<?php
declare(strict_types=1);

const ADMIN_STATUSES = ['new', 'read', 'done', 'archived'];

function adminStatusFile(array $config): string
{
    // Laravel only exposes list/delete, so these non-destructive workflow flags
    // belong to the portfolio. Separate them by upstream identity and API base.
    return dataDir('admin') . '/status-' . ($config['source'] ?? 'local') . '.json';
}

function adminInbox(array $config): array
{
    $messages = adminRemoteInbox($config);
    $file = adminStatusFile($config);
    $states = is_file($file) ? adminReadFile($file) : [];
    foreach ($messages as $id => $message) {
        if (in_array($states[$id] ?? null, ADMIN_STATUSES, true)) {
            $messages[$id]['status'] = $states[$id];
        }
    }
    uasort($messages, static fn(array $a, array $b) => strtotime($b['date']) <=> strtotime($a['date']));
    return $messages;
}

function adminStatus(array $config, array $body): never
{
    $id = adminField($body['id'] ?? '');
    $status = $body['status'] ?? '';
    if ($id === '' || !in_array($status, ADMIN_STATUSES, true)) {
        reject(422, 'invalid');
    }
    if (!isset(adminInbox($config)[$id])) {
        reject(404, 'not_found');
    }
    $file = adminStatusFile($config);
    $lock = adminLock($file);
    $states = is_file($file) ? adminReadFile($file) : [];
    $states[$id] = $status;
    saveJson($file, $states);
    fclose($lock);
    reply(200, ['ok' => true]);
}

function adminDashboard(array $config, mixed $days): never
{
    if (!in_array($days, ['7', '30', '90'], true)) {
        reject(422, 'invalid', ['days']);
    }
    $map = [
        'page_view' => 'views', 'client_path' => 'clients', 'recruiter_path' => 'recruiters',
        'cv_download' => 'cv', 'case_open' => 'cases', 'form_start' => 'starts',
        'form_success' => 'success', 'form_error' => 'errors',
    ];
    $report = [];
    $languages = $downloads = array_fill_keys(LANGUAGES, 0);
    $devices = array_fill_keys(['desktop', 'mobile', 'tablet', 'other'], 0);
    $sources = array_fill_keys(['direct', 'search', 'social', 'other'], 0);
    $byPage = [];
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    $metrics = dataDir('metrics');
    for ($back = (int) $days - 1; $back >= 0; $back--) {
        $date = $today->modify('-' . $back . ' days')->format('Y-m-d');
        $day = ['date' => $date] + array_fill_keys(array_values($map), 0);
        $file = $metrics . '/' . $date . '.json';
        $counts = is_file($file) ? adminReadFile($file) : [];
        foreach ($counts as $key => $value) {
            [$event, $lang, $path, , , $device, $source] = array_pad(explode('|', $key), 7, '');
            if (!isset($map[$event], $languages[$lang]) || !is_int($value) || $value < 0) {
                continue;
            }
            $day[$map[$event]] += $value;
            if ($event === 'page_view') {
                $byPage[$path] = ($byPage[$path] ?? 0) + $value;
                $languages[$lang] += $value;
                if (isset($devices[$device])) {
                    $devices[$device] += $value;
                }
                if (isset($sources[$source])) {
                    $sources[$source] += $value;
                }
            } elseif ($event === 'cv_download') {
                $downloads[$lang] += $value;
            }
        }
        $report[] = $day;
    }
    arsort($byPage);
    $pages = [];
    foreach ($byPage as $path => $views) {
        $pages[] = ['path' => $path, 'views' => $views];
    }
    reply(200, [
        'ok' => true, 'days' => $report, 'pages' => $pages, 'languages' => $languages, 'downloads' => $downloads,
        'devices' => $devices, 'sources' => $sources, 'inbox' => array_values(adminInbox($config)),
    ]);
}
