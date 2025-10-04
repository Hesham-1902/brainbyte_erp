<?php
// BrainByte ERP - Customers Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Customers {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getCustomers($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (isset($filters['has_balance']) && $filters['has_balance'] === 'true') {
            $where[] = "c.balance != 0";
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                c.*,
                COUNT(s.id) as total_sales,
                COALESCE(SUM(s.total), 0) as total_amount,
                COALESCE(SUM(s.paid), 0) as total_paid
            FROM customers c
            LEFT JOIN sales s ON c.id = s.customer_id
            {$whereClause}
            GROUP BY c.id
            ORDER BY c.created_at DESC
            LIMIT 100
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createCustomer($data) {
        // Validate required fields
        if (empty($data['name'])) {
            throw new Exception("اسم العميل مطلوب");
        }
        
        $customerData = [
            'name' => $data['name'],
            'phone' => $data['phone'] ?? '',
            'address' => $data['address'] ?? '',
            'notes' => $data['notes'] ?? '',
            'balance' => $data['balance'] ?? 0,
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($customerData));
        $placeholders = implode(', ', array_fill(0, count($customerData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO customers ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($customerData));
        
        $customerId = $this->pdo->lastInsertId();
        return $this->getCustomer($customerId);
    }
    
    public function updateCustomer($id, $data) {
        $existing = $this->getCustomer($id);
        if (!$existing) {
            throw new Exception("العميل غير موجود");
        }
        
        $updateData = [
            'name' => $data['name'] ?? $existing['name'],
            'phone' => $data['phone'] ?? $existing['phone'],
            'address' => $data['address'] ?? $existing['address'],
            'notes' => $data['notes'] ?? $existing['notes'],
            'balance' => $data['balance'] ?? $existing['balance']
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE customers SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getCustomer($id);
    }
    
    public function deleteCustomer($id) {
        $customer = $this->getCustomer($id);
        if (!$customer) {
            throw new Exception("العميل غير موجود");
        }
        
        // Check if customer has sales
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM sales WHERE customer_id = ?");
        $stmt->execute([$id]);
        $salesCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($salesCount > 0) {
            throw new Exception("لا يمكن حذف العميل لأنه مرتبط بفواتير مبيعات");
        }
        
        // Delete customer
        $stmt = $this->pdo->prepare("DELETE FROM customers WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getCustomer($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                c.*,
                COUNT(s.id) as total_sales,
                COALESCE(SUM(s.total), 0) as total_amount,
                COALESCE(SUM(s.paid), 0) as total_paid
            FROM customers c
            LEFT JOIN sales s ON c.id = s.customer_id
            WHERE c.id = ?
            GROUP BY c.id
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function getCustomerSales($customerId, $filters = []) {
        $where = ["s.customer_id = ?"];
        $params = [$customerId];
        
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
        
        $whereClause = "WHERE " . implode(" AND ", $where);
        
        $sql = "
            SELECT 
                s.*,
                u.name as user_name
            FROM sales s
            LEFT JOIN users u ON s.user_id = u.id
            {$whereClause}
            ORDER BY s.created_at DESC
            LIMIT 50
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function updateCustomerBalance($customerId, $amount) {
        $stmt = $this->pdo->prepare("UPDATE customers SET balance = balance + ? WHERE id = ?");
        $stmt->execute([$amount, $customerId]);
        return true;
    }
}

// Handle customers requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $customers = new Customers();
    
    $customerId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'GET':
            if ($action === 'sales' && $customerId) {
                $filters = [
                    'from_date' => $_GET['from_date'] ?? '',
                    'to_date' => $_GET['to_date'] ?? '',
                    'status' => $_GET['status'] ?? ''
                ];
                $sales = $customers->getCustomerSales($customerId, $filters);
                echo json_encode([
                    'success' => true,
                    'data' => $sales
                ]);
            } elseif ($customerId) {
                $customer = $customers->getCustomer($customerId);
                if ($customer) {
                    echo json_encode([
                        'success' => true,
                        'data' => $customer
                    ]);
                } else {
                    throw new Exception("العميل غير موجود");
                }
            } else {
                $filters = [
                    'search' => $_GET['search'] ?? '',
                    'has_balance' => $_GET['has_balance'] ?? ''
                ];
                $customersList = $customers->getCustomers($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $customersList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $customer = $customers->createCustomer($input);
            echo json_encode([
                'success' => true,
                'data' => $customer,
                'message' => 'تم إنشاء العميل بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$customerId) {
                throw new Exception("معرف العميل مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $customer = $customers->updateCustomer($customerId, $input);
            echo json_encode([
                'success' => true,
                'data' => $customer,
                'message' => 'تم تحديث العميل بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$customerId) {
                throw new Exception("معرف العميل مطلوب");
            }
            $customers->deleteCustomer($customerId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف العميل بنجاح'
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