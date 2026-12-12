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
    if (preg_match('~^/content/(uz|en|ru)$~D', $route, $matches)) {
        require_once __DIR__ . '/lib/admin-content.php';
        $lang = $matches[1];
        $file = portfolioData() . '/admin/content.json';
        $defaults = cmsRead(portfolioSeed() . '/defaults.json');
        $content = is_file($file) ? journeyDefaults(cmsRead($file), $defaults) : $defaults;
        $published = [];
        foreach (['projects', 'experiences', 'skills', 'posts'] as $key) {
            $published[$key] = array_values(array_filter(
                $content['collections'][$key],
                static fn(array $row): bool => $row['published'] === true
            ));
        }
        reply(200, [
            'profile' => $content['profile'],
            'copy' => $content['copy'][$lang],
            'roads' => $content['roads'][$lang],
            'collections' => $published,
        ]);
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
