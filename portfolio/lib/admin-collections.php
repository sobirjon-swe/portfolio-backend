<?php
declare(strict_types=1);
require_once __DIR__ . '/admin-images.php';

/** Validate the whole draft, including unpublished rows, before it can be saved. */
function validateCollections(array $data): bool
{
    $translations = [
        'projects' => [
            'title' => 140, 'summary' => 700, 'description' => 1800,
            'problem' => 3200, 'users' => 3200, 'role' => 3200,
            'solution' => 3200, 'decision' => 3200, 'result' => 3200,
        ],
        'experiences' => [
            'role' => 140, 'company' => 140, 'period' => 100, 'location' => 140, 'description' => 5000,
        ],
        'skills' => [],
        'posts' => ['title' => 180, 'summary' => 700, 'body' => 40000],
    ];
    $shared = [
        'projects' => ['tech' => 500, 'url' => 1000],
        'experiences' => ['current' => false, 'project' => 64],
        'skills' => ['name' => 70, 'home' => false, 'resume' => false],
        'posts' => ['kind' => 4, 'date' => 10, 'url' => 1000],
    ];
    $validFields = static function (array $row, array $rules): bool {
        if (count($row) !== count($rules)) {
            return false;
        }
        foreach ($rules as $key => $rule) {
            $v = $row[$key] ?? null;
            if ($rule === false) {
                if (!is_bool($v)) {
                    return false;
                }
            } elseif (!is_string($v) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $v) !== 0
                    || (function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : preg_match_all('/./us', $v)) > $rule) {
                return false;
            }
        }
        return true;
    };
    if (count($data) !== count($shared)) {
        return false;
    }
    $projectIds = [];
    $legacyPaths = [];
    $postPaths = [];
    foreach ($shared as $name => $fields) {
        $list = $data[$name] ?? null;
        $maxRows = $name === 'skills' ? 400 : 100;
        if (!is_array($list) || !array_is_list($list) || count($list) > $maxRows) {
            return false;
        }
        $ids = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                return false;
            }
            // Explicitly validate optional fields before checking the legacy fixed schema.
            if (array_key_exists('demo', $item)) {
                if (!is_bool($item['demo'])) {
                    return false;
                }
                unset($item['demo']);
            }
            if ($name === 'skills' && array_key_exists('icon', $item)) {
                if (!is_string($item['icon']) || !preg_match('/^[a-z0-9-]{0,64}$/D', $item['icon'])) {
                    return false;
                }
                unset($item['icon']);
            }
            if ($name === 'projects' && array_key_exists('images', $item)) {
                $images = $item['images'];
                if (!is_array($images) || !array_is_list($images) || count($images) > 6) {
                    return false;
                }
                foreach ($images as $image) {
                    if (!in_array($image, DEMO_PROJECT_IMAGES, true) && !portfolioImageFile($image)) {
                        return false;
                    }
                }
                unset($item['images']);
            }
            if ($name === 'posts' && array_key_exists('legacyPath', $item)) {
                $path = $item['legacyPath'];
                if (!is_string($path) || !preg_match('~^/(?:blog|news)/[A-Za-z0-9_-]{1,255}$~D', $path)
                        || isset($legacyPaths[$path])) {
                    return false;
                }
                $legacyPaths[$path] = $item['id'] ?? null;
                unset($item['legacyPath']);
            }
            if ($translations[$name]) {
                foreach (['uz', 'en', 'ru'] as $lang) {
                    if (!is_array($item[$lang] ?? null) || !$validFields($item[$lang], $translations[$name])) {
                        return false;
                    }
                }
                $uz = $item['uz'];
                unset($item['uz'], $item['en'], $item['ru']);
            }
            if (!$validFields($item, ['id' => 64, 'published' => false] + $fields)
                    || !preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $item['id']) || isset($ids[$item['id']])) {
                return false;
            }
            $ids[$item['id']] = true;
            $url = $item['url'] ?? '';
            if ($url !== '' && (!preg_match('~^https://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL)
                    || parse_url($url, PHP_URL_USER) !== null || str_contains($url, '\\'))) {
                return false;
            }
            if ($name === 'projects') {
                $projectIds[$item['id']] = true;
                if ($item['published'] && trim($uz['title']) === '') {
                    return false;
                }
            } elseif ($name === 'experiences') {
                if (($item['project'] !== '' && !isset($projectIds[$item['project']]))
                        || ($item['published'] && trim($uz['role']) === '')) {
                    return false;
                }
            } elseif ($name === 'skills') {
                if ($item['published'] && (trim($item['name']) === '' || (!$item['home'] && !$item['resume']))) {
                    return false;
                }
            } else {
                if (!in_array($item['kind'], ['blog', 'news'], true)) {
                    return false;
                }
                $postPaths['/' . $item['kind'] . '/' . $item['id']] = $item['id'];
                if ($item['date'] !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $item['date'], $parts)
                        || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]))) {
                    return false;
                }
                if ($item['published'] && ($item['date'] === '' || trim($uz['title']) === '' || trim($uz['body']) === '')) {
                    return false;
                }
            }
        }
    }
    foreach (array_intersect_key($postPaths, $legacyPaths) as $path => $id) {
        if ($id !== $legacyPaths[$path]) {
            return false;
        }
    }
    return true;
}
