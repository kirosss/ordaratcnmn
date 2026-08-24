<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
if (!ordarat_installed()) { http_response_code(503); exit; }
ordarat_ensure_admin_schema();
ordarat_ensure_ai_schema();
require_admin(true);
require_permission('menu_manage', true);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('طريقة الطلب غير صالحة.');
    require_csrf_or_fail($_POST['csrf'] ?? null, true);
    $id=(int)($_POST['id']??0);
    if($id<=0) throw new RuntimeException('الصنف غير صالح.');
    $item=menu_item_by_id($id); if(!$item) throw new RuntimeException('الصنف غير موجود.');
    $path=generate_gemini_menu_image($item);
    db()->prepare('UPDATE menu_items SET image_path=? WHERE id=?')->execute([$path,$id]);
    echo json_encode(['ok'=>true,'id'=>$id,'path'=>$path,'url'=>'../'.$path,'message'=>'تم إنشاء الصورة بنجاح.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
} catch(Throwable $e){
    error_log(sprintf('Ordarat AI image error: %s in %s:%d',$e->getMessage(),$e->getFile(),$e->getLine()));
    http_response_code(500);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
