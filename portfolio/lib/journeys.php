<?php
declare(strict_types=1);

// Extend pre-editor files in memory. Only the owner's explicit Save writes data.
function journeyDefaults(array $content, array $defaults): array {
    foreach (['uz','en','ru'] as $language) {
        foreach (['planner','cycle'] as $editor) {
            $content['roads'][$language][$editor] ??= $defaults['roads'][$language][$editor];
        }
    }
    return $content;
}

// cmsShape already guarantees the exact branching structure and leaf types.
// Use the same character budgets as the editor, independent of PHP extensions.
function journeyValid(array $roads): bool {
    $rules = json_decode(file_get_contents(__DIR__.'/journey-limits.json'), true, 16, JSON_THROW_ON_ERROR);
    foreach ($roads as $lang) {
        foreach ($rules as $section=>$fields) {
            foreach ($fields as $key=>$limits) {
                $rows = $lang[$section][$key];
                if (!in_array($key,['steps','specifics'],true)) $rows = [$rows];
                foreach ($rows as $row) {
                    foreach ((array)$row as $i=>$text) {
                        $limit = is_array($limits) ? $limits[$i] : $limits;
                        if (!preg_match('/\S/u',$text) || preg_match_all('/./us',$text)>$limit) return false;
                    }
                }
            }
        }
    }
    return true;
}

function journeyHTML(string $html, array $values, string $section): string {
    // Generated markers are only used in HTML text, never in attributes, URLs or scripts.
    $html = preg_replace_callback('~<!--sq:([a-zA-Z0-9.]+)-->([^<]*)<!--/sq-->~',
        static function(array $m) use ($values, $section): string {
            $path = explode('.', $m[1]);
            if (array_shift($path)!==$section) return $m[2];
            $value=$values;
            foreach ($path as $key) $value=$value[$key]??null;
            return is_string($value) ? htmlspecialchars($value, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') : $m[2];
        }, $html);
    if ($section==='planner' && $values) {
        $json = json_encode($values, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_HEX_APOS);
        $html = preg_replace_callback('~(<script type="application/json" id="brief-data">)[^<]*(</script>)~',
            static fn($m)=>$m[1].$json.$m[2], $html, 1);
    }
    return $html;
}
