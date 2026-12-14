<?php
declare(strict_types=1);

require_once __DIR__ . '/public-content.php';
require_once __DIR__ . '/public-editorial.php';

const PORTFOLIO_ORIGIN = 'https://sobirjonswe.com';
const LEGACY_PORTFOLIO_CASES = ['docco-crm', 'trackora', 'portfolio'];

function portfolioHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function portfolioPageReply(int $status, string $content, string $type = 'text/html'): never
{
    http_response_code($status);
    header('Content-Type: ' . $type . '; charset=utf-8');
    header("Content-Security-Policy: frame-ancestors 'none'");
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo $content;
    }
    exit;
}

function portfolioPageNotFound(string $lang = 'uz'): never
{
    $title = ['uz' => 'Sahifa topilmadi', 'en' => 'Page not found', 'ru' => 'Страница не найдена'][$lang];
    $prefix = $lang === 'uz' ? '' : '/' . $lang;
    header('X-Robots-Tag: noindex');
    portfolioPageReply(404, '<!doctype html><html lang="' . $lang . '"><meta charset="utf-8">'
        . '<title>' . $title . '</title><h1>' . $title . '</h1><p><a href="' . $prefix . '/work">'
        . ['uz' => 'Loyihalar', 'en' => 'Projects', 'ru' => 'Проекты'][$lang] . '</a></p></html>');
}

function portfolioPageFile(string $file): string
{
    $data = @file_get_contents($file);
    if ($data === false) {
        throw new RuntimeException('Portfolio page is unavailable');
    }
    return $data;
}

function portfolioLocalizedCopy(array $row, string $lang, string $field): string
{
    $translation = trim($row[$lang][$field] ?? '');
    return $translation !== '' ? $translation : trim($row['uz'][$field] ?? '');
}

function portfolioProjectCopy(array $row, string $lang, string $field): string
{
    return portfolioHtml(portfolioLocalizedCopy($row, $lang, $field));
}

function portfolioShareDescription(string $text): string
{
    $text = preg_replace('/\s+/u', ' ', trim($text));
    return portfolioHtml(mb_strimwidth($text, 0, 160, '…', 'UTF-8'));
}

function portfolioProjectShareImage(array $row, string $root): string
{
    foreach ($row['images'] ?? [] as $image) {
        if (portfolioImageFile($image)) {
            return $image;
        }
    }
    $image = $row['id'] . '.webp';
    return is_file($root . '/_portfolio/share/' . $image) ? '/projects/' . $row['id'] . '/share.webp' : '/og-image.png';
}

function portfolioProjectTech(array $row): string
{
    $items = array_filter(array_map('trim', explode(',', $row['tech'])));
    return $items ? '<ul class="tech"><li>' . implode('</li><li>', array_map('portfolioHtml', $items)) . '</li></ul>' : '';
}

function portfolioProjectArt(array $row, string $title, array $presentation, bool $case): string
{
    $slug = $row['id'];
    $art = ($case ? $presentation['caseArt'][$slug] ?? null : null)
        ?? $presentation['art'][$slug] ?? $presentation['diagram'] ?? '';
    $image = $row['images'][0] ?? '';
    if (preg_match('~^/(?:api/v1/portfolio/media/[a-f0-9]{32}|assets/demo/(?:dispatch|insights|booking))\.webp$~D', $image)) {
        $cover = '<div class="canvas sq-cover"><img src="' . $image . '" alt="" decoding="async"></div>';
        // Keep the interactive board available below an uploaded cover.
        return $case && $slug === 'docco-crm'
            ? $cover . '<details class="sq-trial"><summary>' . $presentation['trial'] . '</summary>' . $art . '</details>'
            : $cover;
    }
    $art = preg_replace_callback('~(<strong>)DOCCO <span>CRM</span>(</strong>)~', static fn(array $m): string =>
        $title === 'DOCCO CRM' ? $m[0] : $m[1] . $title . $m[2], $art);
    return str_replace(' Trackora</b>', ' ' . $title . '</b>', $art);
}

function portfolioProjectCard(array $row, string $lang, string $prefix, array $model, array $presentation, bool $featured): string
{
    $slug = $row['id'];
    $title = portfolioProjectCopy($row, $lang, 'title');
    $summary = portfolioProjectCopy($row, $lang, 'summary');
    $level = $featured ? 'h3' : 'h2';
    $art = portfolioProjectArt($row, $title, $presentation, false);
    $read = portfolioHtml($model['copy']['work']['read']);
    $heading = $featured ? '<div class="titleline"><h2>' . portfolioHtml($model['copy']['work']['featured'])
        . '</h2>' . ($presentation['workLink'] ?? '') . '</div>' : '';
    return '<section class="work-block wrap" id="project-' . $slug . '" data-project-id="' . $slug . '">' . $heading
        . '<a class="work-link" href="' . $prefix . '/projects/' . $slug . '" aria-label="' . $title . ' · ' . $read . '">' . $art . '<div class="project-body">'
        . '<' . $level . '>' . $title . '</' . $level . '>' . ($summary !== '' ? '<p>' . $summary . '</p>' : '')
        . portfolioProjectTech($row) . '<span class="read">' . $read . ($presentation['arrow'] ?? '')
        . '</span></div></a></section>';
}

function portfolioProjectCase(string $html, array $row, string $lang, array $presentation, string $root): string
{
    $title = portfolioProjectCopy($row, $lang, 'title');
    $summary = portfolioProjectCopy($row, $lang, 'summary');
    $description = portfolioProjectCopy($row, $lang, 'description') ?: $summary;
    $sections = '';
    foreach (['problem', 'users', 'role', 'solution', 'decision', 'result'] as $i => $field) {
        $value = portfolioProjectCopy($row, $lang, $field);
        if ($value !== '') {
            $label = $row['id'] === 'trackora' && $field === 'role' ? $presentation['trackoraRole'] : $presentation['sections'][$i];
            $sections .= '<div data-case-section="' . $field . '"><dt>' . portfolioHtml($label) . '</dt><dd>' . $value . '</dd></div>';
        }
    }
    $link = '';
    $url = $row['url'];
    if (str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)) {
        $link = '<a class="external" href="' . portfolioHtml($url) . '" target="_blank" rel="noopener noreferrer">'
            . ($row['id'] === 'portfolio' ? $presentation['code'] : $presentation['open']) . '</a>';
    }
    // strtr does not interpret template markers in CMS values.
    return strtr($html, [
        '{{portfolio.slug}}' => $row['id'],
        '{{portfolio.title}}' => $title,
        '{{portfolio.summary}}' => portfolioShareDescription(portfolioLocalizedCopy($row, $lang, 'summary')
            ?: portfolioLocalizedCopy($row, $lang, 'description') ?: portfolioLocalizedCopy($row, $lang, 'title')),
        '{{portfolio.image}}' => portfolioProjectShareImage($row, $root),
        '{{portfolio.description}}' => $description !== '' ? '<p class="sq-text">' . $description . '</p>' : '',
        '{{portfolio.tech}}' => portfolioProjectTech($row),
        '{{portfolio.link}}' => $link,
        '{{portfolio.art}}' => portfolioProjectArt($row, $title, $presentation, true),
        '{{portfolio.sections}}' => $sections,
    ]);
}

function portfolioSitemap(string $root): never
{
    $published = publishedPortfolioContent('uz')['collections'];
    $xml = portfolioPageFile($root . '/sitemap.xml');
    // Older releases include bundled and legacy project URLs. Rebuild just
    // this section from the same publication state that gates case pages.
    $xml = preg_replace('~^[ \t]*<url>\s*<loc>https?://[^/<]+/(?:en/|ru/)?projects/[^<]*</loc>.*?</url>\R?~ms', '', $xml);
    $editorial = is_file($root . '/_portfolio/uz/blog.html');
    if ($editorial) {
        $xml = preg_replace('~^[ \t]*<url>\s*<loc>https?://[^/<]+/(?:en/|ru/)?(?:blog|news)(?:/[^<]*)?</loc>.*?</url>\R?~ms', '', $xml);
    }
    $entries = '';
    foreach (['', '/en', '/ru'] as $prefix) {
        foreach ($published['projects'] as $row) {
            $slug = $row['id'];
            if (is_file($root . '/_portfolio/' . ($prefix === '' ? 'uz' : substr($prefix, 1)) . '/case.html')
                || is_file($root . $prefix . '/projects/' . $slug . '/index.html')) {
                $entries .= '  <url><loc>' . PORTFOLIO_ORIGIN . $prefix . '/projects/' . $slug . "</loc></url>\n";
            }
        }
        if ($editorial) {
            foreach (array_unique(array_column($published['posts'], 'kind')) as $kind) {
                $entries .= '  <url><loc>' . PORTFOLIO_ORIGIN . $prefix . '/' . $kind . "</loc></url>\n";
            }
            foreach ($published['posts'] as $row) {
                $entries .= '  <url><loc>' . PORTFOLIO_ORIGIN . $prefix . portfolioEditorialPath($row) . "</loc></url>\n";
            }
        }
    }
    portfolioPageReply(200, str_replace('</urlset>', $entries . '</urlset>', $xml), 'application/xml');
}

function portfolioProjectListings(string $html, string $page, string $lang, string $prefix, array $model, array $presentation): string
{
    $projects = $model['collections']['projects'];
    $featured = $projects ? portfolioProjectCard($projects[0], $lang, $prefix, $model, $presentation, true) : '';
    if ($page === '/' && $featured !== '') {
        $featured .= '<template id="alt-projects">' . implode('', array_map(
            static fn(array $row): string => portfolioProjectCard($row, $lang, $prefix, $model, $presentation, false),
            array_slice($projects, 1, 2)
        )) . '</template>';
    }
    $cards = $page === '/work' ? implode('', array_map(
        static fn(array $row): string => portfolioProjectCard($row, $lang, $prefix, $model, $presentation, false), $projects
    )) : '';
    $case = '';
    foreach ($model['collections']['experiences'] as $experience) {
        if ($experience['id'] === 'docco' && $experience['project'] !== '') {
            $related = array_column($projects, null, 'id')[$experience['project']];
            $case = '<a class="read" href="' . $prefix . '/projects/' . $related['id'] . '">'
                . portfolioProjectCopy($related, $lang, 'title') . ($presentation['arrow'] ?? '') . '</a>';
        }
    }
    if (!$presentation) {
        // The previous frontend embedded complete seed cards. Drop them before
        // rendering current model rows during a release or a rollback.
        $html = preg_replace('~<template id="alt-projects">.*?</template>~s', '', $html);
        $html = preg_replace('~<section class="work-block wrap">.*?</section>~s', '<!-- portfolio:legacy-projects -->', $html);
        $html = preg_replace('~<a class="read" href="[^"]*/projects/docco-crm(?:/index\.html|\?lang=uz)?">.*?</a>~s',
            '<!-- portfolio:career-case -->', $html);
        $cards = preg_replace_callback('~<section .*?</section>~s', static function (array $matches) use ($prefix): string {
            // No generic cases exist in the preceding frontend release.
            return preg_match('~href="' . $prefix . '/projects/(?:docco-crm|trackora|portfolio)"~', $matches[0]) ? $matches[0] : '';
        }, $cards);
        $marker = '<!-- portfolio:legacy-projects -->';
        $position = strpos($html, $marker);
        if ($position !== false) {
            $html = substr_replace($html, $page === '/work' ? $cards : $featured, $position, strlen($marker));
        }
        $html = str_replace($marker, '', $html);
    }
    return strtr($html, [
        '<!-- portfolio:featured -->' => $featured,
        '<!-- portfolio:work -->' => $cards,
        '<!-- portfolio:career-case -->' => $case,
    ]);
}

function servePortfolioPage(string $route): never
{
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        reject(405, 'invalid');
    }
    $root = $_SERVER['PORTFOLIO_FRONTEND_ROOT'] ?? (preview() ? getenv('PORTFOLIO_FRONTEND_ROOT') : false);
    clearstatcache(true);
    $root = $root ? realpath($root) : false;
    if (!$root) {
        throw new RuntimeException('Portfolio frontend release is unavailable');
    }
    if ($route === '/sitemap.xml') {
        portfolioSitemap($root);
    }
    if (preg_match('~^/projects/([a-z][a-z0-9-]{0,63})/share\.webp$~D', $route, $match)) {
        $file = $root . '/_portfolio/share/' . $match[1] . '.webp';
        $projects = publishedPortfolioContent('uz')['collections']['projects'];
        if (!in_array($match[1], array_column($projects, 'id'), true) || !is_file($file)) {
            portfolioPageNotFound();
        }
        header('Content-Type: image/webp');
        header('Cross-Origin-Resource-Policy: cross-origin');
        header('Content-Length: ' . filesize($file));
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            readfile($file);
        }
        exit;
    }
    $originalRoute = $route;
    $route = rtrim(preg_replace('~/index\.html$~D', '', $route), '/') ?: '/';
    if (!preg_match('~^(?P<prefix>/(?:en|ru))?(?P<page>/(?:work|for-hr|for-clients|resume|projects/[a-z][a-z0-9-]{0,63}|(?:blog|news)(?:/[A-Za-z0-9_-]{1,255})?)?)?$~D', $route, $matches)) {
        portfolioPageNotFound(preg_match('~^/(en|ru)(?:/|$)~', $route, $locale) ? $locale[1] : 'uz');
    }
    $prefix = $matches['prefix'] ?? '';
    $lang = $prefix === '' ? 'uz' : substr($prefix, 1);
    $page = ($matches['page'] ?? '') ?: '/';
    $model = publishedPortfolioContent($lang);
    $presentationFile = $root . '/_portfolio/' . $lang . '/presentation.json';
    $presentation = is_file($presentationFile) ? cmsRead($presentationFile) : [];
    $file = $root . rtrim($prefix . $page, '/') . '/index.html';
    if (str_starts_with($page, '/projects/')) {
        $slug = substr($page, strlen('/projects/'));
        $projects = array_column($model['collections']['projects'], null, 'id');
        if (!isset($projects[$slug]) || (!$presentation && (!in_array($slug, LEGACY_PORTFOLIO_CASES, true) || !is_file($file)))) {
            portfolioPageNotFound($lang);
        }
        $html = $presentation
            ? portfolioProjectCase(portfolioPageFile($root . '/_portfolio/' . $lang . '/case.html'), $projects[$slug], $lang, $presentation, $root)
            : portfolioPageFile($file);
    } elseif (preg_match('~^/(blog|news)(/[^/]+)?$~D', $page, $editorial)) {
        $html = portfolioEditorialPage($root, $file, $originalRoute, $prefix, $page, $editorial[1], $lang, $model, $presentation);
    } else {
        $html = portfolioProjectListings(portfolioPageFile($file), $page, $lang, $prefix, $model, $presentation);
        if ($page === '/work' && isset($presentation['editorial'])) {
            $html = str_replace('<!-- portfolio:work-editorial -->', portfolioEditorialList(
                $model['collections']['posts'], $lang, $prefix, $presentation['editorial'], true
            ), $html);
        }
    }
    if (isset($presentation['editorial'])) {
        $model['collections']['posts'] = [];
    }
    $embedded = json_encode($model, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $html = preg_replace_callback('~(<script type="application/json" id="edits">)[^<]*(</script>)~', static fn(array $matches): string =>
        $matches[1] . $embedded . $matches[2], $html, 1, $replacements);
    if ($replacements !== 1) {
        throw new RuntimeException('Portfolio page template is unavailable');
    }
    $html = str_replace('<html lang=', '<html data-server-publication lang=', $html);
    portfolioPageReply(200, $html);
}
