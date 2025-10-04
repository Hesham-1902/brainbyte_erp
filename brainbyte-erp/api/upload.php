<?php
// BrainByte ERP - File Upload
require_once 'config.php';
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

class Upload {
    private $allowedImageTypes = [
        'image/jpeg',
        'image/png', 
        'image/gif',
        'image/webp'
    ];
    
    private $allowedDocumentTypes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    ];
    
    public function handleUpload($file, $type = 'image') {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("فشل في رفع الملف: " . $this->getUploadError($file['error']));
        }
        
        // Validate file size
        if ($file['size'] > Config::MAX_FILE_SIZE) {
            throw new Exception("حجم الملف كبير جداً. الحد الأقصى: 3MB");
        }
        
        // Validate file type
        if ($type === 'image') {
            if (!in_array($file['type'], $this->allowedImageTypes)) {
                throw new Exception("نوع الملف غير مسموح به. المسموح: JPEG, PNG, GIF, WebP");
            }
        } elseif ($type === 'document') {
            if (!in_array($file['type'], $this->allowedDocumentTypes)) {
                throw new Exception("نوع الملف غير مسموح به. المسموح: PDF, Word, Excel");
            }
        }
        
        // Generate unique filename
        $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
        $filename = uniqid() . '.' . $extension;
        $filepath = Config::UPLOAD_PATH . $filename;
        
        // Move uploaded file
        if (!move_uploaded_file($file['tmp_name'], $filepath)) {
            throw new Exception("فشل في حفظ الملف");
        }
        
        // Compress image if it's an image
        if ($type === 'image') {
            $this->compressImage($filepath);
        }
        
        return [
            'filename' => $filename,
            'original_name' => $file['name'],
            'file_path' => $filename,
            'file_size' => $file['size'],
            'mime_type' => $file['type']
        ];
    }
    
    private function getUploadError($errorCode) {
        $errors = [
            UPLOAD_ERR_INI_SIZE => 'الملف أكبر من الحجم المسموح به في الخادم',
            UPLOAD_ERR_FORM_SIZE => 'الملف أكبر من الحجم المسموح به في النموذج',
            UPLOAD_ERR_PARTIAL => 'تم رفع جزء من الملف فقط',
            UPLOAD_ERR_NO_FILE => 'لم يتم رفع أي ملف',
            UPLOAD_ERR_NO_TMP_DIR => 'المجلد المؤقت غير موجود',
            UPLOAD_ERR_CANT_WRITE => 'فشل في كتابة الملف على القرص',
            UPLOAD_ERR_EXTENSION => 'رفع الملف متوقف بسبب امتداد غير مسموح'
        ];
        
        return $errors[$errorCode] ?? 'خطأ غير معروف في الرفع';
    }
    
    private function compressImage($filepath) {
        $quality = 80; // Compression quality (0-100)
        $info = getimagesize($filepath);
        
        if (!$info) {
            return false;
        }
        
        $mime = $info['mime'];
        
        switch ($mime) {
            case 'image/jpeg':
                $image = imagecreatefromjpeg($filepath);
                imagejpeg($image, $filepath, $quality);
                break;
                
            case 'image/png':
                $image = imagecreatefrompng($filepath);
                imagepng($image, $filepath, round(9 * $quality / 100));
                break;
                
            case 'image/gif':
                $image = imagecreatefromgif($filepath);
                imagegif($image, $filepath);
                break;
                
            case 'image/webp':
                $image = imagecreatefromwebp($filepath);
                imagewebp($image, $filepath, $quality);
                break;
        }
        
        if (isset($image)) {
            imagedestroy($image);
        }
        
        return true;
    }
    
    public function deleteFile($filename) {
        $filepath = Config::UPLOAD_PATH . $filename;
        
        if (file_exists($filepath)) {
            return unlink($filepath);
        }
        
        return false;
    }
    
    public function getFileInfo($filename) {
        $filepath = Config::UPLOAD_PATH . $filename;
        
        if (!file_exists($filepath)) {
            throw new Exception("الملف غير موجود");
        }
        
        $info = [
            'filename' => $filename,
            'file_path' => $filepath,
            'file_size' => filesize($filepath),
            'mime_type' => mime_content_type($filepath),
            'last_modified' => date('Y-m-d H:i:s', filemtime($filepath))
        ];
        
        return $info;
    }
}

// Handle upload requests
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $upload = new Upload();
    
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'POST':
            if (!isset($_FILES['file'])) {
                throw new Exception("لم يتم رفع أي ملف");
            }
            
            $type = $_POST['type'] ?? 'image';
            $result = $upload->handleUpload($_FILES['file'], $type);
            
            echo json_encode([
                'success' => true,
                'data' => $result,
                'message' => 'تم رفع الملف بنجاح'
            ]);
            break;
            
        case 'GET':
            if (empty($action)) {
                throw new Exception("الإجراء مطلوب");
            }
            
            if ($action === 'info') {
                $filename = $_GET['filename'] ?? '';
                if (empty($filename)) {
                    throw new Exception("اسم الملف مطلوب");
                }
                
                $info = $upload->getFileInfo($filename);
                echo json_encode([
                    'success' => true,
                    'data' => $info
                ]);
            }
            break;
            
        case 'DELETE':
            $input = json_decode(file_get_contents('php://input'), true);
            $filename = $input['filename'] ?? '';
            
            if (empty($filename)) {
                throw new Exception("اسم الملف مطلوب");
            }
            
            $result = $upload->deleteFile($filename);
            
            echo json_encode([
                'success' => $result,
                'message' => $result ? 'تم حذف الملف بنجاح' : 'فشل في حذف الملف'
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