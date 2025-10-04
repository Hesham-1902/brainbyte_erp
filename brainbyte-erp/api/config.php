<?php
// BrainByte ERP - Configuration File
header('Content-Type: application/json; charset=utf-8');

// CORS Configuration
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Environment configuration
class Config {
    // Database Configuration
    const DB_TYPE = 'sqlite'; // 'mysql' or 'sqlite'
    const DB_HOST = 'localhost';
    const DB_NAME = 'brainbyte_erp';
    const DB_USER = 'root';
    const DB_PASS = '';
    
    // For SQLite
    const SQLITE_PATH = __DIR__ . '/data/brainbyte_erp.sqlite';
    
    // JWT Configuration
    const JWT_SECRET = 'brainbyte_erp_secret_key_change_in_production';
    const JWT_ALGORITHM = 'HS256';
    
    // Application Settings
    const DEFAULT_CURRENCY = 'EGP';
    const DEFAULT_LANGUAGE = 'ar';
    const UPLOAD_PATH = __DIR__ . '/uploads/';
    const MAX_FILE_SIZE = 3 * 1024 * 1024; // 3MB
    
    // SMTP Configuration (for email notifications)
    const SMTP_HOST = 'smtp.gmail.com';
    const SMTP_PORT = 587;
    const SMTP_USER = '';
    const SMTP_PASS = '';
    
    // Application Version
    const VERSION = '1.0.0';
    
    public static function init() {
        // Create necessary directories
        if (!file_exists(self::UPLOAD_PATH)) {
            mkdir(self::UPLOAD_PATH, 0777, true);
        }
        
        if (self::DB_TYPE === 'sqlite') {
            $dbDir = dirname(self::SQLITE_PATH);
            if (!file_exists($dbDir)) {
                mkdir($dbDir, 0777, true);
            }
        }
        
        // Set timezone
        date_default_timezone_set('Africa/Cairo');
        
        // Set error reporting based on environment
        if (self::isDevelopment()) {
            error_reporting(E_ALL);
            ini_set('display_errors', 1);
        } else {
            error_reporting(0);
            ini_set('display_errors', 0);
        }
    }
    
    public static function isDevelopment() {
        return $_SERVER['SERVER_NAME'] === 'localhost' || 
               strpos($_SERVER['SERVER_NAME'], '127.0.0.1') !== false ||
               strpos($_SERVER['SERVER_NAME'], '.test') !== false ||
               strpos($_SERVER['SERVER_NAME'], '.local') !== false;
    }
}

// Initialize configuration
Config::init();

// Error handling
function handleError($errno, $errstr, $errfile, $errline) {
    error_log("Error [$errno]: $errstr in $errfile on line $errline");
    
    if (Config::isDevelopment()) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => "خطأ في الخادم: $errstr في $errfile على السطر $errline"
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'حدث خطأ في الخادم'
        ]);
    }
    exit;
}

set_error_handler('handleError', E_ALL);

// Exception handling
function handleException($exception) {
    error_log("Exception: " . $exception->getMessage() . " in " . $exception->getFile() . " on line " . $exception->getLine());
    
    if (Config::isDevelopment()) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'استثناء: ' . $exception->getMessage() . ' في ' . $exception->getFile() . ' على السطر ' . $exception->getLine()
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'حدث خطأ في الخادم'
        ]);
    }
    exit;
}

set_exception_handler('handleException');

// Shutdown function to catch fatal errors
function handleShutdown() {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        error_log("Fatal error: {$error['message']} in {$error['file']} on line {$error['line']}");
        
        if (Config::isDevelopment()) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => "خطأ فادح: {$error['message']} في {$error['file']} على السطر {$error['line']}"
            ]);
        } else {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => 'حدث خطأ فادح في الخادم'
            ]);
        }
    }
}

register_shutdown_function('handleShutdown');
?>