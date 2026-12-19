<?php
/**
 * Tests für lib/html-markdown.php
 *
 * Aufruf:  php tests/html-markdown.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Prüft die Umwandlung von Landingpage-HTML in Markdown: welche Elemente
 * wie herauskommen, was wegfällt und dass kaputtes oder leeres HTML keinen
 * Fehler wirft. Den Weg über /content/<datei>.md prüft tests/admin.php.
 */

define('CMS_ENTRY', true);
require dirname(__DIR__) . '/lib/html-markdown.php';

// ─── Mini-Testhelfer ────────────────────────────────────────────────────────

$tests_run    = 0;
$tests_failed = 0;

function group(string $name): void {
    echo "\n" . $name . "\n";
}

function ok(bool $condition, string $what): void {
    global $tests_run, $tests_failed;
    $tests_run++;
    if (!$condition) {
        $tests_failed++;
    }
    echo ($condition ? '  ok    ' : '  FEHL  ') . $what . "\n";
}

function is_same($actual, $expected, string $what): void {
    ok($actual === $expected, $what);
    if ($actual !== $expected) {
        echo "        erwartet: " . var_export($expected, true) . "\n";
        echo "        erhalten: " . var_export($actual, true) . "\n";
    }
}

$md = static fn(string $html): string => cms_html_to_markdown($html);

// ─── Grundelemente ──────────────────────────────────────────────────────────

group('Überschriften und Absätze');

is_same($md('<h1>Titel</h1><p>Erster Absatz.</p>'), "# Titel\n\nErster Absatz.\n", 'h1 und p');
is_same($md('<h3>Drei</h3>'), "### Drei\n", 'h3 behält seine Ebene');
is_same($md("<p>Viel\n   Leerraum\tim   Text</p>"), "Viel Leerraum im Text\n", 'Leerraum im Absatz wird zusammengefasst');
is_same($md('<p>Zeile eins<br>Zeile zwei</p>'), "Zeile eins\nZeile zwei\n", 'br wird ein Zeilenumbruch');
is_same($md('<p>Ä ö ü ß – „Zitat“ €</p>'), "Ä ö ü ß – „Zitat“ €\n", 'Umlaute und Sonderzeichen bleiben intakt');
is_same($md('<p>A &amp; B &lt;tag&gt; &nbsp;C</p>'), "A & B <tag> C\n", 'Entities werden zu Text');
is_same($md('<h2></h2><p>  </p>'), '', 'leere Überschrift und leerer Absatz fallen weg');

group('Hervorhebungen, Links und Bilder');

is_same($md('<p>Ein <strong>fetter</strong> und <em>kursiver</em> Text</p>'), "Ein **fetter** und *kursiver* Text\n", 'strong und em');
is_same($md('<p>Ein<b> fetter </b>Text</p>'), "Ein **fetter** Text\n", 'Leerraum innerhalb der Hervorhebung wandert nach außen');
is_same($md('<p><code>php -l</code> und <del>alt</del></p>'), "`php -l` und ~~alt~~\n", 'code und del');
is_same($md('<p>Siehe <a href="https://example.test/x">hier</a>.</p>'), "Siehe [hier](https://example.test/x).\n", 'Link mit Ziel');
is_same($md('<p><a href="#vorteile">Zu den Vorteilen</a></p>'), "Zu den Vorteilen\n", 'Sprungmarke auf der Seite: nur der Text bleibt');
is_same($md('<p><a href="javascript:alert(1)">Klick</a></p>'), "Klick\n", 'javascript:-Link: nur der Text bleibt');
is_same($md('<p><img src="assets/images/a.jpg" alt="Ein Bild"></p>'), "![Ein Bild](assets/images/a.jpg)\n", 'Bild mit Alt-Text, Pfad wie in der Quelle');
is_same($md('<p><img alt="ohne Quelle"></p>'), '', 'Bild ohne src fällt weg');

// ─── Listen, Tabellen, FAQ ──────────────────────────────────────────────────

group('Listen');

is_same($md('<ul><li>Eins</li><li>Zwei</li></ul>'), "- Eins\n- Zwei\n", 'ungeordnete Liste');
is_same($md('<ol><li>Erst</li><li>Dann</li></ol>'), "1. Erst\n2. Dann\n", 'nummerierte Liste');
is_same(
    $md('<ol><li><h3>Schritt</h3><p>Erklärung</p></li><li><h3>Noch einer</h3><p>Mehr</p></li></ol>'),
    "1. **Schritt**\n\n   Erklärung\n\n2. **Noch einer**\n\n   Mehr\n",
    'Überschrift im Listenpunkt wird fett, weitere Absätze eingerückt'
);
is_same(
    $md('<ul><li>Oben<ul><li>Unten</li></ul></li></ul>'),
    "- Oben\n\n  - Unten\n",
    'Unterliste wird eingerückt'
);

group('Tabellen');

is_same(
    $md('<table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table>'),
    "| A | B |\n| --- | --- |\n| 1 | 2 |\n",
    'Tabelle mit Kopfzeile'
);
is_same(
    $md('<table><tbody><tr><td>x|y</td></tr><tr><td>1</td><td>2</td></tr></tbody></table>'),
    "| x\\|y |  |\n| --- | --- |\n| 1 | 2 |\n",
    'Senkrechter Strich wird maskiert, kurze Zeilen werden aufgefüllt'
);

group('FAQ und Zitate');

is_same(
    $md('<details><summary>Frage?</summary><p>Antwort.</p></details>'),
    "**Frage?**\n\nAntwort.\n",
    'details/summary: Frage fett, Antwort darunter'
);
is_same($md('<blockquote><p>Zitat</p></blockquote>'), "> Zitat\n", 'blockquote');
is_same($md("<pre>a  b\n  c</pre>"), "```\na  b\n  c\n```\n", 'pre behält Leerraum im Codeblock');

// ─── Gestaltung fällt weg ───────────────────────────────────────────────────

group('Gestaltung und Bedienelemente fallen weg');

$noise = '<style>.x{color:red}</style><svg><text>Grafiktext</text></svg>'
    . '<form><input value="Feld"><button>Senden</button></form><script>alert(1)</script>'
    . '<span aria-hidden="true">Icon</span><p hidden>Versteckt</p><p>Inhalt</p>';
is_same($md($noise), "Inhalt\n", 'style, svg, form, button, script, aria-hidden und hidden fallen weg');

is_same(
    $md("<div class=\"facts\">\n<span>Keine Datenbank</span>\n<span>Keine Plugins</span>\n</div>"),
    "Keine Datenbank\nKeine Plugins\n",
    'Inline-Elemente untereinander im Quelltext bleiben getrennte Zeilen'
);
is_same(
    $md('<section><div><div><h2>Tief</h2><div><p>Verschachtelt</p></div></div></div></section>'),
    "## Tief\n\nVerschachtelt\n",
    'Layout-Container tragen nichts bei, nur ihr Inhalt'
);
is_same(
    $md('<div>Lose<p>Absatz</p>danach</div>'),
    "Lose\n\nAbsatz\n\ndanach\n",
    'loser Text zwischen Blöcken wird ein eigener Absatz'
);

// ─── Robustheit ─────────────────────────────────────────────────────────────

group('Leeres und kaputtes HTML');

is_same($md(''), '', 'leerer String');
is_same($md("  \n "), '', 'nur Leerraum');
is_same($md('<div><svg></svg></div>'), '', 'nur Gestaltung ergibt einen leeren String');
// Wie libxml kaputtes HTML repariert, hängt an der Version. Geprüft wird
// deshalb nur, dass kein Text verloren geht, nicht die genaue Form.
$broken = $md('<p>Offen<div>Kaputt</p></div><h2>Weiter');
ok(str_contains($broken, 'Offen') && str_contains($broken, 'Kaputt') && str_contains($broken, '## Weiter'), 'falsch verschachteltes HTML wirft keinen Fehler und verliert keinen Text');
is_same($md('Nur Text ohne Tags'), "Nur Text ohne Tags\n", 'reiner Text ohne Tags');

// ─── Ergebnis ────────────────────────────────────────────────────────────────

echo "\n";
echo str_repeat('─', 60) . "\n";
if ($tests_failed === 0) {
    echo "Alle {$tests_run} Prüfungen grün.\n";
    exit(0);
}
echo "{$tests_failed} von {$tests_run} Prüfungen fehlgeschlagen.\n";
exit(1);
