<?php
// BrainByte ERP - Suppliers Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Suppliers {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getSuppliers($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(s.name LIKE ? OR s.phone LIKE ? OR s.address LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                s.*,
                COUNT(p.id) as products_count
            FROM suppliers s
            LEFT JOIN products p ON s.id = p.supplier_id
            {$whereClause}
            GROUP BY s.id
            ORDER BY s.created_at DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createSupplier($data) {
        // Validate required fields
        if (empty($data['name'])) {
            throw new Exception("اسم المورد مطلوب");
        }
        
        $supplierData = [
            'name' => $data['name'],
            'phone' => $data['phone'] ?? '',
            'address' => $data['address'] ?? '',
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($supplierData));
        $placeholders = implode(', ', array_fill(0, count($supplierData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO suppliers ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($supplierData));
        
        $supplierId = $this->pdo->lastInsertId();
        return $this->getSupplier($supplierId);
    }
    
    public function updateSupplier($id, $data) {
        $existing = $this->getSupplier($id);
        if (!$existing) {
            throw new Exception("المورد غير موجود");
        }
        
        $updateData = [
            'name' => $data['name'] ?? $existing['name'],
            'phone' => $data['phone'] ?? $existing['phone'],
            'address' => $data['address'] ?? $existing['address']
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE suppliers SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getSupplier($id);
    }
    
    public function deleteSupplier($id) {
        $supplier = $this->getSupplier($id);
        if (!$supplier) {
            throw new Exception("المورد غير موجود");
        }
        
        // Check if supplier has products
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM products WHERE supplier_id = ?");
        $stmt->execute([$id]);
        $productsCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($productsCount > 0) {
            throw new Exception("لا يمكن حذف المورد لأنه مرتبط بمنتجات");
        }
        
        // Delete supplier
        $stmt = $this->pdo->prepare("DELETE FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getSupplier($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                s.*,
                COUNT(p.id) as products_count
            FROM suppliers s
            LEFT JOIN products p ON s.id = p.supplier_id
            WHERE s.id = ?
            GROUP BY s.id
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function getSupplierProducts($supplierId) {
        $stmt = $this->pdo->prepare("
            SELECT 
                p.*,
                COALESCE(SUM(ws.quantity), 0) as total_stock
            FROM products p
            LEFT JOIN warehouse_stock ws ON p.id = ws.product_id
            WHERE p.supplier_id = ?
            GROUP BY p.id
            ORDER BY p.created_at DESC
        ");
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Handle suppliers requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $suppliers = new Suppliers();
    
    $supplierId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'GET':
            if ($action === 'products' && $supplierId) {
                $products = $suppliers->getSupplierProducts($supplierId);
                echo json_encode([
                    'success' => true,
                    'data' => $products
                ]);
            } elseif ($supplierId) {
                $supplier = $suppliers->getSupplier($supplierId);
                if ($supplier) {
                    echo json_encode([
                        'success' => true,
                        'data' => $supplier
                    ]);
                } else {
                    throw new Exception("المورد غير موجود");
                }
            } else {
                $filters = [
                    'search' => $_GET['search'] ?? ''
                ];
                $suppliersList = $suppliers->getSuppliers($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $suppliersList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $supplier = $suppliers->createSupplier($input);
            echo json_encode([
                'success' => true,
                'data' => $supplier,
                'message' => 'تم إنشاء المورد بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$supplierId) {
                throw new Exception("معرف المورد مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $supplier = $suppliers->updateSupplier($supplierId, $input);
            echo json_encode([
                'success' => true,
                'data' => $supplier,
                'message' => 'تم تحديث المورد بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$supplierId) {
                throw new Exception("معرف المورد مطلوب");
            }
            $suppliers->deleteSupplier($supplierId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف المورد بنجاح'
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