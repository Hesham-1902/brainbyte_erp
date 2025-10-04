<?php
// BrainByte ERP - Human Resources
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class HR {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getEmployees($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['search']) && !empty($filters['search'])) {
            $where[] = "(e.name LIKE ? OR e.position LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm]);
        }
        
        if (isset($filters['position']) && !empty($filters['position'])) {
            $where[] = "e.position = ?";
            $params[] = $filters['position'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                e.*,
                COUNT(DISTINCT s.id) as total_sales,
                COALESCE(SUM(s.total), 0) as sales_amount
            FROM employees e
            LEFT JOIN sales s ON e.id = s.user_id
            {$whereClause}
            GROUP BY e.id
            ORDER BY e.created_at DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createEmployee($data) {
        // Validate required fields
        if (empty($data['name'])) {
            throw new Exception("اسم الموظف مطلوب");
        }
        
        $employeeData = [
            'name' => $data['name'],
            'position' => $data['position'] ?? '',
            'salary' => $data['salary'] ?? 0,
            'allowances' => json_encode($data['allowances'] ?? []),
            'deductions' => json_encode($data['deductions'] ?? []),
            'attendance' => json_encode($data['attendance'] ?? []),
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($employeeData));
        $placeholders = implode(', ', array_fill(0, count($employeeData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO employees ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($employeeData));
        
        $employeeId = $this->pdo->lastInsertId();
        return $this->getEmployee($employeeId);
    }
    
    public function updateEmployee($id, $data) {
        $existing = $this->getEmployee($id);
        if (!$existing) {
            throw new Exception("الموظف غير موجود");
        }
        
        $updateData = [
            'name' => $data['name'] ?? $existing['name'],
            'position' => $data['position'] ?? $existing['position'],
            'salary' => $data['salary'] ?? $existing['salary'],
            'allowances' => json_encode($data['allowances'] ?? json_decode($existing['allowances'], true) ?? []),
            'deductions' => json_encode($data['deductions'] ?? json_decode($existing['deductions'], true) ?? []),
            'attendance' => json_encode($data['attendance'] ?? json_decode($existing['attendance'], true) ?? [])
        ];
        
        $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($updateData)));
        $params = array_values($updateData);
        $params[] = $id;
        
        $stmt = $this->pdo->prepare("UPDATE employees SET {$setClause} WHERE id = ?");
        $stmt->execute($params);
        
        return $this->getEmployee($id);
    }
    
    public function deleteEmployee($id) {
        $employee = $this->getEmployee($id);
        if (!$employee) {
            throw new Exception("الموظف غير موجود");
        }
        
        // Check if employee has sales
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM sales WHERE user_id = ?");
        $stmt->execute([$id]);
        $salesCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
        
        if ($salesCount > 0) {
            throw new Exception("لا يمكن حذف الموظف لأنه مرتبط بسجلات مبيعات");
        }
        
        // Delete employee
        $stmt = $this->pdo->prepare("DELETE FROM employees WHERE id = ?");
        $stmt->execute([$id]);
        
        return true;
    }
    
    public function getEmployee($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                e.*,
                COUNT(DISTINCT s.id) as total_sales,
                COALESCE(SUM(s.total), 0) as sales_amount
            FROM employees e
            LEFT JOIN sales s ON e.id = s.user_id
            WHERE e.id = ?
            GROUP BY e.id
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function recordAttendance($employeeId, $date, $status, $notes = '') {
        $employee = $this->getEmployee($employeeId);
        if (!$employee) {
            throw new Exception("الموظف غير موجود");
        }
        
        $attendance = json_decode($employee['attendance'], true) ?? [];
        
        // Remove existing record for the same date
        $attendance = array_filter($attendance, function($record) use ($date) {
            return $record['date'] !== $date;
        });
        
        // Add new record
        $attendance[] = [
            'date' => $date,
            'status' => $status,
            'notes' => $notes,
            'recorded_at' => date('Y-m-d H:i:s')
        ];
        
        // Update employee record
        $stmt = $this->pdo->prepare("UPDATE employees SET attendance = ? WHERE id = ?");
        $stmt->execute([json_encode($attendance), $employeeId]);
        
        return $this->getEmployee($employeeId);
    }
    
    public function getAttendanceReport($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "DATE(JSON_EXTRACT(value, '$.date')) >= ?";
            $params[] = $filters['from_date'];
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "DATE(JSON_EXTRACT(value, '$.date')) <= ?";
            $params[] = $filters['to_date'];
        }
        
        if (isset($filters['employee_id']) && !empty($filters['employee_id'])) {
            $where[] = "e.id = ?";
            $params[] = $filters['employee_id'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                e.id as employee_id,
                e.name as employee_name,
                e.position,
                JSON_EXTRACT(att.value, '$.date') as date,
                JSON_EXTRACT(att.value, '$.status') as status,
                JSON_EXTRACT(att.value, '$.notes') as notes
            FROM employees e,
            json_each(e.attendance) att
            {$whereClause}
            ORDER BY e.name, date DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getPayrollReport($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['month']) && !empty($filters['month'])) {
            $where[] = "strftime('%Y-%m', e.created_at) = ?";
            $params[] = $filters['month'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                e.*,
                COUNT(DISTINCT s.id) as total_sales,
                COALESCE(SUM(s.total), 0) as sales_amount,
                (
                    e.salary + 
                    COALESCE(SUM(JSON_EXTRACT(e.allowances, '$[*].amount')), 0) -
                    COALESCE(SUM(JSON_EXTRACT(e.deductions, '$[*].amount')), 0)
                ) as net_salary
            FROM employees e
            LEFT JOIN sales s ON e.id = s.user_id
            {$whereClause}
            GROUP BY e.id
            ORDER BY e.name
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Handle HR requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $hr = new HR();
    
    $employeeId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'GET':
            if ($action === 'attendance') {
                $filters = [
                    'from_date' => $_GET['from_date'] ?? '',
                    'to_date' => $_GET['to_date'] ?? '',
                    'employee_id' => $_GET['employee_id'] ?? ''
                ];
                $attendance = $hr->getAttendanceReport($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $attendance
                ]);
            } elseif ($action === 'payroll') {
                $filters = [
                    'month' => $_GET['month'] ?? date('Y-m')
                ];
                $payroll = $hr->getPayrollReport($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $payroll
                ]);
            } elseif ($employeeId) {
                $employee = $hr->getEmployee($employeeId);
                if ($employee) {
                    echo json_encode([
                        'success' => true,
                        'data' => $employee
                    ]);
                } else {
                    throw new Exception("الموظف غير موجود");
                }
            } else {
                $filters = [
                    'search' => $_GET['search'] ?? '',
                    'position' => $_GET['position'] ?? ''
                ];
                $employees = $hr->getEmployees($filters);
                echo json_encode([
                    'success' => true,
                    'data' => $employees
                ]);
            }
            break;
            
        case 'POST':
            if ($action === 'attendance' && $employeeId) {
                $input = json_decode(file_get_contents('php://input'), true);
                $employee = $hr->recordAttendance(
                    $employeeId,
                    $input['date'] ?? date('Y-m-d'),
                    $input['status'] ?? 'present',
                    $input['notes'] ?? ''
                );
                echo json_encode([
                    'success' => true,
                    'data' => $employee,
                    'message' => 'تم تسجيل الحضور بنجاح'
                ]);
            } else {
                $input = json_decode(file_get_contents('php://input'), true);
                $employee = $hr->createEmployee($input);
                echo json_encode([
                    'success' => true,
                    'data' => $employee,
                    'message' => 'تم إنشاء الموظف بنجاح'
                ]);
            }
            break;
            
        case 'PUT':
            if (!$employeeId) {
                throw new Exception("معرف الموظف مطلوب");
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $employee = $hr->updateEmployee($employeeId, $input);
            echo json_encode([
                'success' => true,
                'data' => $employee,
                'message' => 'تم تحديث الموظف بنجاح'
            ]);
            break;
            
        case 'DELETE':
            if (!$employeeId) {
                throw new Exception("معرف الموظف مطلوب");
            }
            $hr->deleteEmployee($employeeId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف الموظف بنجاح'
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