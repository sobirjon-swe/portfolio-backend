<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-laravel.php';
require_once __DIR__ . '/admin-dashboard.php';

const ADMIN_IDLE = 1800;
const ADMIN_LIFETIME = 28800;
const ADMIN_LOGIN_LIMIT = 6;
const ADMIN_LOGIN_WINDOW = 900;

function adminField(mixed $value): string
{
    return is_string($value) ? $value : '';
}

function adminBody(int $limit): array
{
    $type = explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0];
    if (strtolower(trim($type)) !== 'application/json') {
        reject(415, 'invalid');
    }
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($raw) || strlen($raw) > $limit) {
        reject(413, 'invalid');
    }
    $value = json_decode($raw, true, 64);
    if (!is_array($value) || !str_starts_with(ltrim($raw), '{')) {
        reject(422, 'invalid');
    }
    return $value;
}

function adminReadFile(string $file): array
{
    $parsed = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($parsed)) {
        reject(503, 'unavailable');
    }
    return $parsed;
}

function adminLock(string $path)
{
    $fp = fopen($path . '.lock', 'c');
    if (!$fp || !flock($fp, LOCK_EX)) {
        reject(503, 'unavailable');
    }
    return $fp;
}

function adminStartSession(bool $secure, string $mode): void
{
    $private = dataDir('admin/sessions');
    // Different hosts, ports, data directories and auth modes do not share a cookie.
    $identity = $private . '|' . $_SERVER['HTTP_HOST'] . '|' . $mode;
    $cookie = ($secure ? '__Secure-' : '') . 'sqadmin' . substr(hash('sha256', $identity), 0, 16);
    session_name($cookie);
    session_save_path($private);
    session_cache_limiter('');
    ini_set('session.save_handler', 'files');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string) (ADMIN_LIFETIME + 120));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => PORTFOLIO_API . '/admin', 'secure' => $secure,
        'httponly' => true, 'samesite' => 'Strict',
    ]);
    if (!session_start()) {
        reject(503, 'unavailable');
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function adminRotate(?array $user = null): void
{
    $_SESSION = [];
    if (!session_regenerate_id(true)) {
        reject(503, 'unavailable');
    }
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    if ($user !== null) {
        $_SESSION['owner'] = ['issued' => time(), 'seen' => time(), 'role' => 'owner'] + $user;
    }
}

function adminSessionData(array $config): never
{
    $current = $_SESSION['owner'] ?? null;
    reply(200, [
        'ok' => true, 'auth' => $current !== null, 'setup' => false,
        'mode' => $config['mode'], 'email' => $current['email'] ?? '', 'csrf' => $_SESSION['csrf'],
        'recoveryAvailable' => adminRecoveryMailer() !== null,
    ]);
}

function adminOwnerMatches(array $user, array $config): bool
{
    if (($user['role'] ?? '') !== 'owner' || ($user['mode'] ?? '') !== $config['mode']) {
        return false;
    }
    return $user['source'] === $config['source'] && $user['email'] === $config['email'];
}

function adminVerifySession(array $config): void
{
    $user = $_SESSION['owner'] ?? null;
    if ($user === null) {
        return;
    }
    if (!adminOwnerMatches($user, $config)) {
        adminRotate();
        return;
    }
    if (time() - $user['seen'] >= ADMIN_IDLE || time() - $user['issued'] >= ADMIN_LIFETIME) {
        adminRotate();
        if ($user['mode'] === 'laravel') {
            adminRemoteLogout($config, $user['token']);
        }
        return;
    }
    if ($user['mode'] === 'laravel') {
        $identity = adminRemoteMe($config, $user['token']);
        if ($identity !== $user['id']) {
            adminRotate();
            adminRemoteLogout($config, $user['token']);
            return;
        }
    }
    $_SESSION['owner']['seen'] = time();
}

// Shared file lock prevents concurrent attempts from passing the same rate check.
// Use an installation-specific digest instead of retaining a raw network address.
function adminAttempt(array $body, array $config): never
{
    // Serialize credential updates with the issuance of admin tokens.
    $accountLock = adminLock(dataDir('admin') . '/account');
    $config = ['mode' => $config['mode']] + adminRemoteConfig();
    $key = hash('sha256', $config['source'] . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $rateFile = dataDir('admin') . '/limits.json';
    $lock = adminLock($rateFile);
    $rates = is_file($rateFile) ? adminReadFile($rateFile) : [];
    foreach ($rates as $name => $attempts) {
        $rates[$name] = array_values(array_filter($attempts, static fn(int $t) => $t > time() - ADMIN_LOGIN_WINDOW));
        if (!$rates[$name]) {
            unset($rates[$name]);
        }
    }
    if (count($rates[$key] ?? []) >= ADMIN_LOGIN_LIMIT) {
        header('Retry-After: ' . max(1, $rates[$key][0] + ADMIN_LOGIN_WINDOW - time()));
        reject(429, 'rate');
    }
    $email = strtolower(trim(adminField($body['email'] ?? '')));
    $password = adminField($body['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        reject(422, 'invalid', ['email']);
    }
    $rates[$key][] = time();
    saveJson($rateFile, $rates);
    adminRotate(adminRemoteLogin($config, $email, $password));
    unset($rates[$key]);
    saveJson($rateFile, $rates);
    fclose($lock);
    fclose($accountLock);
    adminSessionData($config);
}

function adminDispatch(): never
{
    $action = adminField($_GET['action'] ?? '');
    $read = ['session', 'dashboard', 'content', 'cv', 'preview'];
    $write = ['login', 'logout', 'status', 'save', 'upload', 'resetcv', 'image', 'account', 'forgot-password', 'reset-password'];
    if (!in_array($action, [...$read, ...$write], true)) {
        reject(404, 'not_found');
    }
    $post = in_array($action, $write, true);
    $method = $post ? 'POST' : 'GET';
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        reject(405, 'invalid');
    }
    $secure = in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!$host || (!$secure && !preview())
        || !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin', 'none'], true)
        || ($origin !== '' && $origin !== ($secure ? 'https://' : 'http://') . $host)) {
        reject(403, 'forbidden');
    }
    $mode = 'laravel';
    $config = ['mode' => $mode] + adminRemoteConfig();
    require_once __DIR__ . '/admin-recovery.php';
    adminStartSession($secure, $mode);
    if ($post && !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        reject(403, 'csrf');
    }
    if ($action === 'logout') {
        $user = $_SESSION['owner'] ?? [];
        adminRotate();
        if ($mode === 'laravel' && ($user['source'] ?? '') === $config['source']) {
            adminRemoteLogout($config, $user['token']);
        }
        adminSessionData($config);
    }
    adminVerifySession($config);
    if ($action === 'session') {
        adminSessionData($config);
    }
    if ($action === 'login') {
        if (isset($_SESSION['owner'])) {
            reject(409, 'exists');
        }
        adminAttempt(adminBody(8192), $config);
    }
    if ($action === 'forgot-password') {
        adminRequestReset(adminBody(4096));
    }
    if ($action === 'reset-password') {
        adminResetPassword(adminBody(4096));
    }
    if (!isset($_SESSION['owner'])) {
        reject(401, 'unauthorized');
    }
    switch ($action) {
        case 'account':
            require_once __DIR__ . '/admin-account.php';
            adminChangeAccount($config, adminBody(4096));
        case 'dashboard':
            adminDashboard($config, $_GET['days'] ?? '7');
        case 'status':
            adminStatus($config, adminBody(2048));
        case 'save':
        case 'content':
            require_once __DIR__ . '/admin-content.php';
            adminContent($action, $post ? adminBody(4 * 1024 * 1024) : []);
        case 'image':
        case 'preview':
            require_once __DIR__ . '/admin-images.php';
            if ($action === 'preview') {
                session_write_close();
                servePortfolioImage(adminField($_GET['image'] ?? ''), true);
            }
            adminUploadImage();
        case 'cv':
        case 'upload':
        case 'resetcv':
            require_once __DIR__ . '/admin-cv.php';
            adminCv($action);
        default:
            reject(404, 'not_found');
    }
}
