<?php
declare(strict_types=1);

use App\Models\News;
use App\Models\Post;

require_once __DIR__ . '/lib/kernel.php';

header_remove('X-Powered-By');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    return;
}

$route = $_SERVER['PORTFOLIO_ROUTE'] ?? '';
if (!preg_match('~^/(blog|news)/([A-Za-z0-9_-]{1,255})(?:/index\.html|/)?$~D', $route, $match)) {
    http_response_code(404);
    return;
}

try {
    portfolioKernel();
    [, $section, $slug] = $match;
    $model = $section === 'blog' ? Post::class : News::class;
    if (!$model::query()->published()->where('slug', $slug)->exists()) {
        http_response_code(404);
        return;
    }

    $root = $_SERVER['PORTFOLIO_FRONTEND_ROOT'] ?? '';
    $file = $root . '/' . $section . '/' . $slug . '/index.html';
    if (!is_file($file)) {
        $file = $root . '/' . $section . '/index.html';
    }
    if ($root === '' || !is_readable($file)) {
        http_response_code(503);
        return;
    }
    if ($method === 'GET') {
        readfile($file);
    }
} catch (Throwable) {
    http_response_code(503);
}
