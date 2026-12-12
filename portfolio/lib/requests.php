<?php
declare(strict_types=1);

const PORTFOLIO_API = '/api/v1/portfolio';
// Both repositories live side by side on the VPS. Keep the original CVs
// and editable defaults in the private frontend checkout, outside dist/.
function portfolioSeed(): string
{
    return dirname(__DIR__, 3) . '/portfolio-frontend/v9/seed';
}
const LANGUAGES = ['uz', 'en', 'ru'];
const INTENTS = ['project', 'vacancy'];

function reply(int $status, array $body): never
{
    http_response_code($status);
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    exit;
}

function reject(int $status, string $error, array $fields = []): never
{
    reply($status, ['ok' => false, 'error' => $error] + ($fields ? ['fields' => $fields] : []));
}

function preview(): bool
{
    return PHP_SAPI === 'cli-server'
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && in_array(strtolower($_SERVER['SERVER_NAME'] ?? ''), ['localhost', '127.0.0.1', '::1', '[::1]'], true)
        && !isset($_SERVER['HTTP_X_FORWARDED_FOR']) && !isset($_SERVER['HTTP_FORWARDED'])
        && !isset($_SERVER['HTTP_X_REAL_IP']) && !isset($_SERVER['HTTP_X_FORWARDED_HOST'])
        && !isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:[0-9]+)?$/iD', $_SERVER['HTTP_HOST'] ?? '');
}

function readRequest(int $limit): array
{
    ini_set('display_errors', '0');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    set_exception_handler(static function (Throwable $error): never {
        // Avoid returning the request or writing personal details to logs.
        reject(503, 'unavailable');
    });
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        reject(405, 'invalid');
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin', 'none'], true)
        || ($origin !== '' && $origin !== 'https://' . $host && !(preview() && $origin === 'http://' . $host))) {
        reject(403, 'invalid');
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        reject(415, 'invalid');
    }
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($raw === false || strlen($raw) > $limit) {
        reject(413, 'invalid');
    }
    $data = json_decode($raw, true, 4);
    if (!is_array($data) || array_is_list($data)) {
        reject(400, 'invalid');
    }
    return $data;
}

function portfolioData(): string
{
    // Not under either public/ or Laravel's storage/app/public symlink.
    $test = preview() ? getenv('PORTFOLIO_DATA') : false;
    return $test ?: dirname(__DIR__, 2) . '/storage/portfolio';
}

function dataDir(string $folder): string
{
    $base = portfolioData();
    $dir = $base . '/' . $folder;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        reject(503, 'unavailable');
    }
    $resolved = realpath($dir);
    $web = realpath(dirname(__DIR__, 2) . '/public');
    if (!$resolved || !$web || str_starts_with(strtolower($resolved . DIRECTORY_SEPARATOR), strtolower($web . DIRECTORY_SEPARATOR))) {
        reject(503, 'unavailable');
    }
    return $resolved;
}

function saveJson(string $path, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($temp, $json) !== strlen($json) || !@rename($temp, $path)) {
        @unlink($temp);
        reject(503, 'unavailable');
    }
}

// Lock a stable side file so another request cannot race the atomic rename.
function bump(string $file, string $key): int
{
    $lock = @fopen($file . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        reject(503, 'unavailable');
    }
    $counts = is_file($file) ? json_decode(file_get_contents($file), true, 4, JSON_THROW_ON_ERROR) : [];
    $counts[$key] = ($counts[$key] ?? 0) + 1;
    saveJson($file, $counts);
    fclose($lock);
    return $counts[$key];
}
