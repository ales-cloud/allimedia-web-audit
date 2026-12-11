<?php

declare(strict_types=1);

// Jednorázová mechanická lokalizace nového pluginu, nikoli jeho runtime závislost.
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/plugin', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $tokens = token_get_all(file_get_contents($file->getPathname()));
    $result = '';
    $significant = [];
    foreach ($tokens as $token) {
        $text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
            && preg_match('/[áčďéěíňóřšťúůýž]/ui', $text)
            && !(end($significant) === '(' && in_array($significant[count($significant) - 2] ?? '', ['__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e'], true))) {
            $text = '__('.$text.', \'allimedia-leads\')';
        }
        if (is_array($token) && $token[0] === T_INLINE_HTML) {
            $text = preg_replace_callback('/(?<=>)([^<>]+)(?=<)/u', static function (array $match): string {
                $label = trim($match[1]);
                if ($label === '' || !preg_match('/\p{L}/u', $label) || $label === 'Allimedia Leads') {
                    return $match[1];
                }
                return str_replace($label, '<?php esc_html_e('.var_export($label, true).', \'allimedia-leads\'); ?>', $match[1]);
            }, $text);
        }
        $result .= $text;
        if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $significant[] = is_array($token) ? $token[1] : $token;
        }
    }
    file_put_contents($file->getPathname(), $result);
}
