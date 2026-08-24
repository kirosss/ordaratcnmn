<?php

declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
if (!ordarat_installed()) { header('Location: ../install.php'); exit; }
require_admin();
require_once __DIR__ . '/../lib/excel_import.php';
require_once __DIR__ . '/../lib/pdf_menu_import.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { admin_redirect('overview', 'طلب غير صالح.', 'error'); }
require_csrf_or_fail($_POST['csrf'] ?? null);
$action = (string)($_POST['action'] ?? '');
if ($action !== 'logout' && ($requiredPermission = admin_action_permission($action)) !== null) {
    require_permission($requiredPermission);
}
$tab = (string)($_POST['return_tab'] ?? 'overview');
$isAjaxAction = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

try {
    if ($action === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_destroy();
        header('Location: index.php'); exit;
    }

    if ($action === 'save_admin_user') {
        require_permission('users_manage');
        $id=(int)($_POST['id']??0);
        $username=trim((string)($_POST['username']??''));
        $role=((string)($_POST['role']??'staff'))==='superadmin'?'superadmin':'staff';
        $active=isset($_POST['is_active'])?1:0;
        $scopeAll=isset($_POST['branch_scope_all'])?1:0;
        $password=(string)($_POST['password']??'');
        if(!preg_match('/^[A-Za-z0-9_.-]{3,80}$/',$username)) throw new RuntimeException('اسم المستخدم يجب أن يكون من 3 إلى 80 حرفاً بدون مسافات.');
        if($id===(int)$_SESSION['admin_id'] && !$active) throw new RuntimeException('لا يمكنك تعطيل حسابك الحالي.');
        if($id>0){
            $est=db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1');$est->execute([$id]);$existing=$est->fetch();
            if(!$existing) throw new RuntimeException('المستخدم غير موجود.');
            if($id===(int)$_SESSION['admin_id'] && $existing['role']==='superadmin' && $role!=='superadmin') throw new RuntimeException('لا يمكنك تحويل حساب السوبر أدمن الحالي إلى Staff.');
            if($existing['role']==='superadmin' && $role!=='superadmin'){
                $count=(int)db()->query("SELECT COUNT(*) FROM admins WHERE role='superadmin' AND is_active=1")->fetchColumn();
                if($count<=1) throw new RuntimeException('يجب أن يبقى سوبر أدمن واحد نشط على الأقل.');
            }
            if($password!==''){
                if(strlen($password)<8) throw new RuntimeException('كلمة المرور يجب أن تكون 8 أحرف على الأقل.');
                db()->prepare('UPDATE admins SET username=?,role=?,is_active=?,branch_scope_all=?,password_hash=? WHERE id=?')->execute([$username,$role,$active,$scopeAll,password_hash($password,PASSWORD_DEFAULT),$id]);
            } else {
                db()->prepare('UPDATE admins SET username=?,role=?,is_active=?,branch_scope_all=? WHERE id=?')->execute([$username,$role,$active,$scopeAll,$id]);
            }
        } else {
            if(strlen($password)<8) throw new RuntimeException('كلمة المرور مطلوبة ويجب أن تكون 8 أحرف على الأقل.');
            $st=db()->prepare('INSERT INTO admins (username,password_hash,role,is_active,branch_scope_all) VALUES (?,?,?,?,?)');
            $st->execute([$username,password_hash($password,PASSWORD_DEFAULT),$role,$active,$scopeAll]);
            $id=(int)db()->lastInsertId();
        }
        db()->prepare('DELETE FROM admin_permissions WHERE admin_id=?')->execute([$id]);
        $allowed=array_keys(ORDARAT_PERMISSIONS);
        $ins=db()->prepare('INSERT INTO admin_permissions (admin_id,permission) VALUES (?,?)');
        if($role==='staff'){
            foreach((array)($_POST['permissions']??[]) as $perm){ if(in_array($perm,$allowed,true)) $ins->execute([$id,$perm]); }
        }
        db()->prepare('DELETE FROM admin_branches WHERE admin_id=?')->execute([$id]);
        if($role==='staff' && !$scopeAll){
            $bIns=db()->prepare('INSERT IGNORE INTO admin_branches (admin_id,branch_id) VALUES (?,?)');
            foreach((array)($_POST['branch_ids']??[]) as $branchId){ $branchId=(int)$branchId; if($branchId>0) $bIns->execute([$id,$branchId]); }
        }
        admin_redirect('users','تم حفظ المستخدم والصلاحيات بنجاح.');
    }

    if ($action === 'toggle_admin_user') {
        require_permission('users_manage');
        $id=(int)($_POST['id']??0);
        if($id===(int)$_SESSION['admin_id']) throw new RuntimeException('لا يمكنك تعطيل حسابك الحالي.');
        $ust=db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1');$ust->execute([$id]);$u=$ust->fetch(); if(!$u) throw new RuntimeException('المستخدم غير موجود.');
        if($u['role']==='superadmin' && (int)$u['is_active']){
            $count=(int)db()->query("SELECT COUNT(*) FROM admins WHERE role='superadmin' AND is_active=1")->fetchColumn();
            if($count<=1) throw new RuntimeException('يجب أن يبقى سوبر أدمن واحد نشط على الأقل.');
        }
        db()->prepare('UPDATE admins SET is_active=1-is_active WHERE id=?')->execute([$id]);
        admin_redirect('users','تم تحديث حالة المستخدم.');
    }

    if ($action === 'save_push_settings') {
        require_permission('settings_manage');
        ordarat_ensure_customer_schema();
        $enabled=isset($_POST['push_enabled'])?1:0;
        $subject=text_substr(trim((string)($_POST['push_vapid_subject']??'')),0,255);
        if($enabled && $subject==='') $subject='mailto:admin@example.com';
        $current=push_settings();
        $public=$current['push_vapid_public']; $private=$current['push_vapid_private'];
        if(isset($_POST['generate_vapid']) || ($enabled && ($public===''||$private===''))){
            $keys=webpush_generate_vapid_keys(); $public=$keys['public']; $private=$keys['private_pem'];
        }
        if($enabled && ($public===''||$private==='')) throw new RuntimeException('تعذر تهيئة مفاتيح VAPID.');
        db()->prepare('UPDATE restaurant_settings SET push_enabled=?,push_vapid_public=?,push_vapid_private=?,push_vapid_subject=?,pwa_cache_version=pwa_cache_version+1 WHERE id=1')->execute([$enabled,$public,$private,$subject]);
        if(function_exists('opcache_reset')) @opcache_reset();
        admin_redirect('settings','تم حفظ إعدادات Web Push وتوليد مفاتيح VAPID بنجاح.');
    }

    if ($action === 'send_push_notification') {
        require_permission('customers_manage');
        ordarat_ensure_customer_schema();
        $title=text_substr(trim((string)($_POST['title']??'')),0,190);
        $body=text_substr(trim((string)($_POST['body']??'')),0,500);
        $image=text_substr(trim((string)($_POST['image']??'')),0,1000);
        $url=text_substr(trim((string)($_POST['target_url']??'')),0,1000);
        $audience=in_array((string)($_POST['audience_type']??'all'),['all','has_orders','new_customers','branch','selected'],true)?(string)$_POST['audience_type']:'all';
        $value=text_substr(trim((string)($_POST['audience_value']??'')),0,5000);
        if($title===''||$body==='') throw new RuntimeException('أدخل عنوان الإشعار ونصه.');
        $ps=push_settings(); if(!$ps['push_enabled']) throw new RuntimeException('فعّل Web Push أولاً من إعدادات الإشعارات.');
        if($audience==='branch'){
            $bid=(int)$value; if($bid<=0) throw new RuntimeException('اختر الفرع.');
            if(!admin_branch_scope_all() && !in_array($bid,admin_allowed_branch_ids(),true)) throw new RuntimeException('لا يمكنك الإرسال لهذا الفرع.');
        }
        $subs=push_subscriptions_for_audience($audience,$value);
        if(!admin_branch_scope_all()){
            $allowed=admin_allowed_branch_ids();
            if(!$allowed) $subs=[];
            else { $ph=implode(',',array_fill(0,count($allowed),'?')); $st=db()->prepare("SELECT DISTINCT customer_id FROM orders WHERE branch_id IN ($ph)");$st->execute($allowed);$ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));$ok=[];foreach($ids as $id)$ok[$id]=true;$subs=array_values(array_filter($subs,static fn($r)=>isset($ok[(int)$r['customer_id']]))); }
        }
        if($audience==='selected' && $value==='') throw new RuntimeException('اختر عميلًا واحدًا على الأقل.');
        $payload=['title'=>$title,'body'=>$body,'image'=>$image,'url'=>$url!==''?$url:'./'];
        $st=db()->prepare('INSERT INTO push_notifications (title,body,image,target_url,audience_type,audience_value,created_by) VALUES (?,?,?,?,?,?,?)');
        $st->execute([$title,$body,$image!==''?$image:null,$url!==''?$url:null,$audience,$value!==''?$value:null,(int)(admin_user()['id']??0)]); $notificationId=(int)db()->lastInsertId();
        $sent=0;$failed=0;$removed=0;
        foreach($subs as $sub){
            try{
                $result=push_send_notification($sub,$payload); $code=(int)$result['status'];
                if($code>=200 && $code<300){$sent++;}
                elseif(in_array($code,[404,410],true)){push_deactivate_subscription((string)$sub['endpoint']);$removed++;$failed++;}
                else {$failed++;}
            }catch(Throwable $e){$failed++;}
        }
        db()->prepare('UPDATE push_notifications SET sent_count=?,failed_count=?,sent_at=NOW() WHERE id=?')->execute([$sent,$failed,$notificationId]);
        $suffix=$removed>0?' — تم تنظيف '.$removed.' اشتراك منتهي':'';
        admin_redirect('notifications',"تم إرسال الإشعار إلى {$sent} جهاز. فشل {$failed}.{$suffix}");
    }

    if ($action === 'save_wawp_settings') {
        require_permission('settings_manage');
        ordarat_ensure_customer_schema();
        $enabled=isset($_POST['wawp_auth_enabled'])?1:0;
        $instance=text_substr(trim((string)($_POST['wawp_instance_id']??'')),0,190);
        $token=text_substr(trim((string)($_POST['wawp_access_token']??'')),0,2000);
        $lang=trim((string)($_POST['wawp_otp_lang']??'ar'));
        $footer=text_substr(trim((string)($_POST['wawp_otp_footer']??'')),0,255);
        if(!in_array($lang,['ar','en','fr','es','pt','de','tr','id','ru','ja','ko','zh','nl','pl','vi','ms','fa','ur','bn','el','ro','sv','uk'],true)) $lang='ar';
        if($enabled && ($instance===''||$token==='')) throw new RuntimeException('عند تفعيل Wawp يجب إدخال Instance ID وAccess Token.');
        db()->prepare('UPDATE restaurant_settings SET wawp_auth_enabled=?,wawp_instance_id=?,wawp_access_token=?,wawp_otp_lang=?,wawp_otp_footer=?,pwa_cache_version=pwa_cache_version+1 WHERE id=1')->execute([$enabled,$instance,$token,$lang,$footer]);
        if(function_exists('opcache_reset')) @opcache_reset();
        admin_redirect('settings','تم حفظ إعدادات WhatsApp OTP عبر Wawp بنجاح.');
    }

    if ($action === 'export_customers_xlsx') {
        require_permission('customers_view');
        if (!class_exists('ZipArchive')) throw new RuntimeException('استضافة السيرفر لا تدعم إنشاء ملفات XLSX حالياً. فعّل ZipArchive في PHP.');
        $params=[];
        $scope=admin_branch_scope_all() ? '' : admin_branch_scope_sql('o.branch_id',$params);
        $sql="SELECT c.id,c.phone,c.name,c.email,c.is_verified,c.is_active,c.created_at,c.updated_at,
                     (SELECT COUNT(*) FROM orders oo WHERE oo.customer_id=c.id) AS order_count,
                     (SELECT COALESCE(SUM(oo.total),0) FROM orders oo WHERE oo.customer_id=c.id AND oo.status<>'cancelled') AS total_spent,
                     (SELECT MAX(oo.created_at) FROM orders oo WHERE oo.customer_id=c.id) AS last_order_at,
                     (SELECT ca.address FROM customer_addresses ca WHERE ca.customer_id=c.id ORDER BY ca.is_default DESC,ca.updated_at DESC,ca.id DESC LIMIT 1) AS default_address,
                     (SELECT ca.zone_name FROM customer_addresses ca WHERE ca.customer_id=c.id ORDER BY ca.is_default DESC,ca.updated_at DESC,ca.id DESC LIMIT 1) AS default_zone
              FROM customers c";
        if(!admin_branch_scope_all()) {
            $sql.=" WHERE EXISTS (SELECT 1 FROM orders o WHERE o.customer_id=c.id".$scope.")";
        }
        $sql.=' ORDER BY c.id DESC';
        $st=db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll();
        $headers=['ID','رقم الهاتف','اسم العميل','البريد الإلكتروني','حالة التحقق','حالة الحساب','عدد الطلبات','إجمالي الإنفاق','آخر طلب','العنوان الافتراضي','منطقة التوصيل','تاريخ التسجيل','آخر تحديث'];
        $all=array_merge([$headers],array_map(static function($r){return [
            $r['id'], $r['phone'], $r['name'], $r['email']??'', (int)$r['is_verified']?'متحقق':'غير متحقق', (int)$r['is_active']?'نشط':'متوقف',
            (int)$r['order_count'], (float)$r['total_spent'], $r['last_order_at']??'', $r['default_address']??'', $r['default_zone']??'', $r['created_at']??'', $r['updated_at']??''
        ];},$rows));
        $tmp=tempnam(sys_get_temp_dir(),'ordarat_customers_');
        $zip=new ZipArchive(); if($zip->open($tmp,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('تعذر إنشاء ملف Excel.');
        $escXml=static fn($v)=>htmlspecialchars((string)$v,ENT_XML1|ENT_QUOTES,'UTF-8');
        $sheetRows=''; $ridx=1; foreach($all as $row){$cells=''; $cidx=0; foreach($row as $v){$col='';$n=$cidx;do{$col=chr(65+($n%26)).$col;$n=intdiv($n,26)-1;}while($n>=0);$ref=$col.$ridx;$text=(string)$v; $cells.='<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.$escXml($text).'</t></is></c>';$cidx++;}$sheetRows.='<row r="'.$ridx.'">'.$cells.'</row>';$ridx++;}
        $zip->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="العملاء" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/worksheets/sheet1.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>');
        $zip->close();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="ordarat-customers-'.date('Y-m-d').'.xlsx"'); header('Content-Length: '.filesize($tmp)); header('Cache-Control: no-store'); readfile($tmp); @unlink($tmp); exit;
    }

    if ($action === 'save_customer') {
        require_permission('customers_manage');
        $id=(int)($_POST['id']??0); $name=text_substr(trim((string)($_POST['name']??'')),0,190); $email=text_substr(trim((string)($_POST['email']??'')),0,190); $active=isset($_POST['is_active'])?1:0;
        if($id<=0) throw new RuntimeException('العميل غير صالح.'); if(text_len($name)<2) throw new RuntimeException('اسم العميل غير صالح.'); if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('البريد الإلكتروني غير صالح.');
        $st=db()->prepare('UPDATE customers SET name=?,email=?,is_active=? WHERE id=?');$st->execute([$name,$email!==''?$email:null,$active,$id]);
        admin_redirect('customers','تم حفظ بيانات العميل.');
    }

    if ($action === 'toggle_branch') {
        $current = settings();
        $next = $current['is_open'] ? 0 : 1;
        db()->prepare('UPDATE restaurant_settings SET is_open = ?, accepting_orders = ? WHERE id = 1')->execute([$next, $next]);
        admin_redirect('settings', $next ? 'تم فتح المطعم واستقبال الطلبات.' : 'تم إغلاق المطعم مؤقتاً.');
    }

    if ($action === 'save_settings') {
        $current = settings();
        $heroImage = trim((string)($_POST['hero_card_image'] ?? $current['hero_card_image']));
        $brandLogo = trim((string)($current['brand_logo'] ?? ''));
        if (!empty($_FILES['brand_logo_file']['name'])) {
            $uploadedLogo = save_uploaded_image($_FILES['brand_logo_file'], 'logo');
            if ($uploadedLogo !== '') $brandLogo = $uploadedLogo;
        }
        if (!empty($_FILES['hero_image_file']['name'])) {
            $uploaded = save_uploaded_image($_FILES['hero_image_file'], 'hero');
            if ($uploaded !== '') $heroImage = $uploaded;
        }
        $pwaIcon = trim((string)($current['pwa_icon'] ?? ''));
        $pwaSplashLogo = trim((string)($current['pwa_splash_logo'] ?? ''));
        if (!empty($_FILES['pwa_icon_file']['name'])) {
            $uploaded = save_pwa_icon($_FILES['pwa_icon_file']);
            if ($uploaded !== '') $pwaIcon = $uploaded;
        }
        if (!empty($_FILES['pwa_splash_logo_file']['name'])) {
            $uploaded = save_uploaded_image($_FILES['pwa_splash_logo_file'], 'pwa-splash');
            if ($uploaded !== '') $pwaSplashLogo = $uploaded;
        }
        $sql = 'UPDATE restaurant_settings SET site_name=?, brand_logo=?, hero_heading_prefix=?, pwa_enabled=?, pwa_app_name=?, pwa_short_name=?, pwa_description=?, pwa_install_title=?, pwa_install_text=?, pwa_install_button=?, pwa_icon=?, pwa_splash_logo=?, pwa_splash_title=?, pwa_splash_enabled=?, pwa_theme_color=?, pwa_background_color=?, branch_name=?, phone=?, whatsapp_number=?, address=?,
                delivery_fee=?, min_order_amount=?, estimated_delivery_time=?, closing_message=?, hero_card_image=?,
                hero_card_badge=?, hero_card_title=?, hero_card_desc=?, hero_card_price=?, currency=?, order_prefix=?, accepting_orders=? WHERE id=1';
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)($_POST['order_prefix'] ?? 'OR'))) ?: 'OR';
        db()->prepare($sql)->execute([
            trim((string)($_POST['site_name'] ?? '')), $brandLogo, text_substr(trim((string)($_POST['hero_heading_prefix'] ?? 'اطلب أكلك المفضل من')),0,190), isset($_POST['pwa_enabled']) ? 1 : 0,
            text_substr(trim((string)($_POST['pwa_app_name'] ?? '')),0,120), text_substr(trim((string)($_POST['pwa_short_name'] ?? '')),0,40), text_substr(trim((string)($_POST['pwa_description'] ?? '')),0,255),
            text_substr(trim((string)($_POST['pwa_install_title'] ?? '')),0,190), text_substr(trim((string)($_POST['pwa_install_text'] ?? '')),0,255), text_substr(trim((string)($_POST['pwa_install_button'] ?? '')),0,80),
            $pwaIcon, $pwaSplashLogo, text_substr(trim((string)($_POST['pwa_splash_title'] ?? '')),0,190), isset($_POST['pwa_splash_enabled']) ? 1 : 0,
            preg_match('/^#[0-9A-Fa-f]{6}$/',(string)($_POST['pwa_theme_color'] ?? '')) ? (string)$_POST['pwa_theme_color'] : '#0f172a',
            preg_match('/^#[0-9A-Fa-f]{6}$/',(string)($_POST['pwa_background_color'] ?? '')) ? (string)$_POST['pwa_background_color'] : '#f8fafc',
            trim((string)($_POST['branch_name'] ?? '')),
            trim((string)($_POST['phone'] ?? '')), trim((string)($_POST['whatsapp_number'] ?? '')),
            trim((string)($_POST['address'] ?? '')), max(0,(float)($_POST['delivery_fee'] ?? 0)),
            max(0,(float)($_POST['min_order_amount'] ?? 0)), trim((string)($_POST['estimated_delivery_time'] ?? '')),
            trim((string)($_POST['closing_message'] ?? '')), $heroImage,
            trim((string)($_POST['hero_card_badge'] ?? '')), trim((string)($_POST['hero_card_title'] ?? '')),
            trim((string)($_POST['hero_card_desc'] ?? '')), trim((string)($_POST['hero_card_price'] ?? '')),
            trim((string)($_POST['currency'] ?? 'ج.م')) ?: 'ج.م', $prefix, isset($_POST['accepting_orders']) ? 1 : 0,
        ]);
        // Settings changes should also invalidate the PWA cache generation.
        db()->prepare('UPDATE restaurant_settings SET pwa_cache_version = pwa_cache_version + 1 WHERE id=1')->execute();
        if (function_exists('opcache_reset')) { @opcache_reset(); }
        admin_redirect('settings', 'تم حفظ إعدادات المطعم وتحديث نسخة الكاش بنجاح.');
    }

    if ($action === 'clear_pwa_cache') {
        // Browser/service-worker caches cannot be deleted directly by PHP.
        // Incrementing this generation forces all future clients to fetch a new SW.
        db()->prepare('UPDATE restaurant_settings SET pwa_cache_version = pwa_cache_version + 1 WHERE id=1')->execute();
        if (function_exists('opcache_reset')) { @opcache_reset(); }
        admin_redirect('settings', 'تم تنظيف نسخة كاش PWA وتحديث إصدار التطبيق. سيحمّل العملاء الملفات الجديدة عند الزيارة القادمة.');
    }

    if ($action === 'save_branch_zone') {
        $branchId=(int)($_POST['branch_id']??0); $zoneId=(int)($_POST['zone_id']??0);
        if($branchId<=0) throw new RuntimeException('اختر فرعاً صالحاً.');
        if(!admin_branch_scope_all()&&!in_array($branchId,admin_allowed_branch_ids(),true)) throw new RuntimeException('ليس لديك صلاحية لإدارة هذا الفرع.');
        if(!branch_by_id($branchId,false)) throw new RuntimeException('الفرع غير موجود.');
        $district=text_substr(trim((string)($_POST['district']??'')),0,190);
        $sub=text_substr(trim((string)($_POST['sub_district']??'')),0,255);
        $fee=max(0,(float)($_POST['delivery_fee']??0));
        $sort=(int)($_POST['sort_order']??0); $active=isset($_POST['is_active'])?1:0;
        $polygon=normalize_zone_polygon((string)($_POST['polygon_json']??''));
        if($sub==='') throw new RuntimeException('اسم المنطقة مطلوب.');
        if(count($polygon)<3) throw new RuntimeException('ارسم منطقة مغلقة على الخريطة قبل الحفظ.');
        $polygonJson=json_encode($polygon,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($polygonJson===false) throw new RuntimeException('تعذر حفظ حدود المنطقة.');
        $area=(float)($_POST['area_m2']??0); if($area<0)$area=0;
        $pdo=db();
        if($zoneId>0){
            $check=$pdo->prepare('SELECT id FROM branch_delivery_zones WHERE id=? AND branch_id=?');$check->execute([$zoneId,$branchId]);if(!$check->fetch())throw new RuntimeException('منطقة التوصيل غير موجودة.');
            $dup=$pdo->prepare('SELECT id FROM branch_delivery_zones WHERE branch_id=? AND district=? AND sub_district=? AND id<>? LIMIT 1');$dup->execute([$branchId,$district,$sub,$zoneId]);if($dup->fetch())throw new RuntimeException('هذه المنطقة مسجلة بالفعل لهذا الفرع.');
            $pdo->prepare('UPDATE branch_delivery_zones SET district=?,sub_district=?,delivery_fee=?,polygon_json=?,area_m2=?,is_active=?,sort_order=? WHERE id=? AND branch_id=?')->execute([$district,$sub,$fee,$polygonJson,$area?:null,$active,$sort,$zoneId,$branchId]);
            $msg='تم تحديث منطقة التوصيل وحدودها بنجاح.';
        } else {
            $dup=$pdo->prepare('SELECT id FROM branch_delivery_zones WHERE branch_id=? AND district=? AND sub_district=? LIMIT 1');$dup->execute([$branchId,$district,$sub]);if($dup->fetch())throw new RuntimeException('هذه المنطقة مسجلة بالفعل لهذا الفرع.');
            $pdo->prepare('INSERT INTO branch_delivery_zones (branch_id,district,sub_district,delivery_fee,polygon_json,area_m2,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?)')->execute([$branchId,$district,$sub,$fee,$polygonJson,$area?:null,$active,$sort]);
            $msg='تمت إضافة منطقة التوصيل الجديدة بنجاح.';
        }
        if ($isAjaxAction || (isset($_SERVER['HTTP_ACCEPT']) && stripos((string)$_SERVER['HTTP_ACCEPT'], 'application/json') !== false)) { json_response(['ok'=>true,'message'=>$msg,'branch_id'=>$branchId,'zone_id'=>$zoneId,'mode'=>$zoneId>0?'update':'create']); }
        $_SESSION['flash']=['message'=>$msg,'type'=>'success']; header('Location: index.php?tab=branches&edit_branch='.$branchId); exit;
    }

    if ($action === 'delete_branch_zone') {
        $branchId=(int)($_POST['branch_id']??0);$zoneId=(int)($_POST['zone_id']??0);
        if($branchId<=0||$zoneId<=0)throw new RuntimeException('منطقة غير صالحة.');
        if(!admin_branch_scope_all()&&!in_array($branchId,admin_allowed_branch_ids(),true))throw new RuntimeException('ليس لديك صلاحية لإدارة هذا الفرع.');
        $st=db()->prepare('DELETE FROM branch_delivery_zones WHERE id=? AND branch_id=?');$st->execute([$zoneId,$branchId]);
        $_SESSION['flash']=['message'=>'تم حذف منطقة التوصيل بنجاح.','type'=>'success']; header('Location: index.php?tab=branches&edit_branch='.$branchId); exit;
    }

    if ($action === 'import_branch_zones') {
        $branchId=(int)($_POST['branch_id']??0); if($branchId<=0) throw new RuntimeException('اختر فرعاً صالحاً.');
        if(!admin_branch_scope_all()&&!in_array($branchId,admin_allowed_branch_ids(),true)) throw new RuntimeException('ليس لديك صلاحية لإدارة هذا الفرع.');
        if(!branch_by_id($branchId,false)) throw new RuntimeException('الفرع غير موجود.');
        $file=$_FILES['zones_file']??null; if(!$file||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) throw new RuntimeException('اختر ملف Excel صالحاً.');
        $originalName=(string)($file['name']??''); if(strtolower(pathinfo($originalName,PATHINFO_EXTENSION))!=='xlsx') throw new RuntimeException('ملف المناطق يجب أن يكون XLSX فقط.');
        $tmp=(string)($file['tmp_name']??''); $size=(int)($file['size']??0); if($tmp===''||!is_file($tmp)||$size<=0) throw new RuntimeException('ملف Excel غير صالح أو فارغ.');
        if($size>10*1024*1024) throw new RuntimeException('حجم ملف المناطق يجب ألا يتجاوز 10MB.');
        $sig=@file_get_contents($tmp,false,null,0,4); if($sig!=="PK\x03\x04" && $sig!=="PK\x05\x06" && $sig!=="PK\x07\x08") throw new RuntimeException('الملف ليس XLSX حقيقيًا. احفظه من Excel بصيغة Excel Workbook (*.xlsx).');
        $sheets=ordarat_xlsx_read($tmp); if(!$sheets) throw new RuntimeException('تعذر قراءة ملف Excel. تأكد أنه XLSX عادي وليس XLS أو CSV، وأن امتداد ZipArchive أو Phar متاح على الخادم.');
        $norm=static function(string $v):string{$v=preg_replace('/^\xEF\xBB\xBF/u','',trim($v))??trim($v);$v=function_exists('mb_strtolower')?mb_strtolower($v,'UTF-8'):strtolower($v);$v=str_replace(["\xC2\xA0",'_','-','—','–'],[' ',' ',' ',' ',' '],$v);return preg_replace('/\s+/u',' ',$v)??$v;};
        $headerRow=-1; $header=[]; $rows=[]; $sheetName='';
        $aliases=[
            'district'=>['district','main district','area','المنطقة','المنطقه','المنطقة الرئيسية','المنطقه الرئيسية','الحي','الحى'],
            'sub_district'=>['sub district','subdistrict','sub district name','area name','المنطقة الفرعية','المنطقه الفرعيه','المنطقة الفرعيه','اسم المنطقة','اسم المنطقه','المنطقة الداخلية','المنطقه الداخلية','المنطقة الصغرى'],
            'delivery_fee'=>['delivery fees','delivery fee','delivery price','delivery cost','fee','price','رسوم التوصيل','سعر التوصيل','سعر التوصيل للمنطقة','سعر التوصيل للمنطقه','تكلفة التوصيل','التوصيل']
        ];
        foreach($sheets as $sn=>$sheetRows){
            if(!is_array($sheetRows)||!$sheetRows) continue;
            $limit=min(40,count($sheetRows));
            for($ri=0;$ri<$limit;$ri++){
                $cand=[];
                foreach(($sheetRows[$ri]??[]) as $ci=>$v){$n=$norm((string)$v); foreach($aliases as $key=>$list) if(in_array($n,array_map($norm,$list),true)) $cand[$ci]=$key;}
                if(in_array('district',$cand,true)&&in_array('sub_district',$cand,true)&&in_array('delivery_fee',$cand,true)){ $headerRow=$ri;$header=$cand;$rows=$sheetRows;$sheetName=(string)$sn;break 2; }
            }
        }
        if($headerRow<0) throw new RuntimeException('لم أجد أعمدة المناطق. المطلوب: District + Sub District + Delivery Fees. يمكن وضعها في أي أعمدة وأي صف ضمن أول 40 صفًا.');
        $records=[];$errors=[];$seen=[];
        foreach(array_slice($rows,$headerRow+1) as $offset=>$row){$excelRow=$headerRow+$offset+2;$district='';$sub='';$feeRaw='';foreach($header as $ci=>$key){if($key==='district')$district=trim((string)($row[$ci]??''));elseif($key==='sub_district')$sub=trim((string)($row[$ci]??''));elseif($key==='delivery_fee')$feeRaw=trim((string)($row[$ci]??''));}if($district===''&&$sub===''&&$feeRaw==='')continue;$fee=ordarat_import_decimal($feeRaw);if($district==='')$errors[]="الصف {$excelRow}: المنطقة الرئيسية فارغة.";if($sub==='')$errors[]="الصف {$excelRow}: المنطقة الفرعية فارغة.";if($fee<0)$errors[]="الصف {$excelRow}: سعر التوصيل غير صالح.";$key=$norm($district).'|'.$norm($sub);if(isset($seen[$key]))$errors[]="الصف {$excelRow}: المنطقة مكررة.";$seen[$key]=true;$records[]=['district'=>$district,'sub_district'=>$sub,'delivery_fee'=>max(0,$fee),'sort_order'=>$excelRow];}
        if(!$records)throw new RuntimeException('لم يتم العثور على مناطق صالحة داخل الملف.'); if($errors)throw new RuntimeException("لم يتم الاستيراد بسبب أخطاء:\n".implode("\n",array_slice($errors,0,40)));
        $pdo=db();$pdo->beginTransaction();try{if(isset($_POST['replace_existing'])){$st=$pdo->prepare('DELETE FROM branch_delivery_zones WHERE branch_id=?');$st->execute([$branchId]);}$st=$pdo->prepare('INSERT INTO branch_delivery_zones (branch_id,district,sub_district,delivery_fee,is_active,sort_order) VALUES (?,?,?,?,1,?) ON DUPLICATE KEY UPDATE delivery_fee=VALUES(delivery_fee),is_active=1,sort_order=VALUES(sort_order)');foreach($records as $r)$st->execute([$branchId,$r['district'],$r['sub_district'],$r['delivery_fee'],$r['sort_order']]);$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        admin_redirect('branches','تم استيراد '.count($records).' منطقة/منطقة فرعية للفرع بنجاح.','success');
    }

    if ($action === 'save_branch') {
        $id=(int)($_POST['id']??0);
        if($id<=0 && !admin_branch_scope_all()) throw new RuntimeException('لا يمكنك إنشاء فرع جديد خارج نطاق الفروع المحدد لحسابك.');
        if($id>0 && !admin_branch_scope_all()){ $ids=admin_allowed_branch_ids(); if(!in_array($id,$ids,true)) throw new RuntimeException('ليس لديك صلاحية لإدارة هذا الفرع.'); }
        $name=text_substr(trim((string)($_POST['name']??'')),0,190);$phone=text_substr(trim((string)($_POST['phone']??'')),0,60);$wa=text_substr(trim((string)($_POST['whatsapp_number']??'')),0,60);$address=text_substr(trim((string)($_POST['address']??'')),0,600);$fee=max(0,(float)($_POST['delivery_fee']??0));$min=max(0,(float)($_POST['min_order_amount']??0));$estimate=text_substr(trim((string)($_POST['estimated_delivery_time']??'')),0,100);$sort=(int)($_POST['sort_order']??0);$active=isset($_POST['is_active'])?1:0;$accept=isset($_POST['accepting_orders'])?1:0;
        if($name==='') throw new RuntimeException('اسم الفرع مطلوب.');
        if($id>0) db()->prepare('UPDATE branches SET name=?,phone=?,whatsapp_number=?,address=?,delivery_fee=?,min_order_amount=?,estimated_delivery_time=?,is_active=?,accepting_orders=?,sort_order=? WHERE id=?')->execute([$name,$phone,$wa,$address,$fee,$min,$estimate,$active,$accept,$sort,$id]);
        else db()->prepare('INSERT INTO branches (name,phone,whatsapp_number,address,delivery_fee,min_order_amount,estimated_delivery_time,is_active,accepting_orders,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$name,$phone,$wa,$address,$fee,$min,$estimate,$active,$accept,$sort]);
        admin_redirect('branches','تم حفظ الفرع بنجاح.');
    }

    if ($action === 'toggle_branch_status') {
        $id=(int)($_POST['id']??0);if(!admin_branch_scope_all()){ $ids=admin_allowed_branch_ids(); if(!in_array($id,$ids,true)) throw new RuntimeException('ليس لديك صلاحية لإدارة هذا الفرع.'); }$count=(int)db()->query('SELECT COUNT(*) FROM branches')->fetchColumn();$branch=branch_by_id($id,false);if(!$branch)throw new RuntimeException('الفرع غير موجود.');
        if($branch['is_active'] && $count<=1) throw new RuntimeException('يجب أن يظل فرع واحد على الأقل مفعلاً.');
        db()->prepare('UPDATE branches SET is_active=1-is_active WHERE id=?')->execute([$id]); admin_redirect('branches','تم تحديث حالة الفرع.');
    }

    if ($action === 'save_coupon') {
        ordarat_ensure_coupon_schema();
        $id = (int)($_POST['id'] ?? 0);
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $code = preg_replace('/\s+/', '', $code);
        if ($code === '') throw new RuntimeException('أدخل كود الخصم.');
        if (!preg_match('/^[A-Z0-9_-]{2,80}$/', $code)) throw new RuntimeException('كود الكوبون يجب أن يحتوي على حروف إنجليزية أو أرقام أو _ أو - فقط.');
        $percent = max(0, min(100, (float)($_POST['discount_percent'] ?? 0)));
        if ($percent <= 0) throw new RuntimeException('نسبة الخصم يجب أن تكون أكبر من صفر.');
        $min = max(0, (float)($_POST['min_order_amount'] ?? 0));
        $usageLimit = max(0, (int)($_POST['usage_limit'] ?? 0));
        $expiresRaw = trim((string)($_POST['expires_at'] ?? ''));
        $expiresAt = null;
        if ($expiresRaw !== '') {
            $ts = strtotime($expiresRaw);
            if ($ts === false) throw new RuntimeException('تاريخ انتهاء الكوبون غير صالح.');
            $expiresAt = date('Y-m-d H:i:s', $ts);
        }
        $firstOrderOnly = !empty($_POST['first_order_only']) ? 1 : 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        if ($id > 0) {
            $exists = db()->prepare('SELECT id,usage_count FROM coupons WHERE id=? LIMIT 1');
            $exists->execute([$id]);
            $current = $exists->fetch();
            if (!$current) throw new RuntimeException('الكوبون غير موجود.');
            if ($usageLimit > 0 && $usageLimit < (int)$current['usage_count']) throw new RuntimeException('حد الاستخدام لا يمكن أن يكون أقل من عدد مرات الاستخدام الحالي ('.(int)$current['usage_count'].').');
            $dup = db()->prepare('SELECT id FROM coupons WHERE code=? AND id<>? LIMIT 1');
            $dup->execute([$code,$id]);
            if ($dup->fetchColumn()) throw new RuntimeException('هذا الكود مستخدم بالفعل لكوبون آخر.');
            db()->prepare('UPDATE coupons SET code=?,discount_percent=?,min_order_amount=?,usage_limit=?,expires_at=?,first_order_only=?,is_active=? WHERE id=?')->execute([$code,$percent,$min,$usageLimit,$expiresAt,$firstOrderOnly,$isActive,$id]);
            admin_redirect('settings', 'تم تحديث الكوبون الذكي بنجاح.');
        }
        $stmt = db()->prepare('INSERT INTO coupons (code,discount_percent,min_order_amount,usage_limit,usage_count,expires_at,first_order_only,is_active) VALUES (?,?,?,?,0,?,?,?)');
        $stmt->execute([$code,$percent,$min,$usageLimit,$expiresAt,$firstOrderOnly,$isActive]);
        admin_redirect('settings', 'تم إنشاء الكوبون الذكي بنجاح.');
    }

    if ($action === 'toggle_coupon') {
        $id=(int)($_POST['id']??0);
        $st=db()->prepare('SELECT id,is_active FROM coupons WHERE id=? LIMIT 1');$st->execute([$id]);$coupon=$st->fetch();
        if(!$coupon) throw new RuntimeException('الكوبون غير موجود.');
        db()->prepare('UPDATE coupons SET is_active=1-is_active WHERE id=?')->execute([$id]);
        admin_redirect('settings','تم تحديث حالة الكوبون.');
    }

    if ($action === 'delete_coupon') {
        db()->prepare('DELETE FROM coupons WHERE id=?')->execute([(int)($_POST['id'] ?? 0)]);
        admin_redirect('settings', 'تم حذف الكوبون.');
    }

    if ($action === 'save_category') {
        $id=trim((string)($_POST['id']??''));
        $name=text_substr(trim((string)($_POST['name']??'')),0,120);
        $icon=text_substr(trim((string)($_POST['icon']??'🍽️')),0,30) ?: '🍽️';
        $sort=(int)($_POST['sort_order']??0);
        if($name==='') throw new RuntimeException('اسم التصنيف مطلوب.');
        if($id==='') {
            $id='cat_'.bin2hex(random_bytes(6));
            db()->prepare('INSERT INTO categories (id,name,icon,sort_order,is_active) VALUES (?,?,?,?,1)')->execute([$id,$name,$icon,$sort]);
            admin_redirect('menu','تمت إضافة التصنيف بنجاح.');
        }
        $st=db()->prepare('SELECT id FROM categories WHERE id=? LIMIT 1');$st->execute([$id]);if(!$st->fetchColumn())throw new RuntimeException('التصنيف غير موجود.');
        db()->prepare('UPDATE categories SET name=?,icon=?,sort_order=? WHERE id=?')->execute([$name,$icon,$sort,$id]);
        admin_redirect('menu','تم تحديث التصنيف بنجاح.');
    }

    if ($action === 'delete_category') {
        $id=trim((string)($_POST['id']??''));
        if($id==='') throw new RuntimeException('التصنيف غير صالح.');
        $st=db()->prepare('SELECT COUNT(*) FROM menu_items WHERE category_id=?');$st->execute([$id]);$count=(int)$st->fetchColumn();
        if($count>0) throw new RuntimeException('لا يمكن حذف التصنيف لأنه يحتوي على '.$count.' صنف. انقل الأصناف أولاً ثم احذفه.');
        db()->prepare('DELETE FROM categories WHERE id=?')->execute([$id]);
        admin_redirect('menu','تم حذف التصنيف.');
    }

    if ($action === 'bulk_assign_addons_except_drinks') {
        require_permission('menu_manage');
        $activeAddons = addons(true);
        if (!$activeAddons) throw new RuntimeException('لا توجد إضافات فعالة لتطبيقها. أضف إضافة واحدة على الأقل أولاً.');

        $items = db()->query("SELECT m.id, m.name, c.name AS category_name
                              FROM menu_items m
                              JOIN categories c ON c.id = m.category_id
                              ORDER BY c.sort_order, m.sort_order, m.id")->fetchAll();
        if (!$items) throw new RuntimeException('لا توجد أصناف في المنيو.');

        $targets = [];
        $skippedDrinks = [];
        foreach ($items as $item) {
            if (ordarat_is_drink_item($item)) {
                $skippedDrinks[] = $item;
                continue;
            }
            $targets[] = $item;
        }
        if (!$targets) throw new RuntimeException('لم يتم العثور على أصناف غير مشروبات لتطبيق الإضافات عليها.');

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $delete = $pdo->prepare('DELETE FROM menu_item_addons WHERE menu_item_id=?');
            $insert = $pdo->prepare('INSERT IGNORE INTO menu_item_addons (menu_item_id,addon_id) VALUES (?,?)');
            foreach ($targets as $item) {
                $itemId = (int)$item['id'];
                $delete->execute([$itemId]);
                foreach ($activeAddons as $addon) {
                    $insert->execute([$itemId, (int)$addon['id']]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $message = 'تم تطبيق جميع الإضافات الفعالة على '.count($targets).' صنفاً.';
        if ($skippedDrinks) $message .= ' تم استثناء '.count($skippedDrinks).' صنف مشروبات بدون تغيير روابطها الحالية.';
        admin_redirect('menu', $message, 'success');
    }

    if ($action === 'save_addon') {
        $id=(int)($_POST['id']??0); $name=trim((string)($_POST['name']??'')); $price=max(0,(float)($_POST['price']??0));
        if ($name==='') throw new RuntimeException('اسم الإضافة مطلوب.');
        if ($id>0) db()->prepare('UPDATE addons SET name=?,price=?,is_active=? WHERE id=?')->execute([$name,$price,isset($_POST['is_active'])?1:0,$id]);
        else db()->prepare('INSERT INTO addons (name,price,is_active,sort_order) VALUES (?,?,1,100)')->execute([$name,$price]);
        admin_redirect('menu', 'تم حفظ الإضافة.');
    }

    if ($action === 'delete_addon') {
        db()->prepare('DELETE FROM addons WHERE id=?')->execute([(int)($_POST['id']??0)]);
        admin_redirect('menu', 'تم حذف الإضافة.');
    }


    if ($action === 'bulk_upload_menu_images') {
        $normalized = [];
        $zipTmp = '';
        $zipDir = '';

        // Preferred path for 73+ images: one ZIP avoids PHP's max_file_uploads=20 limit.
        if (!empty($_FILES['menu_images_zip']['tmp_name']) && (int)($_FILES['menu_images_zip']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if (!class_exists('ZipArchive')) throw new RuntimeException('استضافة السيرفر لا تدعم ZIP. استخدم رفع الصور المتعددة أو فعّل ZipArchive.');
            $zipTmp=(string)$_FILES['menu_images_zip']['tmp_name'];
            $zipSize=(int)($_FILES['menu_images_zip']['size']??0);
            if($zipSize<=0||$zipSize>100*1024*1024) throw new RuntimeException('ملف ZIP يجب ألا يتجاوز 100MB.');
            $zipDir=ORDARAT_ROOT.'/uploads/menu/.bulk-'.bin2hex(random_bytes(8));
            if(!mkdir($zipDir,0755,true)) throw new RuntimeException('تعذر تجهيز مجلد ZIP المؤقت.');
            $za=new ZipArchive();
            if($za->open($zipTmp)!==true){@rmdir($zipDir);throw new RuntimeException('ملف ZIP غير صالح.');}
            $allowed=0;
            for($i=0;$i<$za->numFiles;$i++){
                $entry=$za->getNameIndex($i);
                if($entry===false||str_ends_with($entry,'/')) continue;
                $base=basename($entry);
                $ext=strtolower(pathinfo($base,PATHINFO_EXTENSION));
                if(!in_array($ext,['jpg','jpeg','png','webp'],true)) continue;
                $safeName=preg_replace('/[^\p{L}\p{N}._()\[\]{} -]+/u','-', $base)??$base;
                $safeName=trim($safeName); if($safeName==='') continue;
                $target=$zipDir.'/'.$safeName;
                $in=$za->getStream($entry); if(!$in) continue;
                $out=fopen($target,'wb'); if(!$out){fclose($in);continue;}
                stream_copy_to_stream($in,$out); fclose($in); fclose($out);
                $normalized[]=['name'=>$safeName,'type'=>'','tmp_name'=>$target,'error'=>UPLOAD_ERR_OK,'size'=>filesize($target)];
                $allowed++;
                if($allowed>120){$za->close();throw new RuntimeException('الحد الأقصى 120 صورة في الرفع الواحد.');}
            }
            $za->close();
            if(!$normalized) throw new RuntimeException('لم يتم العثور على صور JPG/PNG/WEBP داخل ZIP.');
        } elseif (!empty($_FILES['menu_images']['name']) && is_array($_FILES['menu_images']['name'])) {
            $files=$_FILES['menu_images'];
            $count=is_array($files['name']??null)?count($files['name']):0;
            if($count<1) throw new RuntimeException('اختر صور المنيو أولاً.');
            if($count>120) throw new RuntimeException('الحد الأقصى 120 صورة في الرفع الواحد.');
            for($i=0;$i<$count;$i++) $normalized[]=['name'=>$files['name'][$i]??'','type'=>$files['type'][$i]??'','tmp_name'=>$files['tmp_name'][$i]??'','error'=>$files['error'][$i]??UPLOAD_ERR_NO_FILE,'size'=>$files['size'][$i]??0];
        } else {
            throw new RuntimeException('اختر الصور أو ارفع ملف ZIP يحتوي على الصور.');
        }

        $result = ordarat_match_uploaded_image_to_items($normalized);
        if($zipDir && is_dir($zipDir)){foreach(glob($zipDir.'/*')?:[] as $f){@unlink($f);}@rmdir($zipDir);}
        $summary = 'تم ربط '.$result['matched'] ? '' : '';
        $parts = ['تم رفع وربط '.count($result['matched']).' صورة من أصل '.$result['total'].'.'];
        if ($result['unmatched']) {
            $names = array_map(fn($r) => (string)$r['file'], $result['unmatched']);
            $parts[] = 'لم يتم العثور على صنف مطابق لـ: '.implode('، ', array_slice($names,0,8)).(count($names)>8?' …':'');
        }
        if ($result['errors']) {
            $parts[] = 'أخطاء: '.implode('، ', array_slice($result['errors'],0,5));
        }
        admin_redirect('menu', implode(' ', $parts));
    }

    if ($action === 'import_menu_excel') {
        if (!isset($_FILES['menu_excel']) || !is_array($_FILES['menu_excel'])) throw new RuntimeException('اختر ملف Excel أولاً.');
        $file=$_FILES['menu_excel']; $uploadError=(int)($file['error']??UPLOAD_ERR_NO_FILE);
        if($uploadError!==UPLOAD_ERR_OK){$messages=[UPLOAD_ERR_INI_SIZE=>'حجم الملف أكبر من الحد المسموح به على الخادم.',UPLOAD_ERR_FORM_SIZE=>'حجم الملف أكبر من الحد المسموح به للنموذج.',UPLOAD_ERR_PARTIAL=>'تم رفع الملف بشكل غير كامل. حاول مرة أخرى.',UPLOAD_ERR_NO_FILE=>'لم يتم اختيار ملف.'];throw new RuntimeException($messages[$uploadError]??'حدث خطأ أثناء رفع ملف Excel.');}
        $tmp=(string)$file['tmp_name'];$size=(int)($file['size']??0);if($size<=0||$size>10*1024*1024)throw new RuntimeException('حجم ملف Excel يجب أن يكون أكبر من 0 وأقل من 10MB.');
        $original=(string)($file['name']??'');if(!preg_match('/\.xlsx$/i',$original))throw new RuntimeException('صيغة الملف غير مدعومة. استخدم Excel XLSX فقط.');
        $finfo=new finfo(FILEINFO_MIME_TYPE);$mime=(string)$finfo->file($tmp);$allowedMimes=['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip','application/octet-stream'];if(!in_array($mime,$allowedMimes,true))throw new RuntimeException('الملف المرفوع لا يبدو كملف XLSX صالح.');
        $mode=in_array((string)($_POST['import_mode']??'upsert'),['upsert','insert'],true)?(string)$_POST['import_mode']:'upsert';$createCategories=isset($_POST['create_categories']);$createAddons=isset($_POST['create_addons']);
        $safeTmp=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ordarat_import_'.bin2hex(random_bytes(10)).'.xlsx';if(!@copy($tmp,$safeTmp))throw new RuntimeException('تعذر تجهيز ملف Excel للقراءة على الخادم.');
        try{$result=ordarat_import_items_from_xlsx($safeTmp,$createCategories,$createAddons,$mode);}finally{@unlink($safeTmp);}
        $parts=['تم استيراد الشيت بنجاح.','الصفوف: '.$result['rows'],'جديد: '.$result['inserted'],'محدث: '.$result['updated']];if($result['createdCategories'])$parts[]='أقسام جديدة: '.$result['createdCategories'];if($result['createdAddons'])$parts[]='إضافات جديدة: '.$result['createdAddons'];if(!empty($result['sheets']))$parts[]='الأوراق المقروءة: '.implode('، ',$result['sheets']);admin_redirect('menu',implode(' • ',$parts));
    }

    if ($action === 'preview_menu_pdf') {
        if (!isset($_FILES['menu_pdf']) || !is_array($_FILES['menu_pdf'])) throw new RuntimeException('اختر ملف PDF أولاً.');
        $file=$_FILES['menu_pdf'];$err=(int)($file['error']??UPLOAD_ERR_NO_FILE);
        if($err!==UPLOAD_ERR_OK) throw new RuntimeException('تعذر رفع ملف PDF.');
        $size=(int)($file['size']??0);if($size<=0||$size>25*1024*1024)throw new RuntimeException('حجم ملف PDF يجب ألا يتجاوز 25MB.');
        $name=(string)($file['name']??'');if(!preg_match('/\.pdf$/i',$name))throw new RuntimeException('استخدم ملف PDF فقط.');
        $finfo=new finfo(FILEINFO_MIME_TYPE);$mime=(string)$finfo->file((string)$file['tmp_name']);if($mime!=='application/pdf' && $mime!=='application/octet-stream')throw new RuntimeException('الملف المرفوع ليس PDF صالحاً.');
        $safe=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ordarat_menu_'.bin2hex(random_bytes(10)).'.pdf';
        if(!@copy((string)$file['tmp_name'],$safe))throw new RuntimeException('تعذر تجهيز PDF للقراءة.');
        try{$parsed=ordarat_pdf_import_parse($safe);}finally{@unlink($safe);}
        $items=0;foreach($parsed['categories'] as $c)$items+=count($c['items']);
        if($items===0 && count($parsed['addons'])===0) throw new RuntimeException('لم يتم اكتشاف أصناف أو إضافات واضحة من هذا PDF.');
        $_SESSION['ordarat_pdf_menu_preview']=$parsed;
        admin_redirect('menu','تم تحليل PDF بنجاح: '.$items.' صنف و'.count($parsed['addons']).' إضافة. راجع المعاينة ثم اعتمد الاستيراد.');
    }

    if ($action === 'import_menu_pdf') {
        $parsed=$_SESSION['ordarat_pdf_menu_preview']??null;
        if(!is_array($parsed)) throw new RuntimeException('لا توجد معاينة PDF جاهزة للاستيراد. حلل الملف أولاً.');
        $result=ordarat_pdf_import_to_database($parsed);
        unset($_SESSION['ordarat_pdf_menu_preview']);
        admin_redirect('menu','تم استيراد PDF بنجاح • تصنيفات جديدة: '.$result['createdCategories'].' • أصناف جديدة: '.$result['createdItems'].' • أصناف محدثة: '.$result['updatedItems'].' • إضافات جديدة: '.$result['createdAddons'].' • إضافات محدثة: '.$result['updatedAddons']);
    }

    if ($action === 'clear_pdf_preview') {
        unset($_SESSION['ordarat_pdf_menu_preview']);
        admin_redirect('menu','تم إلغاء معاينة PDF.');
    }

    if ($action === 'bulk_delete_items') {
        $ids=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['ids']??[])),fn($v)=>$v>0)));
        if(!$ids) throw new RuntimeException('لم يتم تحديد أي صنف.');
        $ph=implode(',',array_fill(0,count($ids),'?'));$pdo=db();$pdo->beginTransaction();
        try{$pdo->prepare("DELETE FROM menu_items WHERE id IN ($ph)")->execute($ids);$deleted=(int)$pdo->query('SELECT ROW_COUNT()')->fetchColumn();$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        admin_redirect('menu','تم حذف '.$deleted.' صنف من المنيو.');
    }

    if ($action === 'delete_all_items') {
        $pdo=db();$pdo->beginTransaction();
        try{$pdo->exec('DELETE FROM menu_items');$deleted=(int)$pdo->query('SELECT ROW_COUNT()')->fetchColumn();$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        admin_redirect('menu','تم حذف جميع الأصناف من المنيو ('.$deleted.' صنف).');
    }

    if ($action === 'toggle_item') {
        db()->prepare('UPDATE menu_items SET is_available = 1 - is_available WHERE id=?')->execute([(int)($_POST['id']??0)]);
        admin_redirect('menu', 'تم تحديث حالة توفر الصنف.');
    }

    if ($action === 'delete_item') {
        db()->prepare('DELETE FROM menu_items WHERE id=?')->execute([(int)($_POST['id']??0)]);
        admin_redirect('menu', 'تم حذف الصنف.');
    }

    if ($action === 'upload_item_image') {
        $id=(int)($_POST['id']??0);
        if($id<=0) throw new RuntimeException('رقم الصنف غير صالح.');
        $check=db()->prepare('SELECT id FROM menu_items WHERE id=? LIMIT 1'); $check->execute([$id]);
        if(!$check->fetchColumn()) throw new RuntimeException('الصنف غير موجود.');
        if(empty($_FILES['image_file']['name'])) throw new RuntimeException('اختر صورة أولاً.');
        $image=save_uploaded_image($_FILES['image_file'],'dish');
        if($image==='') throw new RuntimeException('تعذر حفظ الصورة.');
        db()->prepare('UPDATE menu_items SET image_path=?, updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$image,$id]);
        if($isAjaxAction){ header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>true,'id'=>$id,'image_path'=>$image,'message'=>'تم تحديث صورة الصنف بنجاح.'],JSON_UNESCAPED_UNICODE); exit; }
        admin_redirect('menu','تم تحديث صورة الصنف بنجاح.');
    }

    if ($action === 'bulk_save_items') {
        $raw = (string)($_POST['items_json'] ?? '');
        $payload = json_decode($raw, true);
        if (!is_array($payload)) throw new RuntimeException('بيانات التعديلات غير صالحة.');
        if (count($payload) > 100) throw new RuntimeException('يمكن حفظ 100 صنف كحد أقصى في العملية الواحدة.');
        if (!$payload) {
            if ($isAjaxAction) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>true,'saved'=>0,'message'=>'لا توجد تعديلات للحفظ.'], JSON_UNESCAPED_UNICODE); exit; }
            admin_redirect('menu','لا توجد تعديلات للحفظ.','success');
        }
        $pdo=db();
        $pdo->beginTransaction();
        $saved=0;
        try {
            $catCheck=$pdo->prepare('SELECT COUNT(*) FROM categories WHERE id=?');
            $itemCheck=$pdo->prepare('SELECT id FROM menu_items WHERE id=? LIMIT 1');
            $update=$pdo->prepare('UPDATE menu_items SET category_id=?,name=?,description=?,base_price=?,is_available=?,is_popular=?,is_spicy=?,is_new=?,is_slider=?,sort_order=? WHERE id=?');
            $deleteSizes=$pdo->prepare('DELETE FROM menu_sizes WHERE menu_item_id=?');
            $sizeInsert=$pdo->prepare('INSERT INTO menu_sizes (menu_item_id,name,price,sort_order) VALUES (?,?,?,?)');
            $deleteAddons=$pdo->prepare('DELETE FROM menu_item_addons WHERE menu_item_id=?');
            $addonInsert=$pdo->prepare('INSERT IGNORE INTO menu_item_addons (menu_item_id,addon_id) VALUES (?,?)');
            foreach ($payload as $row) {
                if (!is_array($row)) throw new RuntimeException('أحد صفوف التعديل غير صالح.');
                $id=(int)($row['id']??0);
                $name=text_substr(trim((string)($row['name']??'')),0,220);
                $category=trim((string)($row['category_id']??''));
                $desc=text_substr(trim((string)($row['description']??'')),0,5000);
                $price=max(0,(float)($row['base_price']??0));
                $sort=(int)($row['sort_order']??0);
                if($id<=0||$name===''||$category==='') throw new RuntimeException('يوجد صنف بدون اسم أو تصنيف.');
                $itemCheck->execute([$id]); if(!$itemCheck->fetchColumn()) throw new RuntimeException('الصنف رقم '.$id.' غير موجود.');
                $catCheck->execute([$category]); if(!(int)$catCheck->fetchColumn()) throw new RuntimeException('التصنيف المحدد للصنف «'.$name.'» غير صالح.');
                $flags=[!empty($row['is_available'])?1:0,!empty($row['is_popular'])?1:0,!empty($row['is_spicy'])?1:0,!empty($row['is_new'])?1:0,!empty($row['is_slider'])?1:0];
                $update->execute([$category,$name,$desc,$price,...$flags,$sort,$id]);

                $deleteSizes->execute([$id]);
                $sizeLines=(string)($row['size_lines']??'');
                $order=10;
                foreach(preg_split('/\r?\n/',trim($sizeLines)) ?: [] as $line){
                    $line=trim($line); if($line==='') continue;
                    $parts=array_map('trim',explode('|',$line,2));
                    if(count($parts)!==2||$parts[0]==='') throw new RuntimeException('صيغة الأحجام للصنف «'.$name.'» غير صحيحة. استخدم الاسم|السعر في كل سطر.');
                    if(!is_numeric(str_replace(',','.',$parts[1]))) throw new RuntimeException('سعر حجم غير صالح في الصنف «'.$name.'».');
                    $sizeInsert->execute([$id,text_substr($parts[0],0,160),max(0,(float)str_replace(',','.',$parts[1])),$order]); $order+=10;
                }

                $deleteAddons->execute([$id]);
                $addonIds=array_values(array_unique(array_filter(array_map('intval',(array)($row['addon_ids']??[])),fn($v)=>$v>0)));
                if($addonIds){
                    $validPh=implode(',',array_fill(0,count($addonIds),'?'));
                    $validStmt=$pdo->prepare("SELECT id FROM addons WHERE is_active=1 AND id IN ($validPh)");
                    $validStmt->execute($addonIds); $valid=array_map('intval',$validStmt->fetchAll(PDO::FETCH_COLUMN));
                    foreach($valid as $addonId) $addonInsert->execute([$id,$addonId]);
                }
                $saved++;
            }
            $pdo->commit();
        } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        if($isAjaxAction){header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true,'saved'=>$saved,'message'=>'تم حفظ '.$saved.' صنف بنجاح.'],JSON_UNESCAPED_UNICODE);exit;}
        admin_redirect('menu','تم حفظ '.$saved.' صنف بنجاح.');
    }

    if ($action === 'save_item') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $category = trim((string)($_POST['category_id'] ?? ''));
        $price = max(0, (float)($_POST['base_price'] ?? 0));
        if ($name === '' || $category === '') throw new RuntimeException('اسم الصنف والقسم مطلوبان.');
        $check = db()->prepare('SELECT COUNT(*) FROM categories WHERE id=?'); $check->execute([$category]);
        if (!(int)$check->fetchColumn()) throw new RuntimeException('القسم المحدد غير صالح.');

        $image = trim((string)($_POST['image_url'] ?? ''));
        if ($id > 0 && $image === '') {
            $st=db()->prepare('SELECT image_path FROM menu_items WHERE id=?');$st->execute([$id]);$image=(string)($st->fetchColumn() ?: '');
        }
        if (!empty($_FILES['image_file']['name'])) {
            $uploaded = save_uploaded_image($_FILES['image_file'], 'dish');
            if ($uploaded !== '') $image = $uploaded;
        }

        $flags = [isset($_POST['is_available'])?1:0,isset($_POST['is_popular'])?1:0,isset($_POST['is_spicy'])?1:0,isset($_POST['is_new'])?1:0,isset($_POST['is_slider'])?1:0];
        $pdo=db(); $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $pdo->prepare('UPDATE menu_items SET category_id=?,name=?,description=?,base_price=?,image_path=?,is_available=?,is_popular=?,is_spicy=?,is_new=?,is_slider=? WHERE id=?')
                    ->execute([$category,$name,$desc,$price,$image,...$flags,$id]);
            } else {
                $pdo->prepare('INSERT INTO menu_items (category_id,name,description,base_price,image_path,is_available,is_popular,is_spicy,is_new,is_slider,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,100)')
                    ->execute([$category,$name,$desc,$price,$image,...$flags]);
                $id=(int)$pdo->lastInsertId();
            }
            $pdo->prepare('DELETE FROM menu_sizes WHERE menu_item_id=?')->execute([$id]);
            $sizeStmt=$pdo->prepare('INSERT INTO menu_sizes (menu_item_id,name,price,sort_order) VALUES (?,?,?,?)');
            $lines=preg_split('/\r?\n/', trim((string)($_POST['size_lines']??''))) ?: [];
            $order=10;
            foreach($lines as $line){
                $line=trim($line); if($line==='')continue; $parts=array_map('trim',explode('|',$line,2));
                if(count($parts)!==2||$parts[0]==='')continue; $sizeStmt->execute([$id,$parts[0],max(0,(float)$parts[1]),$order]);$order+=10;
            }
            $pdo->prepare('DELETE FROM menu_item_addons WHERE menu_item_id=?')->execute([$id]);
            $link=$pdo->prepare('INSERT IGNORE INTO menu_item_addons (menu_item_id,addon_id) VALUES (?,?)');
            foreach((array)($_POST['addon_ids']??[]) as $addonId){$addonId=(int)$addonId;if($addonId>0)$link->execute([$id,$addonId]);}
            $pdo->commit();
        } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        admin_redirect('menu', 'تم حفظ الصنف بنجاح.');
    }

    if ($action === 'create_internal_order') {
        $cartJson=(string)($_POST['cart_json']??'');$cart=json_decode($cartJson,true);
        if(!is_array($cart)) throw new RuntimeException('بيانات سلة الطلب غير صالحة.');
        $payload=[
            'branch_id'=>(int)($_POST['branch_id']??0),'customer_name'=>(string)($_POST['customer_name']??''),'customer_phone'=>(string)($_POST['customer_phone']??''),'customer_email'=>(string)($_POST['customer_email']??''),'customer_address'=>(string)($_POST['customer_address']??''),'building_floor'=>(string)($_POST['building_floor']??''),'customer_notes'=>(string)($_POST['customer_notes']??''),'latitude'=>(string)($_POST['latitude']??''),'longitude'=>(string)($_POST['longitude']??''),'zone_id'=>(int)($_POST['zone_id']??0),'order_type'=>(string)($_POST['order_type']??'delivery'),'payment_method'=>(string)($_POST['payment_method']??'cash'),'status'=>(string)($_POST['status']??'pending'),'coupon_code'=>(string)($_POST['coupon_code']??''),'cart'=>$cart,
        ];
        $created=admin_create_internal_order($payload);
        $_SESSION['internal_order_last']=$created['order_id'];
        $_SESSION['internal_order_whatsapp']=(string)($created['whatsapp_url']??'');
        $message='تم إنشاء الطلب #'.$created['order_number'].' بنجاح.';
        admin_redirect('orders',$message);
    }

    if ($action === 'update_order_status') {
        $id=(int)($_POST['id']??0);$status=(string)($_POST['status']??'pending');
        if(!admin_branch_scope_all()){ $st=db()->prepare('SELECT branch_id FROM orders WHERE id=?');$st->execute([$id]);$bid=(int)$st->fetchColumn();$ids=admin_allowed_branch_ids();if(!$bid || !in_array($bid,$ids,true)) throw new RuntimeException('ليس لديك صلاحية لتعديل هذا الطلب.'); }
        if(!in_array($status,['pending','preparing','delivering','completed','cancelled'],true))throw new RuntimeException('حالة الطلب غير صالحة.');
        db()->prepare('UPDATE orders SET status=? WHERE id=?')->execute([$status,$id]);
        admin_redirect('orders', 'تم تحديث حالة الطلب.');
    }

    if ($action === 'change_password') {
        $current=(string)($_POST['current_password']??'');$new=(string)($_POST['new_password']??'');
        $stmt=db()->prepare('SELECT password_hash FROM admins WHERE id=?');$stmt->execute([(int)$_SESSION['admin_id']]);$hash=(string)$stmt->fetchColumn();
        if(!$hash||!password_verify($current,$hash))throw new RuntimeException('كلمة المرور الحالية غير صحيحة.');
        if(strlen($new)<8)throw new RuntimeException('كلمة المرور الجديدة يجب أن تكون 8 أحرف على الأقل.');
        db()->prepare('UPDATE admins SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),(int)$_SESSION['admin_id']]);
        admin_redirect('settings', 'تم تغيير كلمة مرور المدير.');
    }

    if ($action === 'reset_demo') {
        $pdo=db();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach(['order_item_addons','order_items','orders','menu_item_addons','menu_sizes','menu_items','addons','coupons','categories','branches','restaurant_settings'] as $t){$pdo->exec("TRUNCATE TABLE `$t`");}
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        require_once __DIR__ . '/../lib/seed.php';
        ordarat_seed($pdo, 'Ordarat Restaurant');
        admin_redirect('overview', 'تمت إعادة البيانات الافتراضية.');
    }

    throw new RuntimeException('الإجراء غير معروف.');
} catch (Throwable $e) {
    if ($isAjaxAction) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false,'message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    admin_redirect($tab, $e->getMessage(), 'error');
}
