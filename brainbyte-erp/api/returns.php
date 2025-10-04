<?php
// BrainByte ERP - Returns Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Returns {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getReturns($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "r.created_at >= ?";
            $params[] = $filters['from_date'] . ' 00:00:00';
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "r.created_at <= ?";
            $params[] = $filters['to_date'] . ' 23:59:59';
        }
        
        if (isset($filters['status']) && !empty($filters['status'])) {
            $where[] = "r.status = ?";
            $params[] = $filters['status'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                r.*,
                s.invoice_no as sale_invoice,
                c.name as customer_name
            FROM returns r
            LEFT JOIN sales s ON r.original_sale_id = s.id
            LEFT JOIN customers c ON s.customer_id = c.id
            {$whereClause}
            ORDER BY r.created_at DESC
            LIMIT 100
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createReturn($data, $userId) {
        // Validate required fields
        if (empty($data['items']) || !is_array($data['items']) || count($data['items']) === 0) {
            throw new Exception("يجب إضافة منتجات للاسترجاع");
        }
        
        $originalSaleId = $data['original_sale_id'] ?? null;
        $refundAmount = 0;
        $itemsData = [];
        
        // Validate items and calculate refund
        foreach ($data['items'] as $item) {
            if (empty($item['product_id']) || empty($item['quantity']) || empty($item['price'])) {
                throw new Exception("بيانات المنتج غير مكتملة");
            }
            
            // Get product details
            $product = $this->getProduct($item['product_id']);
            if (!$product) {
                throw new Exception("المنتج غير موجود: " . $item['product_id']);
            }
            
            // If original sale is provided, validate that the product was in that sale
            if ($originalSaleId) {
                $isValid = $this->validateReturnItem($originalSaleId, $item['product_id'], $item['quantity']);
                if (!$isValid) {
                    throw new Exception("المنتج أو الكمية غير صالحة للاسترجاع من الفاتورة الأصلية");
                }
            }
            
            $itemRefund = $item['quantity'] * $item['price'];
            $refundAmount += $itemRefund;
            
            $itemsData[] = [
                'product_id' => $item['product_id'],
                'product_name' => $product['name_ar'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'refund_amount' => $itemRefund
            ];
        }
        
        $returnData = [
            'original_sale_id' => $originalSaleId,
            'items' => json_encode($itemsData, JSON_UNESCAPED_UNICODE),
            'refund_amount' => $refundAmount,
            'status' => $data['status'] ?? 'completed',
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        // Start transaction
        $this->pdo->beginTransaction();
        
        try {
            // Insert return
            $columns = implode(', ', array_keys($returnData));
            $placeholders = implode(', ', array_fill(0, count($returnData), '?'));
            
            $stmt = $this->pdo->prepare("INSERT INTO returns ({$columns}) VALUES ({$placeholders})");
            $stmt->execute(array_values($returnData));
            $returnId = $this->pdo->lastInsertId();
            
            // Update stock and create stock movements
            foreach ($data['items'] as $item) {
                $warehouseId = $item['warehouse_id'] ?? 1;
                $this->updateStockAfterReturn($item['product_id'], $warehouseId, $item['quantity'], $userId, $returnId);
            }
            
            // Update customer balance if original sale has a customer
            if ($originalSaleId) {
                $sale = $this->getSale($originalSaleId);
                if ($sale && $sale['customer_id']) {
                    $this->updateCustomerBalance($sale['customer_id'], -$refundAmount);
                }
            }
            
            $this->pdo->commit();
            
            return $this->getReturn($returnId);
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    public function updateReturn($id, $data) {
        $existing = $this->getReturn($id);
        if (!$existing) {
            throw new Exception("المرتجع غير موجود");
        }
        
        if ($existing['status'] === 'completed') {
            throw new Exception("لا يمكن تعديل مرتجع مكتمل");
        }
        
        $updateData = [
            'status' => $data['status'] ?? $existing['status']
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE returns SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getReturn($id);
    }
    
    public function deleteReturn($id) {
        $return = $this->getReturn($id);
        if (!$return) {
            throw new Exception("المرتجع غير موجود");
        }
        
        if ($return['status'] === 'completed') {
            throw new Exception("لا يمكن حذف مرتجع مكتمل");
        }
        
        // Start transaction
        $this->pdo->beginTransaction();
        
        try {
            // Reverse stock updates
            $items = json_decode($return['items'], true);
            foreach ($items as $item) {
                $warehouseId = 1; // Default warehouse
                $this->reverseStockReturn($item['product_id'], $warehouseId, $item['quantity'], $return['id']);
            }
            
            // Reverse customer balance update
            if ($return['original_sale_id']) {
                $sale = $this->getSale($return['original_sale_id']);
                if ($sale && $sale['customer_id']) {
                    $this->updateCustomerBalance($sale['customer_id'], $return['refund_amount']);
                }
            }
            
            // Delete return
            $stmt = $this->pdo->prepare("DELETE FROM returns WHERE id = ?");
            $stmt->execute([$id]);
            
            $this->pdo->commit();
            
            return true;
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    public function getReturn($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                r.*,
                s.invoice_no as sale_invoice,
                c.name as customer_name
            FROM returns r
            LEFT JOIN sales s ON r.original_sale_id = s.id
            LEFT JOIN customers c ON s.customer_id = c.id
            WHERE r.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function getProduct($productId) {
        $stmt = $this->pdo->prepare("SELECT * FROM products WHERE id = ?");
        $stmt->execute([$productId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function getSale($saleId) {
        $stmt = $this->pdo->prepare("SELECT * FROM sales WHERE id = ?");
        $stmt->execute([$saleId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function validateReturnItem($saleId, $productId, $quantity) {
        $stmt = $this->pdo->prepare("SELECT items FROM sales WHERE id = ?");
        $stmt->execute([$saleId]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$sale) return false;
        
        $items = json_decode($sale['items'], true);
        $totalReturned = $this->getTotalReturnedQuantity($saleId, $productId);
        
        foreach ($items as $item) {
            if ($item['product_id'] == $productId) {
                $maxReturnable = $item['quantity'] - $totalReturned;
                return $quantity <= $maxReturnable;
            }
        }
        
        return false;
    }
    
    private function getTotalReturnedQuantity($saleId, $productId) {
        $stmt = $this->pdo->prepare("
            SELECT SUM(JSON_EXTRACT(value, '$.quantity')) as total_returned
            FROM returns r, json_each(r.items)
            WHERE r.original_sale_id = ? 
            AND JSON_EXTRACT(value, '$.product_id') = ?
            AND r.status != 'cancelled'
        ");
        $stmt->execute([$saleId, $productId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result['total_returned'] ?? 0;
    }
    
    private function updateStockAfterReturn($productId, $warehouseId, $quantity, $userId, $returnId) {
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
        $stmt->execute([$productId, $warehouseId, $quantity, $userId, $returnId, date('Y-m-d H:i:s')]);
    }
    
    private function reverseStockReturn($productId, $warehouseId, $quantity, $returnId) {
        // Update warehouse stock
        $stmt = $this->pdo->prepare("
            UPDATE warehouse_stock 
            SET quantity = quantity - ?
            WHERE product_id = ? AND warehouse_id = ?
        ");
        $stmt->execute([$quantity, $productId, $warehouseId]);
        
        // Delete stock movement
        $stmt = $this->pdo->prepare("DELETE FROM stock_movements WHERE related_id = ? AND type = 'return'");
        $stmt->execute([$returnId]);
    }
    
    private function updateCustomerBalance($customerId, $amount) {
        $stmt = $this->pdo->prepare("UPDATE customers SET balance = balance + ? WHERE id = ?");
        $stmt->execute([$amount, $customerId]);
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

// Handle returns requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $returns = new Returns();
    
    $returnId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    $currentUserId = $returns->getCurrentUserId();
    if (!$currentUserId && $method !== 'OPTIONS') {
        throw new Exception("المصادقة مطلوبة");
    }
    
    switch ($method) {
        case 'GET':
            if ($returnId) {
                $return = $returns->getReturn($returnId);
                if ($return) {
                    echo json_encode([
                        'success' => true,
                        'data' => $return
                    ]);
                } else {
                    throw new Exception("المرتجع غير موجود");
                }
            } else {
                $filters = [
                    'from_date' => $_GET['from_date'] ?? '',
                    'to_date' => $_GET['to_date'] ?? '',
                    'status' => $_GET['status'] ?? ''
                ];
                $returnsList = $returns->getReturns($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $returnsList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $return = $returns->createReturn($input, $currentUserId);
            echo json_encode([
                'success' => true,
                'data' => $return,
                'message' => 'تم إنشاء المرتجع بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$returnId) {
                throw new Exception("معرف المرتجع مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $return = $returns->updateReturn($returnId, $input);
            echo json_encode([
                'success' => true,
                'data' => $return,
                'message' => 'تم تحديث المرتجع بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$returnId) {
                throw new Exception("معرف المرتجع مطلوب");
            }
            $returns->deleteReturn($returnId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف المرتجع بنجاح'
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