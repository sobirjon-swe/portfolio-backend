<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/requests.php';

$input = readRequest(512);
$allowed = [
    'event' => ['page_view', 'recruiter_path', 'client_path', 'cv_download', 'case_open', 'form_start', 'form_success', 'form_error'],
    'lang' => LANGUAGES,
    'page' => ['/', '/for-hr', '/for-clients', '/resume', '/contact', '/work',
        '/projects/docco-crm', '/projects/trackora', '/projects/portfolio'],
    'intent' => [...INTENTS, ''],
    'variant' => ['baseline', 'challenger'],
];
$isView = ($input['event'] ?? '') === 'page_view';
$source = '';
if ($isView && array_key_exists('source', $input)) {
    $source = $input['source'];
    if (!in_array($source, ['direct', 'search', 'social', 'other'], true)) {
        reject(422, 'invalid');
    }
    unset($input['source']);
}
if (array_diff_key($input, $allowed)) {
    reject(422, 'invalid');
}
$input += ['intent' => '', 'variant' => 'baseline'];
$parts = [];
foreach ($allowed as $key => $options) {
    if (!in_array($input[$key] ?? null, $options, true)) {
        reject(422, 'invalid');
    }
    $parts[] = $input[$key];
}
// Optional suffix keeps legacy five-part metric keys readable. The raw agent,
// referrer, visitor identity and form content never enter the metrics files.
if ($isView) {
    $agent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);
    $parts[] = match (true) {
        (bool) preg_match('/bot|crawler|spider|headless/i', $agent) => 'other',
        (bool) preg_match('/ipad|tablet|kindle|silk|android(?!.*mobile)/i', $agent) => 'tablet',
        (bool) preg_match('/mobi|iphone|ipod|windows phone/i', $agent) => 'mobile',
        (bool) preg_match('/windows nt|macintosh|linux|cros/i', $agent) => 'desktop',
        default => 'other',
    };
    $parts[] = $source;
}
$file = dataDir('metrics') . '/' . gmdate('Y-m-d') . '.json';
bump($file, implode('|', $parts));
reply(200, ['ok' => true]);
