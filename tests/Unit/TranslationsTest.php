<?php

/**
 * Every message the plugin prints in its own category, read from its PHP and Twig files.
 *
 * @return string[]
 */
function pluginMessages(): array
{
    $quoted = "'((?:[^'\\\\]|\\\\.)*)'";
    $patterns = [
        "/Craft::t\\((?:'quick-forms'|self::HANDLE|Plugin::HANDLE),\\s*$quoted/",
        // Permissions and other lists translate through a short closure.
        "/\\\$t\\($quoted/",
        "/$quoted\\s*\\|\\s*t\\('quick-forms'/",
    ];
    $messages = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!preg_match('/\.(php|twig)$/', $file->getFilename()) || str_contains($file->getPathname(), '/translations/')) {
            continue;
        }
        $source = (string)file_get_contents($file->getPathname());
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $source, $matches);
            foreach ($matches[1] as $message) {
                $messages[] = stripcslashes($message);
            }
        }
    }
    $messages = array_values(array_unique($messages));
    sort($messages);

    return $messages;
}

it('translates every message into every language it ships', function(string $language) {
    $translations = require dirname(__DIR__, 2) . "/src/translations/$language/quick-forms.php";
    $missing = array_values(array_diff(pluginMessages(), array_keys($translations)));
    $unused = array_values(array_diff(array_keys($translations), pluginMessages()));
    expect($missing)->toBe([], "Missing in $language")
        ->and($unused)->toBe([], "No longer used in $language")
        ->and(array_filter($translations, static fn(string $text): bool => trim($text) === ''))->toBe([]);
})->with(['de', 'es', 'fr', 'nl']);

it('keeps the placeholders of a message in its translations', function(string $language) {
    $translations = require dirname(__DIR__, 2) . "/src/translations/$language/quick-forms.php";
    foreach ($translations as $message => $text) {
        // Arguments, as `{name}` or `{count, plural, …}`; not the texts of a plural's cases, such as `=1{One}`.
        $pattern = '/(?<![=\w])\{(\w+)(?=[},])/';
        preg_match_all($pattern, $message, $expected);
        preg_match_all($pattern, $text, $found);
        sort($expected[1]);
        sort($found[1]);
        expect($found[1])->toBe($expected[1], "$language: $message");
    }
})->with(['de', 'es', 'fr', 'nl']);
