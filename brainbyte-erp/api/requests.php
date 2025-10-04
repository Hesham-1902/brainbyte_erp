<?php
// BrainByte ERP - Requests Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Requests {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getRequests($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['type']) && !empty($filters['type'])) {
            $where[] = "r.type = ?";
            $params[] = $filters['type'];
        }
        
        if (isset($filters['status']) && !empty($filters['status'])) {
            $where[] = "r.status = ?";
            $params[] = $filters['status'];
        }
        
        if (isset($filters['from_warehouse']) && !empty($filters['from_warehouse'])) {
            $where[] = "r.from_warehouse = ?";
            $params[] = $filters['from_warehouse'];
        }
        
        if (isset($filters['to_warehouse']) && !empty($filters['to_warehouse'])) {
            $where[] = "r.to_warehouse = ?";
            $params[] = $filters['to_warehouse'];
        }
        
        if (isset($filters['created_by']) && !empty($filters['created_by'])) {
            $where[] = "r.created_by = ?";
            $params[] = $filters['created_by'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                r.*,
                wf.name as from_warehouse_name,
                wt.name as to_warehouse_name,
                uc.name as created_by_name,
                ua.name as approved_by_name
            FROM requests r
            LEFT JOIN warehouses wf ON r.from_warehouse = wf.id
            LEFT JOIN warehouses wt ON r.to_warehouse = wt.id
            LEFT JOIN users uc ON r.created_by = uc.id
            LEFT JOIN users ua ON r.approved_by = ua.id
            {$whereClause}
            ORDER BY r.created_at DESC
            LIMIT 100
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createRequest($data, $userId) {
        // Validate required fields
        if (empty($data['type']) || empty($data['from_warehouse']) || empty($data['to_warehouse'])) {
            throw new Exception("نوع الطلب والمخازن مطلوبة");
        }
        
        if (empty($data['items']) || !is_array($data['items']) || count($data['items']) === 0) {
            throw new Exception("يجب إضافة منتجات للطلب");
        }
        
        // Validate request type
        $validTypes = ['transfer', 'issue'];
        if (!in_array($data['type'], $validTypes)) {
            throw new Exception("نوع الطلب غير صالح");
        }
        
        // Validate warehouses are different
        if ($data['from_warehouse'] == $data['to_warehouse']) {
            throw new Exception("يجب أن يكون المخزن المصدر والهدف مختلفين");
        }
        
        $itemsData = [];
        
        // Validate items and check stock availability for transfers
        foreach ($data['items'] as $item) {
            if (empty($item['product_id']) || empty($item['quantity'])) {
                throw new Exception("بيانات المنتج غير مكتملة");
            }
            
            // Get product details
            $product = $this->getProduct($item['product_id']);
            if (!$product) {
                throw new Exception("المنتج غير موجود: " . $item['product_id']);
            }
            
            // Check stock availability for transfers
            if ($data['type'] === 'transfer') {
                $availableStock = $this->getAvailableStock($item['product_id'], $data['from_warehouse']);
                if ($availableStock < $item['quantity']) {
                    throw new Exception("الكمية غير متوفرة للمنتج: " . $product['name_ar']);
                }
            }
            
            $itemsData[] = [
                'product_id' => $item['product_id'],
                'product_name' => $product['name_ar'],
                'quantity' => $item['quantity'],
                'notes' => $item['notes'] ?? ''
            ];
        }
        
        $requestData = [
            'type' => $data['type'],
            'from_warehouse' => $data['from_warehouse'],
            'to_warehouse' => $data['to_warehouse'],
            'items' => json_encode($itemsData, JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($requestData));
        $placeholders = implode(', ', array_fill(0, count($requestData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO requests ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($requestData));
        
        $requestId = $this->pdo->lastInsertId();
        return $this->getRequest($requestId);
    }
    
    public function approveRequest($id, $userId, $action = 'approve') {
        $request = $this->getRequest($id);
        if (!$request) {
            throw new Exception("الطلب غير موجود");
        }
        
        if ($request['status'] !== 'pending') {
            throw new Exception("الطلب ليس في حالة انتظار للموافقة");
        }
        
        if ($action === 'approve') {
            return $this->processApproval($request, $userId);
        } elseif ($action === 'reject') {
            return $this->processRejection($request, $userId);
        } else {
            throw new Exception("الإجراء غير معروف");
        }
    }
    
    private function processApproval($request, $userId) {
        // Start transaction
        $this->pdo->beginTransaction();
        
        try {
            // Update request status
            $stmt = $this->pdo->prepare("
                UPDATE requests 
                SET status = 'approved', approved_by = ?, approved_at = datetime('now') 
                WHERE id = ?
            ");
            $stmt->execute([$userId, $request['id']]);
            
            // Process items based on request type
            $items = json_decode($request['items'], true);
            
            foreach ($items as $item) {
                if ($request['type'] === 'transfer') {
                    $this->processTransfer($item, $request['from_warehouse'], $request['to_warehouse'], $userId, $request['id']);
                } elseif ($request['type'] === 'issue') {
                    $this->processIssue($item, $request['from_warehouse'], $userId, $request['id']);
                }
            }
            
            $this->pdo->commit();
            
            return $this->getRequest($request['id']);
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    private function processRejection($request, $userId) {
        $stmt = $this->pdo->prepare("
            UPDATE requests 
            SET status = 'rejected', approved_by = ?, approved_at = datetime('now') 
            WHERE id = ?
        ");
        $stmt->execute([$userId, $request['id']]);
        
        return $this->getRequest($request['id']);
    }
    
    private function processTransfer($item, $fromWarehouse, $toWarehouse, $userId, $requestId) {
        // Reduce stock from source warehouse
        $stmt = $this->pdo->prepare("
            UPDATE warehouse_stock 
            SET quantity = quantity - ? 
            WHERE product_id = ? AND warehouse_id = ?
        ");
        $stmt->execute([$item['quantity'], $item['product_id'], $fromWarehouse]);
        
        // Add stock to destination warehouse
        $stmt = $this->pdo->prepare("
            INSERT INTO warehouse_stock (warehouse_id, product_id, quantity, created_at, updated_at)
            VALUES (?, ?, ?, datetime('now'), datetime('now'))
            ON CONFLICT(warehouse_id, product_id) 
            DO UPDATE SET quantity = quantity + ?
        ");
        $stmt->execute([$toWarehouse, $item['product_id'], $item['quantity'], $item['quantity']]);
        
        // Create stock movement
        $stmt = $this->pdo->prepare("
            INSERT INTO stock_movements (product_id, warehouse_from, warehouse_to, type, qty, user_id, related_id, created_at)
            VALUES (?, ?, ?, 'transfer', ?, ?, ?, ?)
        ");
        $stmt->execute([
            $item['product_id'], 
            $fromWarehouse, 
            $toWarehouse, 
            $item['quantity'], 
            $userId, 
            $requestId, 
            date('Y-m-d H:i:s')
        ]);
    }
    
    private function processIssue($item, $fromWarehouse, $userId, $requestId) {
        // Reduce stock from warehouse
        $stmt = $this->pdo->prepare("
            UPDATE warehouse_stock 
            SET quantity = quantity - ? 
            WHERE product_id = ? AND warehouse_id = ?
        ");
        $stmt->execute([$item['quantity'], $item['product_id'], $fromWarehouse]);
        
        // Create stock movement
        $stmt = $this->pdo->prepare("
            INSERT INTO stock_movements (product_id, warehouse_from, type, qty, user_id, related_id, created_at)
            VALUES (?, ?, 'issue', ?, ?, ?, ?)
        ");
        $stmt->execute([
            $item['product_id'], 
            $fromWarehouse, 
            $item['quantity'], 
            $userId, 
            $requestId, 
            date('Y-m-d H:i:s')
        ]);
    }
    
    public function deleteRequest($id) {
        $request = $this->getRequest($id);
        if (!$request) {
            throw new Exception("الطلب غير موجود");
        }
        
        if ($request['status'] !== 'pending') {
            throw new Exception("لا يمكن حذف الطلب إلا إذا كان في حالة انتظار");
        }
        
        $stmt = $this->pdo->prepare("DELETE FROM requests WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getRequest($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                r.*,
                wf.name as from_warehouse_name,
                wt.name as to_warehouse_name,
                uc.name as created_by_name,
                ua.name as approved_by_name
            FROM requests r
            LEFT JOIN warehouses wf ON r.from_warehouse = wf.id
            LEFT JOIN warehouses wt ON r.to_warehouse = wt.id
            LEFT JOIN users uc ON r.created_by = uc.id
            LEFT JOIN users ua ON r.approved_by = ua.id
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

// Handle requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $requests = new Requests();
    
    $requestId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    $currentUserId = $requests->getCurrentUserId();
    if (!$currentUserId && $method !== 'OPTIONS') {
        throw new Exception("المصادقة مطلوبة");
    }
    
    switch ($method) {
        case 'GET':
            if ($requestId) {
                $request = $requests->getRequest($requestId);
                if ($request) {
                    echo json_encode([
                        'success' => true,
                        'data' => $request
                    ]);
                } else {
                    throw new Exception("الطلب غير موجود");
                }
            } else {
                $filters = [
                    'type' => $_GET['type'] ?? '',
                    'status' => $_GET['status'] ?? '',
                    'from_warehouse' => $_GET['from_warehouse'] ?? '',
                    'to_warehouse' => $_GET['to_warehouse'] ?? '',
                    'created_by' => $_GET['created_by'] ?? ''
                ];
                $requestsList = $requests->getRequests($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $requestsList
                ]);
            }
            break;
            
        case 'POST':
            if ($action === 'approve' && $requestId) {
                $input = json_decode(file_get_contents('php://input'), true);
                $actionType = $input['action'] ?? 'approve';
                $request = $requests->approveRequest($requestId, $currentUserId, $actionType);
                echo json_encode([
                    'success' => true,
                    'data' => $request,
                    'message' => $actionType === 'approve' ? 'تم الموافقة على الطلب' : 'تم رفض الطلب'
                ]);
            } else {
                $input = json_decode(file_get_contents('php://input'), true);
                $request = $requests->createRequest($input, $currentUserId);
                echo json_encode([
                    'success' => true,
                    'data' => $request,
                    'message' => 'تم إنشاء الطلب بنجاح'
                ]);
            }
            break;
            
        case 'DELETE':
            if (!$requestId) {
                throw new Exception("معرف الطلب مطلوب");
            }
            $requests->deleteRequest($requestId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف الطلب بنجاح'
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