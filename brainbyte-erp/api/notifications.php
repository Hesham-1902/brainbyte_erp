<?php
// BrainByte ERP - Notifications
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Notifications {
    private $pdo;
    
    public function __construct() {
        $this->pdo = db();
    }
    
    public function getNotifications($userId, $filters = []) {
        $where = ["n.user_id = ? OR n.user_id IS NULL"];
        $params = [$userId];
        
        if (isset($filters['unread_only']) && $filters['unread_only'] === 'true') {
            $where[] = "n.is_read = 0";
        }
        
        if (isset($filters['type']) && !empty($filters['type'])) {
            $where[] = "JSON_EXTRACT(n.data, '$.type') = ?";
            $params[] = $filters['type'];
        }
        
        $whereClause = "WHERE " . implode(" AND ", $where);
        
        $sql = "
            SELECT 
                n.*,
                u.name as user_name
            FROM notifications n
            LEFT JOIN users u ON n.user_id = u.id
            {$whereClause}
            ORDER BY n.created_at DESC
            LIMIT 50
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createNotification($data) {
        // Validate required fields
        if (empty($data['title']) || empty($data['body'])) {
            throw new Exception("عنوان ومحتوى الإشعار مطلوبان");
        }
        
        $notificationData = [
            'title' => $data['title'],
            'body' => $data['body'],
            'data' => json_encode($data['data'] ?? []),
            'user_id' => $data['user_id'] ?? null,
            'is_read' => 0,
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $columns = implode(', ', array_keys($notificationData));
        $placeholders = implode(', ', array_fill(0, count($notificationData), '?'));
        
        $stmt = $this->pdo->prepare("INSERT INTO notifications ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($notificationData));
        
        $notificationId = $this->pdo->lastInsertId();
        return $this->getNotification($notificationId);
    }
    
    public function markAsRead($notificationId, $userId) {
        $notification = $this->getNotification($notificationId);
        if (!$notification) {
            throw new Exception("الإشعار غير موجود");
        }
        
        // Check if user has permission to mark this notification as read
        if ($notification['user_id'] && $notification['user_id'] != $userId) {
            throw new Exception("ليس لديك صلاحية لتعديل هذا الإشعار");
        }
        
        $stmt = $this->pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ?");
        $stmt->execute([$notificationId]);
        
        return true;
    }
    
    public function markAllAsRead($userId) {
        $stmt = $this->pdo->prepare("
            UPDATE notifications 
            SET is_read = 1 
            WHERE (user_id = ? OR user_id IS NULL) AND is_read = 0
        ");
        $stmt->execute([$userId]);
        
        return true;
    }
    
    public function deleteNotification($notificationId, $userId) {
        $notification = $this->getNotification($notificationId);
        if (!$notification) {
            throw new Exception("الإشعار غير موجود");
        }
        
        // Check if user has permission to delete this notification
        if ($notification['user_id'] && $notification['user_id'] != $userId) {
            throw new Exception("ليس لديك صلاحية لحذف هذا الإشعار");
        }
        
        $stmt = $this->pdo->prepare("DELETE FROM notifications WHERE id = ?");
        $stmt->execute([$notificationId]);
        
        return true;
    }
    
    public function getNotification($id) {
        $stmt = $this->pdo->prepare("
            SELECT 
                n.*,
                u.name as user_name
            FROM notifications n
            LEFT JOIN users u ON n.user_id = u.id
            WHERE n.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function getUnreadCount($userId) {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) as count 
            FROM notifications 
            WHERE (user_id = ? OR user_id IS NULL) AND is_read = 0
        ");
        $stmt->execute([$userId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return intval($result['count']);
    }
    
    public function createSystemNotification($title, $body, $data = [], $userId = null) {
        return $this->createNotification([
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'user_id' => $userId
        ]);
    }
    
    // Predefined notification types
    public function notifyLowStock($product, $currentStock) {
        $title = "منتج منخفض في المخزون";
        $body = "المنتج {$product['name_ar']} وصل إلى الحد الأدنى للمخزون. الكمية الحالية: {$currentStock}";
        
        return $this->createSystemNotification($title, $body, [
            'type' => 'low_stock',
            'product_id' => $product['id'],
            'current_stock' => $currentStock,
            'min_stock' => $product['min_stock']
        ]);
    }
    
    public function notifyNewSale($sale) {
        $title = "بيع جديد";
        $body = "تم إنشاء فاتورة جديدة برقم: {$sale['invoice_no']} بقيمة: {$sale['total']} EGP";
        
        return $this->createSystemNotification($title, $body, [
            'type' => 'new_sale',
            'sale_id' => $sale['id'],
            'invoice_no' => $sale['invoice_no'],
            'amount' => $sale['total']
        ]);
    }
    
    public function notifyPendingPayment($sale) {
        $title = "دفعة معلقة";
        $body = "فاتورة {$sale['invoice_no']} لها دفعة معلقة بقيمة: {$sale['due']} EGP";
        
        return $this->createSystemNotification($title, $body, [
            'type' => 'pending_payment',
            'sale_id' => $sale['id'],
            'invoice_no' => $sale['invoice_no'],
            'due_amount' => $sale['due']
        ]);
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

// Handle notifications requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $notifications = new Notifications();
    
    $notificationId = isset($_GET['id']) ? intval($_GET['id']) : null;
    $action = $_GET['action'] ?? '';
    
    $currentUserId = $notifications->getCurrentUserId();
    if (!$currentUserId && $method !== 'OPTIONS') {
        throw new Exception("المصادقة مطلوبة");
    }
    
    switch ($method) {
        case 'GET':
            if ($action === 'count') {
                $count = $notifications->getUnreadCount($currentUserId);
                echo json_encode([
                    'success' => true,
                    'data' => ['count' => $count]
                ]);
            } elseif ($notificationId) {
                $notification = $notifications->getNotification($notificationId);
                if ($notification) {
                    echo json_encode([
                        'success' => true,
                        'data' => $notification
                    ]);
                } else {
                    throw new Exception("الإشعار غير موجود");
                }
            } else {
                $filters = [
                    'unread_only' => $_GET['unread_only'] ?? '',
                    'type' => $_GET['type'] ?? ''
                ];
                $notificationsList = $notifications->getNotifications($currentUserId, $filters);
                echo json_encode([
                    'success' => true,
                    'data' => $notificationsList
                ]);
            }
            break;
            
        case 'POST':
            if ($action === 'mark_all_read') {
                $notifications->markAllAsRead($currentUserId);
                echo json_encode([
                    'success' => true,
                    'message' => 'تم تعليم جميع الإشعارات كمقروءة'
                ]);
            } else {
                $input = json_decode(file_get_contents('php://input'), true);
                $notification = $notifications->createNotification($input);
                echo json_encode([
                    'success' => true,
                    'data' => $notification,
                    'message' => 'تم إنشاء الإشعار بنجاح'
                ]);
            }
            break;
            
        case 'PUT':
            if (!$notificationId) {
                throw new Exception("معرف الإشعار مطلوب");
            }
            
            if ($action === 'read') {
                $notifications->markAsRead($notificationId, $currentUserId);
                echo json_encode([
                    'success' => true,
                    'message' => 'تم تعليم الإشعار كمقروء'
                ]);
            } else {
                throw new Exception("إجراء غير معروف");
            }
            break;
            
        case 'DELETE':
            if (!$notificationId) {
                throw new Exception("معرف الإشعار مطلوب");
            }
            $notifications->deleteNotification($notificationId, $currentUserId);
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف الإشعار بنجاح'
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