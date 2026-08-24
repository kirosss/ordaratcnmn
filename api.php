<?php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
ordarat_require_installed(true);

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

try {
    if ($action === 'customer_me') {
        $customer=customer_current();
        if(!$customer) json_response(['ok'=>true,'authenticated'=>false]);
        $customer['addresses']=customer_addresses((int)$customer['id']);
        json_response(['ok'=>true,'authenticated'=>true,'customer'=>$customer,'orders'=>customer_orders((int)$customer['id'],20),'coupons'=>customer_active_coupons()]);
    }

    if ($action === 'customer_order_details') {
        $customer=customer_current();
        if(!$customer) json_response(['ok'=>false,'message'=>'يجب تسجيل الدخول أولاً.'],401);
        $orderId=(int)($_GET['order_id']??0);
        if($orderId<=0) json_response(['ok'=>false,'message'=>'الطلب غير صالح.'],422);
        $st=db()->prepare('SELECT id FROM orders WHERE id=? AND customer_id=? LIMIT 1');
        $st->execute([$orderId,(int)$customer['id']]);
        if(!$st->fetchColumn()) json_response(['ok'=>false,'message'=>'هذا الطلب غير مرتبط بحسابك.'],403);
        $order=order_with_items($orderId);
        if(!$order) json_response(['ok'=>false,'message'=>'تعذر العثور على الطلب.'],404);
        json_response(['ok'=>true,'order'=>$order,'status_label'=>order_status_label((string)$order['status']),'status_class'=>order_status_class((string)$order['status'])]);
    }

    if ($action === 'customer_wawp_signin') {
        if(!rate_limit('customer_wawp_signin',20,300)) json_response(['ok'=>false,'message'=>'محاولات تسجيل كثيرة. حاول لاحقًا.'],429);
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true);
        $phone=normalize_phone((string)($data['phone']??''));
        if(strlen($phone)<8||strlen($phone)>15) json_response(['ok'=>false,'message'=>'رقم الهاتف غير صالح.'],422);
        $verified=customer_verify_wawp_otp($phone,(string)($data['code']??''));
        if(($verified['code']??'')!=='success') json_response(['ok'=>false,'message'=>'تعذر التحقق من رمز WhatsApp.'],422);
        $customer=customer_upsert_wawp($phone,(string)($data['name']??''),(string)($data['email']??''));
        if(!(int)$customer['is_active']) json_response(['ok'=>false,'message'=>'حساب العميل غير نشط.'],403);
        customer_establish_session((int)$customer['id']);
        $customer=customer_current(); $customer['addresses']=customer_addresses((int)$customer['id']);
        json_response(['ok'=>true,'authenticated'=>true,'customer'=>$customer,'orders'=>customer_orders((int)$customer['id'],20),'coupons'=>customer_active_coupons()]);
    }

    if ($action === 'customer_request_otp') {
        if(!rate_limit('customer_otp_request',3,60)) json_response(['ok'=>false,'message'=>'يرجى الانتظار قليلًا قبل طلب رمز جديد.'],429);
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true);
        $phone=normalize_phone((string)($data['phone']??''));
        if(strlen($phone)<8||strlen($phone)>15) json_response(['ok'=>false,'message'=>'أدخل رقم هاتف صحيح.'],422);
        ordarat_ensure_customer_schema();
        // New customers are created only after the WhatsApp OTP is successfully verified.
        // This keeps the login form phone-only and lets us collect the name after OTP.
        $existingCustomer=customer_by_phone($phone);
        $isNewCustomer=!$existingCustomer;
        // Wawp generates and stores the OTP server-side; Ordarat only records a short-lived request marker.
        db()->prepare("UPDATE customer_otps SET consumed_at=NOW() WHERE phone=? AND purpose='login' AND consumed_at IS NULL")->execute([$phone]);
        db()->prepare("INSERT INTO customer_otps (phone,purpose,code_hash,expires_at,request_ip) VALUES (?,?,?,?,?)")->execute([$phone,'login','wawp',date('Y-m-d H:i:s',time()+300),client_ip()]);
        if(!customer_send_otp($phone,'','login')) {
            db()->prepare("DELETE FROM customer_otps WHERE phone=? AND purpose='login' AND consumed_at IS NULL")->execute([$phone]);
            json_response(['ok'=>false,'message'=>'تعذر إرسال رمز التحقق عبر WhatsApp. تأكد من إعدادات Wawp واتصال الـInstance.'],503);
        }
        json_response(['ok'=>true,'message'=>'تم إرسال رمز التحقق إلى WhatsApp.','expires_in'=>300,'channel'=>'whatsapp','is_new'=>$isNewCustomer]);
    }

    if ($action === 'customer_verify_otp') {
        if(!rate_limit('customer_otp_verify',10,300)) json_response(['ok'=>false,'message'=>'محاولات تحقق كثيرة. حاول لاحقًا.'],429);
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true);
        $phone=normalize_phone((string)($data['phone']??'')); $code=trim((string)($data['code']??''));
        $existingCustomer=customer_by_phone($phone);
        $isNewCustomer=!$existingCustomer;
        $name=text_substr(trim((string)($data['name']??'')),0,190);
        if(strlen($phone)<8||strlen($phone)>15||!preg_match('/^\d{6}$/',$code)) json_response(['ok'=>false,'message'=>'رقم الهاتف أو رمز التحقق غير صحيح.'],422);
        if($isNewCustomer && text_len($name)<2) json_response(['ok'=>false,'message'=>'بعد التحقق، أدخل اسم العميل لإكمال إنشاء الحساب.'],422);
        $st=db()->prepare("SELECT * FROM customer_otps WHERE phone=? AND purpose='login' AND consumed_at IS NULL AND expires_at>NOW() ORDER BY id DESC LIMIT 1"); $st->execute([$phone]); $otp=$st->fetch();
        if(!$otp) json_response(['ok'=>false,'message'=>'انتهت صلاحية جلسة التحقق. اطلب رمزًا جديدًا.'],422);
        if((string)$otp['code_hash']!=='wawp') json_response(['ok'=>false,'message'=>'جلسة التحقق غير صالحة. اطلب رمزًا جديدًا.'],422);
        try {
            customer_verify_wawp_otp($phone,$code);
            $pdo=db(); $pdo->beginTransaction(); try {
                $pdo->prepare('UPDATE customer_otps SET consumed_at=NOW() WHERE id=?')->execute([(int)$otp['id']]);
                $customer=customer_upsert_wawp($phone,$name,'');
                $pdo->prepare('UPDATE customers SET is_verified=1,last_login_at=NOW() WHERE id=?')->execute([(int)$customer['id']]);
                $pdo->commit();
            } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        } catch(Throwable $e){
            $msg=$e->getMessage();
            if(str_contains($msg,'429')||stripos($msg,'rate limit')!==false) json_response(['ok'=>false,'message'=>'تم تجاوز محاولات التحقق مؤقتًا من Wawp. انتظر قليلًا ثم حاول مرة أخرى.'],429);
            json_response(['ok'=>false,'message'=>$msg!==''?$msg:'رمز التحقق غير صحيح.'],422);
        }
        customer_establish_session((int)$customer['id']);
        $customer=customer_current(); $customer['addresses']=customer_addresses((int)$customer['id']);
        json_response(['ok'=>true,'authenticated'=>true,'customer'=>$customer,'orders'=>customer_orders((int)$customer['id'],20),'coupons'=>customer_active_coupons()]);
    }

    if ($action === 'save_push_subscription') {
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true); $customer=customer_current(); if(!$customer) json_response(['ok'=>false,'message'=>'يجب تسجيل الدخول أولاً.'],401);
        $ps=push_settings(); if(!$ps['push_enabled']||$ps['push_vapid_public']==='') json_response(['ok'=>false,'message'=>'إشعارات العملاء غير مفعلة حاليًا.'],503);
        $sub=$data['subscription']??null; if(!is_array($sub)) json_response(['ok'=>false,'message'=>'بيانات الاشتراك غير صالحة.'],422);
        push_save_subscription((int)$customer['id'],$sub); json_response(['ok'=>true,'message'=>'تم تفعيل الإشعارات على هذا الجهاز.']);
    }

    if ($action === 'remove_push_subscription') {
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true); $customer=customer_current(); if(!$customer) json_response(['ok'=>false,'message'=>'يجب تسجيل الدخول أولاً.'],401);
        $endpoint=trim((string)($data['endpoint']??'')); if($endpoint==='') json_response(['ok'=>false,'message'=>'الاشتراك غير صالح.'],422); push_deactivate_subscription($endpoint); json_response(['ok'=>true]);
    }

    if ($action === 'customer_logout') {
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true); customer_clear_remember(); json_response(['ok'=>true]);
    }

    if ($action === 'customer_save_profile') {
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true); $customer=customer_current(); if(!$customer) json_response(['ok'=>false,'message'=>'يجب تسجيل الدخول أولاً.'],401);
        $name=text_substr(trim((string)($data['name']??'')),0,190); $email=text_substr(trim((string)($data['email']??'')),0,190); if(text_len($name)<2) json_response(['ok'=>false,'message'=>'أدخل الاسم بشكل صحيح.'],422); if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)) json_response(['ok'=>false,'message'=>'البريد الإلكتروني غير صالح.'],422);
        db()->prepare('UPDATE customers SET name=?,email=? WHERE id=?')->execute([$name,$email!==''?$email:null,(int)$customer['id']]); json_response(['ok'=>true,'customer'=>customer_current()]);
    }

    if ($action === 'customer_save_address') {
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true); $customer=customer_current(); if(!$customer) json_response(['ok'=>false,'message'=>'يجب تسجيل الدخول أولاً.'],401);
        $id=(int)($data['id']??0); $label=text_substr(trim((string)($data['label']??'المنزل')),0,80); $address=text_substr(trim((string)($data['address']??'')),0,600); $floor=text_substr(trim((string)($data['building_floor']??'')),0,190); $notes=text_substr(trim((string)($data['notes']??'')),0,1000); $branchId=(int)($data['branch_id']??0); $zoneId=(int)($data['zone_id']??0); $lat=isset($data['latitude'])&&$data['latitude']!==''&&$data['latitude']!==null?(float)$data['latitude']:null; $lng=isset($data['longitude'])&&$data['longitude']!==''&&$data['longitude']!==null?(float)$data['longitude']:null;
        if(text_len($address)<5) json_response(['ok'=>false,'message'=>'أدخل العنوان بالتفصيل.'],422);
        $zone=null; if($branchId>0&&$zoneId>0){$zone=branch_zone_by_id($branchId,$zoneId,true); if(!$zone) json_response(['ok'=>false,'message'=>'المنطقة غير صالحة لهذا الفرع.'],422);} elseif($branchId>0&&$lat!==null&&$lng!==null){$zone=branch_zone_for_point($branchId,$lat,$lng,true); $zoneId=$zone?(int)$zone['id']:null;} else {$branchId=$branchId>0?$branchId:null;$zoneId=null;}
        $default=!empty($data['is_default']); $pdo=db(); $pdo->beginTransaction(); try{if($default)$pdo->prepare('UPDATE customer_addresses SET is_default=0 WHERE customer_id=?')->execute([(int)$customer['id']]); if($id>0){$check=$pdo->prepare('SELECT id FROM customer_addresses WHERE id=? AND customer_id=?');$check->execute([$id,(int)$customer['id']]);if(!$check->fetch())throw new RuntimeException('العنوان غير موجود.');$pdo->prepare('UPDATE customer_addresses SET label=?,address=?,building_floor=?,notes=?,branch_id=?,zone_id=?,zone_district=?,zone_name=?,latitude=?,longitude=?,is_default=? WHERE id=? AND customer_id=?')->execute([$label,$address,$floor,$notes,$branchId,$zoneId,$zone['district']??'',$zone['sub_district']??'',$lat,$lng,$default?1:0,$id,(int)$customer['id']]);}else{$pdo->prepare('INSERT INTO customer_addresses (customer_id,label,address,building_floor,notes,branch_id,zone_id,zone_district,zone_name,latitude,longitude,is_default) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([(int)$customer['id'],$label,$address,$floor,$notes,$branchId,$zoneId,$zone['district']??'',$zone['sub_district']??'',$lat,$lng,$default?1:0]);} $count=(int)$pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id='.(int)$customer['id'])->fetchColumn(); if($count===1)$pdo->exec('UPDATE customer_addresses SET is_default=1 WHERE customer_id='.(int)$customer['id']); $pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        json_response(['ok'=>true,'addresses'=>customer_addresses((int)$customer['id'])]);
    }

    if ($action === 'customer_delete_address') {
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true); $customer=customer_current(); if(!$customer) json_response(['ok'=>false,'message'=>'يجب تسجيل الدخول أولاً.'],401); $id=(int)($data['id']??0); if($id<=0) json_response(['ok'=>false,'message'=>'العنوان غير صالح.'],422); db()->prepare('DELETE FROM customer_addresses WHERE id=? AND customer_id=?')->execute([$id,(int)$customer['id']]); json_response(['ok'=>true,'addresses'=>customer_addresses((int)$customer['id'])]);
    }

    if ($action === 'track') {
        if (!rate_limit('track', 12, 60)) json_response(['ok' => false, 'message' => 'محاولات بحث كثيرة. انتظر دقيقة ثم حاول مرة أخرى.'], 429);
        $phone = trim((string)($_GET['phone'] ?? $_GET['q'] ?? ''));
        if ($phone === '') json_response(['ok' => false, 'message' => 'أدخل رقم الهاتف المرتبط بالطلب.'], 422);
        $order = find_latest_order_for_tracking_phone($phone);
        if (!$order) json_response(['ok' => false, 'message' => 'لم يتم العثور على طلب مرتبط بهذا الرقم.'], 404);
        $cfg = settings();
        json_response([
            'ok' => true,
            'order' => $order,
            'status_label' => order_status_label($order['status']),
            'whatsapp_url' => whatsapp_order_url($order, $cfg),
        ]);
    }

    if ($action === 'apply_coupon') {
        $data = json_body();
        require_csrf_or_fail($data['csrf'] ?? null, true);
        $code = strtoupper(trim((string)($data['code'] ?? '')));
        if (!rate_limit('coupon', 20, 60)) json_response(['ok' => false, 'message' => 'محاولات كثيرة. انتظر دقيقة ثم حاول مرة أخرى.'], 429);
        $subtotal = max(0, min(1000000, (float)($data['subtotal'] ?? 0)));
        $currentCustomer = customer_current();
        $customerPhone = $currentCustomer ? (string)$currentCustomer['phone'] : trim((string)($data['phone'] ?? ''));
        $customerId = $currentCustomer ? (int)$currentCustomer['id'] : 0;
        if ($code === '') json_response(['ok' => false, 'message' => 'أدخل كود الخصم.'], 422);
        $stmt = db()->prepare('SELECT * FROM coupons WHERE code = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$code]);
        $coupon = $stmt->fetch();
        if (!$coupon) json_response(['ok' => false, 'message' => 'كوبون الخصم غير صحيح أو غير نشط.'], 404);
        if (!empty($coupon['expires_at']) && strtotime((string)$coupon['expires_at']) <= time()) {
            json_response(['ok' => false, 'message' => 'انتهت صلاحية هذا الكوبون.'], 422);
        }
        $usageLimit = (int)($coupon['usage_limit'] ?? 0);
        $usageCount = (int)($coupon['usage_count'] ?? 0);
        if ($usageLimit > 0 && $usageCount >= $usageLimit) {
            json_response(['ok' => false, 'message' => 'تم الوصول إلى الحد الأقصى لاستخدام هذا الكوبون.'], 422);
        }
        if (!empty($coupon['first_order_only'])) {
            if ($customerPhone === '') json_response(['ok' => false, 'message' => 'أدخل رقم الهاتف أولًا لاستخدام هذا الكوبون.'], 422);
            $stFirst = $customerId>0 ? db()->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status <> 'cancelled'") : db()->prepare("SELECT COUNT(*) FROM orders WHERE customer_phone = ? AND status <> 'cancelled'");
            $stFirst->execute([$customerId>0?$customerId:$customerPhone]);
            if ((int)$stFirst->fetchColumn() > 0) json_response(['ok' => false, 'message' => 'هذا الكوبون متاح لأول طلب فقط.'], 422);
        }
        if ($subtotal < (float)$coupon['min_order_amount']) {
            json_response(['ok' => false, 'message' => 'الحد الأدنى لاستخدام الكوبون هو ' . money($coupon['min_order_amount']) . ' ج.م.'], 422);
        }
        $percent = (float)$coupon['discount_percent'];
        if ($percent < 0 || $percent > 100) json_response(['ok' => false, 'message' => 'نسبة خصم الكوبون غير صالحة.'], 422);
        $discount = min($subtotal, round($subtotal * ($percent / 100), 2));
        json_response([
            'ok' => true,
            'coupon' => [
                'code' => $coupon['code'],
                'discount_percent' => (float)$coupon['discount_percent'],
                'min_order_amount' => (float)$coupon['min_order_amount'],
            ],
            'discount' => $discount,
            'message' => 'تم تطبيق خصم ' . money($coupon['discount_percent']) . '% بنجاح.',
        ]);
    }

    if ($action === 'branches') {
        $rows = array_values(array_filter(branches(true), fn($b) => $b['accepting_orders']));
        json_response(['ok'=>true,'branches'=>$rows]);
    }

    if ($action === 'branch_zones') {
        $branchId=(int)($_GET['branch_id']??0); if($branchId<=0) json_response(['ok'=>false,'message'=>'الفرع غير صالح.'],422);
        $branch=branch_by_id($branchId,true); if(!$branch||!$branch['accepting_orders']) json_response(['ok'=>false,'message'=>'الفرع غير متاح حالياً.'],409);
        $zones=branch_delivery_zones($branchId,true); json_response(['ok'=>true,'branch_id'=>$branchId,'has_zones'=>!empty($zones),'zones'=>$zones,'fallback_fee'=>(float)$branch['delivery_fee']]);
    }

    if ($action === 'branch_zone_by_point') {
        $branchId=(int)($_GET['branch_id']??0); $lat=(float)($_GET['latitude']??0); $lng=(float)($_GET['longitude']??0);
        if($branchId<=0 || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) json_response(['ok'=>false,'message'=>'إحداثيات الموقع غير صالحة.'],422);
        $branch=branch_by_id($branchId,true); if(!$branch) json_response(['ok'=>false,'message'=>'الفرع غير متاح.'],404);
        $zone=branch_zone_for_point($branchId,$lat,$lng,true);
        json_response(['ok'=>true,'found'=>(bool)$zone,'zone'=>$zone,'fallback_fee'=>(float)$branch['delivery_fee']]);
    }

    if ($action === 'geidea_callback') {
        // Public server-to-server webhook: no CSRF because Geidea calls this endpoint directly.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok'=>false,'message'=>'Method not allowed.'],405);
        $payload = json_body();
        if (!$payload) { $raw=file_get_contents('php://input'); $payload=json_decode((string)$raw,true); }
        if (!is_array($payload)) json_response(['ok'=>false,'message'=>'Invalid callback payload.'],400);
        try { $result=geidea_process_callback($payload); json_response($result,200); }
        catch(Throwable $e){ error_log('Ordarat Geidea callback error: '.$e->getMessage()); json_response(['ok'=>false,'message'=>'Callback rejected.'],400); }
    }

    if ($action === 'geidea_create_session') {
        if (!rate_limit('geidea_create_session', 12, 60)) json_response(['ok'=>false,'message'=>'تم تجاوز عدد محاولات الدفع.'],429);
        $data=json_body(); require_csrf_or_fail($data['csrf']??null,true);
        $orderId=(int)($data['order_id']??0); if($orderId<=0) json_response(['ok'=>false,'message'=>'رقم الطلب غير صالح.'],422);
        $order=order_with_items($orderId); if(!$order) json_response(['ok'=>false,'message'=>'الطلب غير موجود.'],404);
        $customer=customer_current(); if(!$customer || (string)$customer['phone']!==(string)$order['customer_phone']) json_response(['ok'=>false,'message'=>'غير مصرح لك بهذا الطلب.'],403);
        try { json_response(['ok'=>true]+geidea_create_session_for_order($orderId),200); }
        catch(Throwable $e){ error_log('Ordarat Geidea session error: '.$e->getMessage()); json_response(['ok'=>false,'message'=>$e->getMessage()],502); }
    }

    if ($action === 'place_order') {
        if (!rate_limit('place_order', 10, 60)) json_response(['ok' => false, 'message' => 'تم تجاوز عدد محاولات الطلب. انتظر دقيقة ثم حاول مرة أخرى.'], 429);
        $data = json_body();
        require_csrf_or_fail($data['csrf'] ?? null, true);
        $cfg = settings();
        $branchId = (int)($data['branch_id'] ?? 0);
        $branch = branch_by_id($branchId, true);
        if (!$branch || !$branch['accepting_orders']) json_response(['ok'=>false,'message'=>'الفرع المختار غير متاح لاستقبال الطلبات حالياً.'],409);
        $zoneId=(int)($data['zone_id']??0); $zone=null; $branchZones=branch_delivery_zones($branchId,true);
        if (!$cfg['is_open'] || !$cfg['accepting_orders']) {
            json_response(['ok' => false, 'message' => $cfg['closing_message'] ?: 'المطعم لا يستقبل طلبات حالياً.'], 409);
        }

        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $name = text_substr(trim((string)($customer['name'] ?? '')), 0, 100);
        $phone = normalize_phone((string)($customer['phone'] ?? ''));
        $sessionCustomer = customer_current();
        if($sessionCustomer && $phone !== (string)$sessionCustomer['phone']) json_response(['ok'=>false,'message'=>'رقم الهاتف لا يطابق حساب العميل الحالي.'],409);
        $address = text_substr(trim((string)($customer['address'] ?? '')), 0, 600);
        $floor = text_substr(trim((string)($customer['building_floor'] ?? '')), 0, 190);
        $notes = text_substr(trim((string)($customer['notes'] ?? '')), 0, 2000);
        $latitude = isset($customer['latitude']) && $customer['latitude'] !== '' && $customer['latitude'] !== null ? (float)$customer['latitude'] : null;
        $longitude = isset($customer['longitude']) && $customer['longitude'] !== '' && $customer['longitude'] !== null ? (float)$customer['longitude'] : null;
        $orderType = (string)($data['order_type'] ?? 'delivery');
        $paymentMethod = (string)($data['payment_method'] ?? 'cash');
        if (!in_array($orderType, ['delivery','pickup','dinein'], true)) $orderType = 'delivery';
        if (!in_array($paymentMethod, ['cash','vodafone_cash','card'], true)) $paymentMethod = 'cash';
        if ($orderType === 'delivery' && $branchZones) {
            if ($zoneId<=0 && $latitude!==null && $longitude!==null) { $autoZone=branch_zone_for_point($branchId,$latitude,$longitude,true); if($autoZone){$zone=$autoZone;$zoneId=(int)$autoZone['id'];} }
            if ($zoneId<=0) json_response(['ok'=>false,'message'=>'حدد موقعك على الخريطة أو اختر منطقة التوصيل أولاً.'],422);
            if (!$zone) { $zone=branch_zone_by_id($branchId,$zoneId,true); if(!$zone) json_response(['ok'=>false,'message'=>'منطقة التوصيل المختارة غير متاحة لهذا الفرع.'],422); }
        } else { $zoneId=0; $zone=null; }

        if (text_len($name) < 2) json_response(['ok' => false, 'message' => 'أدخل اسم العميل بشكل صحيح.'], 422);
        $digits = $phone;
        if (strlen($digits) < 8 || strlen($digits) > 15) json_response(['ok' => false, 'message' => 'أدخل رقم هاتف صحيح.'], 422);
        if ($orderType === 'delivery' && text_len($address) < 5) json_response(['ok' => false, 'message' => 'أدخل عنوان التوصيل بالتفصيل.'], 422);

        $rawCart = is_array($data['cart'] ?? null) ? $data['cart'] : [];
        if (!$rawCart) json_response(['ok' => false, 'message' => 'السلة فارغة.'], 422);
        if (count($rawCart) > 60) json_response(['ok' => false, 'message' => 'عدد أصناف الطلب أكبر من المسموح.'], 422);

        $normalizedItems = [];
        $subtotal = 0.0;
        foreach ($rawCart as $raw) {
            if (!is_array($raw)) continue;
            $itemId = (int)($raw['item_id'] ?? 0);
            $quantity = max(1, min(99, (int)($raw['quantity'] ?? 1)));
            $itemNotes = text_substr(trim((string)($raw['notes'] ?? '')), 0, 1000);

            $stmt = db()->prepare('SELECT m.id, m.name, m.base_price, m.is_available
                FROM menu_items m JOIN categories c ON c.id = m.category_id
                WHERE m.id = ? AND c.is_active = 1 LIMIT 1');
            $stmt->execute([$itemId]);
            $item = $stmt->fetch();
            if (!$item || !(bool)$item['is_available']) {
                json_response(['ok' => false, 'message' => 'أحد الأصناف لم يعد متاحاً. حدّث الصفحة وحاول مرة أخرى.'], 409);
            }

            $unitPrice = (float)$item['base_price'];
            $sizeName = null;
            $sizeId = isset($raw['size_id']) && $raw['size_id'] !== '' ? (int)$raw['size_id'] : 0;
            $sizeCountStmt = db()->prepare('SELECT COUNT(*) FROM menu_sizes WHERE menu_item_id = ?');
            $sizeCountStmt->execute([$itemId]);
            $hasSizes = (int)$sizeCountStmt->fetchColumn() > 0;
            if ($hasSizes && $sizeId <= 0) {
                json_response(['ok' => false, 'message' => 'يجب اختيار حجم صالح لأحد الأصناف.'], 422);
            }
            if ($sizeId > 0) {
                $stmt = db()->prepare('SELECT id, name, price FROM menu_sizes WHERE id = ? AND menu_item_id = ? LIMIT 1');
                $stmt->execute([$sizeId, $itemId]);
                $size = $stmt->fetch();
                if (!$size) json_response(['ok' => false, 'message' => 'الحجم المختار غير صالح لأحد الأصناف.'], 422);
                $unitPrice = (float)$size['price'];
                $sizeName = $size['name'];
            }

            $chosenAddons = [];
            $addonIds = array_values(array_unique(array_map('intval', is_array($raw['addon_ids'] ?? null) ? $raw['addon_ids'] : [])));
            if ($addonIds) {
                $ph = implode(',', array_fill(0, count($addonIds), '?'));
                $params = array_merge([$itemId], $addonIds);
                $stmt = db()->prepare("SELECT a.id, a.name, a.price
                    FROM menu_item_addons mia JOIN addons a ON a.id = mia.addon_id
                    WHERE mia.menu_item_id = ? AND a.is_active = 1 AND a.id IN ($ph)");
                $stmt->execute($params);
                $rows = $stmt->fetchAll();
                if (count($rows) !== count($addonIds)) json_response(['ok' => false, 'message' => 'إحدى الإضافات المختارة لم تعد متاحة.'], 409);
                foreach ($rows as $addon) {
                    $price = (float)$addon['price'];
                    $unitPrice += $price;
                    $chosenAddons[] = ['name' => $addon['name'], 'price' => $price];
                }
            }

            $lineTotal = round($unitPrice * $quantity, 2);
            $subtotal += $lineTotal;
            $normalizedItems[] = [
                'menu_item_id' => $itemId,
                'item_name' => $item['name'],
                'size_name' => $sizeName,
                'unit_price' => round($unitPrice, 2),
                'quantity' => $quantity,
                'line_total' => $lineTotal,
                'notes' => $itemNotes,
                'addons' => $chosenAddons,
            ];
        }

        $subtotal = round($subtotal, 2);
        if ($subtotal <= 0) json_response(['ok' => false, 'message' => 'تعذر حساب قيمة الطلب.'], 422);
        if ($subtotal > 1000000) json_response(['ok' => false, 'message' => 'قيمة الطلب غير صالحة.'], 422);
        if ($subtotal < (float)$branch['min_order_amount']) {
            json_response(['ok' => false, 'message' => 'الحد الأدنى للطلب هو ' . money($branch['min_order_amount']) . ' ' . $cfg['currency'] . '.'], 422);
        }

        $couponCode = strtoupper(trim((string)($data['coupon_code'] ?? '')));
        $discount = 0.0;
        $coupon = null;
        if ($couponCode !== '') {
            $stmt = db()->prepare('SELECT * FROM coupons WHERE code = ? AND is_active = 1 LIMIT 1');
            $stmt->execute([$couponCode]);
            $coupon = $stmt->fetch();
            if (!$coupon) json_response(['ok' => false, 'message' => 'كوبون الخصم لم يعد صالحاً.'], 422);
            if (!empty($coupon['expires_at']) && strtotime((string)$coupon['expires_at']) <= time()) json_response(['ok' => false, 'message' => 'انتهت صلاحية هذا الكوبون.'], 422);
            $usageLimit = (int)($coupon['usage_limit'] ?? 0);
            if ($usageLimit > 0 && (int)$coupon['usage_count'] >= $usageLimit) json_response(['ok' => false, 'message' => 'تم الوصول إلى الحد الأقصى لاستخدام هذا الكوبون.'], 422);
            if (!empty($coupon['first_order_only'])) {
                $stFirst = db()->prepare("SELECT COUNT(*) FROM orders WHERE customer_phone = ? AND status <> 'cancelled'");
                $stFirst->execute([$phone]);
                if ((int)$stFirst->fetchColumn() > 0) json_response(['ok' => false, 'message' => 'هذا الكوبون متاح لأول طلب فقط.'], 422);
            }
            if ($subtotal < (float)$coupon['min_order_amount']) json_response(['ok' => false, 'message' => 'الطلب لا يحقق الحد الأدنى للكوبون.'], 422);
            $percent = (float)$coupon['discount_percent'];
            if ($percent < 0 || $percent > 100) json_response(['ok' => false, 'message' => 'نسبة خصم الكوبون غير صالحة.'], 422);
            $discount = min($subtotal, round($subtotal * ($percent / 100), 2));
        }

        $deliveryFee = $orderType === 'delivery' ? (float)($zone['delivery_fee'] ?? $branch['delivery_fee']) : 0.0;
        $total = max(0, round($subtotal - $discount + $deliveryFee, 2));
        $estimate = $orderType === 'delivery' ? (int)preg_replace('/\D+/', '', (string)$branch['estimated_delivery_time']) : 15;
        if ($estimate <= 0) $estimate = $orderType === 'delivery' ? 30 : 15;
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$cfg['order_prefix']) ?: 'OR';
        $orderNumber = $prefix . '-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));

        $pdo = db();
        $customerRecord = $sessionCustomer ?: customer_upsert($phone,$name,'');
        $customerId = (int)$customerRecord['id'];
        if($name!=='') db()->prepare('UPDATE customers SET name=? WHERE id=?')->execute([$name,$customerId]);
        $pdo->beginTransaction();
        try {
            // Revalidate and reserve one coupon use atomically to prevent race conditions.
            if ($couponCode !== '') {
                $lock = $pdo->prepare('SELECT * FROM coupons WHERE code = ? AND is_active = 1 LIMIT 1 FOR UPDATE');
                $lock->execute([$couponCode]);
                $lockedCoupon = $lock->fetch();
                if (!$lockedCoupon) throw new RuntimeException('كوبون الخصم لم يعد صالحاً.');
                if (!empty($lockedCoupon['expires_at']) && strtotime((string)$lockedCoupon['expires_at']) <= time()) throw new RuntimeException('انتهت صلاحية هذا الكوبون.');
                $limit = (int)($lockedCoupon['usage_limit'] ?? 0);
                if ($limit > 0 && (int)$lockedCoupon['usage_count'] >= $limit) throw new RuntimeException('تم الوصول إلى الحد الأقصى لاستخدام هذا الكوبون.');
                if (!empty($lockedCoupon['first_order_only'])) {
                    $stFirst = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status <> 'cancelled'");
                    $stFirst->execute([$customerId]);
                    if ((int)$stFirst->fetchColumn() > 0) throw new RuntimeException('هذا الكوبون متاح لأول طلب فقط.');
                }
                $percent = (float)$lockedCoupon['discount_percent'];
                if ($percent < 0 || $percent > 100) throw new RuntimeException('نسبة خصم الكوبون غير صالحة.');
                if ($subtotal < (float)$lockedCoupon['min_order_amount']) throw new RuntimeException('الطلب لا يحقق الحد الأدنى للكوبون.');
                $discount = min($subtotal, round($subtotal * ($percent / 100), 2));
                $total = max(0, round($subtotal - $discount + $deliveryFee, 2));
            }
            $inserted = false;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $stmt = $pdo->prepare('INSERT INTO orders
                        (order_number, customer_id, branch_id, branch_name, zone_id, zone_district, zone_name, customer_name, customer_phone, customer_address, latitude, longitude, building_floor, customer_notes,
                         order_type, payment_method, status, subtotal, delivery_fee, discount, total, coupon_code, estimated_time_minutes)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([
                        $orderNumber, $customerId, $branch['id'], $branch['name'], $zone ? $zone['id'] : null, $zone['district'] ?? '', $zone['sub_district'] ?? '', $name, $phone, $orderType === 'delivery' ? $address : '', $latitude, $longitude, $floor, $notes,
                        $orderType, $paymentMethod, 'pending', $subtotal, $deliveryFee, $discount, $total, $couponCode ?: null, $estimate,
                    ]);
                    if ($couponCode !== '') {
                        if (!empty($lockedCoupon['first_order_only'])) {
                            try {
                                $pdo->prepare('INSERT INTO coupon_redemptions (coupon_id, customer_id, customer_phone, order_id) VALUES (?,?,?,?)')->execute([(int)$lockedCoupon['id'], $customerId, $phone, (int)$pdo->lastInsertId()]);
                            } catch (PDOException $redemptionError) {
                                if ((string)$redemptionError->getCode() === '23000') {
                                    throw new RuntimeException('هذا الكوبون متاح لأول طلب للعميل فقط.');
                                }
                                throw $redemptionError;
                            }
                        }
                        $pdo->prepare('UPDATE coupons SET usage_count = usage_count + 1 WHERE id = ?')->execute([(int)$lockedCoupon['id']]);
                    }
                    $inserted = true;
                    break;
                } catch (PDOException $insertError) {
                    if ((string)$insertError->getCode() !== '23000' || $attempt === 2) {
                        throw $insertError;
                    }
                    $orderNumber = $prefix . '-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 8));
                }
            }
            if (!$inserted) throw new RuntimeException('تعذر إنشاء رقم طلب فريد.');
            $orderId = (int)$pdo->lastInsertId();
            $stmtItem = $pdo->prepare('INSERT INTO order_items
                (order_id, menu_item_id, item_name, size_name, unit_price, quantity, line_total, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmtAddon = $pdo->prepare('INSERT INTO order_item_addons (order_item_id, addon_name, addon_price) VALUES (?, ?, ?)');
            foreach ($normalizedItems as $item) {
                $stmtItem->execute([$orderId, $item['menu_item_id'], $item['item_name'], $item['size_name'], $item['unit_price'], $item['quantity'], $item['line_total'], $item['notes']]);
                $orderItemId = (int)$pdo->lastInsertId();
                foreach ($item['addons'] as $addon) {
                    $stmtAddon->execute([$orderItemId, $addon['name'], $addon['price']]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $order = order_with_items($orderId);
        $paymentSession = null;
        if ($paymentMethod === 'card') {
            try {
                $paymentSession = geidea_create_session_for_order($orderId);
            } catch (Throwable $paymentError) {
                error_log('Ordarat Geidea session after order creation failed: '.$paymentError->getMessage());
                json_response(['ok'=>false,'message'=>'تم إنشاء الطلب ولكن تعذر بدء بوابة الدفع. يمكنك المحاولة مرة أخرى من حسابك.','order'=>$order,'order_number'=>$order['order_number'],'payment_error'=>true],502);
            }
        }
        json_response([
            'ok' => true,
            'message' => $paymentSession ? 'تم إنشاء الطلب وتجهيز الدفع الإلكتروني.' : 'تم تسجيل طلبك بنجاح.',
            'order' => $order,
            'status_label' => order_status_label('pending'),
            'whatsapp_url' => whatsapp_order_url($order, $cfg),
            'payment' => $paymentSession ? ['provider'=>'geidea','session_id'=>$paymentSession['session_id']] : null,
        ], 201);
    }

    json_response(['ok' => false, 'message' => 'الإجراء المطلوب غير معروف.'], 404);
} catch (Throwable $e) {
    error_log('Ordarat API error: ' . $e->getMessage());
    json_response(['ok' => false, 'message' => 'حدث خطأ داخلي. يرجى المحاولة مرة أخرى.'], 500);
}
