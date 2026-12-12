<?php
declare(strict_types=1);

require_once __DIR__ . '/requests.php';

// Language and asset names are fixed. User-provided filenames never become paths.
const ADMIN_CV_PDFS = [
    'uz' => 'Sobirjon-Qurbonov-CV-uz.pdf',
    'en' => 'Sobirjon-Qurbonov-CV.pdf',
    'ru' => 'Sobirjon-Qurbonov-CV-ru.pdf',
];
const ADMIN_CV_LIMIT = 2 * 1024 * 1024;

function adminCvInput(string $key, string $extension, string $mime): string
{
    $file = $_FILES[$key] ?? null;
    if (!is_array($file) || !is_int($file['error'] ?? null)) {
        reject(422, 'cv_file');
    }
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        || ($file['size'] ?? 0) > ADMIN_CV_LIMIT) {
        reject(413, 'cv_size');
    }
    $tmp = $file['tmp_name'] ?? null;
    if ($file['error'] !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)
        || !is_string($file['name'] ?? null)
        || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== $extension) {
        reject(422, 'cv_file');
    }
    $data = file_get_contents($tmp, false, null, 0, ADMIN_CV_LIMIT + 1);
    if (!$data || strlen($data) > ADMIN_CV_LIMIT || (new finfo(FILEINFO_MIME_TYPE))->buffer($data) !== $mime) {
        reject(422, $key === 'pdf' ? 'cv_pdf' : 'cv_preview');
    }
    return $data;
}

function adminCvCheckPdf(string $pdf): void
{
    // Basic structure checks supplement the browser's full PDF.js parse.
    if (!preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)[\r\n]/', $pdf)
        || !preg_match('/startxref\s+(\d{1,10})\s+%%EOF\s*\z/', $pdf, $match)
        || (int) $match[1] >= strlen($pdf)
        || !preg_match('/\G(?:xref\b|\d+\s+\d+\s+obj\b)/', $pdf, $ignored, 0, (int) $match[1])
        || !preg_match('~/Root\s*\d+\s+\d+\s+R\b~', $pdf)) {
        reject(422, 'cv_pdf');
    }

    // Some PDF producers compress the page dictionaries into object streams.
    // Bound the work even when a very small compressed stream expands substantially.
    $objects = $pdf;
    $offset = 0;
    $budget = 4 * 1024 * 1024;
    while (preg_match('~/Type\s*/ObjStm\b~', $pdf, $found, PREG_OFFSET_CAPTURE, $offset)) {
        $offset = $found[0][1] + strlen($found[0][0]);
        $begin = strpos($pdf, 'stream', $offset);
        $end = $begin === false ? false : strpos($pdf, 'endstream', $begin);
        if ($end === false || $budget <= 0) {
            reject(422, 'cv_pdf');
        }
        $stream = ltrim(substr($pdf, $begin + 6, $end - $begin - 6), "\r\n");
        $plain = @zlib_decode($stream, $budget);
        if ($plain === false) {
            $plain = $stream;
        }
        $objects .= "\n" . $plain;
        $budget -= strlen($plain);
        $offset = $end + 9;
    }
    $objects = preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn($m) => chr(hexdec($m[1])), $objects);
    if (preg_match('~/(?:JS|JavaScript|Launch|RichMedia|XFA|Encrypt|SubmitForm|ImportData|FileAttachment)\b~', $objects)) {
        reject(422, 'cv_pdf');
    }
    if (preg_match_all('~/Type\s*/Page\b~', $objects) !== 1 || !preg_match('~/Type\s*/Pages\b~', $objects)) {
        reject(422, 'cv_pages');
    }
}

function adminCvPreview(string $data): string
{
    // Check dimensions before GD allocates the bitmap. Re-encode a single image
    // so the published preview carries no uploaded container data or metadata.
    $info = @getimagesizefromstring($data);
    if (!$info || $info[2] !== IMAGETYPE_WEBP || $info[0] !== 1500 || $info[1] < 600 || $info[1] > 3300) {
        reject(422, 'cv_preview');
    }
    $image = @imagecreatefromstring($data);
    if (!$image || imagesx($image) !== $info[0] || imagesy($image) !== $info[1]) {
        reject(422, 'cv_preview');
    }
    ob_start();
    $ok = @imagewebp($image, null, 96);
    $encoded = ob_get_clean();
    if (!$ok || !$encoded || strlen($encoded) > ADMIN_CV_LIMIT) {
        reject(422, 'cv_preview');
    }
    return $encoded;
}

function adminCvBase(string $dir, string $lang): ?string
{
    $id = @file_get_contents("$dir/$lang.current", false, null, 0, 33);
    if (!$id || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        return null;
    }
    $base = "$dir/$lang-$id";
    return is_file("$base.pdf") && is_file("$base.webp") ? $base : null;
}

function adminCvLock(string $dir, string $lang, bool $write)
{
    $lock = @fopen("$dir/$lang.lock", $write ? 'c' : 'rb');
    if (!$lock || !flock($lock, $write ? LOCK_EX : LOCK_SH)) {
        reject(503, 'unavailable');
    }
    return $lock;
}

function adminCvCommit(string $dir, string $lang, ?array $pair): void
{
    $lock = adminCvLock($dir, $lang, true);
    $old = adminCvBase($dir, $lang);
    $pointer = "$dir/$lang.current";
    if ($pair === null) {
        if (is_file($pointer) && !@unlink($pointer)) {
            reject(503, 'unavailable');
        }
    } else {
        // Publish both files with one rename. A failed upload leaves the old
        // pair untouched. Reset removes the override, never a bundled original.
        $id = bin2hex(random_bytes(16));
        $base = "$dir/$lang-$id";
        if (@file_put_contents("$base.pdf", $pair[0]) !== strlen($pair[0])
            || @file_put_contents("$base.webp", $pair[1]) !== strlen($pair[1])
            || @file_put_contents("$base.tmp", $id) !== strlen($id)
            || !@rename("$base.tmp", $pointer)) {
            @unlink("$base.tmp");
            @unlink("$base.pdf");
            @unlink("$base.webp");
            reject(503, 'unavailable');
        }
    }
    if ($old !== null) {
        @unlink("$old.pdf");
        @unlink("$old.webp");
    }
    fclose($lock);
}

function adminCv(string $action): never
{
    $dir = dataDir('cv');
    if ($action === 'upload' || $action === 'resetcv') {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 2 * ADMIN_CV_LIMIT + 65536) {
            reject(413, 'cv_size');
        }
        $lang = $_POST['lang'] ?? null;
        if (!is_string($lang) || !isset(ADMIN_CV_PDFS[$lang])) {
            reject(422, 'cv_lang');
        }
        if ($action === 'upload') {
            if (!class_exists(finfo::class) || !function_exists('imagewebp') || !function_exists('zlib_decode')) {
                reject(503, 'cv_support');
            }
            $pdf = adminCvInput('pdf', 'pdf', 'application/pdf');
            adminCvCheckPdf($pdf);
            $image = adminCvPreview(adminCvInput('preview', 'webp', 'image/webp'));
            adminCvCommit($dir, $lang, [$pdf, $image]);
        } else {
            adminCvCommit($dir, $lang, null);
        }
    }
    $files = [];
    foreach (ADMIN_CV_PDFS as $lang => $name) {
        $lock = is_file("$dir/$lang.current") ? adminCvLock($dir, $lang, false) : null;
        $base = $lock ? adminCvBase($dir, $lang) : null;
        $path = $base ? "$base.pdf" : portfolioSeed() . "/cv/$name";
        $files[$lang] = [
            'pdf' => PORTFOLIO_API . "/cv/$name",
            'preview' => PORTFOLIO_API . "/cv/previews/$lang-1.webp",
            'bytes' => filesize($path),
            'custom' => $base !== null,
            'updated' => $base ? gmdate('c', filemtime($path)) : null,
        ];
        if ($lock) {
            fclose($lock);
        }
    }
    reply(200, ['ok' => true, 'files' => $files]);
}

function serveAdminCv(string $path): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        return;
    }
    foreach (ADMIN_CV_PDFS as $lang => $name) {
        $pdf = $path === PORTFOLIO_API . "/cv/$name";
        if (!$pdf && $path !== PORTFOLIO_API . "/cv/previews/$lang-1.webp") {
            continue;
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if ($pdf) {
            header('Content-Disposition: inline; filename="' . $name . '"');
        }
        // Stock assets stay available even when the data directory is read-only.
        $dir = portfolioData() . '/cv';
        $lock = is_file("$dir/$lang.current") ? adminCvLock($dir, $lang, false) : null;
        $base = $lock ? adminCvBase($dir, $lang) : null;
        $file = $base
            ? $base . ($pdf ? '.pdf' : '.webp')
            : portfolioSeed() . '/cv/' . ($pdf ? $name : "previews/$lang-1.webp");
        if (!is_readable($file)) {
            reject(503, 'unavailable');
        }
        header('Content-Type: ' . ($pdf ? 'application/pdf' : 'image/webp'));
        header('Content-Length: ' . filesize($file));
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            readfile($file);
        }
        if ($lock) {
            fclose($lock);
        }
        exit;
    }
}
