<?php
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

// Reuse Laravel's own auth, throttling, validation and message delivery. No
// connection back to this server, no inbound cookies or authorization headers.
function portfolioKernel(): Kernel
{
    static $kernel = null;
    if (!$kernel) {
        $root = dirname(__DIR__, 2);
        require_once $root . '/vendor/autoload.php';
        $app = require $root . '/bootstrap/app.php';
        $app->instance('request', Request::create('https://localhost/'));
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
    }
    return $kernel;
}

function portfolioCall(string $path, string $token = '', ?array $post = null, string $lang = 'uz'): array
{
    if (!preg_match('~^/(login|logout|me|messages(?:\?per_page=100&page=[1-9][0-9]{0,4})?)$~D', $path)) {
        throw new LogicException('Unknown portfolio operation');
    }
    $kernel = portfolioKernel();
    $server = [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ACCEPT_LANGUAGE' => $lang,
        'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? '',
        'CONTENT_TYPE' => 'application/json',
    ];
    if ($token !== '') {
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    }
    $request = Request::create(
        'https://localhost/api/v1' . $path,
        $post === null ? 'GET' : 'POST',
        [], [], [], $server,
        $post === null ? '' : json_encode((object) $post, JSON_THROW_ON_ERROR)
    );
    // Each internal request must authenticate independently, even after login.
    app('auth')->forgetGuards();
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $data = json_decode((string) $response->getContent(), true, 32);
    return [$response->getStatusCode(), is_array($data) ? $data : []];
}
