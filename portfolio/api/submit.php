<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/requests.php';

$input = readRequest(32768);
$limits = ['name' => 120, 'contact' => 254, 'message' => 3500, 'budget' => 120, 'deadline' => 120, 'document' => 1000];
$problem = [];
$data = [];
foreach ($limits as $key => $limit) {
    $raw = $input[$key] ?? '';
    $value = is_string($raw) ? trim($raw) : '';
    if (!is_string($raw) || preg_match_all('/./us', $value) > $limit
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
        || ($key !== 'message' && preg_match('/[\n\r\t]/', $value))
        || (in_array($key, ['name', 'message'], true) && !preg_match('/\S/u', $value))) {
        $problem[] = $key;
    }
    $data[$key] = $value;
}
if (preg_match('~^(?:@|(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/)([A-Za-z0-9_]{5,32})/?$~iD', $data['contact'], $match)) {
    $data['contact'] = '@' . $match[1];
} elseif (!filter_var($data['contact'], FILTER_VALIDATE_EMAIL)) {
    $problem[] = 'contact';
}
if ($data['document'] !== '' && (!filter_var($data['document'], FILTER_VALIDATE_URL)
    || strtolower((string) parse_url($data['document'], PHP_URL_SCHEME)) !== 'https'
    || parse_url($data['document'], PHP_URL_USER) !== null)) {
    $problem[] = 'document';
}
foreach (['lang' => LANGUAGES, 'intent' => INTENTS, 'website' => ['']] as $key => $allowed) {
    if (!in_array($input[$key] ?? '', $allowed, true)) {
        $problem[] = $key;
    }
}
if (array_key_exists('idempotency_key', $input)) {
    $key = $input['idempotency_key'];
    if (!is_string($key) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $key)) {
        $problem[] = 'idempotency_key';
    } else {
        $data['idempotency_key'] = strtolower($key);
    }
}
if ($problem) {
    reject(422, 'invalid', array_values(array_unique($problem)));
}
$data['lang'] = $input['lang'];
$data['intent'] = $input['intent'];
require_once dirname(__DIR__) . '/lib/laravel.php';
forwardToLaravel($data);
reply(201, ['ok' => true, 'delivery' => 'laravel']);
