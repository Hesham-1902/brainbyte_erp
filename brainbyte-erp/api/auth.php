<?php
// BrainByte ERP - Authentication
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Auth {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function login($username, $password) {
        // Log login attempt
        $this->logAttempt($username, $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);
        
        $stmt = $this->pdo->prepare("
            SELECT id, username, password_hash, role, name, email, phone, warehouse_id, settings, active
            FROM users 
            WHERE username = ? AND active = 1
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $this->logAttempt($username, $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'], false);
            throw new Exception('اسم المستخدم أو كلمة المرور غير صحيحة');
        }
        
        // Update last login
        $stmt = $this->pdo->prepare("UPDATE users SET last_login = datetime('now') WHERE id = ?");
        $stmt->execute([$user['id']]);
        
        // Generate JWT token
        $token = $this->generateJWT($user);
        
        // Remove sensitive data from response
        unset($user['password_hash']);
        
        return [
            'user' => $user,
            'token' => $token
        ];
    }
    
    public function verifyToken($token) {
        try {
            $payload = $this->decodeJWT($token);
            
            // Check if user still exists and is active
            $stmt = $this->pdo->prepare("SELECT id, active FROM users WHERE id = ?");
            $stmt->execute([$payload->data->user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$user || !$user['active']) {
                throw new Exception('المستخدم غير موجود أو غير نشط');
            }
            
            return $payload->data;
        } catch (Exception $e) {
            throw new Exception('رمز الدخول غير صالح: ' . $e->getMessage());
        }
    }
    
    public function getSystemStatus() {
        $userCount = $this->getUserCount();
        $database = Database::getInstance();
        
        return [
            'installed' => $userCount > 0,
            'user_count' => $userCount,
            'database' => $database->getDatabaseInfo(),
            'version' => Config::VERSION
        ];
    }
    
    private function generateJWT($user) {
        $payload = [
            'iss' => 'brainbyte_erp',
            'aud' => 'brainbyte_erp_user',
            'iat' => time(),
            'exp' => time() + (24 * 60 * 60), // 24 hours
            'data' => [
                'user_id' => $user['id'],
                'username' => $user['username'],
                'role' => $user['role'],
                'warehouse_id' => $user['warehouse_id']
            ]
        ];
        
        $jwt = JWT::encode($payload, Config::JWT_SECRET, Config::JWT_ALGORITHM);
        return $jwt;
    }
    
    private function decodeJWT($token) {
        return JWT::decode($token, Config::JWT_SECRET, [Config::JWT_ALGORITHM]);
    }
    
    private function logAttempt($username, $ip, $userAgent, $success = true) {
        $stmt = $this->pdo->prepare("
            INSERT INTO attempts_log (username, success, ip, user_agent, created_at)
            VALUES (?, ?, ?, ?, datetime('now'))
        ");
        $stmt->execute([$username, $success ? 1 : 0, $ip, $userAgent]);
    }
    
    private function getUserCount() {
        $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM users WHERE active = 1");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return (int)($result['count'] ?? 0);
    }
}

// Handle authentication requests
$action = $_GET['action'] ?? '';

try {
    $auth = new Auth();
    
    switch ($action) {
        case 'login':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('الطريقة غير مسموحة');
            }
            
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!isset($input['username']) || !isset($input['password'])) {
                throw new Exception('بيانات الدخول مطلوبة');
            }
            
            $result = $auth->login($input['username'], $input['password']);
            
            echo json_encode([
                'success' => true,
                'data' => $result
            ]);
            break;
            
        case 'verify':
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
                throw new Exception('الطريقة غير مسموحة');
            }
            
            $headers = getallheaders();
            $authHeader = $headers['Authorization'] ?? '';
            
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];
                $userData = $auth->verifyToken($token);
                
                // Get fresh user data
                $stmt = db()->prepare("
                    SELECT id, username, role, name, email, phone, warehouse_id, settings, last_login
                    FROM users WHERE id = ? AND active = 1
                ");
                $stmt->execute([$userData->user_id]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$user) {
                    throw new Exception('المستخدم غير موجود');
                }
                
                echo json_encode([
                    'success' => true,
                    'data' => ['user' => $user]
                ]);
            } else {
                throw new Exception('رمز المصادقة مطلوب');
            }
            break;
            
        case 'status':
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
                throw new Exception('الطريقة غير مسموحة');
            }
            
            $status = $auth->getSystemStatus();
            echo json_encode([
                'success' => true,
                'data' => $status
            ]);
            break;
            
        case 'logout':
            // For JWT, logout is handled client-side by discarding the token
            echo json_encode([
                'success' => true,
                'message' => 'تم تسجيل الخروج بنجاح'
            ]);
            break;
            
        default:
            throw new Exception('إجراء غير معروف');
    }
    
} catch (Exception $e) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

// Simple JWT implementation for compatibility
class JWT {
    public static function encode($payload, $key, $alg = 'HS256') {
        $header = ['typ' => 'JWT', 'alg' => $alg];
        $segments = [];
        $segments[] = self::urlsafeB64Encode(json_encode($header));
        $segments[] = self::urlsafeB64Encode(json_encode($payload));
        $signing_input = implode('.', $segments);
        
        $signature = self::sign($signing_input, $key, $alg);
        $segments[] = self::urlsafeB64Encode($signature);
        
        return implode('.', $segments);
    }
    
    public static function decode($jwt, $key, $allowed_algs = ['HS256']) {
        $tokens = explode('.', $jwt);
        if (count($tokens) != 3) {
            throw new Exception('Wrong number of segments');
        }
        
        list($headb64, $payloadb64, $cryptob64) = $tokens;
        
        if (null === ($header = json_decode(self::urlsafeB64Decode($headb64)))) {
            throw new Exception('Invalid header encoding');
        }
        
        if (null === $payload = json_decode(self::urlsafeB64Decode($payloadb64))) {
            throw new Exception('Invalid claims encoding');
        }
        
        if (empty($header->alg)) {
            throw new Exception('Empty algorithm');
        }
        
        if (!in_array($header->alg, $allowed_algs)) {
            throw new Exception('Algorithm not allowed');
        }
        
        $sig = self::urlsafeB64Decode($cryptob64);
        
        if (!self::verify("$headb64.$payloadb64", $sig, $key, $header->alg)) {
            throw new Exception('Signature verification failed');
        }
        
        // Check expiration
        if (isset($payload->exp) && $payload->exp < time()) {
            throw new Exception('Token expired');
        }
        
        return $payload;
    }
    
    private static function sign($msg, $key, $alg) {
        switch ($alg) {
            case 'HS256':
                return hash_hmac('sha256', $msg, $key, true);
            default:
                throw new Exception('Algorithm not supported');
        }
    }
    
    private static function verify($msg, $signature, $key, $alg) {
        switch ($alg) {
            case 'HS256':
                $hash = hash_hmac('sha256', $msg, $key, true);
                return hash_equals($signature, $hash);
            default:
                throw new Exception('Algorithm not supported');
        }
    }
    
    private static function urlsafeB64Encode($input) {
        return str_replace('=', '', strtr(base64_encode($input), '+/', '-_'));
    }
    
    private static function urlsafeB64Decode($input) {
        $remainder = strlen($input) % 4;
        if ($remainder) {
            $padlen = 4 - $remainder;
            $input .= str_repeat('=', $padlen);
        }
        return base64_decode(strtr($input, '-_', '+/'));
    }
}
?>