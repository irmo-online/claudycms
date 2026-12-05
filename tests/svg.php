<?php
/**
 * Tests für lib/svg.php
 *
 * Aufruf:  php tests/svg.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Prüft die Positivliste, bekannte Umgehungsversuche und die Ergänzungen an
 * Grafiken aus dem Chat und aus Grafikprogrammen. Die Wege über MCP und das
 * Admin-Formular liegen in tests/mcp.php und tests/admin.php.
 */

define('CMS_ENTRY', true);
require dirname(__DIR__) . '/lib/svg.php';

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

/** Inhalt in eine gültige Hülle setzen und prüfen. */
function check(string $inner, string $attributes = ''): array {
    return cms_sanitize_svg(
        '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" '
        . $attributes . '>' . $inner . '</svg>'
    );
}

// ─── Abgelehnt ──────────────────────────────────────────────────────────────

group('Gefährliches wird abgelehnt');

foreach ([
    'script'                       => '<script>alert(1)</script>',
    'script mit Präfix'            => '<s:script xmlns:s="http://www.w3.org/2000/svg">alert(1)</s:script>',
    'script tief verschachtelt'    => '<g><defs><g><script/></g></defs></g>',
    'foreignObject'                => '<foreignObject><p xmlns="http://www.w3.org/1999/xhtml">x</p></foreignObject>',
    'Link'                         => '<a href="javascript:alert(1)"><text>x</text></a>',
    'Animation'                    => '<rect><set attributeName="href" to="javascript:alert(1)"/></rect>',
    'onclick'                      => '<rect onclick="alert(1)"/>',
    'ONLOAD groß geschrieben'      => '<rect ONLOAD="alert(1)"/>',
    'use auf fremde Datei'         => '<use href="https://example.com/x.svg#a"/>',
    'use mit xlink auf fremde Datei' => '<use xlink:href="//example.com/x.svg#a"/>',
    'use mit data-URL'             => '<use href="data:image/svg+xml;base64,AAAA#a"/>',
    'image von fremdem Server'     => '<image href="https://example.com/x.png"/>',
    'image mit SVG als data-URL'   => '<image href="data:image/svg+xml;base64,AAAA"/>',
    'feImage'                      => '<filter><feImage href="https://example.com/x.png"/></filter>',
    'url() im Attribut'            => '<rect fill="url(https://example.com/x.svg#a)"/>',
    'url() im style-Attribut'      => '<rect style="fill:URL( \'https://example.com/x\' )"/>',
    'url() über Zeichenreferenz'   => '<rect style="fill:&#117;rl(//example.com/x)"/>',
    'url() über CSS-Escape'        => '<style>rect{fill:\75rl(//example.com/x)}</style>',
    '@import'                      => '<style>@import "https://example.com/x.css";</style>',
    '@import in CDATA'             => '<style><![CDATA[@import "//example.com/x.css";]]></style>',
    'Schrift von fremdem Server'   => '<style>@font-face{font-family:x;src:url(https://example.com/x.woff2)}</style>',
] as $name => $inner) {
    $r = check($inner);
    ok(!$r['ok'] && $r['error'] !== '', $name);
}

$bomb = '<!DOCTYPE svg [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text>&b;</text></svg>';
ok(!cms_sanitize_svg($bomb)['ok'], 'Entity-Definitionen');
$xxe = '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text>&x;</text></svg>';
ok(!cms_sanitize_svg($xxe)['ok'], 'externe Entity');
ok(!cms_sanitize_svg((string) mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $xxe, 'UTF-16', 'UTF-8'))['ok'], 'UTF-16');
ok(!cms_sanitize_svg('<?xml version="1.0" encoding="UTF-7"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/>')['ok'], 'andere Kodierung in der XML-Zeile');

group('Unbrauchbares wird abgelehnt');

ok(!cms_sanitize_svg('')['ok'], 'leerer Text');
ok(!cms_sanitize_svg('nur Text')['ok'], 'kein XML');
ok(!cms_sanitize_svg('<html><svg viewBox="0 0 1 1"/></html>')['ok'], 'HTML-Seite mit SVG darin');
$r = cms_sanitize_svg('<svg viewBox="0 0 1 1"><g><rect/>');
ok(!$r['ok'] && str_contains($r['error'], 'gültiges XML'), 'abgeschnittener Code, Meldung nennt den Grund');
ok(!cms_sanitize_svg('<svg><rect/></svg>')['ok'], 'weder viewBox noch feste Größe');
ok(!cms_sanitize_svg('<svg viewBox="0 0 0 10"/>')['ok'], 'viewBox ohne Fläche');
ok(!cms_sanitize_svg('<svg viewBox="0 0 abc 10"/>')['ok'], 'viewBox ohne Zahlen');
$r = check('<rect fill="var(--color-bg)"/>');
ok(!$r['ok'] && str_contains($r['error'], '--color-bg'), 'nicht definierte CSS-Variable, Meldung nennt sie');

// ─── Bereinigt ──────────────────────────────────────────────────────────────

group('Zusatzdaten fallen weg');

$r = cms_sanitize_svg(<<<'SVG'
<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<!-- Created with Inkscape -->
<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">
<svg xmlns="http://www.w3.org/2000/svg" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape"
     xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"
     width="20mm" height="10mm" viewBox="0 0 20 10" inkscape:version="1.3" data-name="Ebene 1">
  <sodipodi:namedview id="base"><script>alert(1)</script></sodipodi:namedview>
  <metadata><rdf:RDF>Autor</rdf:RDF></metadata>
  <style>.cls-1{fill:#f00}</style>
  <path class="cls-1" d="M0 0h20v10z" inkscape:label="Form"/>
</svg>
SVG);
ok($r['ok'], 'Inkscape-Export wird angenommen');
$svg = $r['svg'] ?? '';
ok(!preg_match('/DOCTYPE|namedview|script|Autor|inkscape:label|data-name|Created/', $svg), 'ohne Editor-Daten, Kommentare und DOCTYPE');
ok(str_contains($svg, '.cls-1{fill:#f00}') && str_contains($svg, 'd="M0 0h20v10z"'), 'Zeichnung und CSS bleiben');
ok(str_contains($svg, 'width="20mm"'), 'feste Größe bleibt');

// ─── Erhalten und ergänzt ───────────────────────────────────────────────────

group('Erlaubtes bleibt erhalten');

$r = check('<defs><linearGradient id="v"><stop offset="0" stop-color="#fff"/></linearGradient>'
    . '<marker id="p" orient="auto" refX="5"><path d="M0 0L5 5"/></marker></defs>'
    . '<rect fill="url(#v)" style="stroke:url(\'#v\')"/><line marker-end="url(#p)"/>'
    . '<use xlink:href="#v"/><text font-family="system-ui, sans-serif">A &amp; B &lt; C</text>'
    . '<image href="data:image/png;base64,iVBORw0KGgo="/>', 'role="img" aria-label="C:\Pfad"');
$svg = $r['svg'] ?? '';
ok($r['ok'], 'Verlauf, Marker, use, Text und eingebettetes PNG');
foreach (['fill="url(#v)"', 'marker-end="url(#p)"', 'xlink:href="#v"', 'A &amp; B &lt; C', 'data:image/png;base64,iVBORw0KGgo=', 'role="img"', 'C:\Pfad'] as $part) {
    ok(str_contains($svg, $part), $part);
}
ok(cms_sanitize_svg($svg)['svg'] === $svg, 'ein zweiter Durchlauf ändert nichts mehr');
ok(check('<style>svg{--c:#f00}</style><rect fill="var(--c)"/>')['ok'], 'selbst definierte CSS-Variable');
ok(check('<rect fill="var(--x, #f00)"/>')['ok'], 'CSS-Variable mit Ersatzwert');
ok(check('<style><![CDATA[g > rect{fill:red}]]></style>')['ok'], 'CSS in CDATA');

group('Fehlendes wird ergänzt');

$svg = cms_sanitize_svg('<svg width="100%" viewBox="0 0 680 400"><use xlink:href="#a"/></svg>')['svg'] ?? '';
ok(str_contains($svg, 'xmlns="http://www.w3.org/2000/svg"'), 'SVG-Namensraum');
ok(str_contains($svg, 'xmlns:xlink="http://www.w3.org/1999/xlink"'), 'xlink-Namensraum');
ok(str_contains($svg, 'width="680"') && str_contains($svg, 'height="400"'), 'Breite 100 % wird zur Größe aus der viewBox');
$svg = cms_sanitize_svg("\xEF\xBB\xBF" . '<svg width="30px" height="20"/>')['svg'] ?? '';
ok(str_contains($svg, 'viewBox="0 0 30 20"'), 'viewBox aus Breite und Höhe, BOM stört nicht');

// ─── Ergebnis ────────────────────────────────────────────────────────────────

echo "\n" . str_repeat('─', 60) . "\n";
if ($tests_failed === 0) {
    echo "Alle {$tests_run} Pruefungen bestanden.\n";
    exit(0);
}
echo "{$tests_failed} von {$tests_run} Pruefungen fehlgeschlagen.\n";
exit(1);
