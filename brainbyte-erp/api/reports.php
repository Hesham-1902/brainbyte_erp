<?php
// BrainByte ERP - Reports
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Reports {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getKPIData($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "created_at >= ?";
            $params[] = $filters['from_date'] . ' 00:00:00';
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "created_at <= ?";
            $params[] = $filters['to_date'] . ' 23:59:59';
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        // Total Sales
        $stmt = $this->pdo->prepare("
            SELECT COALESCE(SUM(total), 0) as total_sales 
            FROM sales 
            {$whereClause}
        ");
        $stmt->execute($params);
        $salesData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Total Products
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as total_products FROM products");
        $stmt->execute();
        $productsData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Total Customers
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as total_customers FROM customers");
        $stmt->execute();
        $customersData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Total Warehouses
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as total_warehouses FROM warehouses");
        $stmt->execute();
        $warehousesData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Pending Sales
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) as pending_sales, COALESCE(SUM(due), 0) as total_due 
            FROM sales 
            WHERE due > 0 {$whereClause}
        ");
        $stmt->execute($params);
        $pendingData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return [
            'total_sales' => floatval($salesData['total_sales']),
            'total_products' => intval($productsData['total_products']),
            'total_customers' => intval($customersData['total_customers']),
            'total_warehouses' => intval($warehousesData['total_warehouses']),
            'pending_sales' => intval($pendingData['pending_sales']),
            'total_due' => floatval($pendingData['total_due'])
        ];
    }
    
    public function getChartData($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['from_date']) && !empty($filters['from_date'])) {
            $where[] = "created_at >= ?";
            $params[] = $filters['from_date'] . ' 00:00:00';
        }
        
        if (isset($filters['to_date']) && !empty($filters['to_date'])) {
            $where[] = "created_at <= ?";
            $params[] = $filters['to_date'] . ' 23:59:59';
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        // Sales by day (last 30 days)
        $salesChart = $this->getSalesByDay($whereClause, $params);
        
        // Top products
        $productsChart = $this->getTopProducts($whereClause, $params);
        
        // Sales by category
        $categoriesChart = $this->getSalesByCategory($whereClause, $params);
        
        return [
            'sales' => $salesChart,
            'products' => $productsChart,
            'categories' => $categoriesChart
        ];
    }
    
    private function getSalesByDay($whereClause, $params) {
        $sql = "
            SELECT 
                DATE(created_at) as date,
                COUNT(*) as count,
                COALESCE(SUM(total), 0) as amount
            FROM sales
            {$whereClause}
            AND created_at >= date('now', '-30 days')
            GROUP BY DATE(created_at)
            ORDER BY date
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $labels = [];
        $counts = [];
        $amounts = [];
        
        foreach ($data as $row) {
            $labels[] = $row['date'];
            $counts[] = intval($row['count']);
            $amounts[] = floatval($row['amount']);
        }
        
        return [
            'labels' => $labels,
            'counts' => $counts,
            'amounts' => $amounts
        ];
    }
    
    private function getTopProducts($whereClause, $params) {
        $sql = "
            SELECT 
                p.name_ar as product_name,
                SUM(JSON_EXTRACT(si.value, '$.quantity')) as total_quantity,
                SUM(JSON_EXTRACT(si.value, '$.total')) as total_amount
            FROM sales s,
            json_each(s.items) si
            JOIN products p ON JSON_EXTRACT(si.value, '$.product_id') = p.id
            {$whereClause}
            GROUP BY p.id, p.name_ar
            ORDER BY total_quantity DESC
            LIMIT 10
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $labels = [];
        $quantities = [];
        $amounts = [];
        
        foreach ($data as $row) {
            $labels[] = $row['product_name'];
            $quantities[] = intval($row['total_quantity']);
            $amounts[] = floatval($row['total_amount']);
        }
        
        return [
            'labels' => $labels,
            'quantities' => $quantities,
            'amounts' => $amounts
        ];
    }
    
    private function getSalesByCategory($whereClause, $params) {
        $sql = "
            SELECT 
                c.name_ar as category_name,
                SUM(JSON_EXTRACT(si.value, '$.total')) as total_amount
            FROM sales s,
            json_each(s.items) si
            JOIN products p ON JSON_EXTRACT(si.value, '$.product_id') = p.id
            LEFT JOIN categories c ON p.category_id = c.id
            {$whereClause}
            GROUP BY c.id, c.name_ar
            ORDER BY total_amount DESC
            LIMIT 8
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $labels = [];
        $amounts = [];
        
        foreach ($data as $row) {
            $categoryName = $row['category_name'] ?: 'بدون تصنيف';
            $labels[] = $categoryName;
            $amounts[] = floatval($row['total_amount']);
        }
        
        return [
            'labels' => $labels,
            'amounts' => $amounts
        ];
    }
    
    public function getSalesReport($filters = []) {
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
        
        if (isset($filters['user_id']) && !empty($filters['user_id'])) {
            $where[] = "s.user_id = ?";
            $params[] = $filters['user_id'];
        }
        
        if (isset($filters['customer_id']) && !empty($filters['customer_id'])) {
            $where[] = "s.customer_id = ?";
            $params[] = $filters['customer_id'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                s.*,
                c.name as customer_name,
                u.name as user_name,
                COUNT(r.id) as returns_count
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.user_id = u.id
            LEFT JOIN returns r ON s.id = r.original_sale_id
            {$whereClause}
            GROUP BY s.id
            ORDER BY s.created_at DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getStockReport($filters = []) {
        $where = [];
        $params = [];
        
        if (isset($filters['warehouse_id']) && !empty($filters['warehouse_id'])) {
            $where[] = "ws.warehouse_id = ?";
            $params[] = $filters['warehouse_id'];
        }
        
        if (isset($filters['low_stock']) && $filters['low_stock'] === 'true') {
            $where[] = "ws.quantity <= p.min_stock";
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                p.id, p.sku, p.barcode, p.name_ar, p.name_en,
                p.sale_price, p.min_stock, p.purchase_price,
                c.name_ar as category_name,
                ws.quantity, ws.last_cost, ws.reserved_qty,
                (ws.quantity - ws.reserved_qty) as available_qty,
                (p.sale_price - p.purchase_price) as profit_per_unit,
                ((p.sale_price - p.purchase_price) * ws.quantity) as total_profit_value
            FROM warehouse_stock ws
            JOIN products p ON ws.product_id = p.id
            LEFT JOIN categories c ON p.category_id = c.id
            {$whereClause}
            ORDER BY p.name_ar
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getCustomerReport($filters = []) {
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
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                c.*,
                COUNT(s.id) as total_orders,
                COALESCE(SUM(s.total), 0) as total_spent,
                COALESCE(SUM(s.paid), 0) as total_paid,
                COALESCE(SUM(s.due), 0) as total_due,
                MAX(s.created_at) as last_order_date
            FROM customers c
            LEFT JOIN sales s ON c.id = s.customer_id
            {$whereClause}
            GROUP BY c.id
            ORDER BY total_spent DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Handle reports requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $reports = new Reports();
    
    $action = $_GET['action'] ?? '';
    
    if ($method !== 'GET') {
        throw new Exception("الطريقة غير مسموحة للتقارير");
    }
    
    $filters = [
        'from_date' => $_GET['from_date'] ?? '',
        'to_date' => $_GET['to_date'] ?? '',
        'user_id' => $_GET['user_id'] ?? '',
        'customer_id' => $_GET['customer_id'] ?? '',
        'warehouse_id' => $_GET['warehouse_id'] ?? '',
        'low_stock' => $_GET['low_stock'] ?? ''
    ];
    
    switch ($action) {
        case 'kpi':
            $kpiData = $reports->getKPIData($filters);
            echo json_encode([
                'success' => true,
                'data' => $kpiData
            ]);
            break;
            
        case 'chart_data':
            $chartData = $reports->getChartData($filters);
            echo json_encode([
                'success' => true,
                'data' => $chartData
            ]);
            break;
            
        case 'sales':
            $salesReport = $reports->getSalesReport($filters);
            echo json_encode([
                'success' => true,
                'data' => $salesReport
            ]);
            break;
            
        case 'stock':
            $stockReport = $reports->getStockReport($filters);
            echo json_encode([
                'success' => true,
                'data' => $stockReport
            ]);
            break;
            
        case 'customers':
            $customerReport = $reports->getCustomerReport($filters);
            echo json_encode([
                'success' => true,
                'data' => $customerReport
            ]);
            break;
            
        default:
            throw new Exception("إجراء التقرير غير معروف");
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>