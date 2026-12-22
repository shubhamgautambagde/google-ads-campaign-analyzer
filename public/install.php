<?php
declare(strict_types=1);
/* Installer: creates MySQL schema, first admin (your chosen password) and
   config.php in the project root (outside public/). Locked once config.php
   exists — delete this file after installation. Never wipes existing data:
   schema uses CREATE TABLE IF NOT EXISTS and refuses if users already exist. */
require dirname(__DIR__) . '/app/lib.php';
$configPath = app_root() . '/config.php';
$msg = ''; $err = '';
if (is_file($configPath)) {
    $msg = 'Already installed (config.php exists). Delete public/install.php now.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = trim($_POST['host'] ?? 'localhost'); $port = (int)($_POST['port'] ?? 3306);
    $dbname = trim($_POST['database'] ?? ''); $dbuser = trim($_POST['username'] ?? '');
    $dbpass = $_POST['db_password'] ?? '';
    $adminName = trim($_POST['admin_name'] ?? ''); $adminEmail = trim($_POST['admin_email'] ?? '');
    $adminPass = $_POST['admin_password'] ?? '';
    $appName = trim($_POST['app_name'] ?? 'Ads Campaign Analyzer');
    $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
    if ($dbname === '' || $dbuser === '' || $adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)
        || strlen($adminPass) < 10 || !valid_tz($tz)) {
        $err = 'Fill all fields; admin password must be 10+ characters; timezone must be valid.';
    } else {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $dbuser, $dbpass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
            $schema = file_get_contents(app_root() . '/database/schema.sql');
            foreach (array_filter(array_map('trim', explode(";\n", $schema))) as $stmt) {
                if (str_starts_with($stmt, '--')) {
                    $lines = array_filter(explode("\n", $stmt), fn($l) => !str_starts_with(trim($l), '--'));
                    $stmt = trim(implode("\n", $lines));
                    if ($stmt === '') continue;
                }
                $pdo->exec($stmt);
            }
            $existing = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($existing > 0) throw new RuntimeException('Users already exist — refusing to overwrite. Log in instead.');
            $now = fmt_utc(now_utc());
            foreach (['app_name'=>$appName,'timezone'=>$tz,
                      'currency'=>strtoupper(trim($_POST['currency'] ?? 'INR')),
                      'contact_email'=>$adminEmail] as $k=>$v)
                set_setting($pdo, $k, $v);
            $pdo->prepare('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)')
                ->execute([$adminName, $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT), 'admin', $now]);
            $adminId = (int)$pdo->lastInsertId();
            if (!empty($_POST['sample'])) {
                set_setting($pdo, 'sample_data', '1');
                // Labelled fictional sample account owned by the admin; no demo logins.
                $pdo->prepare('INSERT INTO ad_accounts (owner_id,name,customer_id,currency,timezone,monthly_budget_minor,notes,is_sample,created_at,updated_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$adminId,'Sample Account (Sample)','123-456-7890',
                        strtoupper(trim($_POST['currency'] ?? 'INR')),$tz,15000000,
                        'Fictional sample account — delete or replace with real CSV imports.',1,$now,$now]);
            }
            $cfg = "<?php\nreturn " . var_export(['driver'=>'mysql','host'=>$host,'port'=>$port,
                'database'=>$dbname,'username'=>$dbuser,'password'=>$dbpass], true) . ";\n";
            if (file_put_contents($configPath, $cfg) === false)
                throw new RuntimeException('Could not write config.php — make the project root writable once, then re-run.');
            @chmod($configPath, 0600);
            $msg = 'Installed. Log in as ' . $adminEmail . ', then DELETE public/install.php.';
        } catch (Throwable $ex) { $err = 'Install failed: ' . $ex->getMessage(); }
    }
}
$checks = 'PHP ' . PHP_VERSION . ' · pdo_mysql: ' . (extension_loaded('pdo_mysql') ? 'yes' : 'MISSING')
        . ' · mbstring: ' . (extension_loaded('mbstring') ? 'yes' : 'missing');
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Install — Ads Campaign Analyzer</title><link rel="stylesheet" href="assets/style.css"></head>
<body><main><h1>Install Ads Campaign Analyzer</h1>
<p><?= e($checks) ?></p>
<?php if ($msg): ?><p class="flash"><?= e($msg) ?></p><p><a class="btn" href="index.php?r=login">Go to login</a></p>
<?php else: ?>
<?php if ($err): ?><p class="flash err"><?= e($err) ?></p><?php endif; ?>
<p>Create a MySQL database + user in cPanel first (least privileges on that database only), then enter them here.
Without installing, the app runs a labelled SQLite demo with sample data.
Google Ads API/OAuth, payments and email are not connected by this installer.</p>
<form method="post" class="card">
<label>App name <input name="app_name" value="Ads Campaign Analyzer" required></label>
<label>Default timezone <input name="timezone" value="Asia/Kolkata" required></label>
<label>Default currency code <input name="currency" value="INR" maxlength="8"></label>
<label>MySQL host <input name="host" value="localhost" required></label>
<label>MySQL port <input name="port" type="number" value="3306"></label>
<label>Database name <input name="database" required></label>
<label>Database user <input name="username" required></label>
<label>Database password <input name="db_password" type="password" required></label>
<label>Admin name <input name="admin_name" required></label>
<label>Admin email <input name="admin_email" type="email" required></label>
<label>Admin password (10+ chars, your choice) <input name="admin_password" type="password" required minlength="10"></label>
<label class="check"><input type="checkbox" name="sample"> Add labelled sample ad account (no sample data rows, no demo logins)</label>
<button class="btn">Install</button>
</form><?php endif; ?></main></body></html>
