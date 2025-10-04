<?php
// BrainByte ERP - Warehouses Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Warehouses {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getWarehouses($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(w.name LIKE ? OR w.location LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm]);
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                w.*,
                COUNT(DISTINCT ws.product_id) as products_count,
                COUNT(DISTINCT u.id) as users_count
            FROM warehouses w
            LEFT JOIN warehouse_stock ws ON w.id = ws.warehouse_id
            LEFT JOIN users u ON w.id = u.warehouse_id AND u.active = 1
            {$whereClause}
            GROUP BY w.id
            ORDER BY w.created_at DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createWarehouse($data) {
        // Validate required fields
        if (empty($data['name'])) {
            throw new Exception("اسم المخزن مطلوب");
        }
        
        // Check if warehouse name already exists
        $stmt = $this->pdo->prepare("SELECT id FROM warehouses WHERE name = ?");
        $stmt->execute([$data['name']]);
        if ($stmt->fetch()) {
            throw new Exception("اسم المخزن موجود مسبقاً");
        }
        
        $warehouseData = [
            'name' => $data['name'],
            'location' => $data['location'] ?? '',
            'settings' => json_encode($data['settings'] ?? []),
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($warehouseData));
        $placeholders = implode(', ', array_fill(0, count($warehouseData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO warehouses ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($warehouseData));
        
        $warehouseId = $this->pdo->lastInsertId();
        return $this->getWarehouse($warehouseId);
    }
    
    public function updateWarehouse($id, $data) {
        $existing = $this->getWarehouse($id);
        if (!$existing) {
            throw new Exception("المخزن غير موجود");
        }
        
        // Check if warehouse name already exists (excluding current warehouse)
        if (isset($data['name']) && $data['name'] !== $existing['name']) {
            $stmt = $this->pdo->prepare("SELECT id FROM warehouses WHERE name = ? AND id != ?");
            $stmt->execute([$data['name'], $id]);
            if ($stmt->fetch()) {
                throw new Exception("اسم المخزن موجود مسبقاً");
            }
        }
        
        $updateData = [
            'name' => $data['name'] ?? $existing['name'],
            'location' => $data['location'] ?? $existing['location'],
            'settings' => json_encode($data['settings'] ?? json_decode($existing['settings'], true) ?? []),
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE warehouses SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getWarehouse($id);
    }
    
    public function deleteWarehouse($id) {
        $warehouse = $this->getWarehouse($id);
        if (!$warehouse) {
            throw new Exception("المخزن غير موجود");
        }
        
        // Check if warehouse has stock
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM warehouse_stock WHERE warehouse_id = ? AND quantity > 0");
        $stmt->execute([$id]);
        $stockCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($stockCount > 0) {
            throw new Exception("لا يمكن حذف المخزن لأنه يحتوي على منتجات في المخزون");
        }
        
        // Check if warehouse has users
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM users WHERE warehouse_id = ? AND active = 1");
        $stmt->execute([$id]);
        $usersCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($usersCount > 0) {
            throw new Exception("لا يمكن حذف المخزن لأنه مرتبط بمستخدمين");
        }
        
        // Delete warehouse
        $stmt = $this->pdo->prepare("DELETE FROM warehouses WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getWarehouse($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                w.*,
                COUNT(DISTINCT ws.product_id) as products_count,
                COUNT(DISTINCT u.id) as users_count
            FROM warehouses w
            LEFT JOIN warehouse_stock ws ON w.id = ws.warehouse_id
            LEFT JOIN users u ON w.id = u.warehouse_id AND u.active = 1
            WHERE w.id = ?
            GROUP BY w.id
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function getWarehouseStock($warehouseId, $filters = []) {
        $where = ["ws.warehouse_id = ?"];
        $params = [$warehouseId];
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(p.name_ar LIKE ? OR p.name_en LIKE ? OR p.sku LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (isset($filters['low_stock']) && $filters['low_stock'] === 'true') {
            $where[] = "ws.quantity <= p.min_stock";
        }
        
        $whereClause = "WHERE " . implode(" AND ", $where);
        
        $sql = "
            SELECT 
                p.id, p.sku, p.barcode, p.name_ar, p.name_en,
                p.sale_price, p.min_stock, p.image_path,
                ws.quantity, ws.last_cost, ws.reserved_qty,
                (ws.quantity - ws.reserved_qty) as available_qty
            FROM warehouse_stock ws
            JOIN products p ON ws.product_id = p.id
            {$whereClause}
            ORDER BY p.name_ar
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function updateStock($warehouseId, $productId, $quantity, $cost = null) {
        // Check if stock record exists
        $stmt = $this->pdo->prepare("SELECT * FROM warehouse_stock WHERE warehouse_id = ? AND product_id = ?");
        $stmt->execute([$warehouseId, $productId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing) {
            // Update existing stock
            $updateData = ['quantity' => $quantity, 'updated_at' => date('Y-m-d H:i:s')];
            if ($cost !== null) {
                $updateData['last_cost'] = $cost;
            }
            
            $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
            $params = array_values($updateData);
            $params[] = $warehouseId;
            $params[] = $productId;
            
            $stmt = $this->pdo->prepare("UPDATE warehouse_stock SET {$setClause} WHERE warehouse_id = ? AND product_id = ?");
            $stmt->execute($params);
        } else {
            // Create new stock record
            $stockData = [
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'quantity' => $quantity,
                'last_cost' => $cost ?? 0,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ];
            
            $columns = implode(', ', array_keys($stockData));
            $placeholders = implode(', ', array_fill(0, count($stockData), '?'));
            
            $stmt = $this->pdo->prepare("INSERT INTO warehouse_stock ({$columns}) VALUES ({$placeholders})");
            $stmt->execute(array_values($stockData));
        }
        
        return true;
    }
}

// Handle warehouses requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $warehouses = new Warehouses();
    
    $warehouseId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'GET':
            if ($action === 'stock' && $warehouseId) {
                $filters = [
                    'search' => $_GET['search'] ?? '',
                    'low_stock' => $_GET['low_stock'] ?? ''
                ];
                $stock = $warehouses->getWarehouseStock($warehouseId, $filters);
                echo json_encode([
                    'success' => true,
                    'data' => $stock
                ]);
            } elseif ($warehouseId) {
                $warehouse = $warehouses->getWarehouse($warehouseId);
                if ($warehouse) {
                    echo json_encode([
                        'success' => true,
                        'data' => $warehouse
                    ]);
                } else {
                    throw new Exception("المخزن غير موجود");
                }
            } else {
                $filters = [
                    'search' => $_GET['search'] ?? ''
                ];
                $warehousesList = $warehouses->getWarehouses($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $warehousesList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $warehouse = $warehouses->createWarehouse($input);
            echo json_encode([
                'success' => true,
                'data' => $warehouse,
                'message' => 'تم إنشاء المخزن بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$warehouseId) {
                throw new Exception("معرف المخزن مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $warehouse = $warehouses->updateWarehouse($warehouseId, $input);
            echo json_encode([
                'success' => true,
                'data' => $warehouse,
                'message' => 'تم تحديث المخزن بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$warehouseId) {
                throw new Exception("معرف المخزن مطلوب");
            }
            $warehouses->deleteWarehouse($warehouseId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف المخزن بنجاح'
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