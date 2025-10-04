<?php
// BrainByte ERP - Database Connection
require_once 'config.php';

class Database {
    private $pdo;
    private static $instance = null;

    private function __construct() {
        try {
            if (Config::DB_TYPE === 'sqlite') {
                $dsn = 'sqlite:' . Config::SQLITE_PATH;
                $this->pdo = new PDO($dsn);
                $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                
                // Enable foreign keys for SQLite
                $this->pdo->exec('PRAGMA foreign_keys = ON');
                // Enable WAL mode for better performance
                $this->pdo->exec('PRAGMA journal_mode = WAL');
            } else {
                $dsn = 'mysql:host=' . Config::DB_HOST . ';dbname=' . Config::DB_NAME . ';charset=utf8mb4';
                $this->pdo = new PDO($dsn, Config::DB_USER, Config::DB_PASS);
                $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }
            
            // Set practical timeout
            $this->pdo->setAttribute(PDO::ATTR_TIMEOUT, 30);
            // Set emulated prepares to false for security
            $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            
        } catch (PDOException $e) {
            throw new Exception('فشل الاتصال بقاعدة البيانات: ' . $e->getMessage());
        }
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->pdo;
    }

    public function createTables() {
        $sql = file_get_contents(__DIR__ . '/schema.sql');
        
        try {
            $this->pdo->exec($sql);
            return true;
        } catch (PDOException $e) {
            throw new Exception('فشل في إنشاء الجداول: ' . $e->getMessage());
        }
    }

    public function tableExists($tableName) {
        try {
            if (Config::DB_TYPE === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            } else {
                $stmt = $this->pdo->prepare("SHOW TABLES LIKE ?");
            }
            $stmt->execute([$tableName]);
            return $stmt->fetch() !== false;
        } catch (PDOException $e) {
            return false;
        }
    }

    public function getUserCount() {
        try {
            if (!$this->tableExists('users')) {
                return 0;
            }
            
            $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM users");
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return (int)($result['count'] ?? 0);
        } catch (PDOException $e) {
            return 0;
        }
    }

    public function getDatabaseInfo() {
        $info = [
            'type' => Config::DB_TYPE,
            'version' => $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
            'tables' => []
        ];

        try {
            if (Config::DB_TYPE === 'sqlite') {
                $stmt = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'");
            } else {
                $stmt = $this->pdo->query("SHOW TABLES");
            }
            
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $info['tables'] = $tables;
            
        } catch (PDOException $e) {
            // Ignore errors in getting table list
        }

        return $info;
    }

    public function backupDatabase($backupPath) {
        if (Config::DB_TYPE === 'sqlite') {
            // For SQLite, simply copy the database file
            if (!copy(Config::SQLITE_PATH, $backupPath)) {
                throw new Exception('فشل في إنشاء نسخة احتياطية');
            }
            return true;
        } else {
            // For MySQL, you would use mysqldump command
            // This is a simplified version - in production, use proper mysqldump
            throw new Exception('النسخ الاحتياطي لقاعدة بيانات MySQL غير مدعوم في هذا الإصدار');
        }
    }

    public function optimizeDatabase() {
        try {
            if (Config::DB_TYPE === 'sqlite') {
                $this->pdo->exec('VACUUM');
                $this->pdo->exec('PRAGMA optimize');
            } else {
                $this->pdo->exec('OPTIMIZE TABLE users, products, sales, customers, warehouses');
            }
            return true;
        } catch (PDOException $e) {
            error_log('Database optimization failed: ' . $e->getMessage());
            return false;
        }
    }
}

// Helper function for database operations
function db() {
    return Database::getInstance()->getConnection();
}

// Helper function for executing queries with error handling
function executeQuery($sql, $params = []) {
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        throw new Exception('فشل في تنفيذ الاستعلام: ' . $e->getMessage());
    }
}

// Helper function for fetching single row
function fetchOne($sql, $params = []) {
    $stmt = executeQuery($sql, $params);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Helper function for fetching all rows
function fetchAll($sql, $params = []) {
    $stmt = executeQuery($sql, $params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Helper function for inserting data
function insert($table, $data) {
    $columns = implode(', ', array_keys($data));
    $placeholders = implode(', ', array_fill(0, count($data), '?'));
    
    $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";
    $stmt = executeQuery($sql, array_values($data));
    
    return db()->lastInsertId();
}

// Helper function for updating data
function update($table, $data, $where, $whereParams = []) {
    $setClause = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($data)));
    $params = array_merge(array_values($data), $whereParams);
    
    $sql = "UPDATE {$table} SET {$setClause} WHERE {$where}";
    $stmt = executeQuery($sql, $params);
    
    return $stmt->rowCount();
}

// Helper function for deleting data
function delete($table, $where, $params = []) {
    $sql = "DELETE FROM {$table} WHERE {$where}";
    $stmt = executeQuery($sql, $params);
    
    return $stmt->rowCount();
}
?>