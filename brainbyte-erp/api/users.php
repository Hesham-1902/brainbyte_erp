<?php
// BrainByte ERP - Users Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Users {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getUsers($filters = []) {
        $where = ['u.active = 1'];
        $params = [];
        
        if (isset($filters['role']) && !empty($filters['role'])) {
            $where[] = "u.role = ?";
            $params[] = $filters['role'];
        }
        
        if (isset($filters['warehouse_id']) && !empty($filters['warehouse_id'])) {
            $where[] = "u.warehouse_id = ?";
            $params[] = $filters['warehouse_id'];
        }
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(u.username LIKE ? OR u.name LIKE ? OR u.email LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                u.id, u.username, u.role, u.name, u.email, u.phone,
                u.warehouse_id, u.last_login, u.created_at, u.updated_at,
                w.name as warehouse_name
            FROM users u
            LEFT JOIN warehouses w ON u.warehouse_id = w.id
            {$whereClause}
            ORDER BY u.created_at DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createUser($data) {
        // Validate required fields
        $required = ['username', 'password', 'name', 'role'];
        foreach ($required as $field) {
            if (empty($data[$field])) {
                throw new Exception("الحقل {$field} مطلوب");
            }
        }
        
        // Check if username already exists
        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->execute([$data['username']]);
        if ($stmt->fetch()) {
            throw new Exception("اسم المستخدم موجود مسبقاً");
        }
        
        // Validate role
        $validRoles = ['admin', 'manager', 'salesperson', 'accountant', 'warehouse'];
        if (!in_array($data['role'], $validRoles)) {
            throw new Exception("الدور غير صالح");
        }
        
        // Hash password
        $passwordHash = password_hash($data['password'], PASSWORD_DEFAULT);
        
        $userData = [
            'username' => $data['username'],
            'password_hash' => $passwordHash,
            'role' => $data['role'],
            'name' => $data['name'],
            'email' => $data['email'] ?? '',
            'phone' => $data['phone'] ?? '',
            'warehouse_id' => $data['warehouse_id'] ?? null,
            'settings' => json_encode($data['settings'] ?? []),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($userData));
        $placeholders = implode(', ', array_fill(0, count($userData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO users ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($userData));
        
        $userId = $this->pdo->lastInsertId();
        return $this->getUser($userId);
    }
    
    public function updateUser($id, $data) {
        $existing = $this->getUser($id);
        if (!$existing) {
            throw new Exception("المستخدم غير موجود");
        }
        
        // Check if username already exists (excluding current user)
        if (isset($data['username']) && $data['username'] !== $existing['username']) {
            $stmt = $this->pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
            $stmt->execute([$data['username'], $id]);
            if ($stmt->fetch()) {
                throw new Exception("اسم المستخدم موجود مسبقاً");
            }
        }
        
        $updateData = [
            'username' => $data['username'] ?? $existing['username'],
            'role' => $data['role'] ?? $existing['role'],
            'name' => $data['name'] ?? $existing['name'],
            'email' => $data['email'] ?? $existing['email'],
            'phone' => $data['phone'] ?? $existing['phone'],
            'warehouse_id' => $data['warehouse_id'] ?? $existing['warehouse_id'],
            'settings' => json_encode($data['settings'] ?? json_decode($existing['settings'], true) ?? []),
            'updated_at' => date('Y-m-d H:i:s')
        ];
        
        // Update password if provided
        if (!empty($data['password'])) {
            $updateData['password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
        }
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE users SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getUser($id);
    }
    
    public function deleteUser($id) {
        // Prevent deleting own account
        if ($id == $this->getCurrentUserId()) {
            throw new Exception("لا يمكن حذف حسابك الشخصي");
        }
        
        // Check if user has related records
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM sales WHERE user_id = ?");
        $stmt->execute([$id]);
        $salesCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($salesCount > 0) {
            throw new Exception("لا يمكن حذف المستخدم لأنه مرتبط بسجلات مبيعات");
        }
        
        // Soft delete (set active to 0)
        $stmt = $this->pdo->prepare("UPDATE users SET active = 0 WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getUser($id) {
        $stmt = $this->pdo->prepare("
            SELECT u.*, w.name as warehouse_name 
            FROM users u 
            LEFT JOIN warehouses w ON u.warehouse_id = w.id 
            WHERE u.id = ? AND u.active = 1
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function getCurrentUserId() {
        // This should be implemented based on your authentication system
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
    
    public function getRoles() {
        return [
            ['value' => 'admin', 'label' => 'مدير النظام', 'permissions' => ['all']],
            ['value' => 'manager', 'label' => 'مدير', 'permissions' => ['products', 'sales', 'customers', 'reports']],
            ['value' => 'salesperson', 'label' => 'بائع', 'permissions' => ['sales', 'customers']],
            ['value' => 'accountant', 'label' => 'محاسب', 'permissions' => ['sales', 'reports', 'expenses']],
            ['value' => 'warehouse', 'label' => 'مسؤول مخزن', 'permissions' => ['products', 'warehouses']]
        ];
    }
}

// Handle users requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $users = new Users();
    
    $userId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    // Check authentication
    $headers = getallheaders();
    $authHeader = $headers['Authorization'] ?? '';
    if (empty($authHeader) && $method !== 'OPTIONS') {
        throw new Exception("المصادقة مطلوبة");
    }
    
    switch ($method) {
        case 'GET':
            if ($action === 'roles') {
                $roles = $users->getRoles();
                echo json_encode([
                    'success' => true,
                    'data' => $roles
                ]);
            } elseif ($userId) {
                $user = $users->getUser($userId);
                if ($user) {
                    echo json_encode([
                        'success' => true,
                        'data' => $user
                    ]);
                } else {
                    throw new Exception("المستخدم غير موجود");
                }
            } else {
                $filters = [
                    'role' => $_GET['role'] ?? '',
                    'warehouse_id' => $_GET['warehouse_id'] ?? '',
                    'search' => $_GET['search'] ?? ''
                ];
                $usersList = $users->getUsers($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $usersList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $user = $users->createUser($input);
            echo json_encode([
                'success' => true,
                'data' => $user,
                'message' => 'تم إنشاء المستخدم بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$userId) {
                throw new Exception("معرف المستخدم مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $user = $users->updateUser($userId, $input);
            echo json_encode([
                'success' => true,
                'data' => $user,
                'message' => 'تم تحديث المستخدم بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$userId) {
                throw new Exception("معرف المستخدم مطلوب");
            }
            $users->deleteUser($userId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف المستخدم بنجاح'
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