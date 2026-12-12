<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Only the dedicated portfolio namespace uses the compiled-site bridge.
// Existing Laravel routes, middleware and all other requests remain unchanged.
if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/v1/portfolio/')) {
    require __DIR__.'/../portfolio/bridge.php';
    exit;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
