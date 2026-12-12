<?php
declare(strict_types=1);

require_once __DIR__ . '/requests.php';

const PORTFOLIO_IMAGE_LIMIT = 2 * 1024 * 1024;
const DEMO_PROJECT_IMAGES = [
    '/assets/demo/dispatch.webp',
    '/assets/demo/insights.webp',
    '/assets/demo/booking.webp',
];

// A URL never supplies a directory or a user-provided filename.
function portfolioImageFile(mixed $url): ?string
{
    if (!is_string($url) || !preg_match('~^/api/v1/portfolio/media/([a-f0-9]{32}\.webp)$~D', $url, $match)) {
        return null;
    }
    $data = portfolioData();
    $file = "$data/media/" . $match[1];
    return is_file($file) && !is_link($file) ? $file : null;
}

function portfolioImagePublished(string $url): bool
{
    $data = portfolioData();
    $json = @file_get_contents("$data/admin/content.json");
    if (!$json) {
        return false;
    }
    $model = json_decode($json, true, 64);
    if (($model['profile']['image'] ?? '') === $url) {
        return true;
    }
    foreach ($model['collections']['projects'] ?? [] as $project) {
        if ($project['published'] === true && in_array($url, $project['images'] ?? [], true)) {
            return true;
        }
    }
    return false;
}

// Only the authenticated admin API can request a private preview. Public requests
// check the current publication state even for previously published URLs.
function servePortfolioImage(string $url, bool $privatePreview = false): never
{
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $file = portfolioImageFile($url);
    if (!$file || (!$privatePreview && !portfolioImagePublished($url))) {
        reject(404, 'not_found');
    }
    header('Content-Type: image/webp');
    header('Content-Length: ' . filesize($file));
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        readfile($file);
    }
    exit;
}

// Bake orientation into pixels before discarding JPEG metadata, including GPS.
function portfolioOrientJpeg(GdImage $image, string $path): GdImage
{
    if (!function_exists('exif_read_data')) {
        return $image;
    }
    $orientation = (int) (@exif_read_data($path, 'IFD0')['Orientation'] ?? 1);
    if (in_array($orientation, [2, 5, 7], true)) {
        imageflip($image, IMG_FLIP_HORIZONTAL);
    } elseif ($orientation === 4) {
        imageflip($image, IMG_FLIP_VERTICAL);
    }
    $angle = match ($orientation) {
        3 => 180,
        5, 8 => 90,
        6, 7 => -90,
        default => 0,
    };
    return $angle ? imagerotate($image, $angle, 0) : $image;
}

function portfolioEncodeImage(string $tmp, int $maxSide): string
{
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
        || (new finfo(FILEINFO_MIME_TYPE))->file($tmp) !== $info['mime']) {
        reject(422, 'image_file');
    }
    [$width, $height, $type] = $info;
    if (!$width || !$height || max($width, $height) > 8192 || $width * $height > 16000000) {
        reject(422, 'image_dimensions');
    }
    // Bound allocations before decoding and keep a new scaled canvas only.
    $source = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($tmp),
        IMAGETYPE_PNG => @imagecreatefrompng($tmp),
        IMAGETYPE_WEBP => @imagecreatefromwebp($tmp),
    };
    if (!$source || imagesx($source) !== $width || imagesy($source) !== $height) {
        reject(422, 'image_file');
    }
    $ratio = min(1, $maxSide / max($width, $height));
    $w = max(1, (int) round($width * $ratio));
    $h = max(1, (int) round($height * $ratio));
    $image = imagecreatetruecolor($w, $h);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    if (!imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $width, $height)) {
        reject(422, 'image_file');
    }
    unset($source);
    if ($type === IMAGETYPE_JPEG) {
        $image = portfolioOrientJpeg($image, $tmp);
    }
    ob_start();
    $ok = @imagewebp($image, null, 88);
    $webp = ob_get_clean();
    if (!$ok || !$webp || (@getimagesizefromstring($webp)[2] ?? null) !== IMAGETYPE_WEBP) {
        reject(422, 'image_file');
    }
    return $webp;
}

function adminUploadImage(): never
{
    $file = $_FILES['file'] ?? null;
    $error = $file['error'] ?? null;
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > PORTFOLIO_IMAGE_LIMIT + 65536
        || in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        || ($file['size'] ?? 0) > PORTFOLIO_IMAGE_LIMIT) {
        reject(413, 'image_size');
    }
    $kind = $_POST['kind'] ?? null;
    if (!in_array($kind, ['portrait', 'project'], true)) {
        reject(422, 'image_kind');
    }
    $tmp = $file['tmp_name'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)
        || !is_file($tmp) || filesize($tmp) > PORTFOLIO_IMAGE_LIMIT) {
        reject(422, 'image_file');
    }
    if (!class_exists(finfo::class) || !function_exists('imagewebp')
        || !function_exists('imagecreatefromwebp') || !function_exists('imagecreatefrompng')
        || !function_exists('imagecreatefromjpeg')) {
        reject(503, 'image_support');
    }
    $webp = portfolioEncodeImage($tmp, $kind === 'portrait' ? 1400 : 2200);
    $dir = dataDir('media');
    $name = bin2hex(random_bytes(16)) . '.webp';
    $file = "$dir/$name";
    if (@file_put_contents("$file.tmp", $webp) !== strlen($webp) || !@rename("$file.tmp", $file)) {
        @unlink("$file.tmp");
        reject(503, 'unavailable');
    }
    // The versioned content save, not the upload, publishes this asset.
    reply(200, ['ok' => true, 'image' => PORTFOLIO_API . "/media/$name"]);
}
