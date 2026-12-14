<?php
declare(strict_types=1);

use App\Models\News;
use App\Models\Post;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/kernel.php';
require_once __DIR__ . '/lib/public-content.php';

function importEditorialRows(array $state): array
{
    $added = [];
    $knownPaths = array_column($state['collections']['posts'], 'id', 'legacyPath');
    $knownIds = array_fill_keys(array_column($state['collections']['posts'], 'id'), true);
    foreach (['blog' => Post::class, 'news' => News::class] as $kind => $model) {
        foreach ($model::query()->published()->orderBy('id')->lazyById() as $legacy) {
            $path = '/' . $kind . '/' . $legacy->slug;
            if (isset($knownPaths[$path])) {
                continue;
            }
            $id = 'legacy-' . substr(hash('sha256', $path), 0, 32);
            if (isset($knownIds[$id])) {
                throw new RuntimeException('CMS id conflict for ' . $path);
            }
            $titles = $legacy->getTranslations('title');
            $bodies = $legacy->getTranslations('content');
            $date = $legacy->published_at->copy()->setTimezone('Asia/Tashkent')->toDateString();
            $row = ['id' => $id, 'published' => true, 'kind' => $kind, 'legacyPath' => $path, 'date' => $date, 'url' => ''];
            foreach (LANGUAGES as $lang) {
                $title = trim($titles[$lang] ?? '');
                $body = trim($bodies[$lang] ?? '');
                if ($lang === 'uz') {
                    $title = $title ?: trim($titles['en'] ?? '') ?: trim($titles['ru'] ?? '');
                    $body = $body ?: trim($bodies['en'] ?? '') ?: trim($bodies['ru'] ?? '');
                }
                $row[$lang] = ['title' => $title, 'summary' => '', 'body' => $body];
            }
            $state['collections']['posts'][] = $row;
            $knownIds[$id] = true;
            $knownPaths[$path] = $id;
            $added[] = $path;
        }
    }
    if (!validateCollections($state['collections'])) {
        throw new RuntimeException('CMS validation failed. Review route collisions, row limits, translations and lengths before import.');
    }
    return [$state, $added];
}

$apply = count($argv) === 2 && $argv[1] === '--apply';
if (!$apply && count($argv) !== 1) {
    fwrite(STDERR, "Usage: php portfolio/import-editorial.php [--apply]\n");
    exit(2);
}
umask(0077);
$lock = null;
$temporary = null;
$exitCode = 0;
try {
    portfolioKernel();
    $directory = portfolioData() . '/admin';
    $file = $directory . '/content.json';
    if ($apply) {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the CMS data directory.');
        }
        $lock = fopen($directory . '/content.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the CMS data.');
        }
    }
    [$next, $paths] = importEditorialRows(portfolioContentDraft());
    $encoded = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (strlen($encoded) > 1800000) {
        throw new RuntimeException('The updated CMS exceeds the maximum size.');
    }
    foreach ($paths as $path) {
        fwrite(STDOUT, $path . "\n");
    }
    if ($apply && $paths) {
        $suffix = bin2hex(random_bytes(6));
        $backup = $directory . '/before-editorial-import-' . $suffix . '.json';
        $temporary = $file . '.' . $suffix . '.tmp';
        if (is_file($file) && !copy($file, $backup)) {
            throw new RuntimeException('Cannot save the previous CMS state.');
        }
        if (file_put_contents($temporary, $encoded) !== strlen($encoded) || !rename($temporary, $file)) {
            throw new RuntimeException('Cannot save the new CMS state.');
        }
    }
    fwrite(STDOUT, count($paths) . ($apply ? " imported\n" : " available to import (dry run)\n"));
} catch (Throwable $error) {
    $message = get_class($error) === RuntimeException::class ? $error->getMessage() : 'Legacy editorial import failed.';
    fwrite(STDERR, $message . "\n");
    $exitCode = 1;
} finally {
    if ($temporary && is_file($temporary)) {
        unlink($temporary);
    }
    if (is_resource($lock)) {
        fclose($lock);
    }
}
exit($exitCode);
