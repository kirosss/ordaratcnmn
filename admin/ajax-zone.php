<?php

declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
if (!ordarat_installed()) { json_response(['ok'=>false,'message'=>'النظام غير مثبت.'],503); }
require_admin(true);
require_csrf_or_fail($_POST['csrf'] ?? null, true);

try {
    $action=(string)($_POST['action']??'');
    if ($action !== 'save_branch_zone') {
        json_response(['ok'=>false,'message'=>'الإجراء غير معروف.'],400);
    }
    $branchId=(int)($_POST['branch_id']??0);
    $zoneId=(int)($_POST['zone_id']??0);
    if($branchId<=0) throw new RuntimeException('اختر فرعاً صالحاً.');
    if(!admin_branch_scope_all()&&!in_array($branchId,admin_allowed_branch_ids(),true)) throw new RuntimeException('ليس لديك صلاحية لإدارة هذا الفرع.');
    if(!branch_by_id($branchId,false)) throw new RuntimeException('الفرع غير موجود.');

    $district=text_substr(trim((string)($_POST['district']??'')),0,190);
    $sub=text_substr(trim((string)($_POST['sub_district']??'')),0,255);
    $fee=max(0,(float)($_POST['delivery_fee']??0));
    $sort=(int)($_POST['sort_order']??0);
    $active=isset($_POST['is_active'])?1:0;
    $polygon=normalize_zone_polygon((string)($_POST['polygon_json']??''));
    if($sub==='') throw new RuntimeException('اسم المنطقة مطلوب.');
    if(count($polygon)<3) throw new RuntimeException('ارسم منطقة مغلقة على الخريطة قبل الحفظ.');
    $polygonJson=json_encode($polygon,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($polygonJson===false) throw new RuntimeException('تعذر حفظ حدود المنطقة.');
    $area=max(0,(float)($_POST['area_m2']??0));

    $pdo=db();
    if($zoneId>0){
        $check=$pdo->prepare('SELECT id FROM branch_delivery_zones WHERE id=? AND branch_id=?');
        $check->execute([$zoneId,$branchId]);
        if(!$check->fetch()) throw new RuntimeException('منطقة التوصيل غير موجودة.');
        $dup=$pdo->prepare('SELECT id FROM branch_delivery_zones WHERE branch_id=? AND district=? AND sub_district=? AND id<>? LIMIT 1');
        $dup->execute([$branchId,$district,$sub,$zoneId]);
        if($dup->fetch()) throw new RuntimeException('هذه المنطقة مسجلة بالفعل لهذا الفرع.');
        $st=$pdo->prepare('UPDATE branch_delivery_zones SET district=?,sub_district=?,delivery_fee=?,polygon_json=?,area_m2=?,is_active=?,sort_order=? WHERE id=? AND branch_id=?');
        $st->execute([$district,$sub,$fee,$polygonJson,$area?:null,$active,$sort,$zoneId,$branchId]);
        $message='تم تحديث منطقة التوصيل وحدودها بنجاح.';
        $mode='update';
    } else {
        $dup=$pdo->prepare('SELECT id FROM branch_delivery_zones WHERE branch_id=? AND district=? AND sub_district=? LIMIT 1');
        $dup->execute([$branchId,$district,$sub]);
        if($dup->fetch()) throw new RuntimeException('هذه المنطقة مسجلة بالفعل لهذا الفرع.');
        $st=$pdo->prepare('INSERT INTO branch_delivery_zones (branch_id,district,sub_district,delivery_fee,polygon_json,area_m2,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?)');
        $st->execute([$branchId,$district,$sub,$fee,$polygonJson,$area?:null,$active,$sort]);
        $zoneId=(int)$pdo->lastInsertId();
        $message='تمت إضافة منطقة التوصيل الجديدة بنجاح.';
        $mode='create';
    }
    json_response(['ok'=>true,'message'=>$message,'branch_id'=>$branchId,'zone_id'=>$zoneId,'mode'=>$mode]);
} catch(Throwable $e) {
    json_response(['ok'=>false,'message'=>$e->getMessage()],422);
}
