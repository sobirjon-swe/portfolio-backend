<?php
declare(strict_types=1);

umask(0077);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cross-Origin-Resource-Policy: same-origin');

require_once dirname(__DIR__) . '/lib/requests.php';
set_exception_handler(static function (Throwable $e): never {
    // Never serialize an exception, request body, credential or upstream response.
    reject(503, 'unavailable');
});
require_once dirname(__DIR__) . '/lib/admin.php';
adminDispatch();
