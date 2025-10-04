<?php
// BrainByte ERP - Products Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Products {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getProducts($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(p.name_ar LIKE ? OR p.name_en LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (isset($filters['category_id']) && !empty($filters['category_id'])) {
            $where[] = "p.category_id = ?";
            $params[] = $filters['category_id'];
        }
        
        if (isset($filters['warehouse_id']) && !empty($filters['warehouse_id'])) {
            $where[] = "ws.warehouse_id = ?";
            $params[] = $filters['warehouse_id'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                p.*,
                c.name_ar as category_name_ar,
                c.name_en as category_name_en,
                COALESCE(SUM(ws.quantity), 0) as total_stock
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN warehouse_stock ws ON p.id = ws.product_id
            {$whereClause}
            GROUP BY p.id
            ORDER BY p.created_at DESC
            LIMIT 100
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return $products;
    }
    
    public function createProduct($data, $files = []) {
        // Validate required fields
        $required = ['sku', 'name_ar', 'sale_price'];
        foreach ($required as $field) {
            if (empty($data[$field])) {
                throw new Exception("الحقل {$field} مطلوب");
            }
        }
        
        // Check if SKU already exists
        $stmt = $this->pdo->prepare("SELECT id FROM products WHERE sku = ?");
        $stmt->execute([$data['sku']]);
        if ($stmt->fetch()) {
            throw new Exception("رقم SKU موجود مسبقاً");
        }
        
        // Handle image upload
        $imagePath = null;
        if (isset($files['image']) && $files['image']['error'] === UPLOAD_ERR_OK) {
            $imagePath = $this->handleImageUpload($files['image']);
        }
        
        // Prepare product data
        $productData = [
            'sku' => $data['sku'],
            'barcode' => $data['barcode'] ?? '',
            'name_ar' => $data['name_ar'],
            'name_en' => $data['name_en'] ?? '',
            'description' => json_encode([
                'ar' => $data['description_ar'] ?? '',
                'en' => $data['description_en'] ?? ''
            ]),
            'category_id' => $data['category_id'] ?? null,
            'unit' => $data['unit'] ?? 'piece',
            'purchase_price' => $data['purchase_price'] ?? 0,
            'sale_price' => $data['sale_price'],
            'min_stock' => $data['min_stock'] ?? 0,
            'image_path' => $imagePath,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ];
        
        // Insert product
        $columns = implode(', ', array_keys($productData));
        $placeholders = implode(', ', array_fill(0, count($productData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO products ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($productData));
        
        $productId = $this->pdo->lastInsertId();
        
        return $this->getProduct($productId);
    }
    
    public function updateProduct($id, $data, $files = []) {
        // Check if product exists
        $existing = $this->getProduct($id);
        if (!$existing) {
            throw new Exception("المنتج غير موجود");
        }
        
        // Handle image upload
        $imagePath = $existing['image_path'];
        if (isset($files['image']) && $files['image']['error'] === UPLOAD_ERR_OK) {
            // Delete old image if exists
            if ($imagePath && file_exists(Config::UPLOAD_PATH . $imagePath)) {
                unlink(Config::UPLOAD_PATH . $imagePath);
            }
            $imagePath = $this->handleImageUpload($files['image']);
        }
        
        // Prepare update data
        $updateData = [
            'name_ar' => $data['name_ar'] ?? $existing['name_ar'],
            'name_en' => $data['name_en'] ?? $existing['name_en'],
            'description' => json_encode([
                'ar' => $data['description_ar'] ?? (json_decode($existing['description'], true)['ar'] ?? ''),
                'en' => $data['description_en'] ?? (json_decode($existing['description'], true)['en'] ?? '')
            ]),
            'category_id' => $data['category_id'] ?? $existing['category_id'],
            'unit' => $data['unit'] ?? $existing['unit'],
            'purchase_price' => $data['purchase_price'] ?? $existing['purchase_price'],
            'sale_price' => $data['sale_price'] ?? $existing['sale_price'],
            'min_stock' => $data['min_stock'] ?? $existing['min_stock'],
            'image_path' => $imagePath,
            'updated_at' => date('Y-m-d H:i:s')
        ];
        
        // Only update barcode if provided and not duplicate
        if (isset($data['barcode']) && $data['barcode'] !== $existing['barcode']) {
            $stmt = $this->pdo->prepare("SELECT id FROM products WHERE barcode = ? AND id != ?");
            $stmt->execute([$data['barcode'], $id]);
            if ($stmt->fetch()) {
                throw new Exception("الباركود موجود مسبقاً");
            }
            $updateData['barcode'] = $data['barcode'];
        }
        
        // Build update query
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE products SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getProduct($id);
    }
    
    public function deleteProduct($id) {
        // Check if product exists
        $product = $this->getProduct($id);
        if (!$product) {
            throw new Exception("المنتج غير موجود");
        }
        
        // Check if product has sales or stock
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) as count FROM sales s 
            WHERE EXISTS (SELECT 1 FROM json_each(s.items) WHERE json_extract(value, '$.product_id') = ?)
        ");
        $stmt->execute([$id]);
        $salesCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($salesCount > 0) {
            throw new Exception("لا يمكن حذف المنتج لأنه مرتبط بمبيعات سابقة");
        }
        
        // Delete product image if exists
        if ($product['image_path'] && file_exists(Config::UPLOAD_PATH . $product['image_path'])) {
            unlink(Config::UPLOAD_PATH . $product['image_path']);
        }
        
        // Delete product
        $stmt = $this->pdo->prepare("DELETE FROM products WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getProduct($id) {
        $stmt = $this->pdo->prepare("
            SELECT p.*, c.name_ar as category_name_ar, c.name_en as category_name_en
            FROM products p 
            LEFT JOIN categories c ON p.category_id = c.id 
            WHERE p.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function handleImageUpload($file) {
        // Validate file type
        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (!in_array($file['type'], $allowedTypes)) {
            throw new Exception("نوع الملف غير مسموح به. المسموح: JPEG, PNG, GIF, WebP");
        }
        
        // Validate file size
        if ($file['size'] > Config::MAX_FILE_SIZE) {
            throw new Exception("حجم الملف كبير جداً. الحد الأقصى: 3MB");
        }
        
        // Generate unique filename
        $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
        $filename = uniqid() . '.' . $extension;
        $filepath = Config::UPLOAD_PATH . $filename;
        
        // Move uploaded file
        if (!move_uploaded_file($file['tmp_name'], $filepath)) {
            throw new Exception("فشل في رفع الملف");
        }
        
        return $filename;
    }
    
    public function generateBarcode() {
        $prefix = 'BB';
        $timestamp = time();
        $random = mt_rand(1000, 9999);
        return "{$prefix}{$timestamp}{$random}";
    }
}

// Handle products requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $products = new Products();
    
    // Get product ID from URL if present
    $productId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'GET':
            if ($action === 'generate_barcode') {
                $barcode = $products->generateBarcode();
                echo json_encode([
                    'success' => true,
                    'data' => ['barcode' => $barcode]
                ]);
            } elseif ($productId) {
                $product = $products->getProduct($productId);
                if ($product) {
                    echo json_encode([
                        'success' => true,
                        'data' => $product
                    ]);
                } else {
                    throw new Exception("المنتج غير موجود");
                }
            } else {
                $filters = [
                    'search' => $_GET['search'] ?? '',
                    'category_id' => $_GET['category_id'] ?? '',
                    'warehouse_id' => $_GET['warehouse_id'] ?? ''
                ];
                $productsList = $products->getProducts($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $productsList
                ]);
            }
            break;
            
        case 'POST':
            if ($productId) {
                // Update existing product
                $data = $_POST;
                $product = $products->updateProduct($productId, $data, $_FILES);
                echo json_encode([
                    'success' => true,
                    'data' => $product,
                    'message' => 'تم تحديث المنتج بنجاح'
                ]);
            } else {
                // Create new product
                $data = $_POST;
                $product = $products->createProduct($data, $_FILES);
                echo json_encode([
                    'success' => true,
                    'data' => $product,
                    'message' => 'تم إنشاء المنتج بنجاح'
                ]);
            }
            break;
            
        case 'DELETE':
            if (!$productId) {
                throw new Exception("معرف المنتج مطلوب");
            }
            $products->deleteProduct($productId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف المنتج بنجاح'
            ]);
            break;
            
        default:
            throw new Exception("طريقة غير معتمدة");
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>