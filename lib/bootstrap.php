<?php

declare(strict_types=1);

require_once __DIR__ . '/webpush.php';

// Production-safe error handling: keep PHP warnings/errors out of JSON/AJAX responses
// while continuing to send them to the server error log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    // Keep the customer/admin session alive across normal PWA/browser restarts.
    // The customer also receives a separate 30-day remember token below.
    $sessionLifetime = 60 * 60 * 24 * 30;
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Baseline browser hardening. CSP is intentionally not forced here because the
// standalone UI uses inline bootstrap data/scripts and must remain cPanel-friendly.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(self), microphone=(), camera=()');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

const ORDARAT_ROOT = __DIR__ . '/..';

function ordarat_installed(): bool
{
    return is_file(ORDARAT_ROOT . '/config/database.php') && is_file(ORDARAT_ROOT . '/config/installed.lock');
}

const ORDARAT_SCHEMA_VERSION = '2.12.0';

function ordarat_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    if (!ordarat_installed()) return $ready = false;
    $file = ORDARAT_ROOT . '/config/cache/schema-' . ORDARAT_SCHEMA_VERSION . '.ready';
    return $ready = is_file($file);
}

function ordarat_mark_schema_ready(): void
{
    $file = ORDARAT_ROOT . '/config/cache/schema-' . ORDARAT_SCHEMA_VERSION . '.ready';
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!is_file($file)) {
        @file_put_contents($file, gmdate('c'), LOCK_EX);
    }
}

function ordarat_ensure_admin_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $adminCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admins'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('role', $adminCols, true)) $pdo->exec("ALTER TABLE admins ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'superadmin' AFTER password_hash");
    if (!in_array('is_active', $adminCols, true)) $pdo->exec("ALTER TABLE admins ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role");
    if (!in_array('branch_scope_all', $adminCols, true)) $pdo->exec("ALTER TABLE admins ADD COLUMN branch_scope_all TINYINT(1) NOT NULL DEFAULT 1 AFTER is_active");
    $pdo->exec("UPDATE admins SET role='superadmin', is_active=1, branch_scope_all=1 WHERE role IS NULL OR role=''");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_permissions (
        admin_id BIGINT UNSIGNED NOT NULL, permission VARCHAR(80) NOT NULL,
        PRIMARY KEY (admin_id, permission), INDEX idx_admin_permissions_permission (permission),
        CONSTRAINT fk_admin_permissions_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Branches may not exist on a partially migrated database yet.
    $branchExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'branches'")->fetchColumn();
    if ($branchExists) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_branches (
            admin_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (admin_id, branch_id), INDEX idx_admin_branches_branch (branch_id),
            CONSTRAINT fk_admin_branches_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE,
            CONSTRAINT fk_admin_branches_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    $done = true;
}

function ordarat_ensure_branding_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'restaurant_settings'")->fetchColumn();
    if (!$tableExists) return;
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'restaurant_settings'")->fetchAll(PDO::FETCH_COLUMN);
    $adds = [
        'brand_logo' => "ALTER TABLE restaurant_settings ADD COLUMN brand_logo TEXT NULL AFTER site_name",
        'hero_heading_prefix' => "ALTER TABLE restaurant_settings ADD COLUMN hero_heading_prefix VARCHAR(190) NOT NULL DEFAULT 'اطلب أكلك المفضل من' AFTER brand_logo",
    ];
    foreach ($adds as $column => $sql) if (!in_array($column, $cols, true)) $pdo->exec($sql);
    $pdo->exec("CREATE TABLE IF NOT EXISTS coupon_redemptions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, coupon_id BIGINT UNSIGNED NOT NULL, customer_id BIGINT UNSIGNED NULL, customer_phone VARCHAR(60) NOT NULL, order_id BIGINT UNSIGNED NULL, redeemed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_coupon_customer (coupon_id, customer_phone), INDEX idx_coupon_redemptions_order (order_id), INDEX idx_coupon_redemptions_customer (customer_id),
        CONSTRAINT fk_coupon_redemptions_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE CASCADE,
        CONSTRAINT fk_coupon_redemptions_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $redCols=$pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='coupon_redemptions'")->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('customer_id',$redCols,true)) $pdo->exec("ALTER TABLE coupon_redemptions ADD COLUMN customer_id BIGINT UNSIGNED NULL AFTER coupon_id");
    $redIdx=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='coupon_redemptions' AND index_name='idx_coupon_redemptions_customer'")->fetchColumn();
    if(!$redIdx) $pdo->exec("ALTER TABLE coupon_redemptions ADD INDEX idx_coupon_redemptions_customer (customer_id)");
    $done = true;
}

function ordarat_ensure_maps_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $branchExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'branch_delivery_zones'")->fetchColumn();
    if ($branchExists) {
        $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'branch_delivery_zones'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('polygon_json', $cols, true)) $pdo->exec("ALTER TABLE branch_delivery_zones ADD COLUMN polygon_json LONGTEXT NULL AFTER delivery_fee");
        if (!in_array('area_m2', $cols, true)) $pdo->exec("ALTER TABLE branch_delivery_zones ADD COLUMN area_m2 DECIMAL(14,2) NULL AFTER polygon_json");
    }
    $done = true;
}

function map_provider_name(): string
{
    return 'OpenFreeMap + MapLibre';
}

function ordarat_ensure_pwa_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'restaurant_settings'")->fetchColumn();
    if (!$tableExists) return;
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'restaurant_settings'")->fetchAll(PDO::FETCH_COLUMN);
    $adds = [
        'pwa_enabled' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER brand_logo",
        'pwa_app_name' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_app_name VARCHAR(120) NOT NULL DEFAULT '' AFTER pwa_enabled",
        'pwa_short_name' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_short_name VARCHAR(40) NOT NULL DEFAULT '' AFTER pwa_app_name",
        'pwa_description' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_description VARCHAR(255) NOT NULL DEFAULT '' AFTER pwa_short_name",
        'pwa_install_title' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_install_title VARCHAR(190) NOT NULL DEFAULT 'ثبّت التطبيق على هاتفك 📱' AFTER pwa_description",
        'pwa_install_text' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_install_text VARCHAR(255) NOT NULL DEFAULT '' AFTER pwa_install_title",
        'pwa_install_button' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_install_button VARCHAR(80) NOT NULL DEFAULT 'تثبيت التطبيق' AFTER pwa_install_text",
        'pwa_icon' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_icon TEXT NULL AFTER pwa_install_button",
        'pwa_splash_logo' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_splash_logo TEXT NULL AFTER pwa_icon",
        'pwa_splash_title' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_splash_title VARCHAR(190) NOT NULL DEFAULT '' AFTER pwa_splash_logo",
        'pwa_splash_enabled' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_splash_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER pwa_splash_title",
        'pwa_theme_color' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_theme_color VARCHAR(20) NOT NULL DEFAULT '#0f172a' AFTER pwa_splash_enabled",
        'pwa_background_color' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_background_color VARCHAR(20) NOT NULL DEFAULT '#f8fafc' AFTER pwa_theme_color",
        'pwa_cache_version' => "ALTER TABLE restaurant_settings ADD COLUMN pwa_cache_version BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER pwa_background_color",
    ];
    foreach ($adds as $column => $sql) if (!in_array($column, $cols, true)) $pdo->exec($sql);
    $done = true;
}

function pwa_settings(): array
{
    ordarat_ensure_pwa_schema();
    $row = db()->query('SELECT pwa_enabled,pwa_app_name,pwa_short_name,pwa_description,pwa_install_title,pwa_install_text,pwa_install_button,pwa_icon,pwa_splash_logo,pwa_splash_title,pwa_splash_enabled,pwa_theme_color,pwa_background_color,pwa_cache_version,brand_logo,site_name FROM restaurant_settings WHERE id=1')->fetch();
    $site = (string)($row['site_name'] ?? 'Ordarat Restaurant');
    $icon = trim((string)($row['pwa_icon'] ?? '')) ?: trim((string)($row['brand_logo'] ?? ''));
    return [
        'pwa_enabled'=>(bool)($row['pwa_enabled'] ?? true),
        'pwa_app_name'=>trim((string)($row['pwa_app_name'] ?? '')) ?: ($site . ' — طلبات أونلاين'),
        'pwa_short_name'=>trim((string)($row['pwa_short_name'] ?? '')) ?: (function_exists('mb_substr') ? mb_substr($site,0,24,'UTF-8') : substr($site,0,24)),
        'pwa_description'=>trim((string)($row['pwa_description'] ?? '')) ?: ('منيو وطلبات ' . $site),
        'pwa_install_title'=>trim((string)($row['pwa_install_title'] ?? '')) ?: 'ثبّت التطبيق على هاتفك 📱',
        'pwa_install_text'=>trim((string)($row['pwa_install_text'] ?? '')) ?: 'ثبّت المنيو على هاتفك للوصول السريع وفتح الطلبات كتطبيق.',
        'pwa_install_button'=>trim((string)($row['pwa_install_button'] ?? '')) ?: 'تثبيت التطبيق',
        'pwa_icon'=>$icon,
        'pwa_splash_logo'=>trim((string)($row['pwa_splash_logo'] ?? '')) ?: $icon,
        'pwa_splash_title'=>trim((string)($row['pwa_splash_title'] ?? '')) ?: $site,
        'pwa_splash_enabled'=>(bool)($row['pwa_splash_enabled'] ?? true),
        'pwa_theme_color'=>preg_match('/^#[0-9A-Fa-f]{6}$/',(string)($row['pwa_theme_color'] ?? '')) ? $row['pwa_theme_color'] : '#0f172a',
        'pwa_background_color'=>preg_match('/^#[0-9A-Fa-f]{6}$/',(string)($row['pwa_background_color'] ?? '')) ? $row['pwa_background_color'] : '#f8fafc',
        'pwa_cache_version'=>max(1,(int)($row['pwa_cache_version'] ?? 1)),
    ];
}

function ordarat_ensure_ai_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'restaurant_settings'")->fetchColumn();
    if (!$tableExists) return;
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'restaurant_settings'")->fetchAll(PDO::FETCH_COLUMN);
    $adds = [
        'ai_image_provider' => "ALTER TABLE restaurant_settings ADD COLUMN ai_image_provider VARCHAR(40) NOT NULL DEFAULT 'gemini' AFTER order_prefix",
        'ai_image_model' => "ALTER TABLE restaurant_settings ADD COLUMN ai_image_model VARCHAR(100) NOT NULL DEFAULT 'gemini-3.1-flash-image' AFTER ai_image_provider",
        'ai_image_api_key' => "ALTER TABLE restaurant_settings ADD COLUMN ai_image_api_key TEXT NULL AFTER ai_image_model",
        'ai_image_style' => "ALTER TABLE restaurant_settings ADD COLUMN ai_image_style VARCHAR(80) NOT NULL DEFAULT 'premium-food' AFTER ai_image_api_key",
        'ai_image_aspect_ratio' => "ALTER TABLE restaurant_settings ADD COLUMN ai_image_aspect_ratio VARCHAR(20) NOT NULL DEFAULT '1:1' AFTER ai_image_style",
    ];
    foreach ($adds as $column => $sql) if (!in_array($column, $cols, true)) $pdo->exec($sql);
    $done = true;
}

function ai_image_settings(): array
{
    ordarat_ensure_ai_schema();
    $row = db()->query('SELECT ai_image_provider, ai_image_model, ai_image_api_key, ai_image_style, ai_image_aspect_ratio FROM restaurant_settings WHERE id=1')->fetch();
    if (!$row) return ['ai_image_provider'=>'gemini','ai_image_model'=>'gemini-3.1-flash-image','ai_image_api_key'=>'','ai_image_style'=>'premium-food','ai_image_aspect_ratio'=>'1:1'];
    return [
        'ai_image_provider'=>(string)($row['ai_image_provider']??'gemini'),
        'ai_image_model'=>(string)($row['ai_image_model']??'gemini-3.1-flash-image'),
        'ai_image_api_key'=>(string)($row['ai_image_api_key']??''),
        'ai_image_style'=>(string)($row['ai_image_style']??'premium-food'),
        'ai_image_aspect_ratio'=>(string)($row['ai_image_aspect_ratio']??'1:1'),
    ];
}

function ai_menu_prompt(array $item, string $style = 'premium-food'): string
{
    $styles = [
        'premium-food' => 'premium photorealistic restaurant food photography, elegant studio lighting, appetizing natural textures, clean luxury presentation',
        'clean-studio' => 'clean studio food photography, soft neutral background, bright controlled lighting, crisp realistic textures',
        'dark-luxury' => 'dark luxury restaurant food photography, dramatic soft lighting, deep elegant background, premium presentation',
        'fresh-natural' => 'fresh natural food photography, bright soft daylight, subtle organic styling, realistic ingredients',
        'minimal' => 'minimal modern food photography, simple composition, uncluttered background, realistic premium product shot',
    ];
    $styleText = $styles[$style] ?? $styles['premium-food'];
    $name = trim((string)($item['name']??''));
    $category = trim((string)($item['category_name']??''));
    $description = trim((string)($item['description']??''));
    $prompt = "Create one original square menu product photograph for a restaurant ordering system. Product: {$name}. Category: {$category}.";
    if ($description !== '') $prompt .= " Description: {$description}.";
    $prompt .= " Style: {$styleText}. Show only the food/drink product, centered, highly appetizing, realistic proportions, professional commercial photography, no people, no hands, no packaging text, no logos, no prices, no captions, no watermark-like text, no decorative typography. The image must clearly represent the named menu item and be suitable as a clean ecommerce/menu thumbnail.";
    return $prompt;
}

function generate_gemini_menu_image(array $item, ?string $apiKey = null, ?string $model = null, ?string $style = null, ?string $aspectRatio = null): string
{
    $settings = ai_image_settings();
    $apiKey = trim((string)($apiKey ?? $settings['ai_image_api_key']));
    $model = trim((string)($model ?? $settings['ai_image_model'])) ?: 'gemini-3.1-flash-image';
    $style = trim((string)($style ?? $settings['ai_image_style'])) ?: 'premium-food';
    $aspectRatio = trim((string)($aspectRatio ?? $settings['ai_image_aspect_ratio'])) ?: '1:1';
    if ($apiKey === '') throw new RuntimeException('أضف Gemini API Key من الإعدادات أولاً.');
    if (!function_exists('curl_init')) throw new RuntimeException('امتداد cURL غير متاح على الخادم.');
    $allowedRatios = ['1:1','4:5','3:4','4:3','3:2','2:3','16:9','9:16'];
    if (!in_array($aspectRatio, $allowedRatios, true)) $aspectRatio = '1:1';
    $payload = [
        'model' => $model,
        'input' => ai_menu_prompt($item, $style),
        'response_format' => [
            'type' => 'image',
            'mime_type' => 'image/jpeg',
            'aspect_ratio' => $aspectRatio,
            'image_size' => '1K',
        ],
    ];
    $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/interactions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json','x-goog-api-key: '.$apiKey],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 120,
    ]);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('تعذر الاتصال بخدمة Gemini: '.($err ?: 'خطأ اتصال غير معروف.'));
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException('استجابة Gemini غير صالحة.');
    if ($http < 200 || $http >= 300) {
        $msg = $data['error']['message'] ?? 'فشل توليد الصورة.';
        throw new RuntimeException('Gemini: '.text_substr((string)$msg,0,400));
    }
    $b64 = '';
    $mime = 'image/jpeg';
    if (isset($data['output_image']['data'])) { $b64=(string)$data['output_image']['data']; $mime=(string)($data['output_image']['mime_type']??$mime); }
    if ($b64 === '' && isset($data['steps']) && is_array($data['steps'])) {
        foreach ($data['steps'] as $step) {
            $blocks = $step['content'] ?? $step['output'] ?? [];
            if (!is_array($blocks)) continue;
            foreach ($blocks as $block) {
                if (is_array($block) && isset($block['data']) && (($block['type']??'') === 'image' || str_starts_with((string)($block['mime_type']??''),'image/'))) {
                    $b64=(string)$block['data']; $mime=(string)($block['mime_type']??$mime); break 2;
                }
            }
        }
    }
    if ($b64 === '') throw new RuntimeException('Gemini لم يُرجع صورة في الاستجابة.');
    $binary = base64_decode($b64, true);
    if ($binary === false || strlen($binary) < 100) throw new RuntimeException('الصورة الناتجة من Gemini غير صالحة.');
    $ext = str_contains($mime,'png') ? 'png' : (str_contains($mime,'webp') ? 'webp' : 'jpg');
    $name = 'ai-menu-'.date('YmdHis').'-'.bin2hex(random_bytes(5)).'.'.$ext;
    $dest = ORDARAT_ROOT.'/uploads/'.$name;
    if (@file_put_contents($dest, $binary, LOCK_EX) === false) throw new RuntimeException('تعذر حفظ صورة AI داخل مجلد uploads.');
    return 'uploads/'.$name;
}

const ORDARAT_PERMISSIONS = [
    'dashboard_view' => 'الرئيسية والإحصائيات',
    'orders_view' => 'عرض الطلبات',
    'orders_manage' => 'تغيير حالات الطلبات',
    'menu_view' => 'عرض المنيو',
    'menu_manage' => 'إدارة المنيو والاستيراد',
    'reports_view' => 'التقارير',
    'branches_view' => 'عرض الفروع',
    'branches_manage' => 'إدارة الفروع',
    'settings_view' => 'عرض الإعدادات',
    'settings_manage' => 'تعديل الإعدادات والكوبونات',
    'customers_view' => 'عرض العملاء وحساباتهم',
    'customers_manage' => 'إدارة العملاء والعناوين',
];

function admin_user(?int $id = null): ?array
{
    ordarat_ensure_admin_schema();
    $id = $id ?? (int)($_SESSION['admin_id'] ?? 0);
    if ($id <= 0) return null;
    static $cache = [];
    if (array_key_exists($id, $cache)) return $cache[$id];
    $st = db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row || !(int)$row['is_active']) return $cache[$id] = null;
    $row['id']=(int)$row['id'];
    $row['role']=(string)$row['role'];
    $row['is_active']=(bool)$row['is_active'];
    $row['branch_scope_all']=(bool)$row['branch_scope_all'];
    return $cache[$id] = $row;
}

function is_super_admin(): bool
{
    $u=admin_user();
    return $u !== null && $u['role']==='superadmin';
}

function admin_has_permission(string $permission): bool
{
    $u=admin_user();
    if (!$u) return false;
    if ($u['role']==='superadmin') return true;

    static $cache = [];
    $cacheKey = (int)$u['id'] . ':' . $permission;
    if (array_key_exists($cacheKey, $cache)) return $cache[$cacheKey];

    $implies = [
        'orders_manage' => 'orders_view',
        'menu_manage' => 'menu_view',
        'branches_manage' => 'branches_view',
        'settings_manage' => 'settings_view',
        'customers_manage' => 'customers_view',
    ];
    if (isset($implies[$permission]) && admin_has_permission($implies[$permission])) {
        return $cache[$cacheKey] = true;
    }
    if (!isset(ORDARAT_PERMISSIONS[$permission])) return $cache[$cacheKey] = false;
    $st=db()->prepare('SELECT 1 FROM admin_permissions WHERE admin_id=? AND permission=? LIMIT 1');
    $st->execute([(int)$u['id'],$permission]);
    return $cache[$cacheKey] = (bool)$st->fetchColumn();
}

function require_permission(string $permission, bool $json=false): void
{
    if (admin_has_permission($permission)) return;
    if ($json) json_response(['ok'=>false,'message'=>'ليس لديك صلاحية لتنفيذ هذا الإجراء.'],403);
    http_response_code(403);
    exit('Forbidden');
}

function admin_branch_scope_all(): bool
{
    $u=admin_user();
    return !$u || $u['role']==='superadmin' || $u['branch_scope_all'];
}

function admin_allowed_branch_ids(): array
{
    $u=admin_user();
    if (!$u || $u['role']==='superadmin' || $u['branch_scope_all']) return [];
    static $cache = [];
    $id = (int)$u['id'];
    if (array_key_exists($id, $cache)) return $cache[$id];
    $st=db()->prepare('SELECT branch_id FROM admin_branches WHERE admin_id=? ORDER BY branch_id');
    $st->execute([$id]);
    return $cache[$id] = array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));
}

function admin_branch_scope_sql(string $column, array &$params): string
{
    if (admin_branch_scope_all()) return '';
    $ids=admin_allowed_branch_ids();
    if (!$ids) return ' AND 1=0';
    $ph=implode(',',array_fill(0,count($ids),'?'));
    foreach($ids as $id)$params[]=$id;
    return " AND {$column} IN ({$ph})";
}

function admin_visible_branches(bool $withOrderCount=false): array
{
    ordarat_ensure_branch_schema();
    $params=[];
    $sql=$withOrderCount
        ? 'SELECT b.id,b.name,b.sort_order,COUNT(o.id) order_count FROM branches b INNER JOIN orders o ON o.branch_id=b.id'
        : 'SELECT b.* FROM branches b WHERE 1=1';
    if ($withOrderCount) $sql .= ' WHERE 1=1';
    $sql .= admin_branch_scope_sql('b.id',$params);
    if ($withOrderCount) $sql .= ' GROUP BY b.id,b.name,b.sort_order HAVING COUNT(o.id)>0 ORDER BY b.sort_order ASC,b.name ASC';
    else $sql .= ' ORDER BY b.sort_order,b.id';
    $st=db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll();
    return $rows;
}

function admin_action_permission(string $action): ?string
{
    return [
        'toggle_branch'=>'settings_manage', 'save_settings'=>'settings_manage', 'clear_pwa_cache'=>'settings_manage',
        'save_branch'=>'branches_manage', 'toggle_branch_status'=>'branches_manage', 'import_branch_zones'=>'branches_manage', 'save_branch_zone'=>'branches_manage', 'delete_branch_zone'=>'branches_manage',
        'save_coupon'=>'settings_manage', 'toggle_coupon'=>'settings_manage', 'delete_coupon'=>'settings_manage', 'save_wawp_settings'=>'settings_manage', 'save_geidea_settings'=>'settings_manage',
        'save_addon'=>'menu_manage', 'delete_addon'=>'menu_manage', 'bulk_assign_addons_except_drinks'=>'menu_manage', 'save_category'=>'menu_manage', 'delete_category'=>'menu_manage',
        'bulk_delete_items'=>'menu_manage', 'delete_all_items'=>'menu_manage', 'preview_menu_pdf'=>'menu_manage', 'import_menu_pdf'=>'menu_manage',
        'import_menu_excel'=>'menu_manage', 'bulk_save_items'=>'menu_manage', 'toggle_item'=>'menu_manage', 'delete_item'=>'menu_manage', 'save_item'=>'menu_manage', 'upload_item_image'=>'menu_manage',
        'update_order_status'=>'orders_manage', 'create_internal_order'=>'orders_manage', 'reset_demo'=>'settings_manage',
        'save_customer'=>'customers_manage', 'delete_customer'=>'customers_manage', 'send_push_notification'=>'customers_manage', 'save_push_settings'=>'settings_manage',
    ][$action] ?? null;
}

function ordarat_ensure_branch_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'branches'")->fetchColumn();
    if (!$tableExists) {
        $pdo->exec("CREATE TABLE branches (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            phone VARCHAR(60) NOT NULL DEFAULT '',
            whatsapp_number VARCHAR(60) NOT NULL DEFAULT '',
            address VARCHAR(600) NOT NULL DEFAULT '',
            delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
            min_order_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            estimated_delivery_time VARCHAR(100) NOT NULL DEFAULT '',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            accepting_orders TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_branches_active (is_active, accepting_orders),
            INDEX idx_branches_sort (sort_order, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS branch_delivery_zones (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        branch_id BIGINT UNSIGNED NOT NULL,
        district VARCHAR(190) NOT NULL DEFAULT '',
        sub_district VARCHAR(255) NOT NULL,
        delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_branch_zone (branch_id, district, sub_district),
        INDEX idx_zone_branch (branch_id, is_active, sort_order),
        CONSTRAINT fk_zone_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $zoneCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'branch_delivery_zones'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('polygon_json', $zoneCols, true)) $pdo->exec("ALTER TABLE branch_delivery_zones ADD COLUMN polygon_json LONGTEXT NULL AFTER delivery_fee");
    if (!in_array('area_m2', $zoneCols, true)) $pdo->exec("ALTER TABLE branch_delivery_zones ADD COLUMN area_m2 DECIMAL(14,2) NULL AFTER polygon_json");
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('branch_id', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN branch_id BIGINT UNSIGNED NULL AFTER order_number");
    if (!in_array('branch_name', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN branch_name VARCHAR(190) NOT NULL DEFAULT '' AFTER branch_id");
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('zone_id', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN zone_id BIGINT UNSIGNED NULL AFTER branch_name");
    if (!in_array('zone_district', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN zone_district VARCHAR(190) NOT NULL DEFAULT '' AFTER zone_id");
    if (!in_array('zone_name', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN zone_name VARCHAR(255) NOT NULL DEFAULT '' AFTER zone_district");
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('latitude', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN latitude DECIMAL(10,7) NULL AFTER customer_address");
    if (!in_array('longitude', $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude");
    $idx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'orders' AND index_name = 'idx_orders_branch'")->fetchColumn();
    if (!(int)$idx) $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_branch (branch_id, created_at)");
    $fk = $pdo->query("SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'orders' AND constraint_name = 'fk_orders_branch'")->fetchColumn();
    if (!(int)$fk) $pdo->exec("ALTER TABLE orders ADD CONSTRAINT fk_orders_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL ON UPDATE CASCADE");
    $count = (int)$pdo->query('SELECT COUNT(*) FROM branches')->fetchColumn();
    if ($count === 0) {
        $cfg = $pdo->query('SELECT * FROM restaurant_settings WHERE id=1')->fetch();
        if ($cfg) {
            $st = $pdo->prepare('INSERT INTO branches (name,phone,whatsapp_number,address,delivery_fee,min_order_amount,estimated_delivery_time,is_active,accepting_orders,sort_order) VALUES (?,?,?,?,?,?,?,?,?,0)');
            $st->execute([$cfg['branch_name'] ?: 'الفرع الرئيسي', $cfg['phone'] ?? '', $cfg['whatsapp_number'] ?? '', $cfg['address'] ?? '', $cfg['delivery_fee'] ?? 0, $cfg['min_order_amount'] ?? 0, $cfg['estimated_delivery_time'] ?? '', 1, $cfg['accepting_orders'] ?? 1]);
            $branchId=(int)$pdo->lastInsertId();
            $pdo->exec("UPDATE orders SET branch_id = {$branchId}, branch_name = " . $pdo->quote((string)($cfg['branch_name'] ?: 'الفرع الرئيسي')) . " WHERE branch_id IS NULL");
        }
    } else {
        $pdo->exec("UPDATE orders o JOIN branches b ON b.id=o.branch_id SET o.branch_name=b.name WHERE (o.branch_name='' OR o.branch_name IS NULL) AND o.branch_id IS NOT NULL");
        $pdo->exec("UPDATE orders SET branch_name='الفرع الرئيسي' WHERE branch_id IS NULL AND branch_name=''");
    }
    $done = true;
}

function branches(bool $activeOnly = true): array
{
    ordarat_ensure_branch_schema();
    $sql = 'SELECT * FROM branches' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, id';
    $rows = db()->query($sql)->fetchAll();
    foreach ($rows as &$row) {
        $row['id']=(int)$row['id'];
        foreach (['delivery_fee','min_order_amount'] as $f) $row[$f]=(float)$row[$f];
        foreach (['is_active','accepting_orders'] as $f) $row[$f]=(bool)$row[$f];
    }
    return $rows;
}

function branch_by_id(int $id, bool $activeOnly = true): ?array
{
    ordarat_ensure_branch_schema();
    $sql='SELECT * FROM branches WHERE id=?' . ($activeOnly ? ' AND is_active=1' : '') . ' LIMIT 1';
    $st=db()->prepare($sql); $st->execute([$id]); $row=$st->fetch();
    if (!$row) return null;
    $row['id']=(int)$row['id'];
    foreach (['delivery_fee','min_order_amount'] as $f) $row[$f]=(float)$row[$f];
    foreach (['is_active','accepting_orders'] as $f) $row[$f]=(bool)$row[$f];
    return $row;
}

function normalize_zone_polygon($polygon): array
{
    if (is_string($polygon)) $polygon = json_decode($polygon, true);
    if (!is_array($polygon)) return [];
    $out=[];
    foreach ($polygon as $point) {
        if (is_array($point) && isset($point['lat'],$point['lng'])) { $lat=(float)$point['lat']; $lng=(float)$point['lng']; }
        elseif (is_array($point) && count($point)>=2) { $lat=(float)$point[0]; $lng=(float)$point[1]; }
        else continue;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) continue;
        $out[]=['lat'=>$lat,'lng'=>$lng];
    }
    return count($out)>=3 ? $out : [];
}

function point_in_zone_polygon(float $lat, float $lng, array $polygon): bool
{
    $polygon = normalize_zone_polygon($polygon);
    $n=count($polygon); if($n<3)return false;
    $inside=false;
    for($i=0,$j=$n-1;$i<$n;$j=$i++){
        $xi=$polygon[$i]['lng']; $yi=$polygon[$i]['lat'];
        $xj=$polygon[$j]['lng']; $yj=$polygon[$j]['lat'];
        $intersect=(($yi>$lat)!==($yj>$lat)) && ($lng < ($xj-$xi)*($lat-$yi)/(($yj-$yi) ?: 1e-12)+$xi);
        if($intersect)$inside=!$inside;
    }
    return $inside;
}

function branch_zone_for_point(int $branchId, float $lat, float $lng, bool $activeOnly=true): ?array
{
    foreach(branch_delivery_zones($branchId,$activeOnly) as $zone){
        $polygon=normalize_zone_polygon($zone['polygon_json']??'');
        if($polygon && point_in_zone_polygon($lat,$lng,$polygon)) return $zone;
    }
    return null;
}

function branch_delivery_zones(int $branchId, bool $activeOnly = true): array
{
    ordarat_ensure_branch_schema();
    $sql = 'SELECT id, branch_id, district, sub_district, delivery_fee, polygon_json, area_m2, is_active, sort_order FROM branch_delivery_zones WHERE branch_id=?' . ($activeOnly ? ' AND is_active=1' : '') . ' ORDER BY district ASC, sort_order ASC, sub_district ASC, id ASC';
    $st = db()->prepare($sql); $st->execute([$branchId]); $rows = $st->fetchAll();
    foreach ($rows as &$row) { $row['id']=(int)$row['id']; $row['branch_id']=(int)$row['branch_id']; $row['delivery_fee']=(float)$row['delivery_fee']; $row['area_m2']=$row['area_m2']!==null?(float)$row['area_m2']:null; $row['polygon_json']=normalize_zone_polygon($row['polygon_json']??''); $row['is_active']=(bool)$row['is_active']; $row['sort_order']=(int)$row['sort_order']; }
    return $rows;
}
function branch_zone_by_id(int $branchId, int $zoneId, bool $activeOnly = true): ?array
{
    ordarat_ensure_branch_schema();
    $sql='SELECT id, branch_id, district, sub_district, delivery_fee, polygon_json, area_m2, is_active, sort_order FROM branch_delivery_zones WHERE branch_id=? AND id=?' . ($activeOnly ? ' AND is_active=1' : '') . ' LIMIT 1';
    $st=db()->prepare($sql); $st->execute([$branchId,$zoneId]); $row=$st->fetch(); if(!$row)return null;
    $row['id']=(int)$row['id']; $row['branch_id']=(int)$row['branch_id']; $row['delivery_fee']=(float)$row['delivery_fee']; $row['area_m2']=$row['area_m2']!==null?(float)$row['area_m2']:null; $row['polygon_json']=normalize_zone_polygon($row['polygon_json']??''); $row['is_active']=(bool)$row['is_active']; $row['sort_order']=(int)$row['sort_order']; return $row;
}
function branch_zone_groups(int $branchId): array
{
    $groups=[]; foreach(branch_delivery_zones($branchId,true) as $zone){$d=trim((string)$zone['district'])?:'مناطق الفرع'; if(!isset($groups[$d]))$groups[$d]=[]; $groups[$d][]=$zone;} return $groups;
}

function ordarat_ensure_customer_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    ordarat_ensure_customer_analytics_indexes();
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone VARCHAR(60) NOT NULL UNIQUE,
        name VARCHAR(190) NOT NULL DEFAULT '',
        email VARCHAR(190) NULL,
        is_verified TINYINT(1) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        last_login_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_customers_name (name), INDEX idx_customers_updated (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS customer_addresses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_id BIGINT UNSIGNED NOT NULL,
        label VARCHAR(80) NOT NULL DEFAULT 'المنزل',
        address VARCHAR(600) NOT NULL,
        building_floor VARCHAR(190) NULL,
        notes TEXT NULL,
        branch_id BIGINT UNSIGNED NULL,
        zone_id BIGINT UNSIGNED NULL,
        zone_district VARCHAR(190) NOT NULL DEFAULT '',
        zone_name VARCHAR(255) NOT NULL DEFAULT '',
        latitude DECIMAL(10,7) NULL,
        longitude DECIMAL(10,7) NULL,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_customer_addresses_customer (customer_id, is_default),
        CONSTRAINT fk_customer_addresses_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS customer_otps (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone VARCHAR(60) NOT NULL,
        purpose VARCHAR(30) NOT NULL DEFAULT 'login',
        code_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        consumed_at DATETIME NULL,
        request_ip VARCHAR(64) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_customer_otps_phone (phone, purpose, created_at),
        INDEX idx_customer_otps_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_id BIGINT UNSIGNED NOT NULL,
        endpoint TEXT NOT NULL,
        endpoint_hash CHAR(64) NOT NULL,
        p256dh TEXT NOT NULL,
        auth TEXT NOT NULL,
        content_encoding VARCHAR(40) NOT NULL DEFAULT 'aes128gcm',
        user_agent VARCHAR(500) NOT NULL DEFAULT '',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_push_subscription_endpoint (endpoint_hash),
        INDEX idx_push_sub_customer (customer_id, is_active),
        CONSTRAINT fk_push_sub_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS push_notifications (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(190) NOT NULL,
        body VARCHAR(500) NOT NULL,
        image TEXT NULL,
        target_url TEXT NULL,
        audience_type VARCHAR(30) NOT NULL DEFAULT 'all',
        audience_value TEXT NULL,
        sent_count INT UNSIGNED NOT NULL DEFAULT 0,
        failed_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        sent_at DATETIME NULL,
        INDEX idx_push_notifications_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $customerCols=$pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='customers'")->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('remember_token_hash',$customerCols,true)) $pdo->exec("ALTER TABLE customers ADD COLUMN remember_token_hash CHAR(64) NULL AFTER last_login_at");
    if(!in_array('remember_token_expires_at',$customerCols,true)) $pdo->exec("ALTER TABLE customers ADD COLUMN remember_token_expires_at DATETIME NULL AFTER remember_token_hash");
    $ordersExists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='orders'")->fetchColumn();
    if($ordersExists){
        $cols=$pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='orders'")->fetchAll(PDO::FETCH_COLUMN);
        if(!in_array('customer_id',$cols,true)) $pdo->exec("ALTER TABLE orders ADD COLUMN customer_id BIGINT UNSIGNED NULL AFTER order_number");
        $idx=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='orders' AND index_name='idx_orders_customer'")->fetchColumn();
        if(!$idx) $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_customer (customer_id, created_at)");
    }
    $settingsExists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='restaurant_settings'")->fetchColumn();
    if($settingsExists){
        $cols=$pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='restaurant_settings'")->fetchAll(PDO::FETCH_COLUMN);
        $adds=[
            'wawp_auth_enabled'=>"ALTER TABLE restaurant_settings ADD COLUMN wawp_auth_enabled TINYINT(1) NOT NULL DEFAULT 0",
            'wawp_instance_id'=>"ALTER TABLE restaurant_settings ADD COLUMN wawp_instance_id VARCHAR(190) NOT NULL DEFAULT ''",
            'wawp_access_token'=>"ALTER TABLE restaurant_settings ADD COLUMN wawp_access_token TEXT NULL",
            'wawp_otp_lang'=>"ALTER TABLE restaurant_settings ADD COLUMN wawp_otp_lang VARCHAR(10) NOT NULL DEFAULT 'ar'",
            'wawp_otp_footer'=>"ALTER TABLE restaurant_settings ADD COLUMN wawp_otp_footer VARCHAR(255) NOT NULL DEFAULT ''",
            'push_enabled'=>"ALTER TABLE restaurant_settings ADD COLUMN push_enabled TINYINT(1) NOT NULL DEFAULT 0",
            'push_vapid_public'=>"ALTER TABLE restaurant_settings ADD COLUMN push_vapid_public TEXT NULL",
            'push_vapid_private'=>"ALTER TABLE restaurant_settings ADD COLUMN push_vapid_private LONGTEXT NULL",
            'push_vapid_subject'=>"ALTER TABLE restaurant_settings ADD COLUMN push_vapid_subject VARCHAR(255) NOT NULL DEFAULT ''",
        ];
        foreach($adds as $c=>$sql) if(!in_array($c,$cols,true)) $pdo->exec($sql);
    }
    $redExists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='coupon_redemptions'")->fetchColumn();
    if($redExists){
        $cols=$pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='coupon_redemptions'")->fetchAll(PDO::FETCH_COLUMN);
        if(!in_array('customer_id',$cols,true)) $pdo->exec("ALTER TABLE coupon_redemptions ADD COLUMN customer_id BIGINT UNSIGNED NULL AFTER coupon_id");
        $idx=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='coupon_redemptions' AND index_name='idx_coupon_redemptions_customer'")->fetchColumn();
        if(!$idx) $pdo->exec("ALTER TABLE coupon_redemptions ADD INDEX idx_coupon_redemptions_customer (customer_id)");
    }
    // Backfill customer accounts from the existing order history without deleting or changing orders.
    $count=(int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
    if($count===0 && $ordersExists){
        $rows=$pdo->query("SELECT customer_phone, MAX(customer_name) customer_name FROM orders WHERE customer_phone<>'' GROUP BY customer_phone")->fetchAll();
        $ins=$pdo->prepare("INSERT IGNORE INTO customers (phone,name,is_verified,is_active) VALUES (?,?,0,1)");
        foreach($rows as $r) $ins->execute([normalize_phone((string)$r['customer_phone']), text_substr(trim((string)$r['customer_name']),0,190)]);
    }
    if($ordersExists){
        $pdo->exec("UPDATE orders o JOIN customers c ON c.phone=o.customer_phone SET o.customer_id=c.id WHERE o.customer_id IS NULL AND o.customer_phone<>''");
    }
    $done=true;
}

function push_settings(): array
{
    ordarat_ensure_customer_schema();
    $row=db()->query('SELECT push_enabled,push_vapid_public,push_vapid_private,push_vapid_subject FROM restaurant_settings WHERE id=1')->fetch() ?: [];
    return [
        'push_enabled'=>(bool)($row['push_enabled']??false),
        'push_vapid_public'=>(string)($row['push_vapid_public']??''),
        'push_vapid_private'=>(string)($row['push_vapid_private']??''),
        'push_vapid_subject'=>(string)($row['push_vapid_subject']??''),
    ];
}

function push_save_subscription(int $customerId, array $subscription): void
{
    ordarat_ensure_customer_schema();
    $endpoint=trim((string)($subscription['endpoint']??''));
    $p256dh=trim((string)($subscription['keys']['p256dh']??$subscription['p256dh']??''));
    $auth=trim((string)($subscription['keys']['auth']??$subscription['auth']??''));
    if($customerId<=0 || !filter_var($endpoint,FILTER_VALIDATE_URL) || $p256dh==='' || $auth==='') throw new RuntimeException('بيانات الإشعارات غير صالحة.');
    $hash=hash('sha256',$endpoint); $encoding=trim((string)($subscription['contentEncoding']??'aes128gcm')) ?: 'aes128gcm';
    $ua=text_substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500);
    db()->prepare('INSERT INTO push_subscriptions (customer_id,endpoint,endpoint_hash,p256dh,auth,content_encoding,user_agent,is_active) VALUES (?,?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE customer_id=VALUES(customer_id),endpoint=VALUES(endpoint),p256dh=VALUES(p256dh),auth=VALUES(auth),content_encoding=VALUES(content_encoding),user_agent=VALUES(user_agent),is_active=1,updated_at=CURRENT_TIMESTAMP')->execute([$customerId,$endpoint,$hash,$p256dh,$auth,$encoding,$ua]);
}

function push_deactivate_subscription(string $endpoint): void
{
    $endpoint=trim($endpoint); if($endpoint==='') return;
    db()->prepare('UPDATE push_subscriptions SET is_active=0 WHERE endpoint_hash=?')->execute([hash('sha256',$endpoint)]);
}

function push_subscriptions_for_audience(string $audienceType='all', string $audienceValue=''): array
{
    ordarat_ensure_customer_schema();
    $params=[]; $where='ps.is_active=1 AND c.is_active=1';
    if($audienceType==='selected'){
        $ids=array_values(array_filter(array_map('intval',preg_split('/\s*,\s*/',$audienceValue,-1,PREG_SPLIT_NO_EMPTY))));
        if(!$ids) return [];
        $ph=implode(',',array_fill(0,count($ids),'?')); $where.=" AND c.id IN ($ph)"; $params=$ids;
    } elseif($audienceType==='branch'){
        $branchId=(int)$audienceValue; if($branchId<=0) return [];
        $where.=' AND EXISTS (SELECT 1 FROM orders ob WHERE ob.customer_id=c.id AND ob.branch_id=?)'; $params[]=$branchId;
    } elseif($audienceType==='has_orders'){
        $where.=' AND EXISTS (SELECT 1 FROM orders oh WHERE oh.customer_id=c.id)';
    } elseif($audienceType==='new_customers'){
        $where.=" AND c.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
    }
    $st=db()->prepare("SELECT ps.*,c.id customer_id,c.name customer_name FROM push_subscriptions ps INNER JOIN customers c ON c.id=ps.customer_id WHERE $where ORDER BY ps.id DESC"); $st->execute($params); return $st->fetchAll();
}

function push_send_notification(array $subscription, array $payload): array
{
    $settings=push_settings(); if(!$settings['push_enabled']||$settings['push_vapid_public']===''||$settings['push_vapid_private']==='') throw new RuntimeException('إشعارات Push غير مفعلة أو مفاتيح VAPID غير مهيأة.');
    return webpush_send_subscription($subscription,$payload,$settings);
}

function customer_addresses(int $customerId): array
{
    ordarat_ensure_customer_schema();
    $customerId = max(0, $customerId);
    if ($customerId <= 0) return [];
    $st = db()->prepare('SELECT id, customer_id, label, address, building_floor, notes, branch_id, zone_id, zone_district, zone_name, latitude, longitude, is_default, created_at, updated_at FROM customer_addresses WHERE customer_id=? ORDER BY is_default DESC, updated_at DESC, id DESC');
    $st->execute([$customerId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$row) {
        foreach (['id','customer_id','branch_id','zone_id'] as $f) $row[$f] = $row[$f] !== null ? (int)$row[$f] : null;
        foreach (['latitude','longitude'] as $f) $row[$f] = $row[$f] !== null ? (float)$row[$f] : null;
        $row['is_default'] = (bool)$row['is_default'];
    }
    return $rows;
}

function customer_orders(int $customerId, int $limit = 20): array
{
    ordarat_ensure_customer_schema();
    $customerId = max(0, $customerId);
    if ($customerId <= 0) return [];
    $limit = max(1, min(100, $limit));
    $st = db()->prepare("SELECT id, order_number, branch_id, branch_name, zone_id, zone_district, zone_name, customer_name, customer_phone, customer_address, order_type, payment_method, status, subtotal, delivery_fee, discount, total, coupon_code, estimated_time_minutes, created_at, updated_at FROM orders WHERE customer_id=? ORDER BY created_at DESC, id DESC LIMIT {$limit}");
    $st->execute([$customerId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$row) {
        foreach (['id','branch_id','zone_id','estimated_time_minutes'] as $f) $row[$f] = $row[$f] !== null ? (int)$row[$f] : null;
        foreach (['subtotal','delivery_fee','discount','total'] as $f) $row[$f] = (float)$row[$f];
    }
    return $rows;
}

function customer_active_coupons(): array
{
    ordarat_ensure_customer_schema();
    $customer = customer_current();
    $customerId = $customer ? (int)$customer['id'] : 0;

    // One indexed query instead of one redemption query per coupon (N+1).
    $params = [];
    $sql = "SELECT c.id, c.code, c.discount_percent, c.min_order_amount, c.usage_limit,
                   c.usage_count, c.expires_at, c.first_order_only
            FROM coupons c
            WHERE c.is_active=1
              AND (c.expires_at IS NULL OR c.expires_at>NOW())
              AND (c.usage_limit=0 OR c.usage_count<c.usage_limit)";

    if ($customerId > 0) {
        $sql .= " AND (c.first_order_only=0 OR NOT EXISTS (
                    SELECT 1 FROM orders fo
                    WHERE fo.customer_id=? AND fo.status<>'cancelled' LIMIT 1
                  ))
                  AND NOT EXISTS (
                    SELECT 1 FROM coupon_redemptions cr
                    WHERE cr.coupon_id=c.id AND cr.customer_id=? LIMIT 1
                  )";
        $params[] = $customerId;
        $params[] = $customerId;
    }
    $sql .= " ORDER BY c.id DESC";

    $st = db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    foreach ($rows as &$row) {
        $row['id']=(int)$row['id'];
        $row['discount_percent']=(float)$row['discount_percent'];
        $row['min_order_amount']=(float)$row['min_order_amount'];
        $row['usage_limit']=(int)$row['usage_limit'];
        $row['usage_count']=(int)$row['usage_count'];
        $row['first_order_only']=(bool)$row['first_order_only'];
    }
    unset($row);
    return $rows;
}

function customer_upsert(string $phone, string $name = '', string $email = ''): array
{
    return customer_upsert_wawp($phone, $name, $email);
}

function customer_remember_cookie_name(): string
{
    return 'ordarat_customer_remember';
}

function customer_establish_session(int $customerId): void
{
    ordarat_ensure_customer_schema();
    session_regenerate_id(true);
    $_SESSION['customer_id']=$customerId;
    $raw=bin2hex(random_bytes(32));
    $hash=hash('sha256',$raw);
    $expires=(new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');
    db()->prepare('UPDATE customers SET remember_token_hash=?,remember_token_expires_at=?,last_login_at=NOW() WHERE id=?')->execute([$hash,$expires,$customerId]);
    $secure=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off');
    setcookie(customer_remember_cookie_name(),$raw,[
        'expires'=>time()+60*60*24*30,
        'path'=>'/',
        'secure'=>$secure,
        'httponly'=>true,
        'samesite'=>'Lax',
    ]);
}

function customer_clear_remember(): void
{
    $customer=customer_current();
    if($customer){
        db()->prepare('UPDATE customers SET remember_token_hash=NULL,remember_token_expires_at=NULL WHERE id=?')->execute([(int)$customer['id']]);
    }
    unset($_SESSION['customer_id']);
    $secure=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off');
    setcookie(customer_remember_cookie_name(),'',[
        'expires'=>time()-3600,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax'
    ]);
}

function customer_current(): ?array
{
    ordarat_ensure_customer_schema();
    $id=(int)($_SESSION['customer_id']??0);
    $remember=$_COOKIE[customer_remember_cookie_name()]??'';
    if($id<=0 && $remember!==''){
        $hash=hash('sha256',(string)$remember);
        $st=db()->prepare('SELECT id FROM customers WHERE remember_token_hash=? AND remember_token_expires_at>NOW() AND is_active=1 LIMIT 1');
        $st->execute([$hash]);
        $id=(int)($st->fetchColumn()?:0);
        if($id>0) $_SESSION['customer_id']=$id;
    }
    if($id<=0) return null;
    $st=db()->prepare('SELECT id,phone,name,email,is_verified,is_active,last_login_at,created_at,updated_at FROM customers WHERE id=? LIMIT 1');
    $st->execute([$id]); $row=$st->fetch();
    if(!$row || !(int)$row['is_active']) { unset($_SESSION['customer_id']); return null; }
    $row['id']=(int)$row['id']; $row['is_verified']=(bool)$row['is_verified']; $row['is_active']=(bool)$row['is_active'];
    // Refresh the remember token at most once every 12 hours per PHP session.
    // Updating this column on every request creates unnecessary MySQL writes.
    if($remember!=='' && empty($_SESSION['customer_remember_refreshed_at']) ){
        $hash=hash('sha256',(string)$remember);
        db()->prepare('UPDATE customers SET remember_token_expires_at=DATE_ADD(NOW(),INTERVAL 30 DAY) WHERE id=? AND remember_token_hash=?')->execute([$id,$hash]);
        $_SESSION['customer_remember_refreshed_at'] = time();
    } elseif ($remember!=='' && (time() - (int)$_SESSION['customer_remember_refreshed_at']) >= 43200) {
        $hash=hash('sha256',(string)$remember);
        db()->prepare('UPDATE customers SET remember_token_expires_at=DATE_ADD(NOW(),INTERVAL 30 DAY) WHERE id=? AND remember_token_hash=?')->execute([$id,$hash]);
        $_SESSION['customer_remember_refreshed_at'] = time();
    }
    return $row;
}

function customer_by_phone(string $phone): ?array
{
    $phone=normalize_phone($phone); if($phone==='') return null;
    $st=db()->prepare('SELECT * FROM customers WHERE phone=? LIMIT 1'); $st->execute([$phone]); $r=$st->fetch(); return $r?:null;
}
function wawp_settings(): array
{
    ordarat_ensure_customer_schema();
    $row=db()->query('SELECT wawp_auth_enabled,wawp_instance_id,wawp_access_token,wawp_otp_lang,wawp_otp_footer FROM restaurant_settings WHERE id=1')->fetch() ?: [];
    return [
        'enabled'=>(bool)($row['wawp_auth_enabled']??false),
        'instance_id'=>trim((string)($row['wawp_instance_id']??'')),
        'access_token'=>trim((string)($row['wawp_access_token']??'')),
        'lang'=>trim((string)($row['wawp_otp_lang']??'ar')) ?: 'ar',
        'footer'=>trim((string)($row['wawp_otp_footer']??'')),
    ];
}

function customer_upsert_wawp(string $phone,string $name='',string $email=''): array
{
    ordarat_ensure_customer_schema();
    $phone=normalize_phone($phone);
    if(strlen($phone)<8||strlen($phone)>15) throw new RuntimeException('رقم الهاتف غير صالح.');
    $existing=customer_by_phone($phone);
    if($existing){
        $newName=trim($name)!==''?text_substr(trim($name),0,190):(string)$existing['name'];
        $newEmail=trim($email)!==''?text_substr(trim($email),0,190):($existing['email']??null);
        db()->prepare('UPDATE customers SET name=?,email=?,is_verified=1,last_login_at=NOW() WHERE id=?')->execute([$newName,$newEmail,(int)$existing['id']]);
        $id=(int)$existing['id'];
    } else {
        db()->prepare('INSERT INTO customers (phone,name,email,is_verified,is_active,last_login_at) VALUES (?,?,?,?,1,NOW())')->execute([$phone,text_substr(trim($name),0,190),trim($email)!==''?text_substr(trim($email),0,190):null,1]);
        $id=(int)db()->lastInsertId();
    }
    db()->prepare('UPDATE orders SET customer_id=? WHERE customer_id IS NULL AND customer_phone=?')->execute([$id,$phone]);
    db()->prepare('UPDATE coupon_redemptions SET customer_id=? WHERE customer_id IS NULL AND customer_phone=?')->execute([$id,$phone]);
    return customer_by_phone($phone) ?? throw new RuntimeException('تعذر حفظ حساب العميل.');
}

function wawp_chat_id(string $phone): string
{
    $p=normalize_phone($phone);
    if(str_starts_with($p,'00')) $p=substr($p,2);
    if(str_starts_with($p,'+')) $p=substr($p,1);
    if(preg_match('/^01\d{9}$/',$p)) return '20'.substr($p,1);
    return $p;
}

function wawp_api_request(string $endpoint,array $params): array
{
    $cfg=wawp_settings();
    if(!$cfg['enabled']) throw new RuntimeException('تسجيل دخول العملاء عبر WhatsApp OTP غير مفعّل.');
    if($cfg['instance_id']===''||$cfg['access_token']==='') throw new RuntimeException('أكمل Wawp Instance ID وAccess Token من إعدادات النظام.');
    $query=http_build_query(array_merge([
        'instance_id'=>$cfg['instance_id'],
        'access_token'=>$cfg['access_token'],
    ],$params));
    $url='https://api.wawp.net/v2/auth/'.$endpoint.'?'.$query;
    $raw=false; $status=0;
    if(function_exists('curl_init')){
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_HTTPHEADER=>['Accept: application/json']]);
        $raw=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_error($ch); curl_close($ch);
        if($raw===false) throw new RuntimeException('تعذر الاتصال بخدمة Wawp.'.($err!==''?' '.$err:''));
    }else{
        $context=stream_context_create(['http'=>['method'=>'GET','header'=>"Accept: application/json\r\n",'timeout'=>15,'ignore_errors'=>true]]);
        $raw=@file_get_contents($url,false,$context);
        foreach(($http_response_header??[]) as $h){if(preg_match('/^HTTP\/\S+\s+(\d+)/',$h,$m)){$status=(int)$m[1];break;}}
        if($raw===false) throw new RuntimeException('تعذر الاتصال بخدمة Wawp.');
    }
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) $data=['code'=>'error','message'=>'استجابة غير صالحة من Wawp.','raw'=>(string)$raw];
    $data['_http_status']=$status;
    if($status<200||$status>=300){
        $msg=(string)($data['message']??'');
        if($status===401) $msg='بيانات Wawp غير صحيحة. راجع Instance ID وAccess Token.';
        elseif($status===429) $msg='تم تجاوز حد طلبات التحقق مؤقتًا من Wawp. انتظر 60 ثانية ثم حاول مرة أخرى.';
        elseif($status===400 && $msg==='') $msg='رفض Wawp الطلب. راجع رقم الهاتف واتصال الـInstance وإعدادات Wawp.';
        throw new RuntimeException($msg!==''?$msg:'تعذر تنفيذ طلب Wawp.');
    }
    if(isset($data['code']) && $data['code']!=='success') throw new RuntimeException((string)($data['message']??'تعذر تنفيذ طلب Wawp.'));
    return $data;
}

function customer_send_otp(string $phone,string $code,string $purpose='login'): bool
{
    // Wawp owns the OTP generation/verification. The $code argument is retained for API compatibility.
    $cfg=wawp_settings();
    if(!$cfg['enabled']||$cfg['instance_id']===''||$cfg['access_token']==='') return false;
    try{
        $params=['chatId'=>wawp_chat_id($phone),'lang'=>$cfg['lang']];
        if($cfg['footer']!=='') $params['footer']=$cfg['footer'];
        $res=wawp_api_request('otp/send',$params);
        return (($res['code']??'')==='success');
    }catch(Throwable $e){
        error_log('Ordarat Wawp OTP send failed: '.$e->getMessage());
        return false;
    }
}

function customer_verify_wawp_otp(string $phone,string $code): array
{
    $phone=normalize_phone($phone); $code=trim($code);
    if(!preg_match('/^\d{6}$/',$code)) throw new RuntimeException('أدخل رمز التحقق المكون من 6 أرقام.');
    return wawp_api_request('otp/verify',['chatId'=>wawp_chat_id($phone),'code'=>$code]);
}

function ordarat_require_installed(bool $json = false): void
{
    if (ordarat_installed()) {
        ordarat_ensure_branch_schema();
        ordarat_ensure_customer_schema();
        return;
    }
    if ($json) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'السكربت غير مثبت بعد. افتح install.php أولاً.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: install.php');
    exit;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $configFile = ORDARAT_ROOT . '/config/database.php';
    if (!is_file($configFile)) {
        throw new RuntimeException('Database configuration not found.');
    }
    /** @var array{host:string,port:int,name:string,user:string,pass:string} $cfg */
    $cfg = require $configFile;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $host = trim((string)($cfg['host'] ?? 'localhost'));
    $port = (int)($cfg['port'] ?? 3306);
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $cfg['name']);

    try {
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], $options);
    } catch (PDOException $first) {
        // cPanel/shared hosting can have MySQL's Unix socket unavailable while
        // TCP on 127.0.0.1 is available. Retry only for the classic HY000/2002
        // socket error, and only when the configured host is localhost.
        $msg = $first->getMessage();
        $isSocketError = str_contains($msg, 'SQLSTATE[HY000] [2002]') &&
            (stripos($msg, 'No such file or directory') !== false || stripos($msg, 'Connection refused') !== false);
        if ($isSocketError && strcasecmp($host, 'localhost') === 0) {
            $fallbackDsn = sprintf('mysql:host=127.0.0.1;port=%d;dbname=%s;charset=utf8mb4', $port, $cfg['name']);
            try {
                $pdo = new PDO($fallbackDsn, $cfg['user'], $cfg['pass'], $options);
            } catch (PDOException $fallback) {
                throw new RuntimeException(
                    'Database connection failed. The configured MySQL host is localhost and the local socket is unavailable; TCP fallback to 127.0.0.1 also failed. Check config/database.php and cPanel MySQL service/credentials.',
                    0,
                    $fallback
                );
            }
        } else {
            throw $first;
        }
    }
    return $pdo;
}

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


function text_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function text_substr(string $value, int $start, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : substr($value, $start, $length);
}

function text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function money(float|int|string $value): string
{
    $n = (float)$value;
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function client_ip(): string
{
    // Do not trust X-Forwarded-For by default; shared hosting users can spoof it.
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

function rate_limit(string $bucket, int $maxAttempts, int $windowSeconds): bool
{
    $key = hash('sha256', $bucket . '|' . client_ip());
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ordarat_rl_' . $key . '.json';
    $now = time();
    $state = ['start' => $now, 'count' => 0];
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['start'], $decoded['count']) && ($now - (int)$decoded['start']) < $windowSeconds) {
            $state = ['start' => (int)$decoded['start'], 'count' => (int)$decoded['count']];
        }
    }
    $state['count']++;
    @file_put_contents($file, json_encode($state), LOCK_EX);
    if ($state['count'] > $maxAttempts) {
        return false;
    }
    // Best-effort cleanup; never fail the request because a temp file cannot be removed.
    if ($state['count'] === 1) {
        @touch($file, $now);
    }
    return true;
}

function normalize_phone(string $phone): string
{
    return preg_replace('/\D+/', '', $phone) ?: '';
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool
{
    return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function require_csrf_or_fail(?string $token, bool $json = false): void
{
    if (verify_csrf($token)) {
        return;
    }
    if ($json) {
        json_response(['ok' => false, 'message' => 'انتهت الجلسة أو رمز الحماية غير صالح. حدّث الصفحة وحاول مرة أخرى.'], 419);
    }
    http_response_code(419);
    exit('Invalid CSRF token');
}

function is_admin(): bool
{
    return admin_user() !== null;
}

function require_admin(bool $json = false): void
{
    ordarat_ensure_admin_schema();
    if (admin_user() !== null) {
        return;
    }
    if ($json) {
        json_response(['ok' => false, 'message' => 'يجب تسجيل الدخول كمدير.'], 401);
    }
    header('Location: index.php');
    exit;
}

function settings(): array
{
    static $cached = null;
    if (is_array($cached)) return $cached;
    // Customer account schema is required by the customer account system.
    // Ensure it exists before customer and Wawp authentication settings are read.
    ordarat_ensure_customer_schema();
    ordarat_ensure_branding_schema();
    ordarat_ensure_pwa_schema();
    ordarat_ensure_maps_schema();
    ordarat_ensure_coupon_schema();
    ordarat_ensure_geidea_schema();
    $row = db()->query('SELECT * FROM restaurant_settings WHERE id = 1')->fetch();
    if (!$row) {
        throw new RuntimeException('Restaurant settings are missing.');
    }
    foreach (['is_open', 'accepting_orders'] as $field) {
        $row[$field] = (bool)$row[$field];
    }
    foreach (['delivery_fee', 'min_order_amount'] as $field) {
        $row[$field] = (float)$row[$field];
    }
    return $cached = $row;
}


function ordarat_ensure_customer_analytics_indexes(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $indexes = [
        ['orders','idx_orders_customer_status_created','CREATE INDEX idx_orders_customer_status_created ON orders (customer_id, status, created_at)'],
        ['orders','idx_orders_customer_branch_created','CREATE INDEX idx_orders_customer_branch_created ON orders (customer_id, branch_id, created_at)'],
        ['order_items','idx_order_items_order_menu','CREATE INDEX idx_order_items_order_menu ON order_items (order_id, menu_item_id)'],
    ];
    foreach ($indexes as [$table,$index,$sql]) {
        $exists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=".$pdo->quote($table)." AND index_name=".$pdo->quote($index))->fetchColumn();
        if(!$exists) { try { $pdo->exec($sql); } catch (Throwable $e) { error_log('Ordarat analytics index warning: '.$e->getMessage()); } }
    }
    $done = true;
}

function ordarat_ensure_geidea_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $settingsExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='restaurant_settings'")->fetchColumn();
    if ($settingsExists) {
        $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='restaurant_settings'")->fetchAll(PDO::FETCH_COLUMN);
        $adds = [
            'geidea_enabled' => "ALTER TABLE restaurant_settings ADD COLUMN geidea_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER push_vapid_subject",
            'geidea_environment' => "ALTER TABLE restaurant_settings ADD COLUMN geidea_environment VARCHAR(20) NOT NULL DEFAULT 'test' AFTER geidea_enabled",
            'geidea_public_key' => "ALTER TABLE restaurant_settings ADD COLUMN geidea_public_key VARCHAR(255) NOT NULL DEFAULT '' AFTER geidea_environment",
            'geidea_api_password' => "ALTER TABLE restaurant_settings ADD COLUMN geidea_api_password TEXT NULL AFTER geidea_public_key",
            'geidea_currency' => "ALTER TABLE restaurant_settings ADD COLUMN geidea_currency VARCHAR(3) NOT NULL DEFAULT 'EGP' AFTER geidea_api_password",
        ];
        foreach ($adds as $column => $sql) if (!in_array($column, $cols, true)) $pdo->exec($sql);
    }
    $ordersExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='orders'")->fetchColumn();
    if ($ordersExists) {
        $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='orders'")->fetchAll(PDO::FETCH_COLUMN);
        $adds = [
            'payment_status' => "ALTER TABLE orders ADD COLUMN payment_status VARCHAR(30) NOT NULL DEFAULT 'unpaid' AFTER payment_method",
            'geidea_session_id' => "ALTER TABLE orders ADD COLUMN geidea_session_id VARCHAR(100) NULL AFTER payment_status",
            'geidea_merchant_reference' => "ALTER TABLE orders ADD COLUMN geidea_merchant_reference CHAR(36) NULL AFTER geidea_session_id",
            'geidea_order_id' => "ALTER TABLE orders ADD COLUMN geidea_order_id VARCHAR(100) NULL AFTER geidea_session_id",
            'geidea_reference' => "ALTER TABLE orders ADD COLUMN geidea_reference VARCHAR(100) NULL AFTER geidea_order_id",
            'geidea_response_code' => "ALTER TABLE orders ADD COLUMN geidea_response_code VARCHAR(30) NULL AFTER geidea_reference",
            'geidea_payment_message' => "ALTER TABLE orders ADD COLUMN geidea_payment_message VARCHAR(255) NULL AFTER geidea_response_code",
            'paid_at' => "ALTER TABLE orders ADD COLUMN paid_at DATETIME NULL AFTER geidea_payment_message",
        ];
        foreach ($adds as $column => $sql) if (!in_array($column, $cols, true)) $pdo->exec($sql);
        $idxm = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='orders' AND index_name='idx_orders_geidea_merchant_reference'")->fetchColumn();
        if (!$idxm) $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_geidea_merchant_reference (geidea_merchant_reference)");
        $idx = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='orders' AND index_name='idx_orders_geidea_session'")->fetchColumn();
        if (!$idx) $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_geidea_session (geidea_session_id)");
        $idx2 = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='orders' AND index_name='idx_orders_payment_status'")->fetchColumn();
        if (!$idx2) $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_payment_status (payment_status, created_at)");
    }
    $done = true;
}

function geidea_settings(): array
{
    ordarat_ensure_geidea_schema();
    $row = db()->query('SELECT geidea_enabled,geidea_environment,geidea_public_key,geidea_api_password,geidea_currency FROM restaurant_settings WHERE id=1')->fetch() ?: [];
    $env = strtolower(trim((string)($row['geidea_environment'] ?? 'test')));
    if (!in_array($env, ['test','production'], true)) $env = 'test';
    return [
        'enabled'=>(bool)($row['geidea_enabled'] ?? false),
        'environment'=>$env,
        'public_key'=>trim((string)($row['geidea_public_key'] ?? '')),
        'api_password'=>(string)($row['geidea_api_password'] ?? ''),
        'currency'=>strtoupper(trim((string)($row['geidea_currency'] ?? 'EGP'))) ?: 'EGP',
        'api_base'=>$env==='production' ? 'https://api.merchant.geidea.net' : 'https://api.merchant.geidea.net',
        'checkout_js'=>'https://www.merchant.geidea.net/hpp/geideaCheckout.min.js',
    ];
}

function ordarat_current_origin(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $scheme = $https ? 'https' : 'http';
    $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    return $host !== '' ? $scheme . '://' . $host : '';
}

function geidea_uuid_v4(): string
{
    $b=random_bytes(16); $b[6]=chr((ord($b[6])&0x0f)|0x40); $b[8]=chr((ord($b[8])&0x3f)|0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));
}

function geidea_signature(string $publicKey, float $amount, string $currency, string $merchantReferenceId, string $apiPassword, string $timestamp): string
{
    $amountStr = number_format($amount, 2, '.', '');
    $data = $publicKey . $amountStr . $currency . $merchantReferenceId . $timestamp;
    return base64_encode(hash_hmac('sha256', $data, $apiPassword, true));
}

function geidea_callback_signature(string $publicKey, float $amount, string $currency, string $orderId, string $status, string $merchantReferenceId, string $timestamp, string $apiPassword): string
{
    $amountStr = number_format($amount, 2, '.', '');
    $data = $publicKey . $amountStr . $currency . $orderId . $status . $merchantReferenceId . $timestamp;
    return base64_encode(hash_hmac('sha256', $data, $apiPassword, true));
}

function geidea_create_session_for_order(int $orderId): array
{
    $cfg = settings();
    $g = geidea_settings();
    if (!$g['enabled']) throw new RuntimeException('الدفع الإلكتروني عبر Geidea غير مفعّل حاليًا.');
    if ($g['public_key']==='' || $g['api_password']==='') throw new RuntimeException('أكمل Merchant Public Key وAPI Password من إعدادات Geidea أولًا.');
    $order = order_with_items($orderId);
    if (!$order) throw new RuntimeException('الطلب غير موجود.');
    if ((string)$order['payment_method'] !== 'card') throw new RuntimeException('هذا الطلب غير مضبوط على الدفع الإلكتروني.');
    if ((string)($order['payment_status'] ?? 'unpaid') === 'paid') throw new RuntimeException('هذا الطلب مدفوع بالفعل.');
    $origin = ordarat_current_origin();
    if ($origin==='') throw new RuntimeException('تعذر تحديد رابط الموقع الآمن لإنشاء جلسة الدفع.');
    $timestamp = date('Y/m/d H:i:s');
    $merchantReference = trim((string)($order['geidea_merchant_reference'] ?? ''));
    if ($merchantReference==='') $merchantReference=geidea_uuid_v4();
    $signature = geidea_signature($g['public_key'], (float)$order['total'], $g['currency'], $merchantReference, $g['api_password'], $timestamp);
    $items=[];
    foreach (($order['items'] ?? []) as $it) {
        $items[]=['merchantItemId'=>(string)($it['menu_item_id']??$it['id']??'item'),'name'=>(string)($it['item_name']??$it['name']??'صنف'),'count'=>(int)($it['quantity']??1),'price'=>(float)($it['unit_price']??0)];
    }
    $body=[
        'amount'=>number_format((float)$order['total'],2,'.',''),
        'currency'=>$g['currency'],
        'timestamp'=>$timestamp,
        'merchantReferenceId'=>$merchantReference,
        'signature'=>$signature,
        'paymentOperation'=>'Pay',
        'language'=>'ar',
        'callbackUrl'=>$origin.'/api.php?action=geidea_callback',
        'returnUrl'=>$origin.'/index.php?payment=geidea&order='.rawurlencode((string)$order['order_number']),
        'customer'=>['phoneNumber'=>(string)$order['customer_phone'],'firstName'=>(string)$order['customer_name']],
        'order'=>['items'=>$items],
    ];
    $url=$g['api_base'].'/payment-intent/api/v2/direct/session';
    $ch=curl_init($url);
    if(!$ch) throw new RuntimeException('تعذر تهيئة اتصال Geidea.');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],CURLOPT_USERPWD=>$g['public_key'].':'.$g['api_password'],CURLOPT_POSTFIELDS=>json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_error($ch); curl_close($ch);
    if($raw===false||$err!=='') throw new RuntimeException('تعذر الاتصال بخدمة Geidea: '.$err);
    $res=json_decode((string)$raw,true);
    if($http<200||$http>=300||!is_array($res)||empty($res['session']['id'])) {
        error_log('Ordarat Geidea create session failed: HTTP '.$http.' '.substr((string)$raw,0,1000));
        throw new RuntimeException((string)($res['responseMessage']??$res['detailedResponseMessage']??'تعذر إنشاء جلسة الدفع عبر Geidea.'));
    }
    $sessionId=(string)$res['session']['id'];
    $pdo=db();
    $pdo->prepare("UPDATE orders SET payment_status='pending',geidea_session_id=?,geidea_merchant_reference=?,geidea_order_id=?,geidea_reference=? WHERE id=?")->execute([$sessionId,$merchantReference,(string)($res['session']['orderId']??$res['session']['id']??''),(string)($res['session']['merchantReferenceId']??$merchantReference),$orderId]);
    return ['session_id'=>$sessionId,'order_number'=>$merchantReference];
}

function geidea_process_callback(array $payload): array
{
    $g=geidea_settings();
    $amount=(float)($payload['orderAmount']??$payload['amount']??$payload['OrderAmount']??0);
    $currency=strtoupper((string)($payload['orderCurrency']??$payload['currency']??$payload['OrderCurrency']??''));
    $orderId=(string)($payload['orderId']??$payload['OrderId']??'');
    $status=(string)($payload['orderStatus']??$payload['status']??$payload['OrderStatus']??'');
    $merchantRef=(string)($payload['merchantReferenceId']??$payload['merchantRefrenceId']??$payload['MerchantReferenceId']??'');
    $timestamp=(string)($payload['timestamp']??$payload['timeStamp']??$payload['Timestamp']??'');
    $signature=(string)($payload['signature']??$payload['Signature']??'');
    $responseCode=(string)($payload['responseCode']??$payload['ResponseCode']??'');
    $responseMessage=(string)($payload['responseMessage']??$payload['ResponseMessage']??'');
    $detailCode=(string)($payload['detailedResponseCode']??$payload['detailResponseCode']??$payload['DetailedResponseCode']??'');
    $detailMessage=(string)($payload['detailedResponseMessage']??$payload['detailResponseMessage']??$payload['DetailedResponseMessage']??'');
    if($g['public_key']!=='' && $g['api_password']!=='') {
        if($signature==='' || $timestamp==='') throw new RuntimeException('Geidea callback signature is missing.');
        $expected=geidea_callback_signature($g['public_key'],$amount,$currency,$orderId,$status,$merchantRef,$timestamp,$g['api_password']);
        if(!hash_equals($expected,$signature)) throw new RuntimeException('Geidea callback signature mismatch.');
    }
    if($merchantRef==='') throw new RuntimeException('Geidea callback missing merchant reference.');
    $st=db()->prepare('SELECT * FROM orders WHERE geidea_merchant_reference=? OR order_number=? ORDER BY id DESC LIMIT 1');$st->execute([$merchantRef,$merchantRef]);$order=$st->fetch();
    if(!$order) throw new RuntimeException('الطلب المرتبط بعملية Geidea غير موجود.');
    $expectedAmount=round((float)$order['total'],2);
    if($currency!=='' && $currency!==$g['currency']) throw new RuntimeException('Geidea callback currency mismatch.');
    if(abs($amount-$expectedAmount)>0.009) throw new RuntimeException('Geidea callback amount mismatch.');
    $success=($responseCode==='000' && ($responseMessage===''||strcasecmp($responseMessage,'Success')===0) && ($detailCode===''||$detailCode==='000'));
    $pdo=db();
    if($success){
        $pdo->prepare("UPDATE orders SET payment_status='paid',paid_at=COALESCE(paid_at,NOW()),geidea_order_id=?,geidea_reference=?,geidea_response_code=?,geidea_payment_message=? WHERE id=?")->execute([$orderId,$payload['reference']??$merchantRef,$responseCode,$detailMessage?:$responseMessage,(int)$order['id']]);
    } else {
        $pdo->prepare("UPDATE orders SET payment_status='failed',geidea_order_id=?,geidea_reference=?,geidea_response_code=?,geidea_payment_message=? WHERE id=? AND payment_status<>'paid'")->execute([$orderId,$payload['reference']??$merchantRef,$responseCode,$detailMessage?:$responseMessage,(int)$order['id']]);
    }
    return ['ok'=>true,'paid'=>$success,'order_number'=>$merchantRef];
}

function ordarat_ensure_internal_orders_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $exists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='orders'")->fetchColumn();
    if (!$exists) return;
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='orders'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('order_source', $cols, true)) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN order_source VARCHAR(30) NOT NULL DEFAULT 'online' AFTER status");
    }
    $idx = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='orders' AND index_name='idx_orders_source_created'")->fetchColumn();
    if (!$idx) $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_source_created (order_source, created_at)");
    $done = true;
}

function admin_create_internal_order(array $data): array
{
    ordarat_ensure_internal_orders_schema();
    ordarat_ensure_customer_schema();
    ordarat_ensure_branch_schema();
    if (!admin_has_permission('orders_manage')) throw new RuntimeException('ليس لديك صلاحية إنشاء الطلبات.');

    $cfg = settings();
    $branchId = (int)($data['branch_id'] ?? 0);
    $branch = branch_by_id($branchId, true);
    if (!$branch || !$branch['accepting_orders']) throw new RuntimeException('الفرع المختار غير متاح لاستقبال الطلبات.');
    if (!admin_branch_scope_all() && !in_array($branchId, admin_allowed_branch_ids(), true)) throw new RuntimeException('لا يمكنك إنشاء طلب لهذا الفرع.');

    $name = text_substr(trim((string)($data['customer_name'] ?? '')), 0, 100);
    $phone = normalize_phone((string)($data['customer_phone'] ?? ''));
    $email = text_substr(trim((string)($data['customer_email'] ?? '')), 0, 190);
    $address = text_substr(trim((string)($data['customer_address'] ?? '')), 0, 600);
    $floor = text_substr(trim((string)($data['building_floor'] ?? '')), 0, 190);
    $notes = text_substr(trim((string)($data['customer_notes'] ?? '')), 0, 2000);
    $latitude = ($data['latitude'] ?? '') !== '' ? (float)$data['latitude'] : null;
    $longitude = ($data['longitude'] ?? '') !== '' ? (float)$data['longitude'] : null;
    $orderType = in_array((string)($data['order_type'] ?? 'delivery'), ['delivery','pickup','dinein'], true) ? (string)$data['order_type'] : 'delivery';
    $paymentMethod = in_array((string)($data['payment_method'] ?? 'cash'), ['cash','vodafone_cash','card'], true) ? (string)$data['payment_method'] : 'cash';
    $status = in_array((string)($data['status'] ?? 'pending'), ['pending','preparing','delivering','completed','cancelled'], true) ? (string)$data['status'] : 'pending';
    if (text_len($name) < 2) throw new RuntimeException('اسم العميل مطلوب.');
    if (strlen($phone) < 8 || strlen($phone) > 15) throw new RuntimeException('رقم هاتف العميل غير صالح.');
    if ($orderType === 'delivery' && text_len($address) < 5) throw new RuntimeException('عنوان التوصيل مطلوب للطلبات الدليفري.');

    $zone = null; $zoneId = 0;
    if ($orderType === 'delivery') {
        if ($latitude !== null && $longitude !== null && $latitude >= -90 && $latitude <= 90 && $longitude >= -180 && $longitude <= 180) {
            $zone = branch_zone_for_point($branchId, $latitude, $longitude, true);
            if ($zone) $zoneId = (int)$zone['id'];
        }
        if (!$zone && (int)($data['zone_id'] ?? 0) > 0) {
            $zone = branch_zone_by_id($branchId, (int)$data['zone_id'], true);
            if ($zone) $zoneId = (int)$zone['id'];
        }
        $zones = branch_delivery_zones($branchId, true);
        if ($zones && !$zone) throw new RuntimeException('حدد منطقة التوصيل أو موقع العميل داخل نطاق الفرع.');
    }

    $rawCart = is_array($data['cart'] ?? null) ? $data['cart'] : [];
    if (!$rawCart || count($rawCart) > 60) throw new RuntimeException('أضف أصنافًا صحيحة للطلب.');
    $normalized=[]; $subtotal=0.0;
    foreach ($rawCart as $raw) {
        if (!is_array($raw)) continue;
        $itemId=(int)($raw['item_id']??0); $qty=max(1,min(99,(int)($raw['quantity']??1)));
        if ($itemId<=0) continue;
        $st=db()->prepare('SELECT m.id,m.name,m.base_price,m.is_available FROM menu_items m JOIN categories c ON c.id=m.category_id WHERE m.id=? AND c.is_active=1 LIMIT 1');
        $st->execute([$itemId]); $item=$st->fetch();
        if (!$item || !(bool)$item['is_available']) throw new RuntimeException('أحد الأصناف غير متاح حاليًا.');
        $unit=(float)$item['base_price']; $sizeName=null; $sizeId=(int)($raw['size_id']??0);
        $sizeCount=db()->prepare('SELECT COUNT(*) FROM menu_sizes WHERE menu_item_id=?'); $sizeCount->execute([$itemId]);
        if ((int)$sizeCount->fetchColumn()>0 && $sizeId<=0) throw new RuntimeException('اختر الحجم للصنف: '.$item['name']);
        if ($sizeId>0) { $ss=db()->prepare('SELECT id,name,price FROM menu_sizes WHERE id=? AND menu_item_id=? LIMIT 1');$ss->execute([$sizeId,$itemId]);$size=$ss->fetch();if(!$size)throw new RuntimeException('الحجم المختار غير صالح.');$unit=(float)$size['price'];$sizeName=$size['name']; }
        $addons=[]; $addonIds=array_values(array_unique(array_map('intval',is_array($raw['addon_ids']??null)?$raw['addon_ids']:[])));
        if($addonIds){$ph=implode(',',array_fill(0,count($addonIds),'?'));$as=db()->prepare("SELECT a.id,a.name,a.price FROM menu_item_addons mia JOIN addons a ON a.id=mia.addon_id WHERE mia.menu_item_id=? AND a.is_active=1 AND a.id IN ($ph)");$as->execute(array_merge([$itemId],$addonIds));$rows=$as->fetchAll();if(count($rows)!==count($addonIds))throw new RuntimeException('إحدى الإضافات المختارة غير متاحة.');foreach($rows as $a){$price=(float)$a['price'];$unit+=$price;$addons[]=['name'=>$a['name'],'price'=>$price];}}
        $line=round($unit*$qty,2);$subtotal+= $line;
        $normalized[]=['menu_item_id'=>$itemId,'item_name'=>$item['name'],'size_name'=>$sizeName,'unit_price'=>round($unit,2),'quantity'=>$qty,'line_total'=>$line,'notes'=>text_substr(trim((string)($raw['notes']??'')),0,1000),'addons'=>$addons];
    }
    $subtotal=round($subtotal,2); if($subtotal<=0)throw new RuntimeException('قيمة الطلب غير صالحة.');
    if($subtotal<(float)$branch['min_order_amount'])throw new RuntimeException('الحد الأدنى للطلب هو '.money($branch['min_order_amount']).' '.$cfg['currency'].'.');

    $couponCode=strtoupper(trim((string)($data['coupon_code']??'')));$discount=0.0;$lockedCoupon=null;
    $pdo=db();
    if($couponCode!==''){$cs=$pdo->prepare('SELECT * FROM coupons WHERE code=? AND is_active=1 LIMIT 1');$cs->execute([$couponCode]);$coupon=$cs->fetch();if(!$coupon)throw new RuntimeException('كوبون الخصم غير صالح.');if(!empty($coupon['expires_at'])&&strtotime((string)$coupon['expires_at'])<=time())throw new RuntimeException('انتهت صلاحية الكوبون.');if((int)$coupon['usage_limit']>0&&(int)$coupon['usage_count']>=(int)$coupon['usage_limit'])throw new RuntimeException('تم الوصول للحد الأقصى لاستخدام الكوبون.');if(!empty($coupon['first_order_only'])){$fs=$pdo->prepare("SELECT COUNT(*) FROM orders WHERE customer_phone=? AND status<>'cancelled'");$fs->execute([$phone]);if((int)$fs->fetchColumn()>0)throw new RuntimeException('هذا الكوبون متاح لأول طلب فقط.');}if($subtotal<(float)$coupon['min_order_amount'])throw new RuntimeException('الطلب لا يحقق الحد الأدنى للكوبون.');$discount=min($subtotal,round($subtotal*((float)$coupon['discount_percent']/100),2));}
    $deliveryFee=$orderType==='delivery'?(float)($zone['delivery_fee']??$branch['delivery_fee']):0.0;$total=max(0,round($subtotal-$discount+$deliveryFee,2));
    $estimate=$orderType==='delivery'?(int)preg_replace('/\D+/','',(string)$branch['estimated_delivery_time']):15;if($estimate<=0)$estimate=$orderType==='delivery'?30:15;
    $customer=customer_upsert($phone,$name,$email);$customerId=(int)$customer['id'];
    $pdo->beginTransaction();
    try{
        if($couponCode!==''){$lock=$pdo->prepare('SELECT * FROM coupons WHERE code=? AND is_active=1 LIMIT 1 FOR UPDATE');$lock->execute([$couponCode]);$lockedCoupon=$lock->fetch();if(!$lockedCoupon)throw new RuntimeException('كوبون الخصم لم يعد صالحًا.');if((int)$lockedCoupon['usage_limit']>0&&(int)$lockedCoupon['usage_count']>=(int)$lockedCoupon['usage_limit'])throw new RuntimeException('تم الوصول للحد الأقصى لاستخدام الكوبون.');$discount=min($subtotal,round($subtotal*((float)$lockedCoupon['discount_percent']/100),2));$total=max(0,round($subtotal-$discount+$deliveryFee,2));}
        $prefix=preg_replace('/[^A-Za-z0-9_-]/','',(string)$cfg['order_prefix'])?:'OR';$orderNumber=$prefix.'-'.date('ymd').'-'.strtoupper(substr(bin2hex(random_bytes(4)),0,6));
        $inserted=false;
        for($attempt=0;$attempt<3;$attempt++){
            try{$st=$pdo->prepare('INSERT INTO orders (order_number,customer_id,branch_id,branch_name,zone_id,zone_district,zone_name,customer_name,customer_phone,customer_address,latitude,longitude,building_floor,customer_notes,order_type,payment_method,status,order_source,subtotal,delivery_fee,discount,total,coupon_code,estimated_time_minutes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$st->execute([$orderNumber,$customerId,$branch['id'],$branch['name'],$zone?$zone['id']:null,$zone['district']??'',$zone['sub_district']??'',$name,$phone,$orderType==='delivery'?$address:'',$latitude,$longitude,$floor,$notes,$orderType,$paymentMethod,$status,'admin',$subtotal,$deliveryFee,$discount,$total,$couponCode?:null,$estimate]);$orderId=(int)$pdo->lastInsertId();$inserted=true;break;}catch(PDOException $e){if((string)$e->getCode()!=='23000'||$attempt===2)throw $e;$orderNumber=$prefix.'-'.date('ymd').'-'.strtoupper(substr(bin2hex(random_bytes(6)),0,8));}}
        if(!$inserted)throw new RuntimeException('تعذر إنشاء رقم طلب فريد.');
        $oi=$pdo->prepare('INSERT INTO order_items (order_id,menu_item_id,item_name,size_name,unit_price,quantity,line_total,notes) VALUES (?,?,?,?,?,?,?,?)');$oa=$pdo->prepare('INSERT INTO order_item_addons (order_item_id,addon_name,addon_price) VALUES (?,?,?)');
        foreach($normalized as $it){$oi->execute([$orderId,$it['menu_item_id'],$it['item_name'],$it['size_name'],$it['unit_price'],$it['quantity'],$it['line_total'],$it['notes']]);$oid=(int)$pdo->lastInsertId();foreach($it['addons'] as $a)$oa->execute([$oid,$a['name'],$a['price']]);}
        if($lockedCoupon){$pdo->prepare('UPDATE coupons SET usage_count=usage_count+1 WHERE id=?')->execute([(int)$lockedCoupon['id']]);}
        if($address!==''){
            $chk=$pdo->prepare('SELECT id FROM customer_addresses WHERE customer_id=? AND address=? LIMIT 1');$chk->execute([$customerId,$address]);
            if(!(int)$chk->fetchColumn())$pdo->prepare('INSERT INTO customer_addresses (customer_id,label,address,building_floor,notes,branch_id,zone_id,zone_district,zone_name,latitude,longitude,is_default) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$customerId,'الكول سنتر',$address,$floor,$notes,$branchId,$zone?$zone['id']:null,$zone['district']??'',$zone['sub_district']??'',$latitude,$longitude,1]);
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $order=order_with_items($orderId); return ['order_id'=>$orderId,'order_number'=>$orderNumber,'order'=>$order,'whatsapp_url'=>whatsapp_order_url($order,$cfg)];
}

function ordarat_ensure_coupon_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'coupons'")->fetchColumn();
    if (!$tableExists) return;
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'coupons'")->fetchAll(PDO::FETCH_COLUMN);
    $adds = [
        'usage_limit' => "ALTER TABLE coupons ADD COLUMN usage_limit INT UNSIGNED NOT NULL DEFAULT 0 AFTER min_order_amount",
        'usage_count' => "ALTER TABLE coupons ADD COLUMN usage_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER usage_limit",
        'expires_at' => "ALTER TABLE coupons ADD COLUMN expires_at DATETIME NULL AFTER usage_count",
        'first_order_only' => "ALTER TABLE coupons ADD COLUMN first_order_only TINYINT(1) NOT NULL DEFAULT 0 AFTER expires_at",
    ];
    $addedUsageCount = false;
    foreach ($adds as $column => $sql) {
        if (!in_array($column, $cols, true)) {
            $pdo->exec($sql);
            if ($column === 'usage_count') {
                $addedUsageCount = true;
            }
        }
    }
    // Backfill only after the usage_count column has actually been created.
    if ($addedUsageCount) {
        $pdo->exec("UPDATE coupons c SET usage_count = (SELECT COUNT(*) FROM orders o WHERE o.coupon_code = c.code AND o.status <> 'cancelled')");
    }
    $done = true;
}

function ordarat_ensure_menu_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed()) return;
    if (ordarat_schema_ready()) { $done = true; return; }
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'menu_items'")->fetchColumn();
    if (!$tableExists) return;
    $cols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'menu_items'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('is_slider', $cols, true)) {
        $pdo->exec("ALTER TABLE menu_items ADD COLUMN is_slider TINYINT(1) NOT NULL DEFAULT 0 AFTER is_new");
    }
    $done = true;
}

function categories(bool $activeOnly = true): array
{
    $sql = 'SELECT * FROM categories' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name';
    return db()->query($sql)->fetchAll();
}

function ordarat_is_drink_item(array $item): bool
{
    $category = trim((string)($item['category_name'] ?? $item['category'] ?? ''));
    $name = trim((string)($item['name'] ?? ''));
    $text = function_exists('mb_strtolower') ? mb_strtolower($category . ' ' . $name, 'UTF-8') : strtolower($category . ' ' . $name);
    $text = preg_replace('/[\s\-_]+/u', ' ', $text) ?? $text;

    // Category-first classification. Covers the restaurant's current English/Arabic
    // beverage naming plus common drink terms, while avoiding food/dessert categories.
    $drinkPattern = '/(?:beverage|beverages|drink|drinks|hot specialty|coffee|tea|iced|juice|mojito|smoothie|milkshake|frappe|latte|espresso|cappuccino|americano|مشروبات|مشروب|قهوة|شاي|عصير|موهيتو|ميلك شيك|سموزي|لاتيه|اسبريسو|إسبريسو|كابتشينو|امريكانو|أمريكانو|فرابيه)/ui';
    return (bool)preg_match($drinkPattern, $text);
}

function addons(bool $activeOnly = true): array
{
    $sql = 'SELECT * FROM addons' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, id';
    $rows = db()->query($sql)->fetchAll();
    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['price'] = (float)$row['price'];
        $row['is_active'] = (bool)$row['is_active'];
    }
    return $rows;
}


function ordarat_normalize_item_filename(string $value): string
{
    $value = pathinfo($value, PATHINFO_FILENAME);
    $value = trim($value);
    $value = preg_replace('/\s*[\(\[\{]\s*\d+\s*[\)\]\}]\s*$/u', '', $value) ?? $value;
    $value = preg_replace('/(?:[\s_-]+)(?:copy|نسخة|صورة|image)\s*\d*$/iu', '', $value) ?? $value;
    $value = preg_replace('/^\s*\d+[\s._-]+/u', '', $value) ?? $value;
    $value = text_lower($value);
    $value = strtr($value, [
        'أ'=>'ا','إ'=>'ا','آ'=>'ا','ٱ'=>'ا','ى'=>'ي','ئ'=>'ي','ؤ'=>'و','ة'=>'ه','ـ'=>'',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
    ]);
    $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? $value;
    $value = str_replace(['ـ','’','“','”','"',"'"], '', $value);
    $value = preg_replace('/[\s\-_,.\/\\|+&]+/u', ' ', $value) ?? $value;
    $value = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $value) ?? $value;
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    return trim($value);
}

function ordarat_match_tokens(string $value): array
{
    $key = ordarat_normalize_item_filename($value);
    if ($key === '') return [];
    $parts = preg_split('/\s+/u', $key, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $stop = ['رول','قطعه','قطع','pcs','pc','من','او','و','the','from','roll','box','to','go'];
    $out = [];
    foreach ($parts as $part) {
        if ($part === '' || in_array($part, $stop, true)) continue;
        $out[$part] = true;
    }
    return array_keys($out);
}

function ordarat_similarity_score(string $a, string $b): float
{
    $aKey = ordarat_normalize_item_filename($a);
    $bKey = ordarat_normalize_item_filename($b);
    if ($aKey === '' || $bKey === '') return 0.0;
    if ($aKey === $bKey) return 100.0;

    similar_text($aKey, $bKey, $pct);
    $aTokens = ordarat_match_tokens($a);
    $bTokens = ordarat_match_tokens($b);
    $shared = count(array_intersect($aTokens, $bTokens));
    $union = count(array_unique(array_merge($aTokens, $bTokens)));
    $jaccard = $union ? ($shared / $union) * 100.0 : 0.0;

    $contain = (strpos($aKey, $bKey) !== false || strpos($bKey, $aKey) !== false) ? 100.0 : 0.0;
    return max($pct * 0.55 + $jaccard * 0.45, $contain * 0.85 + $pct * 0.15);
}

function ordarat_image_extension_from_upload(array $file): string
{
    $name = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','webp'], true)) {
        throw new RuntimeException('الصور المسموحة: JPG, JPEG, PNG, WEBP فقط.');
    }
    return $ext === 'jpeg' ? 'jpg' : $ext;
}

function ordarat_image_mime_is_safe(string $tmp, string $ext): bool
{
    if (!is_file($tmp)) return false;
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $allowed = ['jpg'=>['image/jpeg'],'png'=>['image/png'],'webp'=>['image/webp']];
    return in_array($mime, $allowed[$ext] ?? [], true);
}

function ordarat_match_uploaded_image_to_items(array $files): array
{
    $items = db()->query('SELECT id,name,image_path FROM menu_items ORDER BY id')->fetchAll();
    $normalized = [];
    foreach ($items as $item) {
        $key = ordarat_normalize_item_filename((string)$item['name']);
        if ($key !== '') $normalized[$key][] = $item;
    }

    $uploadDir = ORDARAT_ROOT . '/uploads/menu';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('تعذر إنشاء مجلد صور المنيو.');
    }

    $matched=[]; $unmatched=[]; $errors=[]; $used=[];
    foreach ($files as $idx=>$file) {
        if (!is_array($file)) continue;
        $err=(int)($file['error']??UPLOAD_ERR_NO_FILE);
        if($err!==UPLOAD_ERR_OK){$errors[]='ملف رقم '.($idx+1).' لم يتم رفعه بشكل صحيح.';continue;}
        $tmp=(string)($file['tmp_name']??''); $orig=(string)($file['name']??'');
        try{$ext=ordarat_image_extension_from_upload($file);}catch(Throwable $e){$errors[]=$orig.': '.$e->getMessage();continue;}
        if(!ordarat_image_mime_is_safe($tmp,$ext)){$errors[]='الملف '.$orig.' ليس صورة صالحة.';continue;}
        $size=(int)($file['size']??0); if($size<=0||$size>8*1024*1024){$errors[]='الصورة '.$orig.' يجب ألا تتجاوز 8MB.';continue;}

        $key=ordarat_normalize_item_filename($orig); $item=null;
        if(isset($normalized[$key]) && count($normalized[$key])===1) $item=$normalized[$key][0];

        if(!$item){
            $best=null;$bestScore=0.0;
            foreach($items as $candidate){
                if(isset($used[(int)$candidate['id']])) continue;
                $score=ordarat_similarity_score($orig,(string)$candidate['name']);
                if($score>$bestScore){$bestScore=$score;$best=$candidate;}
            }
            // Exact-ish filenames are accepted aggressively; fuzzy matches require a strong margin.
            if($best && $bestScore>=78.0) $item=$best;
        }
        if(!$item){$unmatched[]=['file'=>$orig];continue;}
        if(isset($used[(int)$item['id']])){$unmatched[]=['file'=>$orig];continue;}
        $used[(int)$item['id']]=true;

        $safeBase=preg_replace('/[^\p{L}\p{N}_-]+/u','-',trim((string)$item['name']))??('item-'.$item['id']);
        $safeBase=trim($safeBase,'-_'); if($safeBase==='')$safeBase='item-'.$item['id'];
        $filename=$safeBase.'-'.$item['id'].'.'.$ext; $dest=$uploadDir.'/'.$filename;
        if(!move_uploaded_file($tmp,$dest) && !@rename($tmp,$dest)){$errors[]='تعذر حفظ الصورة الخاصة بـ '.$item['name'].'.';continue;}
        @chmod($dest,0644); $relative='uploads/menu/'.$filename;
        db()->prepare('UPDATE menu_items SET image_path=?, updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$relative,(int)$item['id']]);
        $matched[]=['file'=>$orig,'item'=>$item['name'],'path'=>$relative];
    }
    return ['matched'=>$matched,'unmatched'=>$unmatched,'errors'=>$errors,'total'=>count($files)];
}

function menu_items(bool $availableOnly = false): array
{
    $total = 0;
    return menu_items_page(1, 0, $total, $availableOnly);
}

/**
 * Load menu items with optional server-side pagination.
 * $perPage = 0 means no pagination.
 */
function menu_items_page(int $page, int $perPage, int &$total, bool $availableOnly = false, string $categoryId = '', string $search = '', string $availability = 'all', int $itemId = 0): array
{
    ordarat_ensure_menu_schema();
    $page = max(1, $page);
    $perPage = max(0, $perPage);
    $where = ['1=1'];
    $params = [];
    if ($availableOnly) $where[] = 'm.is_available = 1 AND c.is_active = 1';
    if ($categoryId !== '') { $where[] = 'm.category_id = ?'; $params[] = $categoryId; }
    if ($search !== '') { $where[] = '(m.name LIKE ? OR m.description LIKE ?)'; $like = '%'.$search.'%'; $params[] = $like; $params[] = $like; }
    if ($availability === 'available') $where[] = 'm.is_available = 1';
    elseif ($availability === 'unavailable') $where[] = 'm.is_available = 0';
    if ($itemId > 0) { $where[] = 'm.id = ?'; $params[] = $itemId; }
    $whereSql = ' WHERE '.implode(' AND ',$where);

    $totalStmt = db()->prepare("SELECT COUNT(*) FROM menu_items m JOIN categories c ON c.id = m.category_id{$whereSql}");
    $totalStmt->execute($params);
    $total = (int)$totalStmt->fetchColumn();

    $sql = 'SELECT m.*, c.name AS category_name, c.icon AS category_icon
            FROM menu_items m JOIN categories c ON c.id = m.category_id' . $whereSql .
           ' ORDER BY c.sort_order, m.sort_order, m.id';
    $queryParams = $params;
    if ($perPage > 0) {
        $offset = ($page - 1) * $perPage;
        $sql .= ' LIMIT ? OFFSET ?';
        $queryParams[] = $perPage; $queryParams[] = $offset;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($queryParams);
    $items = $stmt->fetchAll();
    if (!$items) {
        return [];
    }

    $ids = array_map(fn($r) => (int)$r['id'], $items);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $stmt = db()->prepare("SELECT id, menu_item_id, name, price, sort_order FROM menu_sizes WHERE menu_item_id IN ($placeholders) ORDER BY sort_order, id");
    $stmt->execute($ids);
    $sizesByItem = [];
    foreach ($stmt->fetchAll() as $size) {
        $size['id'] = (int)$size['id'];
        $size['menu_item_id'] = (int)$size['menu_item_id'];
        $size['price'] = (float)$size['price'];
        $sizesByItem[$size['menu_item_id']][] = $size;
    }

    $stmt = db()->prepare("SELECT mia.menu_item_id, a.id, a.name, a.price
                           FROM menu_item_addons mia JOIN addons a ON a.id = mia.addon_id
                           WHERE mia.menu_item_id IN ($placeholders) AND a.is_active = 1
                           ORDER BY a.sort_order, a.id");
    $stmt->execute($ids);
    $addonsByItem = [];
    foreach ($stmt->fetchAll() as $addon) {
        $addon['menu_item_id'] = (int)$addon['menu_item_id'];
        $addon['id'] = (int)$addon['id'];
        $addon['price'] = (float)$addon['price'];
        $addonsByItem[$addon['menu_item_id']][] = $addon;
    }

    foreach ($items as &$item) {
        $id = (int)$item['id'];
        $item['id'] = $id;
        $item['base_price'] = (float)$item['base_price'];
        foreach (['is_available','is_popular','is_spicy','is_new','is_slider'] as $flag) {
            $item[$flag] = (bool)$item[$flag];
        }
        $item['sizes'] = $sizesByItem[$id] ?? [];
        $item['addons'] = $addonsByItem[$id] ?? [];
    }
    unset($item);
    return $items;
}

function admin_pagination(int $page, int $total, int $perPage, string $param = 'page', string $noun = 'طلب'): string
{
    $totalPages = $perPage > 0 ? (int)ceil($total / $perPage) : 1;
    if ($totalPages <= 1) return '';
    $page = min(max(1, $page), $totalPages);
    $html = '<nav class="admin-pagination" data-pagination="'.e($param).'" aria-label="التنقل بين الصفحات">';
    if ($page > 1) $html .= '<button type="button" class="page-btn" data-page="'.($page-1).'">السابق</button>';
    $start = max(1, $page - 2); $end = min($totalPages, $page + 2);
    if ($start > 1) $html .= '<button type="button" class="page-btn" data-page="1">1</button>'.($start > 2 ? '<span class="page-gap">…</span>' : '');
    for ($i=$start; $i<=$end; $i++) {
        $html .= '<button type="button" class="page-btn'.($i===$page?' active':'').'" data-page="'.$i.'">'.$i.'</button>';
    }
    if ($end < $totalPages) $html .= ($end < $totalPages-1 ? '<span class="page-gap">…</span>' : '').'<button type="button" class="page-btn" data-page="'.$totalPages.'">'.$totalPages.'</button>';
    if ($page < $totalPages) $html .= '<button type="button" class="page-btn" data-page="'.($page+1).'">التالي</button>';
    $html .= '<small>صفحة '.$page.' من '.$totalPages.' • '.$total.' '.e($noun).'</small></nav>';
    return $html;
}

function menu_item_by_id(int $id): ?array
{
    ordarat_ensure_menu_schema();
    foreach (menu_items(false) as $item) {
        if ($item['id'] === $id) {
            return $item;
        }
    }
    return null;
}

function admin_post_hidden(string $action, string $tab, string $csrf): string
{
    return '<input type="hidden" name="csrf" value="'.e($csrf).'"><input type="hidden" name="action" value="'.e($action).'"><input type="hidden" name="return_tab" value="'.e($tab).'">';
}

function order_status_class(string $status): string
{
    return 'status-' . preg_replace('/[^a-z]/', '', $status);
}

function order_status_label(string $status): string
{
    return [
        'pending' => 'جديد / قيد الانتظار',
        'preparing' => 'جاري التحضير',
        'delivering' => 'خرج للتوصيل',
        'completed' => 'مكتمل',
        'cancelled' => 'ملغي',
    ][$status] ?? $status;
}

function order_source_label(string $source): string
{
    return ['online'=>'🌐 أونلاين','admin'=>'☎️ كول سنتر','phone'=>'☎️ هاتف','pos'=>'🏪 POS'][$source] ?? $source;
}

function order_type_label(string $type): string
{
    return ['delivery' => 'توصيل', 'pickup' => 'استلام من الفرع', 'dinein' => 'داخل المطعم'][$type] ?? $type;
}

function payment_label(string $method): string
{
    return ['cash' => 'كاش', 'vodafone_cash' => 'فودافون كاش', 'card' => 'كارت'][$method] ?? $method;
}

function order_with_items(int $orderId): ?array
{
    // Include branch contact data with the order so WhatsApp routing never
    // reads undefined array keys. This also keeps AJAX/admin rendering safe.
    $stmt = db()->prepare('SELECT o.*, b.whatsapp_number AS branch_whatsapp, b.phone AS branch_phone FROM orders o LEFT JOIN branches b ON b.id = o.branch_id WHERE o.id = ?');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll();
    $itemIds = array_map(fn($r) => (int)$r['id'], $items);
    $addonsMap = [];
    if ($itemIds) {
        $ph = implode(',', array_fill(0, count($itemIds), '?'));
        $stmt = db()->prepare("SELECT * FROM order_item_addons WHERE order_item_id IN ($ph) ORDER BY id");
        $stmt->execute($itemIds);
        foreach ($stmt->fetchAll() as $a) {
            $addonsMap[(int)$a['order_item_id']][] = $a;
        }
    }
    foreach ($items as &$item) {
        $item['id'] = (int)$item['id'];
        $item['quantity'] = (int)$item['quantity'];
        $item['unit_price'] = (float)$item['unit_price'];
        $item['line_total'] = (float)$item['line_total'];
        $item['addons'] = $addonsMap[$item['id']] ?? [];
    }
    $order['id'] = (int)$order['id'];
    foreach (['subtotal','delivery_fee','discount','total'] as $f) {
        $order[$f] = (float)$order[$f];
    }
    $order['items'] = $items;
    return $order;
}

function find_latest_order_for_tracking_phone(string $phone): ?array
{
    $phoneDigits = normalize_phone($phone);
    if ($phoneDigits === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT id FROM orders WHERE customer_phone = ? ORDER BY created_at DESC, id DESC LIMIT 1');
    $stmt->execute([$phoneDigits]);
    $id = $stmt->fetchColumn();
    return $id ? order_with_items((int)$id) : null;
}

function whatsapp_order_url(array $order, array $cfg): string
{
    $type = order_type_label($order['order_type']);
    $payment = payment_label($order['payment_method']);
    $lines = [];
    $lines[] = '*طلب جديد - ' . $cfg['site_name'] . '* 🍽️';
    $lines[] = '*رقم الفاتورة:* #' . $order['order_number'];
    if (!empty($order['branch_name'])) $lines[] = '*الفرع:* ' . $order['branch_name'];
    $lines[] = '----------------------------------';
    $lines[] = '*اسم العميل:* ' . $order['customer_name'];
    $lines[] = '*رقم الهاتف:* ' . $order['customer_phone'];
    if (!empty($order['zone_district']) || !empty($order['zone_name'])) $lines[] = '*منطقة التوصيل:* ' . trim(($order['zone_district'] ?? '') . ' — ' . ($order['zone_name'] ?? ''), ' —');
    if (!empty($order['customer_address'])) $lines[] = '*العنوان:* ' . $order['customer_address'];
    if (!empty($order['building_floor'])) $lines[] = '*الدور/الشقة:* ' . $order['building_floor'];
    $lines[] = '*طريقة الاستلام:* ' . $type;
    $lines[] = '*طريقة الدفع:* ' . $payment;
    $lines[] = '----------------------------------';
    $lines[] = '*تفاصيل الأصناف:*';
    foreach ($order['items'] as $i => $item) {
        $lines[] = ($i + 1) . '. *' . $item['item_name'] . '* × ' . $item['quantity'];
        if (!empty($item['size_name'])) $lines[] = '   - الحجم: ' . $item['size_name'];
        if (!empty($item['addons'])) $lines[] = '   - الإضافات: ' . implode(' + ', array_column($item['addons'], 'addon_name'));
        if (!empty($item['notes'])) $lines[] = '   - ملاحظات: ' . $item['notes'];
        $lines[] = '   - السعر: ' . money($item['line_total']) . ' ' . $cfg['currency'];
    }
    $lines[] = '----------------------------------';
    $lines[] = '*المجموع الفرعي:* ' . money($order['subtotal']) . ' ' . $cfg['currency'];
    if ($order['delivery_fee'] > 0) $lines[] = '*رسوم التوصيل:* ' . money($order['delivery_fee']) . ' ' . $cfg['currency'];
    if ($order['discount'] > 0) $lines[] = '*الخصم:* ' . money($order['discount']) . ' ' . $cfg['currency'];
    $lines[] = '*الإجمالي:* ' . money($order['total']) . ' ' . $cfg['currency'] . ' 💥';
    if (!empty($order['customer_notes'])) {
        $lines[] = '----------------------------------';
        $lines[] = '*تعليمات إضافية:* ' . $order['customer_notes'];
    }
    $branchWhatsapp = trim((string)($order['branch_whatsapp'] ?? ''));
    $branchPhone = trim((string)($order['branch_phone'] ?? ''));
    $fallbackWhatsapp = trim((string)($cfg['whatsapp_number'] ?? ''));
    $fallbackPhone = trim((string)($cfg['phone'] ?? ''));
    $phone = preg_replace('/\D+/', '', $branchWhatsapp ?: $branchPhone ?: $fallbackWhatsapp ?: $fallbackPhone);
    if ($phone === '') {
        return '';
    }
    return 'https://wa.me/' . $phone . '?text=' . rawurlencode(implode("\n", $lines));
}

function save_pwa_icon(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('فشل رفع أيقونة PWA.');
    if (($file['size'] ?? 0) > 8 * 1024 * 1024) throw new RuntimeException('حجم أيقونة PWA يجب ألا يزيد عن 8 ميجابايت.');
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) throw new RuntimeException('أيقونة PWA يجب أن تكون PNG أو JPG أو WEBP.');
    if (!function_exists('imagecreatefromstring')) return save_uploaded_image($file, 'pwa-icon');
    $src = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
    if (!$src) return save_uploaded_image($file, 'pwa-icon');
    $paths=[];
    foreach ([192,512] as $size) {
        $dst=imagecreatetruecolor($size,$size);
        imagealphablending($dst,false); imagesavealpha($dst,true);
        $transparent=imagecolorallocatealpha($dst,255,255,255,127); imagefilledrectangle($dst,0,0,$size,$size,$transparent);
        $sw=imagesx($src); $sh=imagesy($src); $scale=min($size/$sw,$size/$sh); $nw=max(1,(int)round($sw*$scale)); $nh=max(1,(int)round($sh*$scale));
        imagecopyresampled($dst,$src,(int)(($size-$nw)/2),(int)(($size-$nh)/2),0,0,$nw,$nh,$sw,$sh);
        $name='pwa-icon-'.$size.'-'.date('YmdHis').'-'.bin2hex(random_bytes(3)).'.png'; $dest=ORDARAT_ROOT.'/uploads/'.$name; imagepng($dst,$dest,6); imagedestroy($dst); $paths[$size]='uploads/'.$name;
    }
    imagedestroy($src);
    // Store the 512 path; the manifest derives both generated files from this basename.
    return $paths[512];
}

function save_uploaded_image(array $file, string $prefix = 'img'): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('فشل رفع الصورة.');
    }
    if (($file['size'] ?? 0) > 8 * 1024 * 1024) {
        throw new RuntimeException('حجم الصورة يجب ألا يزيد عن 8 ميجابايت.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($extMap[$mime])) {
        throw new RuntimeException('نوع الصورة غير مدعوم. استخدم JPG أو PNG أو WEBP أو GIF.');
    }
    $name = $prefix . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $extMap[$mime];
    $dest = ORDARAT_ROOT . '/uploads/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('تعذر حفظ الصورة على السيرفر. تأكد من صلاحيات مجلد uploads.');
    }
    return 'uploads/' . $name;
}

function admin_redirect(string $tab, string $message = '', string $type = 'success'): never
{
    if ($message !== '') {
        $_SESSION['flash'] = ['message' => $message, 'type' => $type];
    }
    header('Location: index.php?tab=' . rawurlencode($tab));
    exit;
}

function flash_message(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}


/*
 * Performance: schema migrations/column checks are now performed once per
 * application version and then short-circuited by a tiny local marker file.
 * This removes repeated INFORMATION_SCHEMA traffic from normal requests.
 */
function ordarat_bootstrap_schema(): void
{
    static $done = false;
    if ($done || !ordarat_installed() || ordarat_schema_ready()) return;
    ordarat_ensure_admin_schema();
    ordarat_ensure_branding_schema();
    ordarat_ensure_maps_schema();
    ordarat_ensure_pwa_schema();
    ordarat_ensure_ai_schema();
    ordarat_ensure_branch_schema();
    ordarat_ensure_customer_schema();
    ordarat_ensure_coupon_schema();
    ordarat_ensure_menu_schema();
    ordarat_ensure_internal_orders_schema();
    ordarat_ensure_geidea_schema();
    ordarat_mark_schema_ready();
    $done = true;
}

ordarat_bootstrap_schema();
