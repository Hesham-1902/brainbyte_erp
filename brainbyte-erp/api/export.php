<?php
// BrainByte ERP - Export Data
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Export {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function exportCSV($type, $filters = [], $language = 'ar') {
        $data = [];
        $filename = '';
        $headers = [];
        
        switch ($type) {
            case 'products':
                $data = $this->getProductsForExport($filters);
                $filename = 'products_' . date('Y-m-d') . '.csv';
                $headers = $this->getProductHeaders($language);
                break;
                
            case 'sales':
                $data = $this->getSalesForExport($filters);
                $filename = 'sales_' . date('Y-m-d') . '.csv';
                $headers = $this->getSalesHeaders($language);
                break;
                
            case 'customers':
                $data = $this->getCustomersForExport($filters);
                $filename = 'customers_' . date('Y-m-d') . '.csv';
                $headers = $this->getCustomerHeaders($language);
                break;
                
            case 'stock':
                $data = $this->getStockForExport($filters);
                $filename = 'stock_' . date('Y-m-d') . '.csv';
                $headers = $this->getStockHeaders($language);
                break;
                
            default:
                throw new Exception("نوع التصدير غير معروف");
        }
        
        return $this->generateCSV($data, $headers, $filename);
    }
    
    private function getProductsForExport($filters) {
        $where = [];
        $params = [];
        
        if (isset($filters['category_id']) && !empty($filters['category_id'])) {
            $where[] = "p.category_id = ?";
            $params[] = $filters['category_id'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                p.sku, p.barcode, p.name_ar, p.name_en,
                p.purchase_price, p.sale_price, p.min_stock,
                c.name_ar as category_name,
                COALESCE(SUM(ws.quantity), 0) as total_stock
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN warehouse_stock ws ON p.id = ws.product_id
            {$whereClause}
            GROUP BY p.id
            ORDER BY p.name_ar
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getSalesForExport($filters) {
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
                s.invoice_no,
                s.created_at,
                c.name as customer_name,
                u.name as user_name,
                s.subtotal,
                s.discount,
                s.total,
                s.paid,
                s.due,
                s.status,
                s.payment_method
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.user_id = u.id
            {$whereClause}
            ORDER BY s.created_at DESC
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getCustomersForExport($filters) {
        $sql = "
            SELECT 
                c.name,
                c.phone,
                c.address,
                c.balance,
                COUNT(s.id) as total_orders,
                COALESCE(SUM(s.total), 0) as total_spent,
                c.created_at
            FROM customers c
            LEFT JOIN sales s ON c.id = s.customer_id
            GROUP BY c.id
            ORDER BY c.name
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getStockForExport($filters) {
        $where = [];
        $params = [];
        
        if (isset($filters['warehouse_id']) && !empty($filters['warehouse_id'])) {
            $where[] = "ws.warehouse_id = ?";
            $params[] = $filters['warehouse_id'];
        }
        
        $whereClause = $where ? "WHERE " . implode(" AND ", $where) : "";
        
        $sql = "
            SELECT 
                p.sku,
                p.barcode,
                p.name_ar,
                p.name_en,
                c.name_ar as category_name,
                w.name as warehouse_name,
                ws.quantity,
                ws.reserved_qty,
                (ws.quantity - ws.reserved_qty) as available_qty,
                ws.last_cost,
                p.min_stock
            FROM warehouse_stock ws
            JOIN products p ON ws.product_id = p.id
            JOIN warehouses w ON ws.warehouse_id = w.id
            LEFT JOIN categories c ON p.category_id = c.id
            {$whereClause}
            ORDER BY p.name_ar
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getProductHeaders($language) {
        if ($language === 'ar') {
            return [
                'SKU', 'الباركود', 'الاسم العربي', 'الاسم الإنجليزي',
                'سعر الشراء', 'سعر البيع', 'الحد الأدنى', 'التصنيف', 'المخزون'
            ];
        } else {
            return [
                'SKU', 'Barcode', 'Arabic Name', 'English Name',
                'Purchase Price', 'Sale Price', 'Min Stock', 'Category', 'Stock'
            ];
        }
    }
    
    private function getSalesHeaders($language) {
        if ($language === 'ar') {
            return [
                'رقم الفاتورة', 'التاريخ', 'العميل', 'المستخدم',
                'المجموع', 'الخصم', 'الإجمالي', 'المدفوع', 'المتبقي', 'الحالة', 'طريقة الدفع'
            ];
        } else {
            return [
                'Invoice No', 'Date', 'Customer', 'User',
                'Subtotal', 'Discount', 'Total', 'Paid', 'Due', 'Status', 'Payment Method'
            ];
        }
    }
    
    private function getCustomerHeaders($language) {
        if ($language === 'ar') {
            return [
                'الاسم', 'الهاتف', 'العنوان', 'الرصيد',
                'عدد الطلبات', 'إجمالي المشتريات', 'تاريخ التسجيل'
            ];
        } else {
            return [
                'Name', 'Phone', 'Address', 'Balance',
                'Total Orders', 'Total Spent', 'Registration Date'
            ];
        }
    }
    
    private function getStockHeaders($language) {
        if ($language === 'ar') {
            return [
                'SKU', 'الباركود', 'الاسم', 'الاسم الإنجليزي',
                'التصنيف', 'المخزن', 'الكمية', 'محجوز', 'متاح', 'آخر سعر', 'الحد الأدنى'
            ];
        } else {
            return [
                'SKU', 'Barcode', 'Name', 'English Name',
                'Category', 'Warehouse', 'Quantity', 'Reserved', 'Available', 'Last Cost', 'Min Stock'
            ];
        }
    }
    
    private function generateCSV($data, $headers, $filename) {
        // Create temporary file
        $tempFile = tempnam(sys_get_temp_dir(), 'export_');
        $file = fopen($tempFile, 'w');
        
        // Add UTF-8 BOM for Arabic support in Excel
        fwrite($file, "\xEF\xBB\xBF");
        
        // Write headers
        fputcsv($file, $headers);
        
        // Write data
        foreach ($data as $row) {
            fputcsv($file, array_values($row));
        }
        
        fclose($file);
        
        // Read file content
        $content = file_get_contents($tempFile);
        
        // Clean up
        unlink($tempFile);
        
        return [
            'filename' => $filename,
            'content' => base64_encode($content),
            'mime_type' => 'text/csv; charset=utf-8'
        ];
    }
    
    public function exportAll($language = 'ar') {
        $exports = [];
        
        // Export all main tables
        $tables = ['products', 'sales', 'customers', 'stock'];
        
        foreach ($tables as $table) {
            $exports[$table] = $this->exportCSV($table, [], $language);
        }
        
        return $exports;
    }
}

// Handle export requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $export = new Export();
    
    $action = $_GET['action'] ?? '';
    $type = $_GET['type'] ?? '';
    $language = $_GET['lang'] ?? 'ar';
    
    if ($method !== 'GET') {
        throw new Exception("الطريقة غير مسموحة للتصدير");
    }
    
    $filters = [
        'from_date' => $_GET['from_date'] ?? '',
        'to_date' => $_GET['to_date'] ?? '',
        'category_id' => $_GET['category_id'] ?? '',
        'warehouse_id' => $_GET['warehouse_id'] ?? ''
    ];
    
    switch ($action) {
        case 'csv':
            if (empty($type)) {
                throw new Exception("نوع التصدير مطلوب");
            }
            
            $result = $export->exportCSV($type, $filters, $language);
            
            // Return download link
            echo json_encode([
                'success' => true,
                'data' => [
                    'download_url' => 'data:' . $result['mime_type'] . ';base64,' . $result['content'],
                    'filename' => $result['filename']
                ]
            ]);
            break;
            
        case 'all':
            $exports = $export->exportAll($language);
            echo json_encode([
                'success' => true,
                'data' => $exports
            ]);
            break;
            
        default:
            throw new Exception("إجراء التصدير غير معروف");
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>