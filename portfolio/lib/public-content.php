<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-content.php';

function portfolioContentDraft(): array
{
    $defaults = cmsRead(portfolioSeed() . '/defaults.json');
    $base = portfolioData();
    $folder = $base . '/admin';
    foreach ([dirname($base), $base, $folder] as $directory) {
        if (is_dir($directory) && !is_readable($directory)) {
            throw new RuntimeException('Portfolio content directory is unavailable');
        }
    }
    $file = $folder . '/content.json';
    return file_exists($file) || is_link($file) ? journeyDefaults(cmsRead($file), $defaults) : $defaults;
}

function publishedPortfolioContent(string $lang): array
{
    $content = portfolioContentDraft();
    $published = [];
    foreach (['projects', 'experiences', 'skills', 'posts'] as $key) {
        $published[$key] = array_values(array_filter(
            $content['collections'][$key],
            static fn(array $row): bool => $row['published'] === true
        ));
    }
    $projects = array_column($published['projects'], null, 'id');
    foreach (['projects', 'posts'] as $group) {
        foreach ($published[$group] as $row) {
            if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $row['id'])) {
                throw new RuntimeException('Invalid portfolio collection id');
            }
        }
    }
    foreach ($published['posts'] as $row) {
        if (!in_array($row['kind'], ['blog', 'news'], true)) {
            throw new RuntimeException('Invalid editorial section');
        }
    }
    usort($published['posts'], static fn(array $a, array $b): int => strcmp($b['date'], $a['date']));
    foreach ($published['experiences'] as &$row) {
        if (!isset($projects[$row['project'] ?? ''])) {
            $row['project'] = '';
        }
    }
    return [
        'profile' => $content['profile'],
        'copy' => $content['copy'][$lang],
        'roads' => $content['roads'][$lang],
        'collections' => $published,
    ];
}
