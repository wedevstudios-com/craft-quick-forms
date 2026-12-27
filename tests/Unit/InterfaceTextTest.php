<?php

/*
 * Nothing people read is written into a template, and the styles mirror in right-to-left languages.
 */

/**
 * A template with its Twig tags, comments, scripts and code samples taken out: what's left is printed as it is.
 */
function untranslatedTemplate(string $source): string
{
    $source = (string)preg_replace('/\{%-?\s*(js|css)\b.*?\{%-?\s*end\1\s*-?%\}/s', ' ', $source);
    $out = '';
    $length = strlen($source);
    $i = 0;
    while ($i < $length) {
        $open = substr($source, $i, 2);
        $close = ['{{' => '}}', '{%' => '%}', '{#' => '#}'][$open] ?? null;
        if ($close === null) {
            $out .= $source[$i++];
            continue;
        }
        // Skip to the tag's end, past any quoted text in it, which can hold braces.
        $i += 2;
        $quote = null;
        while ($i < $length) {
            $char = $source[$i];
            if ($quote !== null) {
                $i += $char === '\\' ? 2 : 1;
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($open !== '{#' && ($char === '"' || $char === "'")) {
                $quote = $char;
            } elseif (substr($source, $i, 2) === $close) {
                $i += 2;
                break;
            }
            $i++;
        }
        $out .= ' ';
    }

    return (string)preg_replace('/<(script|style|code|pre|kbd)\b.*?<\/\1>/s', ' ', $out);
}

it('writes no text people read into a template, only through translations', function() {
    $root = dirname(__DIR__, 2) . '/src/templates';
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!str_ends_with($file->getFilename(), '.twig')) {
            continue;
        }
        $html = untranslatedTemplate((string)file_get_contents($file->getPathname()));
        $name = substr($file->getPathname(), strlen($root) + 1);
        preg_match_all('/\s(title|aria-label|aria-description|placeholder|alt|label)="([^"]*)"/', $html, $attributes, PREG_SET_ORDER);
        foreach ($attributes as [, $attribute, $value]) {
            if (preg_match('/\p{L}{2,}/u', $value)) {
                $found[] = "$name: $attribute=\"$value\"";
            }
        }
        foreach (preg_split('/\n/', (string)preg_replace('/<[^>]*>/s', "\n", $html)) ?: [] as $text) {
            $text = trim(html_entity_decode($text));
            if (preg_match('/\p{L}{2,}/u', $text)) {
                $found[] = "$name: \"$text\"";
            }
        }
    }

    expect($found)->toBe([]);
});

it('finds text written into a template', function() {
    expect(trim(untranslatedTemplate("{{ 'Send'|t('quick-forms') }} <b>Hello</b> {% js %}go();{% endjs %}")))->toBe('<b>Hello</b>')
        ->and(trim(untranslatedTemplate("{{ '{n, plural, =1{one}}'|t('quick-forms', {n: 1}) }}")))->toBe('');
});

it('styles with logical sides, so the control panel and forms mirror in right-to-left languages', function() {
    $root = dirname(__DIR__, 2);
    $physical = '/^\s*(?:(?:margin|padding|border)-(?:left|right)\b|(?:left|right)\s*:|text-align:\s*(?:left|right)\b|float:\s*(?:left|right)\b'
        // Four values whose right and left differ.
        . '|(?:margin|padding|inset):[ \t]*[^\s;]+[ \t]+([^\s;]+)[ \t]+[^\s;]+[ \t]+(?!\1;)[^\s;]+;)/m';
    $found = [];
    foreach (['builder/src/builder.css', 'src/web/assets/cp/dist/cp.css', 'src/web/assets/front/dist/quick-forms.css'] as $file) {
        preg_match_all($physical, (string)file_get_contents("$root/$file"), $matches);
        foreach ($matches[0] as $line) {
            $found[] = "$file: " . trim($line);
        }
    }

    expect($found)->toBe([]);
});
