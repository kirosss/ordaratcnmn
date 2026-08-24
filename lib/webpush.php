<?php
declare(strict_types=1);

function webpush_b64url_encode(string $data): string { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }
function webpush_b64url_decode(string $data): string|false {
    $pad = strlen($data) % 4; if ($pad) $data .= str_repeat('=', 4-$pad);
    return base64_decode(strtr($data, '-_', '+/'), true);
}
function webpush_hkdf_extract(string $salt, string $ikm): string { return hash_hmac('sha256', $ikm, $salt, true); }
function webpush_hkdf_expand(string $prk, string $info, int $length): string {
    $out=''; $t=''; $counter=1;
    while(strlen($out)<$length){ $t=hash_hmac('sha256',$t.$info.chr($counter),$prk,true); $out.=$t; $counter++; if($counter>255) throw new RuntimeException('HKDF output too long.'); }
    return substr($out,0,$length);
}
function webpush_public_key_raw_from_details(array $details): string {
    if(empty($details['ec']['x']) || empty($details['ec']['y'])) throw new RuntimeException('تعذر استخراج مفتاح VAPID العام.');
    return "\x04" . str_pad($details['ec']['x'],32,"\0",STR_PAD_LEFT) . str_pad($details['ec']['y'],32,"\0",STR_PAD_LEFT);
}
function webpush_generate_vapid_keys(): array {
    $key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
    if(!$key) throw new RuntimeException('تعذر إنشاء مفاتيح VAPID على الخادم.');
    $details=openssl_pkey_get_details($key); $private='';
    if(!$details || !openssl_pkey_export($key,$private)) throw new RuntimeException('تعذر تصدير مفتاح VAPID الخاص.');
    $public=webpush_b64url_encode(webpush_public_key_raw_from_details($details));
    return ['public'=>$public,'private_pem'=>$private];
}
function webpush_public_pem_from_raw(string $raw): string {
    if(strlen($raw)!==65 || $raw[0]!=="\x04") throw new RuntimeException('Push public key غير صالح.');
    $der=hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004').substr($raw,1);
    return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der),64,"\n")."-----END PUBLIC KEY-----\n";
}
function webpush_der_to_raw_ecdsa(string $der, int $size=32): string {
    $len=strlen($der); if($len<8 || ord($der[0])!==0x30) throw new RuntimeException('Invalid ECDSA signature.');
    $p=2; if(ord($der[1])&0x80){$n=ord($der[1])&0x7f; $p=2+$n;} if($p>=$len || ord($der[$p])!==0x02) throw new RuntimeException('Invalid ECDSA R.');
    $rLen=ord($der[$p+1]); $r=substr($der,$p+2,$rLen); $p=$p+2+$rLen; if($p+2>$len || ord($der[$p])!==0x02) throw new RuntimeException('Invalid ECDSA S.');
    $sLen=ord($der[$p+1]); $s=substr($der,$p+2,$sLen);
    $r=ltrim($r,"\0"); $s=ltrim($s,"\0"); return str_pad($r,$size,"\0",STR_PAD_LEFT).str_pad($s,$size,"\0",STR_PAD_LEFT);
}
function webpush_vapid_jwt(string $privatePem, string $audience, string $subject): string {
    $header=webpush_b64url_encode(json_encode(['typ'=>'JWT','alg'=>'ES256'],JSON_UNESCAPED_SLASHES));
    $payload=webpush_b64url_encode(json_encode(['aud'=>$audience,'exp'=>time()+3600,'sub'=>$subject],JSON_UNESCAPED_SLASHES));
    $input=$header.'.'.$payload; $signature='';
    $key=openssl_pkey_get_private($privatePem); if(!$key || !openssl_sign($input,$signature,$key,OPENSSL_ALGO_SHA256)) throw new RuntimeException('تعذر توقيع VAPID JWT.');
    return $input.'.'.webpush_b64url_encode(webpush_der_to_raw_ecdsa($signature));
}
function webpush_encrypt_payload(array $subscription, string $payload): array {
    $clientPublic=webpush_b64url_decode((string)($subscription['p256dh']??''));
    $auth=webpush_b64url_decode((string)($subscription['auth']??''));
    if($clientPublic===false || strlen($clientPublic)!==65 || $auth===false || strlen($auth)!==16) throw new RuntimeException('بيانات PushSubscription غير صالحة.');
    $peerPem=webpush_public_pem_from_raw($clientPublic);
    $ephemeral=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']); if(!$ephemeral) throw new RuntimeException('تعذر إنشاء مفتاح Push مؤقت.');
    $epDetails=openssl_pkey_get_details($ephemeral); $serverPublic=webpush_public_key_raw_from_details($epDetails);
    $peer=openssl_pkey_get_public($peerPem); if(!$peer) throw new RuntimeException('تعذر قراءة مفتاح Push العام.');
    $shared=openssl_pkey_derive($peer,$ephemeral,32); if($shared===false) throw new RuntimeException('تعذر إنشاء ECDH secret.');
    $info="WebPush: info\0".$clientPublic.$serverPublic;
    $prk=webpush_hkdf_extract($auth,$shared); $ikm=webpush_hkdf_expand($prk,$info,32);
    $salt=random_bytes(16); $prk2=webpush_hkdf_extract($salt,$ikm);
    $cek=webpush_hkdf_expand($prk2,"Content-Encoding: aes128gcm\0",16);
    $nonce=webpush_hkdf_expand($prk2,"Content-Encoding: nonce\0",12);
    $padded=$payload."\x02"; $tag=''; $cipher=openssl_encrypt($padded,'aes-128-gcm',$cek,OPENSSL_RAW_DATA,$nonce,$tag,'',16);
    if($cipher===false) throw new RuntimeException('تعذر تشفير Push payload.');
    $rs=4096; if(strlen($cipher)>$rs-16-65-1) throw new RuntimeException('نص الإشعار كبير جدًا.');
    $body=$salt.pack('N',$rs).chr(strlen($serverPublic)).$serverPublic.$cipher.$tag;
    return ['body'=>$body,'public'=>$serverPublic];
}
function webpush_send_subscription(array $subscription, array $payload, array $settings): array {
    $endpoint=(string)($subscription['endpoint']??''); if(!filter_var($endpoint,FILTER_VALIDATE_URL)) throw new RuntimeException('Push endpoint غير صالح.');
    $private=(string)($settings['push_vapid_private']??''); $public=(string)($settings['push_vapid_public']??''); $subject=(string)($settings['push_vapid_subject']??'mailto:admin@example.com');
    if($private===''||$public==='') throw new RuntimeException('مفاتيح VAPID غير مهيأة.');
    $u=parse_url($endpoint); if(!$u||empty($u['scheme'])||empty($u['host'])) throw new RuntimeException('Push endpoint غير صالح.');
    $aud=$u['scheme'].'://'.$u['host']; if(isset($u['port'])) $aud.=':'.$u['port'];
    $jwt=webpush_vapid_jwt($private,$aud,$subject); $enc=webpush_encrypt_payload($subscription,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $headers=['Content-Type: application/octet-stream','Content-Encoding: aes128gcm','TTL: 86400','Urgency: normal','Authorization: vapid t='.$jwt.', k='.$public];
    $ch=curl_init($endpoint); curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$enc['body'],CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_HEADER=>true]);
    $raw=curl_exec($ch); if($raw===false){$err=curl_error($ch);curl_close($ch);throw new RuntimeException('Push transport error: '.$err);} $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $headerSize=(int)curl_getinfo($ch,CURLINFO_HEADER_SIZE); $response=substr($raw,$headerSize); curl_close($ch);
    return ['status'=>$status,'body'=>$response];
}
