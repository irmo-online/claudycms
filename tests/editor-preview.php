<?php
/**
 * Tests für die Markdown-Vorschau im Editor (renderMarkdown() in
 * lib/views/admin/editor.php)
 *
 * Aufruf:  php tests/editor-preview.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Die Vorschau läuft im Browser. Der Test schneidet die beiden Funktionen aus
 * der View und führt sie mit Node aus. Ohne Node wird er übersprungen. Dieselben
 * Elemente auf der Website prüft tests/admin.php.
 */

$tests_run    = 0;
$tests_failed = 0;

function is_same($actual, $expected, string $what): void {
    global $tests_run, $tests_failed;
    $tests_run++;
    if ($actual === $expected) {
        echo '  ok    ' . $what . "\n";
        return;
    }
    $tests_failed++;
    echo '  FEHL  ' . $what . "\n";
    echo '        erwartet: ' . var_export($expected, true) . "\n";
    echo '        erhalten: ' . var_export($actual, true) . "\n";
}

$view  = (string)file_get_contents(dirname(__DIR__) . '/lib/views/admin/editor.php');
$start = strpos($view, 'function isSafeUrl(');
$end   = strpos($view, '})();', (int)$start);
if ($start === false || $end === false || !str_contains(substr($view, $start, $end - $start), 'function renderMarkdown(')) {
    echo "renderMarkdown() in lib/views/admin/editor.php nicht gefunden.\n";
    exit(1);
}

exec('node --version 2>&1', $node_version, $node_status);
if ($node_status !== 0) {
    echo "Node fehlt, Test übersprungen.\n";
    exit(0);
}

// [Markdown, erwartetes HTML, Beschreibung]
$cases = [
    ["1. eins\n2. zwei", "<ol><li>eins</li>\n<li>zwei</li></ol>", 'nummerierte Liste'],
    ["- a\n- b\n\n1. c", "<ul><li>a</li>\n<li>b</li></ul>\n\n<ol><li>c</li></ol>", 'beide Listenarten bleiben getrennt'],
    ["> eins\n> zwei\n>\n> drei", "<blockquote><p>eins\nzwei</p>\n<p>drei</p></blockquote>", 'Zitat mit mehreren Zeilen und Absätzen'],
    ["> <img src=x onerror=alert(1)>", "<blockquote><p>&lt;img src=x onerror=alert(1)&gt;</p></blockquote>", 'HTML im Zitat bleibt Text'],
    ["```\n- a\n**b**\n\n> c \$& \$1\n```", "<pre><code>- a\n**b**\n\n&gt; c \$&amp; \$1\n</code></pre>", 'Codeblock bleibt, wie er geschrieben wurde'],
    ['Text `**x**`', '<p>Text <code>**x**</code></p>', 'Inline-Code bleibt, wie er geschrieben wurde'],
    ["Text\n\n## Titel\n\n**fett**", "<p>Text\n\n<h2>Titel</h2>\n\n<strong>fett</strong></p>", 'übrige Elemente unverändert'],
];

$script = tempnam(sys_get_temp_dir(), 'cms-preview-') . '.js';
file_put_contents($script, substr($view, $start, $end - $start)
    . "\nprocess.stdout.write(JSON.stringify(" . json_encode(array_column($cases, 0)) . ".map(renderMarkdown)));\n");
$output = shell_exec('node ' . escapeshellarg($script));
@unlink($script);
@unlink(substr($script, 0, -3));

$results = json_decode((string)$output, true);
if (!is_array($results)) {
    echo "Node lieferte kein Ergebnis.\n";
    exit(1);
}

echo "\nMarkdown-Vorschau im Editor\n";
foreach ($cases as $i => [, $expected, $what]) {
    is_same($results[$i] ?? null, $expected, $what);
}

echo "\n" . str_repeat('─', 60) . "\n";
if ($tests_failed === 0) {
    echo "Alle {$tests_run} Prüfungen bestanden.\n";
    exit(0);
}
echo "{$tests_failed} von {$tests_run} Prüfungen fehlgeschlagen.\n";
exit(1);
