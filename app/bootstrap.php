<?php
declare(strict_types=1);
require __DIR__ . '/core.php';

$root = dirname(__DIR__);
$configFile = $root . '/config.php';
$CONFIG = file_exists($configFile) ? require $configFile : [];
$CONFIG += [
    'app_name' => 'MailDesk',
    'base_url' => '',
    'db_driver' => 'sqlite',           // 'mysql' for production
    'db_host' => 'localhost', 'db_name' => '', 'db_user' => '', 'db_pass' => '',
    'sqlite_path' => $root . '/storage/demo.sqlite',
    'mail_enabled' => false,           // true only when owner SMTP/mail transport is configured
    'webhook_secret' => '',            // set a long random secret for provider webhooks
    'currency' => 'INR',
];
$DEMO_MODE = !file_exists($configFile);

function db(): PDO {
    static $pdo = null;
    global $CONFIG;
    if ($pdo) return $pdo;
    if ($CONFIG['db_driver'] === 'mysql') {
        $dsn = "mysql:host={$CONFIG['db_host']};dbname={$CONFIG['db_name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $CONFIG['db_user'], $CONFIG['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } else {
        $dir = dirname($CONFIG['sqlite_path']);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $pdo = new PDO('sqlite:' . $CONFIG['sqlite_path'], null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        create_schema_sqlite($pdo);
    }
    return $pdo;
}

// Session hardening
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true, 'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(403); exit('Invalid CSRF token. Go back and retry.');
    }
}
function flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'][] = [$type, $msg]; }
function redirect(string $route, array $params = []): void {
    $q = array_merge(['r' => $route], $params);
    header('Location: ?' . http_build_query($q)); exit;
}
function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare("SELECT id,name,email,role,plan,created_at FROM users WHERE id=?");
    $st->execute([$_SESSION['uid']]);
    return $st->fetch() ?: null;
}
function require_login(): array {
    $u = current_user();
    if (!$u) redirect('login');
    return $u;
}
function base_url(): string {
    global $CONFIG;
    if (!empty($CONFIG['base_url'])) return rtrim($CONFIG['base_url'], '/');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    return $scheme . '://' . $host . $path;
}
