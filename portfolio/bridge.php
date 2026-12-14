<?php
declare(strict_types=1);

umask(0077);
ini_set('display_errors', '0');
header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'');
header('Cross-Origin-Resource-Policy: same-origin');

require_once __DIR__ . '/lib/requests.php';

try {
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true) && !preview()) {
        reject(403, 'forbidden');
    }

    // No caller-supplied paths or extensions are included as PHP files.
    $path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
    if (isset($_SERVER['PORTFOLIO_ROUTE']) || (preview() && !str_starts_with($path, PORTFOLIO_API))) {
        require_once __DIR__ . '/lib/public-pages.php';
        servePortfolioPage($_SERVER['PORTFOLIO_ROUTE'] ?? rawurldecode($path));
    }
    $route = substr($path, strlen(PORTFOLIO_API));
    switch ($route) {
        case '/admin':
            require __DIR__ . '/api/admin.php';
            exit;
        case '/submit':
            require __DIR__ . '/api/submit.php';
            exit;
        case '/event':
            require __DIR__ . '/api/event.php';
            exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        reject(405, 'invalid');
    }
    if ($route === '/release') {
        $metadata = __DIR__ . '/release.json';
        if (!is_file($metadata)) {
            reject(404, 'not_found');
        }
        $release = json_decode(file_get_contents($metadata), true, 512, JSON_THROW_ON_ERROR);
        if (!preg_match('/^[a-f0-9]{40}$/D', $release['commit'] ?? '')) {
            reject(503, 'unavailable');
        }
        reply(200, ['commit' => $release['commit']]);
    }
    if (preg_match('~^/content/(uz|en|ru)$~D', $route, $matches)) {
        require_once __DIR__ . '/lib/public-content.php';
        reply(200, publishedPortfolioContent($matches[1]));
    }
    if (str_starts_with($route, '/media/')) {
        require_once __DIR__ . '/lib/admin-images.php';
        servePortfolioImage($path);
    }
    if (str_starts_with($route, '/cv/')) {
        require_once __DIR__ . '/lib/admin-cv.php';
        serveAdminCv($path);
    }
    reject(404, 'not_found');
} catch (Throwable $error) {
    // Do not expose credentials, cookies, request bodies or backend errors.
    reject(503, 'unavailable');
}
