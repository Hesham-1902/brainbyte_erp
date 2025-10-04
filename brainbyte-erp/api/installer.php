<?php
// BrainByte ERP - Installer
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

// Allow GET requests to check installation status
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $database = Database::getInstance();
        
        $response = [
            'success' => true,
            'data' => [
                'installed' => $database->tableExists('users') && $database->getUserCount() > 0,
                'database' => $database->getDatabaseInfo(),
                'version' => Config::VERSION
            ]
        ];
        
        echo json_encode($response);
        exit;
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'فشل في التحقق من حالة التثبيت: ' . $e->getMessage()
        ]);
        exit;
    }
}

// Only allow POST requests for installation
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'الطريقة غير مسموحة'
    ]);
    exit;
}

try {
    $database = Database::getInstance();
    $pdo = $database->getConnection();
    
    // Check if system is already installed
    if ($database->tableExists('users') && $database->getUserCount() > 0) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'النظام مثبت مسبقاً. لا يمكن إنشاء حساب إداري جديد.'
        ]);
        exit;
    }
    
    // Get POST data
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!isset($input['username']) || !isset($input['password']) || !isset($input['name'])) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'بيانات غير مكتملة. يرجى تقديم اسم المستخدم وكلمة المرور والاسم.'
        ]);
        exit;
    }
    
    $username = trim($input['username']);
    $password = $input['password'];
    $name = trim($input['name']);
    $email = isset($input['email']) ? trim($input['email']) : '';
    $phone = isset($input['phone']) ? trim($input['phone']) : '';
    
    // Validate input
    if (strlen($username) < 3) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'اسم المستخدم يجب أن يكون 3 أحرف على الأقل'
        ]);
        exit;
    }
    
    if (strlen($password) < 6) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'كلمة المرور يجب أن تكون 6 أحرف على الأقل'
        ]);
        exit;
    }
    
    if (strlen($name) < 2) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'الاسم يجب أن يكون حرفين على الأقل'
        ]);
        exit;
    }
    
    // Validate email if provided
    if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'البريد الإلكتروني غير صالح'
        ]);
        exit;
    }
    
    // Create tables if they don't exist
    if (!$database->tableExists('users')) {
        $database->createTables();
    }
    
    // Hash password
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    
    // Create admin user
    $stmt = $pdo->prepare("
        INSERT INTO users (username, password_hash, role, name, email, phone, created_at, updated_at) 
        VALUES (?, ?, 'admin', ?, ?, ?, datetime('now'), datetime('now'))
    ");
    
    $stmt->execute([$username, $passwordHash, $name, $email, $phone]);
    
    $userId = $pdo->lastInsertId();
    
    // Create default warehouse
    $stmt = $pdo->prepare("
        INSERT INTO warehouses (name, location, created_at) 
        VALUES ('المخزن الرئيسي', 'المقر الرئيسي', datetime('now'))
    ");
    $stmt->execute();
    $warehouseId = $pdo->lastInsertId();
    
    // Update user with warehouse access
    $stmt = $pdo->prepare("UPDATE users SET warehouse_id = ? WHERE id = ?");
    $stmt->execute([$warehouseId, $userId]);
    
    // Insert default categories
    $defaultCategories = [
        ['أجهزة إلكترونية', 'Electronics'],
        ['ملابس', 'Clothing'],
        ['أغذية', 'Food'],
        ['أثاث', 'Furniture'],
        ['قرطاسية', 'Stationery']
    ];
    
    $stmt = $pdo->prepare("INSERT INTO categories (name_ar, name_en, created_at) VALUES (?, ?, datetime('now'))");
    foreach ($defaultCategories as $category) {
        $stmt->execute([$category[0], $category[1]]);
    }
    
    // Insert default settings
    $defaultSettings = [
        ['company_name', json_encode('شركتي', JSON_UNESCAPED_UNICODE)],
        ['company_phone', json_encode('+20123456789', JSON_UNESCAPED_UNICODE)],
        ['company_address', json_encode('العنوان الرئيسي', JSON_UNESCAPED_UNICODE)],
        ['currency', json_encode('EGP', JSON_UNESCAPED_UNICODE)],
        ['language', json_encode('ar', JSON_UNESCAPED_UNICODE)],
        ['tax_rate', json_encode(14)],
        ['invoice_prefix', json_encode('INV', JSON_UNESCAPED_UNICODE)],
        ['low_stock_threshold', json_encode(10)]
    ];
    
    $stmt = $pdo->prepare("INSERT INTO settings (key, value) VALUES (?, ?)");
    foreach ($defaultSettings as $setting) {
        $stmt->execute([$setting[0], $setting[1]]);
    }
    
    // Log the installation
    $stmt = $pdo->prepare("
        INSERT INTO attempts_log (username, success, ip, user_agent, created_at)
        VALUES (?, 1, ?, ?, datetime('now'))
    ");
    $stmt->execute([$username, $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']]);
    
    $response = [
        'success' => true,
        'message' => 'تم تثبيت النظام بنجاح وإنشاء الحساب الإداري الأول',
        'data' => [
            'user_id' => $userId,
            'username' => $username,
            'warehouse_id' => $warehouseId,
            'version' => Config::VERSION
        ]
    ];
    
    echo json_encode($response);
    
} catch (Exception $e) {
    error_log("Installer Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'حدث خطأ أثناء التثبيت: ' . $e->getMessage()
    ]);
}
?>