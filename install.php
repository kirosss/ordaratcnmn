<?php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/seed.php';

$lockFile = __DIR__ . '/config/installed.lock';
$configFile = __DIR__ . '/config/database.php';
$installed = is_file($lockFile) && is_file($configFile);
$errors = [];
$success = false;
$csrf = csrf_token();

$requirements = [
    'PHP 8.1+' => version_compare(PHP_VERSION, '8.1.0', '>='),
    'PDO MySQL' => extension_loaded('pdo_mysql'),
    'Fileinfo' => extension_loaded('fileinfo'),
    'مجلد config قابل للكتابة' => is_writable(__DIR__ . '/config'),
    'مجلد uploads قابل للكتابة' => is_writable(__DIR__ . '/uploads'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$installed) {
    if (!verify_csrf($_POST['csrf'] ?? null)) {
        $errors[] = 'رمز الحماية غير صالح. حدّث الصفحة وحاول مرة أخرى.';
    }
    $host = trim((string)($_POST['db_host'] ?? 'localhost'));
    $port = (int)($_POST['db_port'] ?? 3306);
    $name = trim((string)($_POST['db_name'] ?? ''));
    $user = trim((string)($_POST['db_user'] ?? ''));
    $pass = (string)($_POST['db_pass'] ?? '');
    $adminUser = trim((string)($_POST['admin_user'] ?? 'admin'));
    $adminPass = (string)($_POST['admin_pass'] ?? '');
    $siteName = trim((string)($_POST['site_name'] ?? 'Ordarat Restaurant'));

    if (!$requirements['PHP 8.1+'] || !$requirements['PDO MySQL']) {
        $errors[] = 'متطلبات PHP الأساسية غير متوفرة على الاستضافة.';
    }
    if ($port < 1 || $port > 65535) $errors[] = 'منفذ قاعدة البيانات غير صالح.';
    if ($name === '' || $user === '') $errors[] = 'اسم قاعدة البيانات واسم المستخدم مطلوبان.';
    if ($adminUser === '' || strlen($adminPass) < 8) $errors[] = 'بيانات المدير مطلوبة، وكلمة المرور يجب أن تكون 8 أحرف على الأقل.';
    if ($siteName === '') $errors[] = 'اسم المطعم مطلوب.';

    if (!$errors) {
        try {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            $sql = file_get_contents(__DIR__ . '/database/schema.sql');
            if ($sql === false) throw new RuntimeException('تعذر قراءة ملف قاعدة البيانات.');
            $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement !== '') $pdo->exec($statement);
            }

            $count = (int)$pdo->query('SELECT COUNT(*) FROM menu_items')->fetchColumn();
            if ($count === 0) ordarat_seed($pdo, $siteName);

            $stmt = $pdo->prepare("INSERT INTO admins (username, password_hash, role, is_active, branch_scope_all) VALUES (?, ?, 'superadmin', 1, 1) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash), role='superadmin', is_active=1, branch_scope_all=1");
            $stmt->execute([$adminUser, password_hash($adminPass, PASSWORD_DEFAULT)]);

            $config = [
                'host' => $host,
                'port' => $port,
                'name' => $name,
                'user' => $user,
                'pass' => $pass,
            ];
            $configPhp = "<?php\nreturn " . var_export($config, true) . ";\n";
            if (file_put_contents($configFile, $configPhp, LOCK_EX) === false) {
                throw new RuntimeException('تعذر كتابة ملف config/database.php.');
            }
            if (file_put_contents($lockFile, "Installed at " . date(DATE_ATOM) . "\n", LOCK_EX) === false) {
                throw new RuntimeException('تعذر إنشاء ملف قفل التثبيت.');
            }
            $success = true;
            $installed = true;
        } catch (Throwable $e) {
            $errors[] = 'فشل التثبيت: ' . $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>تثبيت Ordarat PHP</title>
<style>
@import url("https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&display=swap");
*{box-sizing:border-box}body{margin:0;font-family:"IBM Plex Sans Arabic",Tahoma,Arial,sans-serif;background:#0f172a;color:#e2e8f0;min-height:100vh;padding:28px}.wrap{max-width:820px;margin:auto}.card{background:#fff;color:#0f172a;border-radius:28px;padding:28px;box-shadow:0 30px 80px #0005}.brand{display:flex;gap:14px;align-items:center;margin-bottom:22px}.logo{width:56px;height:56px;border-radius:18px;background:#f59e0b;display:grid;place-items:center;font-size:28px}.muted{color:#64748b;line-height:1.8}.req{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;margin:18px 0}.req span{padding:10px 12px;border-radius:12px;background:#f1f5f9;font-size:13px}.ok{color:#047857}.bad{color:#b91c1c}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.full{grid-column:1/-1}label{display:block;font-weight:700;font-size:13px;margin-bottom:6px}input{width:100%;padding:12px 13px;border:1px solid #cbd5e1;border-radius:12px;font-size:14px;outline:none}input:focus{border-color:#f59e0b;box-shadow:0 0 0 3px #f59e0b22}.btn{border:0;border-radius:14px;padding:13px 18px;background:#f59e0b;color:#111827;font-weight:900;cursor:pointer;font-size:15px}.alert{padding:12px 14px;border-radius:13px;margin:12px 0;line-height:1.7}.err{background:#fee2e2;color:#991b1b}.done{background:#d1fae5;color:#065f46}.links{display:flex;gap:10px;flex-wrap:wrap}.links a{padding:11px 15px;border-radius:12px;text-decoration:none;background:#0f172a;color:white;font-weight:700}.note{font-size:12px;background:#fffbeb;border:1px solid #fde68a;padding:12px;border-radius:12px;color:#92400e;margin-top:14px}@media(max-width:650px){body{padding:12px}.card{padding:20px}.grid{grid-template-columns:1fr}.full{grid-column:auto}}
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <div class="brand"><div class="logo">🍽️</div><div><h1 style="margin:0">Ordarat — Standalone PHP Installer</h1><div class="muted">PHP + MySQL، بدون Node.js أو Composer، ومناسب للاستضافة المشتركة و cPanel.</div></div></div>

    <div class="req">
      <?php foreach ($requirements as $label => $ok): ?>
        <span class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? '✓' : '✕' ?> <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
      <?php endforeach; ?>
    </div>

    <?php foreach ($errors as $error): ?><div class="alert err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>

    <?php if ($installed): ?>
      <div class="alert done"><strong>تم تثبيت السكربت بنجاح.</strong><br>قاعدة البيانات والإعدادات جاهزة ويمكنك الدخول للموقع ولوحة الإدارة.</div>
      <div class="links"><a href="index.php">فتح المنيو</a><a href="admin/">لوحة التحكم</a></div>
      <div class="note">لأمان إضافي بعد التثبيت يمكنك حذف ملف <b>install.php</b> من File Manager. وجود ملف القفل يمنع إعادة التثبيت حتى لو تركته.</div>
    <?php else: ?>
      <div class="muted">أنشئ MySQL Database + User من cPanel أولاً، واربط المستخدم بالقاعدة بصلاحية ALL PRIVILEGES، ثم أدخل البيانات هنا.</div>
      <form method="post" class="grid" style="margin-top:20px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <div><label>DB Host</label><input name="db_host" value="<?= htmlspecialchars($_POST['db_host'] ?? 'localhost') ?>" required></div>
        <div><label>DB Port</label><input name="db_port" type="number" value="<?= htmlspecialchars($_POST['db_port'] ?? '3306') ?>" required></div>
        <div><label>اسم قاعدة البيانات</label><input name="db_name" value="<?= htmlspecialchars($_POST['db_name'] ?? '') ?>" required></div>
        <div><label>مستخدم قاعدة البيانات</label><input name="db_user" value="<?= htmlspecialchars($_POST['db_user'] ?? '') ?>" required></div>
        <div class="full"><label>كلمة مرور قاعدة البيانات</label><input name="db_pass" type="password" value="" autocomplete="new-password"></div>
        <div class="full"><hr style="border:0;border-top:1px solid #e2e8f0;margin:5px 0"></div>
        <div><label>اسم المطعم</label><input name="site_name" value="<?= htmlspecialchars($_POST['site_name'] ?? 'Ordarat Restaurant') ?>" required></div>
        <div><label>اسم مستخدم المدير</label><input name="admin_user" value="<?= htmlspecialchars($_POST['admin_user'] ?? 'admin') ?>" required></div>
        <div class="full"><label>كلمة مرور لوحة التحكم (8 أحرف على الأقل)</label><input name="admin_pass" type="password" minlength="8" autocomplete="new-password" required></div>
        <div class="full"><button class="btn" type="submit">تثبيت Ordarat الآن</button></div>
      </form>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
