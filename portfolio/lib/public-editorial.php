<?php
declare(strict_types=1);

function portfolioEditorialPath(array $row): string
{
    $section = '/' . $row['kind'] . '/';
    $legacy = $row['legacyPath'] ?? '';
    if (str_starts_with($legacy, $section) && preg_match('~^/(?:blog|news)/[A-Za-z0-9_-]{1,255}$~D', $legacy)) {
        return $legacy;
    }
    return $section . $row['id'];
}

function portfolioEditorialList(array $rows, string $lang, string $prefix, array $labels, bool $work = false): string
{
    if (!$rows) {
        return '';
    }
    $items = '';
    foreach ($rows as $row) {
        $path = $prefix . portfolioEditorialPath($row);
        $title = portfolioHtml(portfolioLocalizedCopy($row, $lang, 'title'));
        $summary = portfolioHtml(portfolioLocalizedCopy($row, $lang, 'summary'));
        $date = portfolioHtml($row['date']);
        $heading = $work ? 'h3' : 'h2';
        $items .= '<article class="sq-entry" id="post-' . $row['id'] . '"><div class="editorial-summary"><p class="sq-meta"><time datetime="' . $date . '">'
            . $date . '</time></p><' . $heading . '><a href="' . $path . '">' . $title . '</a></' . $heading . '>'
            . ($summary === '' ? '' : '<p class="sq-text">' . $summary . '</p>') . '</div></article>';
    }
    $heading = $work ? '<h2>' . portfolioHtml($labels['heading']) . '</h2>' : '';
    return '<section class="sq-updates editorial-list wrap"' . ($work ? ' id="updates"' : '') . '>' . $heading . $items . '</section>';
}

function portfolioEditorialPage(
    string $root,
    string $file,
    string $original,
    string $prefix,
    string $page,
    string $kind,
    string $lang,
    array $model,
    array $presentation
): string {
    $template = $root . '/_portfolio/' . $lang . '/' . $kind . '.html';
    if (!is_file($template)) {
        // The prior frontend keeps the Laravel editorial routes during rollback.
        if ($prefix !== '') {
            portfolioPageNotFound($lang);
        }
        if ($page !== '/' . $kind) {
            header("Content-Security-Policy: frame-ancestors 'none'");
            require dirname(__DIR__) . '/legacy-page.php';
            exit;
        }
        portfolioPageReply(200, portfolioPageFile($file));
    }

    $rows = $model['collections']['posts'];
    $labels = $presentation['editorial'];
    if ($page === '/' . $kind) {
        $html = portfolioPageFile($file);
        $entries = portfolioEditorialList(array_values(array_filter(
            $rows, static fn(array $row): bool => $row['kind'] === $kind
        )), $lang, $prefix, $labels);
        if ($entries === '') {
            return $html;
        }
        $html = str_replace('<meta name="robots" content="noindex,follow">', '', $html);
        return preg_replace_callback('~<!-- portfolio:editorial-start -->.*?<!-- portfolio:editorial-end -->~s',
            static fn(): string => $entries, $html);
    }

    foreach ($rows as $row) {
        $canonical = portfolioEditorialPath($row);
        if ($page !== $canonical && $page !== ($row['legacyPath'] ?? null)) {
            continue;
        }
        $choice = $_GET['lang'] ?? '';
        $localePrefix = $prefix === '' && in_array($choice, ['en', 'ru'], true) ? '/' . $choice : $prefix;
        if ($original !== $localePrefix . $canonical) {
            header('Location: ' . $localePrefix . $canonical, true, 301);
            exit;
        }
        $body = portfolioLocalizedCopy($row, $lang, 'body');
        $paragraphs = '';
        foreach (preg_split('/\R\s*\R/u', $body) as $paragraph) {
            if (trim($paragraph) !== '') {
                $paragraphs .= '<p class="sq-text">' . nl2br(portfolioHtml(trim($paragraph)), false) . '</p>';
            }
        }
        $source = '';
        $url = $row['url'];
        if (str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)) {
            $source = '<a class="read" href="' . portfolioHtml($url) . '">' . portfolioHtml($labels['source']) . '</a>';
        }
        return strtr(portfolioPageFile($template), [
            '{{portfolio.slug}}' => basename($canonical),
            '{{portfolio.title}}' => portfolioHtml(portfolioLocalizedCopy($row, $lang, 'title')),
            '{{portfolio.summary}}' => portfolioShareDescription(portfolioLocalizedCopy($row, $lang, 'summary') ?: $body),
            '{{portfolio.date}}' => portfolioHtml($row['date']),
            '{{portfolio.text}}' => $paragraphs,
            '{{portfolio.source}}' => $source,
        ]);
    }
    portfolioPageNotFound($lang);
}
