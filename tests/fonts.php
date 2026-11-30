<?php
/**
 * Tests für lib/fonts.php
 *
 * Aufruf:  php tests/fonts.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Prüft Eingaben, Dateiprüfung, Speichern, Löschen, Auswahl und das erzeugte CSS.
 * Der Weg über das Admin-Formular liegt in tests/admin.php.
 */

// ─── Testumgebung ────────────────────────────────────────────────────────────

define('CMS_ENTRY', true);

$repo_root = dirname(__DIR__);
$tmp_dir   = sys_get_temp_dir() . '/cms-fonts-test-' . getmypid();

// Beide Pfade zeigen auf ein Wegwerf-Verzeichnis, das Repo bleibt unberührt.
define('CMS_FONTS_DIR', $tmp_dir . '/assets/user-fonts');
define('CMS_FONTS_FILE', $tmp_dir . '/config/fonts.json');

require_once $repo_root . '/lib/enums.php';
require_once $repo_root . '/lib/fonts.php';

// ─── Mini-Testhelfer ────────────────────────────────────────────────────────

$tests_run    = 0;
$tests_failed = 0;

function group(string $name): void {
    echo "\n" . $name . "\n";
}

function ok(bool $condition, string $what): void {
    global $tests_run, $tests_failed;
    $tests_run++;
    if ($condition) {
        echo "  ok    " . $what . "\n";
    } else {
        $tests_failed++;
        echo "  FEHL  " . $what . "\n";
    }
}

function is_same($actual, $expected, string $what): void {
    ok($actual === $expected, $what);
    if ($actual !== $expected) {
        echo "        erwartet: " . var_export($expected, true) . "\n";
        echo "        bekommen: " . var_export($actual, true) . "\n";
    }
}

function cleanup(string $dir): void {
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

function font_files(): array {
    return array_values(array_filter(
        glob(CMS_FONTS_DIR . '/*') ?: [],
        static fn(string $f): bool => !str_ends_with($f, 'fonts.css')
    ));
}

/** Kleinste Datei, deren Aufbau einer TTF entspricht. */
function fake_ttf(array $tags = ['cmap', 'head']): string {
    $data   = "\x00\x01\x00\x00" . pack('nnnn', count($tags), 0, 0, 0);
    $offset = 12 + 16 * count($tags);
    foreach ($tags as $i => $tag) {
        $data .= $tag . pack('NNN', 0, $offset + 4 * $i, 4);
    }
    return $data . str_repeat("\x00", 4 * count($tags));
}

cleanup($tmp_dir);
// Echte WOFF2-Datei aus dem Repo als Gegenprobe zur Prüfung.
$woff2 = (string)file_get_contents($repo_root . '/assets/fonts/quicksand-latin-400-normal.woff2');
$ttf   = fake_ttf();

// ─── Eingaben ───────────────────────────────────────────────────────────────

group('Familienname');
is_same(cms_font_family_name('  Roboto Mono '), 'Roboto Mono', 'Name wird getrimmt');
is_same(cms_font_family_name('Source_Sans-3'), 'Source_Sans-3', 'Binde- und Unterstrich sind erlaubt');
foreach (['', "Ro'boto", 'a{}', 'x;y', 'a</style>', 'a\\b', "a\nb", 'Doppelt  Leer', '-vorn', 'Schön', str_repeat('a', 61),
          'serif', 'Inherit', 'quicksand', 'League Spartan'] as $bad) {
    is_same(cms_font_family_name($bad), null, 'abgelehnt: ' . json_encode($bad));
}

group('Stärke');
is_same(cms_font_weight('400'), '400', 'einzelner Wert');
is_same(cms_font_weight('100-700'), '100 700', 'Bereich mit Bindestrich');
is_same(cms_font_weight('100 – 900'), '100 900', 'Bereich mit Gedankenstrich');
is_same(cms_font_weight('100 700'), '100 700', 'Bereich in CSS-Schreibweise');
foreach (['', '0', '1001', 'bold', '700-100', '400-400', '400;', '1 2 3'] as $bad) {
    is_same(cms_font_weight($bad), null, 'abgelehnt: ' . json_encode($bad));
}

// ─── Dateiprüfung ───────────────────────────────────────────────────────────

group('Dateiprüfung');
is_same(cms_font_validate_binary('a.woff2', $woff2)['ext'] ?? null, 'woff2', 'echte WOFF2-Datei');
is_same(cms_font_validate_binary('A.TTF', $ttf)['ext'] ?? null, 'ttf', 'TTF, Endung in Großschreibung');
is_same(cms_font_validate_binary('a.otf', $ttf)['code'] ?? null, 'invalid_extension', 'andere Endung');
is_same(cms_font_validate_binary('a.php', $ttf)['code'] ?? null, 'invalid_extension', 'PHP-Endung');
$bad_content = [
    'TTF-Inhalt als .woff2'      => ['a.woff2', $ttf],
    'WOFF2-Inhalt als .ttf'      => ['a.ttf', $woff2],
    'Text als .ttf'              => ['a.ttf', '<?php echo 1;'],
    'leere Datei'                => ['a.ttf', ''],
    'abgeschnittene WOFF2'       => ['a.woff2', substr($woff2, 0, -10)],
    'WOFF2 mit Anhang'           => ['a.woff2', $woff2 . 'anhang'],
    'nur WOFF2-Kennung'          => ['a.woff2', 'wOF2'],
    'TTF-Kennung ohne Tabellen'  => ['a.ttf', "\x00\x01\x00\x00" . str_repeat("\x00", 20)],
    'abgeschnittene TTF'         => ['a.ttf', substr($ttf, 0, -2)],
    'TTF ohne cmap'              => ['a.ttf', fake_ttf(['glyf', 'head'])],
];
foreach ($bad_content as $what => [$name, $data]) {
    is_same(cms_font_validate_binary($name, $data)['code'] ?? null, 'invalid_content', $what);
}
is_same(cms_font_validate_binary('a.ttf', str_repeat('x', CMS_FONT_MAX_SIZE + 1))['code'] ?? null, 'too_large', 'zu groß');

// ─── Speichern ──────────────────────────────────────────────────────────────

group('Ausgangszustand');
is_same(cms_fonts_load(), cms_fonts_empty(), 'ohne Datei leerer Stand');

group('Speichern');
$first = cms_font_add('Roboto Mono', '400', 'normal', '../../evil.php.ttf', $ttf);
ok($first['ok'], 'erste Datei gespeichert');
$file = $first['font']['file'] ?? '';
ok(preg_match('/^roboto-mono-400-normal-[0-9a-f]{16}\.ttf$/', $file) === 1, 'Dateiname wird selbst erzeugt');
is_same(file_get_contents(CMS_FONTS_DIR . '/' . $file), $ttf, 'Inhalt unverändert');
$css = (string)file_get_contents(CMS_FONTS_DIR . '/fonts.css');
ok(str_contains($css, "font-family: 'Roboto Mono';"), 'CSS nennt die Familie');
ok(str_contains($css, "src: url('" . $file . "') format('truetype');"), 'CSS verweist relativ auf die Datei');

$second = cms_font_add('roboto mono', '100-700', 'italic', 'x.woff2', $woff2);
is_same($second['font']['family'] ?? null, 'Roboto Mono', 'vorhandene Schreibweise gilt für die Familie');
is_same(count(cms_font_families(cms_fonts_load()['files'])), 1, 'beide Dateien bilden eine Familie');
$css = (string)file_get_contents(CMS_FONTS_DIR . '/fonts.css');
ok(str_contains($css, "font-weight: 100 700;") && str_contains($css, "format('woff2')"), 'variabler Bereich und WOFF2 im CSS');

group('Abgelehnte Uploads hinterlassen nichts');
$before = [file_get_contents(CMS_FONTS_FILE), file_get_contents(CMS_FONTS_DIR . '/fonts.css'), font_files()];
is_same(cms_font_add('ROBOTO MONO', '400', 'normal', 'a.ttf', $ttf)['code'] ?? null, 'duplicate', 'gleiche Stärke und gleicher Stil');
is_same(cms_font_add('a;}', '400', 'normal', 'a.ttf', $ttf)['code'] ?? null, 'invalid_family', 'Name');
is_same(cms_font_add('Neu', 'fett', 'normal', 'a.ttf', $ttf)['code'] ?? null, 'invalid_weight', 'Stärke');
is_same(cms_font_add('Neu', '400', 'oblique', 'a.ttf', $ttf)['code'] ?? null, 'invalid_style', 'Stil');
is_same(cms_font_add('Neu', '400', 'normal', 'a.ttf', 'kaputt')['code'] ?? null, 'invalid_content', 'Inhalt');
is_same([file_get_contents(CMS_FONTS_FILE), file_get_contents(CMS_FONTS_DIR . '/fonts.css'), font_files()], $before, 'Daten, CSS und Dateien unverändert');

// ─── Löschen ────────────────────────────────────────────────────────────────

group('Löschen');
$assign = static fn(string $family): array => cms_fonts_assign(['site_name' => $family]);
$assign('Roboto Mono');
ok(cms_font_delete($second['font']['id'])['ok'], 'weitere Datei einer verwendeten Familie darf weg');
is_same(cms_font_delete($first['font']['id'])['code'] ?? null, 'in_use', 'letzte Datei einer verwendeten Familie bleibt');
ok(is_file(CMS_FONTS_DIR . '/' . $file), 'Datei noch vorhanden');
$assign('');
is_same(cms_font_delete('gibtsnicht')['code'] ?? null, 'not_found', 'unbekannte ID');
ok(cms_font_delete($first['font']['id'])['ok'], 'ohne Verwendung löschbar');
is_same(font_files(), [], 'keine Schriftdateien mehr');
ok(!is_file(CMS_FONTS_DIR . '/fonts.css'), 'ohne Schriften und Auswahl gibt es kein fonts.css');

// ─── Auswahl ────────────────────────────────────────────────────────────────

group('Schriftauswahl');
$mono = cms_font_add('Roboto Mono', '400', 'normal', 'a.ttf', $ttf)['font'];
$css  = static fn(): string => (string)file_get_contents(CMS_FONTS_DIR . '/fonts.css');
ok(!str_contains($css(), ':root') && !str_contains($css(), '.site-name'), 'Installieren allein ändert nichts am Design');

ok(cms_fonts_assign(['site_name' => 'Roboto Mono'])['ok'], 'Seitenname gesetzt');
ok(str_contains($css(), ".site-name {\n    font-family: 'Roboto Mono', " . CMS_FONT_FALLBACK . ";\n}"), 'Regel für den Seitennamen');
ok(!str_contains($css(), ':root'), 'Variablen bleiben unberührt');

cms_fonts_assign(['heading' => 'Quicksand', 'body' => 'Roboto Mono']);
ok(str_contains($css(), "--font-heading: 'Quicksand', "), 'mitgelieferte Schrift ist wählbar');
ok(str_contains($css(), "--font-body: 'Roboto Mono', "), 'eigene Schrift für den Fließtext');
is_same(cms_fonts_load()['assignments']['site_name'], 'Roboto Mono', 'nicht genannter Bereich bleibt');

$before = [file_get_contents(CMS_FONTS_FILE), $css()];
is_same(cms_fonts_assign(['heading' => '', 'body' => 'Gibt Es Nicht'])['code'] ?? null, 'unknown_font', 'unbekannte Schrift');
is_same(cms_fonts_assign(['footer' => 'Quicksand'])['code'] ?? null, 'invalid_slot', 'unbekannter Bereich');
is_same([file_get_contents(CMS_FONTS_FILE), $css()], $before, 'dabei wird auch kein Teil übernommen');

cms_fonts_assign(['heading' => '', 'body' => '', 'site_name' => '']);
ok(str_contains($css(), '@font-face') && !str_contains($css(), ':root') && !str_contains($css(), '.site-name'), 'aufgehobene Auswahl verschwindet aus dem CSS');
cms_font_delete($mono['id']);

cms_fonts_assign(['site_name' => 'Quicksand']);
ok(str_contains($css(), '.site-name') && !str_contains($css(), '@font-face'), 'Auswahl ohne eigene Dateien erzeugt CSS');
cms_fonts_assign(['site_name' => '']);
ok(!is_file(CMS_FONTS_DIR . '/fonts.css'), 'ohne Auswahl wird fonts.css entfernt');

group('Mitgelieferte Schriften passen zu style.css');
$style_css = (string)file_get_contents($repo_root . '/assets/style.css');
foreach (CMS_FONT_BUILTIN as $family) {
    ok(str_contains($style_css, cms_font_stack($family) . ';'), $family . ': gleicher Wert wie in style.css');
}

// ─── Veränderte Datendatei ──────────────────────────────────────────────────

group('Von Hand veränderte oder beschädigte Daten');
$good = ['id' => '1', 'family' => 'Gut', 'weight' => '400', 'style' => 'normal', 'file' => 'gut.ttf'];
file_put_contents(CMS_FONTS_FILE, json_encode(['files' => [
    $good,
    ['family' => "x'; } body { display:none } a {"] + $good,
    ['weight' => '400; color: red'] + $good,
    ['style' => 'oblique'] + $good,
    ['file' => '../config.php'] + $good,
    ['file' => "a.ttf\n"] + $good,
    ['family' => ['Array']] + $good,
    'kein Eintrag',
], 'assignments' => ['heading' => ['Array'], 'body' => "x'; } a {", 'site_name' => 'Gut']]));
$loaded = cms_fonts_load();
is_same(array_column($loaded['files'], 'family'), ['Gut'], 'nur der gültige Eintrag bleibt');
is_same($loaded['assignments'], ['heading' => '', 'body' => '', 'site_name' => 'Gut'], 'ungültige Zuweisungen werden leer');

file_put_contents(CMS_FONTS_FILE, '{ kaputt');
is_same(cms_fonts_load(), cms_fonts_empty(), 'beschädigte Datei liefert leeren Stand');
is_same(cms_font_add('Neu', '400', 'normal', 'a.ttf', $ttf)['code'] ?? null, 'corrupt', 'Schreiben wird verweigert');
is_same(file_get_contents(CMS_FONTS_FILE), '{ kaputt', 'beschädigte Datei bleibt erhalten');
is_same(font_files(), [], 'keine Datei liegen geblieben');

// ─── Ergebnis ────────────────────────────────────────────────────────────────

cleanup($tmp_dir);
echo "\n" . str_repeat('─', 60) . "\n";
if ($tests_failed === 0) {
    echo "Alle {$tests_run} Pruefungen bestanden.\n";
    exit(0);
}
echo "{$tests_failed} von {$tests_run} Pruefungen fehlgeschlagen.\n";
exit(1);
