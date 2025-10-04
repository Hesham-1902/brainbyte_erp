<?php
// BrainByte ERP - Expenses Management
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Expenses {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getExpenses($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "e.date >= ?";
            $params[] = $filters['from_date'];
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "e.date <= ?";
            $params[] = $filters['to_date'];
        }
        
        if (isset($filters['category']) && !empty($filters['category'])) {
            $where[] = "e.category = ?";
            $params[] = $filters['category'];
        }
        
        if (isset($filters['created_by']) && !empty($filters['created_by'])) {
            $where[] = "e.created_by = ?";
            $params[] = $filters['created_by'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                e.*,
                u.name as created_by_name
            FROM expenses e
            LEFT JOIN users u ON e.created_by = u.id
            {$whereClause}
            ORDER BY e.date DESC, e.created_at DESC
            LIMIT 100
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createExpense($data, $userId) {
        // Validate required fields
        if (empty($data['title']) || empty($data['amount']) || empty($data['date'])) {
            throw new Exception("العنوان والمبلغ والتاريخ مطلوبة");
        }
        
        if ($data['amount'] <= 0) {
            throw new Exception("المبلغ يجب أن يكون أكبر من الصفر");
        }
        
        $expenseData = [
            'title' => $data['title'],
            'amount' => $data['amount'],
            'date' => $data['date'],
            'category' => $data['category'] ?? 'عام',
            'note' => $data['note'] ?? '',
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($expenseData));
        $placeholders = implode(', ', array_fill(0, count($expenseData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO expenses ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($expenseData));
        
        $expenseId = $this->pdo->lastInsertId();
        return $this->getExpense($expenseId);
    }
    
    public function updateExpense($id, $data, $userId) {
        $existing = $this->getExpense($id);
        if (!$existing) {
            throw new Exception("المصروف غير موجود");
        }
        
        $updateData = [
            'title' => $data['title'] ?? $existing['title'],
            'amount' => $data['amount'] ?? $existing['amount'],
            'date' => $data['date'] ?? $existing['date'],
            'category' => $data['category'] ?? $existing['category'],
            'note' => $data['note'] ?? $existing['note']
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE expenses SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getExpense($id);
    }
    
    public function deleteExpense($id) {
        $expense = $this->getExpense($id);
        if (!$expense) {
            throw new Exception("المصروف غير موجود");
        }
        
        $stmt = $this->pdo->prepare("DELETE FROM expenses WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getExpense($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                e.*,
                u.name as created_by_name
            FROM expenses e
            LEFT JOIN users u ON e.created_by = u.id
            WHERE e.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function getExpenseSummary($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "e.date >= ?";
            $params[] = $filters['from_date'];
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "e.date <= ?";
            $params[] = $filters['to_date'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        // Total expenses
        $sql = "
            SELECT 
                COUNT(*) as total_count,
                COALESCE(SUM(amount), 0) as total_amount,
                AVG(amount) as average_amount
            FROM expenses
            {$whereClause}
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $totals = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Expenses by category
        $sql = "
            SELECT 
                category,
                COUNT(*) as count,
                COALESCE(SUM(amount), 0) as amount
            FROM expenses
            {$whereClause}
            GROUP BY category
            ORDER BY amount DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $byCategory = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Monthly trend
        $sql = "
            SELECT 
                strftime('%Y-%m', date) as month,
                COUNT(*) as count,
                COALESCE(SUM(amount), 0) as amount
            FROM expenses
            {$whereClause}
            GROUP BY strftime('%Y-%m', date)
            ORDER BY month DESC
            LIMIT 12
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $monthlyTrend = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return [
            'totals' => $totals,
            'by_category' => $byCategory,
            'monthly_trend' => $monthlyTrend
        ];
    }
    
    public function getExpenseCategories() {
        $stmt = $this->pdo->prepare("
            SELECT DISTINCT category 
            FROM expenses 
            WHERE category IS NOT NULL AND category != ''
            ORDER BY category
        ");
        $stmt->execute();
        $categories = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        // Add common categories if none exist
        if (empty($categories)) {
            $categories = [
                'رواتب',
                'إيجار',
                'مرافق',
                'نقل',
                'مواد مكتبية',
                'صيانة',
                'تسويق',
                'تدريب',
                'أخرى'
            ];
        }
        
        return $categories;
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

// Handle expenses requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $expenses = new Expenses();
    
    $expenseId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    $currentUserId = $expenses->getCurrentUserId();
    if (!$currentUserId && $method !== 'OPTIONS') {
        throw new Exception("المصادقة مطلوبة");
    }
    
    switch ($method) {
        case 'GET':
            if ($action === 'summary') {
                $filters = [
                    'from_date' => $_GET['from_date'] ?? '',
                    'to_date' => $_GET['to_date'] ?? ''
                ];
                $summary = $expenses->getExpenseSummary($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $summary
                ]);
            } elseif ($action === 'categories') {
                $categories = $expenses->getExpenseCategories();
                echo json_encode([
                    'success' => true,
                    'data' => $categories
                ]);
            } elseif ($expenseId) {
                $expense = $expenses->getExpense($expenseId);
                if ($expense) {
                    echo json_encode([
                        'success' => true,
                        'data' => $expense
                    ]);
                } else {
                    throw new Exception("المصروف غير موجود");
                }
            } else {
                $filters = [
                    'from_date' => $_GET['from_date'] ?? '',
                    'to_date' => $_GET['to_date'] ?? '',
                    'category' => $_GET['category'] ?? '',
                    'created_by' => $_GET['created_by'] ?? ''
                ];
                $expensesList = $expenses->getExpenses($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $expensesList
                ]);
            }
            break;
            
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $expense = $expenses->createExpense($input, $currentUserId);
            echo json_encode([
                'success' => true,
                'data' => $expense,
                'message' => 'تم إنشاء المصروف بنجاح'
            ]);
            break;
            
        case 'PUT':
            if (!$expenseId) {
                throw new Exception("معرف المصروف مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $expense = $expenses->updateExpense($expenseId, $input, $currentUserId);
            echo json_encode([
                'success' => true,
                'data' => $expense,
                'message' => 'تم تحديث المصروف بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$expenseId) {
                throw new Exception("معرف المصروف مطلوب");
            }
            $expenses->deleteExpense($expenseId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف المصروف بنجاح'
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