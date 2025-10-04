<?php
// BrainByte ERP - Sales Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Sales {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getSales($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "s.created_at >= ?";
            $params[] = $filters['from_date'] . ' 00:00:00';
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "s.created_at <= ?";
            $params[] = $filters['to_date'] . ' 23:59:59';
        }
        
        if (isset($filters['status']) && !empty($filters['status'])) {
            $where[] = "s.status = ?";
            $params[] = $filters['status'];
        }
        
        if (isset($filters['customer_id']) && !empty($filters['customer_id'])) {
            $where[] = "s.customer_id = ?";
            $params[] = $filters['customer_id'];
        }
        
        if (isset($filters['user_id']) && !empty($filters['user_id'])) {
            $where[] = "s.user_id = ?";
            $params[] = $filters['user_id'];
        }
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(s.invoice_no LIKE ? OR c.name LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm]);
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                s.*,
                c.name as customer_name,
                c.phone as customer_phone,
                u.name as user_name,
                COUNT(r.id) as returns_count
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.user_id = u.id
            LEFT JOIN returns r ON s.id = r.original_sale_id
            {$whereClause}
            GROUP BY s.id
            ORDER BY s.created_at DESC
            LIMIT 100
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createSale($data, $userId) {
        // Validate required fields
        if (empty($data['items']) || !is_array($data['items']) || count($data['items']) === 0) {
            throw new Exception("يجب إضافة منتجات للفاتورة");
        }
        
        // Generate invoice number
        $invoiceNo = $this->generateInvoiceNumber();
        
        // Calculate totals
        $subtotal = 0;
        $itemsData = [];
        
        foreach ($data['items'] as $item) {
            if (empty($item['product_id']) || empty($item['quantity']) || empty($item['price'])) {
                throw new Exception("بيانات المنتج غير مكتملة");
            }
            
            // Get product details
            $product = $this->getProduct($item['product_id']);
            if (!$product) {
                throw new Exception("المنتج غير موجود: " . $item['product_id']);
            }
            
            // Check stock availability
            $availableStock = $this->getAvailableStock($item['product_id'], $item['warehouse_id'] ?? 1);
            if ($availableStock < $item['quantity']) {
                throw new Exception("الكمية غير متوفرة للمنتج: " . $product['name_ar']);
            }
            
            $itemTotal = $item['quantity'] * $item['price'];
            $subtotal += $itemTotal;
            
            $itemsData[] = [
                'product_id' => $item['product_id'],
                'product_name' => $product['name_ar'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'total' => $itemTotal
            ];
        }
        
        $discount = $data['discount'] ?? 0;
        $total = $subtotal - $discount;
        $paid = $data['paid'] ?? $total;
        $due = $total - $paid;
        
        $saleData = [
            'invoice_no' => $invoiceNo,
            'customer_id' => $data['customer_id'] ?? null,
            'user_id' => $userId,
            'items' => json_encode($itemsData, JSON_UNESCAPED_UNICODE),
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'paid' => $paid,
            'due' => $due,
            'status' => $due > 0 ? 'pending' : 'completed',
            'payment_method' => $data['payment_method'] ?? 'cash',
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        // Start transaction
        $this->pdo->beginTransaction();
        
        try {
            // Insert sale
            $columns = implode(', ', array_keys($saleData));
            $placeholders = implode(', ', array_fill(0, count($saleData), '?'));
            
            $stmt = $this->pdo->prepare("INSERT INTO sales ({$columns}) VALUES ({$placeholders})");
            $stmt->execute(array_values($saleData));
            $saleId = $this->pdo->lastInsertId();
            
            // Update stock and create stock movements
            foreach ($data['items'] as $item) {
                $warehouseId = $item['warehouse_id'] ?? 1;
                $this->updateStockAfterSale($item['product_id'], $warehouseId, $item['quantity'], $userId, $saleId);
            }
            
            // Update customer balance if customer exists
            if (!empty($data['customer_id'])) {
                $this->updateCustomerBalance($data['customer_id'], $due);
            }
            
            $this->pdo->commit();
            
            return $this->getSale($saleId);
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    public function updateSale($id, $data, $userId) {
        $existing = $this->getSale($id);
        if (!$existing) {
            throw new Exception("الفاتورة غير موجودة");
        }
        
        if ($existing['status'] === 'completed' && $existing['due'] == 0) {
            throw new Exception("لا يمكن تعديل فاتورة مكتملة الدفع");
        }
        
        // Only allow updating payment info for now
        $updateData = [
            'paid' => $data['paid'] ?? $existing['paid'],
            'due' => $existing['total'] - ($data['paid'] ?? $existing['paid']),
            'status' => ($existing['total'] - ($data['paid'] ?? $existing['paid'])) > 0 ? 'pending' : 'completed',
            'payment_method' => $data['payment_method'] ?? $existing['payment_method']
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE sales SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        // Update customer balance if changed
        if (!empty($existing['customer_id']) && isset($data['paid'])) {
            $newDue = $existing['total'] - $data['paid'];
            $this->updateCustomerBalance($existing['customer_id'], $newDue);
        }
        
        return $this->getSale($id);
    }
    
    public function deleteSale($id) {
        $sale = $this->getSale($id);
        if (!$sale) {
            throw new Exception("الفاتورة غير موجودة");
        }
        
        // Check if sale has returns
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM returns WHERE original_sale_id = ?");
        $stmt->execute([$id]);
        $returnsCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($returnsCount > 0) {
            throw new Exception("لا يمكن حذف الفاتورة لأنها مرتبطة بمرتجعات");
        }
        
        // Start transaction
        $this->pdo->beginTransaction();
        
        try {
            // Restore stock
            $items = json_decode($sale['items'], true);
            foreach ($items as $item) {
                $warehouseId = 1; // Default warehouse, you might want to store this in sale items
                $this->updateStockAfterReturn($item['product_id'], $warehouseId, $item['quantity'], $sale['user_id'], $sale['id']);
            }
            
            // Update customer balance
            if (!empty($sale['customer_id'])) {
                $this->updateCustomerBalance($sale['customer_id'], -$sale['due']);
            }
            
            // Delete sale
            $stmt = $this->pdo->prepare("DELETE FROM sales WHERE id = ?");
            $stmt->execute([$id]);
            
            $this->pdo->commit();
            
            return true;
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    public function getSale($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                s.*,
                c.name as customer_name,
                c.phone as customer_phone,
                u.name as user_name
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.user_id = u.id
            WHERE s.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function generateInvoiceNumber() {
        $prefix = 'INV';
        $year = date('Y');
        $month = date('m');
        
        // Get last invoice number for this month
        $stmt = $this->pdo->prepare("
            SELECT invoice_no FROM sales 
            WHERE invoice_no LIKE ? 
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$prefix . $year . $month . '%']);
        $lastInvoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($lastInvoice) {
            $lastNumber = intval(substr($lastInvoice['invoice_no'], -4));
            $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '0001';
        }
        
        return $prefix . $year . $month . $newNumber;
    }
    
    private function getProduct($productId) {
        $stmt = $this->pdo->prepare("SELECT * FROM products WHERE id = ?");
        $stmt->execute([$productId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function getAvailableStock($productId, $warehouseId) {
        $stmt = $this->pdo->prepare("
            SELECT quantity - reserved_qty as available 
            FROM warehouse_stock 
            WHERE product_id = ? AND warehouse_id = ?
        ");
        $stmt->execute([$productId, $warehouseId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $result['available'] : 0;
    }
    
    private function updateStockAfterSale($productId, $warehouseId, $quantity, $userId, $saleId) {
        // Update warehouse stock
        $stmt = $this->pdo->prepare("
            UPDATE warehouse_stock 
            SET quantity = quantity - ?, reserved_qty = reserved_qty - ?
            WHERE product_id = ? AND warehouse_id = ?
        ");
        $stmt->execute([$quantity, $quantity, $productId, $warehouseId]);
        
        // Create stock movement
        $stmt = $this->pdo->prepare("
            INSERT INTO stock_movements (product_id, warehouse_from, type, qty, user_id, related_id, created_at)
            VALUES (?, ?, 'sale', ?, ?, ?, ?)
        ");
        $stmt->execute([$productId, $warehouseId, $quantity, $userId, $saleId, date('Y-m-d H:i:s')]);
    }
    
    private function updateStockAfterReturn($productId, $warehouseId, $quantity, $userId, $saleId) {
        // Update warehouse stock
        $stmt = $this->pdo->prepare("
            UPDATE warehouse_stock 
            SET quantity = quantity + ?
            WHERE product_id = ? AND warehouse_id = ?
        ");
        $stmt->execute([$quantity, $productId, $warehouseId]);
        
        // Create stock movement
        $stmt = $this->pdo->prepare("
            INSERT INTO stock_movements (product_id, warehouse_to, type, qty, user_id, related_id, created_at)
            VALUES (?, ?, 'return', ?, ?, ?, ?)
        ");
        $stmt->execute([$productId, $warehouseId, $quantity, $userId, $saleId, date('Y-m-d H:i:s')]);
    }
    
    private function updateCustomerBalance($customerId, $dueAmount) {
        $stmt = $this->pdo->prepare("UPDATE customers SET balance = balance + ? WHERE id = ?");
        $stmt->execute([$dueAmount, $customerId]);
    }
    
    private function getCurrentUserId() {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? '';
        
        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            $token = $matches[1];
            require_once 'auth.php';
            $auth = new Auth();
            $userData = $auth->verifyToken($token);
            return $userData->user_id;
        }
        
        return null;
    }
}

// Handle sales requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $sales = new Sales();
    
    $saleId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    $currentUserId = $sales->getCurrentUserId();
    if (!$currentUserId && $method !== 'OPTIONS') {
        throw new Exception("المصادقة مطلوبة");
    }
    
    switch ($method) {
        case 'GET':
            if ($saleId) {
                $sale = $sales->getSale($saleId);
                if ($sale) {
                    echo json_encode([
                        'success' => true,
                        'data' => $sale
                    ]);
                } else {
                    throw new Exception("الفاتورة غير موجودة");
                }
            } else {
                $filters = [
                    'from_date' => $_GET['from_date'] ?? '',
                    'to_date' => $_GET['to_date'] ?? '',
                    'status' => $_GET['status'] ?? '',
                    'customer_id' => $_GET['customer_id'] ?? '',
                    'user_id' => $_GET['user_id'] ?? '',
                    'search' => $_GET['search'] ?? ''
                ];
                $salesList = $sales->getSales($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $salesList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $sale = $sales->createSale($input, $currentUserId);
            echo json_encode([
                'success' => true,
                'data' => $sale,
                'message' => 'تم إنشاء الفاتورة بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$saleId) {
                throw new Exception("معرف الفاتورة مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $sale = $sales->updateSale($saleId, $input, $currentUserId);
            echo json_encode([
                'success' => true,
                'data' => $sale,
                'message' => 'تم تحديث الفاتورة بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$saleId) {
                throw new Exception("معرف الفاتورة مطلوب");
            }
            $sales->deleteSale($saleId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف الفاتورة بنجاح'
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