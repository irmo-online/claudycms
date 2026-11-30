<?php
declare(strict_types=1);

/**
 * Import von Schriften aus einer ZIP-Datei, wie Google Fonts sie liefert:
 * je Familie variable TTF-Dateien, darunter static/ mit den Einzelschnitten
 * und daneben die Lizenz. Bei mehreren Familien hat jede einen eigenen Ordner.
 *
 *   - cms_font_ttf_info()     Familie, Stil und Stärke aus einer TTF lesen
 *   - cms_font_zip_import()   ZIP prüfen und die nötigen Dateien übernehmen
 *
 * Die ZIP wird nie auf die Platte entpackt. Gelesen werden nur Schrift- und
 * Lizenzdateien, einzeln und mit Größengrenze. Pfade aus der ZIP dienen nur zur
 * Zuordnung, die Dateinamen auf dem Server erzeugt cms_font_add().
 *
 * Braucht lib/fonts.php und die PHP-Erweiterung zip (nur für den Import).
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

const CMS_FONT_ZIP_MAX_SIZE    = 30 * 1024 * 1024;
const CMS_FONT_ZIP_MAX_ENTRIES = 500;
const CMS_FONT_ZIP_MAX_FILES   = 60;
const CMS_FONT_LICENSE_MAX     = 100 * 1024;
const CMS_FONT_LICENSE_NAMES   = ['ofl.txt', 'license.txt', 'licence.txt', 'ufl.txt'];

/** Namenszusätze der Einzelschnitte und ihre Stärke. */
const CMS_FONT_WEIGHT_NAMES = [
    'thin' => 100, 'extralight' => 200, 'light' => 300, 'regular' => 400, 'medium' => 500,
    'semibold' => 600, 'bold' => 700, 'extrabold' => 800, 'black' => 900,
];

// ─── Angaben aus der Schriftdatei ─────────────────────────────────────────────

/**
 * Liest Familie, Stil und Stärke aus einer TTF, die cms_font_is_ttf() besteht.
 * Alle Positionen werden geprüft: die Angaben in der Datei sind nicht
 * vertrauenswürdig.
 *
 * Die Stärke ist bei variablen Schriften der Bereich der Achse "wght". Bei
 * Einzelschnitten hat der Zusatz im Dateinamen Vorrang vor der gespeicherten
 * Zahl, weil manche Schriften für Thin und ExtraLight beide 250 angeben.
 *
 * @return array{family: string, style: string, weight: string, variable: bool}|null
 */
function cms_font_ttf_info(string $data, string $filename): ?array {
    if (!cms_font_is_ttf($data)) {
        return null;
    }
    $tables = [];
    for ($i = 0, $n = unpack('n', substr($data, 4, 2))[1]; $i < $n; $i++) {
        $record = unpack('a4tag/Nchecksum/Noffset/Nlength', substr($data, 12 + $i * 16, 16));
        $tables[$record['tag']] = substr($data, $record['offset'], $record['length']);
    }

    $family = cms_font_ttf_family($tables['name'] ?? '');
    if ($family === '') {
        return null;
    }

    $os2    = $tables['OS/2'] ?? '';
    $italic = false;
    if (strlen($os2) >= 64) {
        $italic = (cms_font_uint16($os2, 62) & 1) === 1;
    } elseif (strlen($tables['head'] ?? '') >= 46) {
        $italic = (cms_font_uint16($tables['head'], 44) & 2) === 2;
    }

    $weight   = cms_font_ttf_weight_axis($tables['fvar'] ?? '');
    $variable = $weight !== null;
    if ($weight === null) {
        $stem   = strtolower(pathinfo($filename, PATHINFO_FILENAME));
        $dash   = strrpos($stem, '-');
        $suffix = $dash === false ? '' : substr($stem, $dash + 1);
        $named  = $suffix === 'italic' ? 'regular' : preg_replace('/italic\z/', '', $suffix);
        $number = CMS_FONT_WEIGHT_NAMES[$named] ?? (strlen($os2) >= 6 ? cms_font_uint16($os2, 4) : 400);
        $weight = cms_font_weight((string)$number);
    }
    if ($weight === null) {
        return null;
    }

    return [
        'family'   => $family,
        'style'    => ($italic ? FontStyle::Italic : FontStyle::Normal)->value,
        'weight'   => $weight,
        'variable' => $variable,
    ];
}

function cms_font_uint16(string $data, int $offset): int {
    return unpack('n', substr($data, $offset, 2))[1];
}

/**
 * Familienname aus der name-Tabelle: bevorzugt Eintrag 16 (Familie über alle
 * Schnitte), sonst Eintrag 1. Nur die Windows-Fassungen (UTF-16).
 */
function cms_font_ttf_family(string $table): string {
    if (strlen($table) < 6) {
        return '';
    }
    $count   = cms_font_uint16($table, 2);
    $strings = cms_font_uint16($table, 4);
    $found   = [];
    for ($i = 0; $i < $count && 6 + ($i + 1) * 12 <= strlen($table); $i++) {
        $r = unpack('nplatform/nencoding/nlanguage/nid/nlength/noffset', substr($table, 6 + $i * 12, 12));
        if ($r['platform'] !== 3 || ($r['id'] !== 1 && $r['id'] !== 16)
            || $strings + $r['offset'] + $r['length'] > strlen($table)) {
            continue;
        }
        // Englisch (US) gewinnt gegen andere Sprachen.
        if (isset($found[$r['id']]) && $r['language'] !== 0x409) {
            continue;
        }
        $found[$r['id']] = trim((string)mb_convert_encoding(substr($table, $strings + $r['offset'], $r['length']), 'UTF-8', 'UTF-16BE'));
    }
    return $found[16] ?? $found[1] ?? '';
}

/** Bereich der Achse "wght" in CSS-Schreibweise oder null ohne diese Achse. */
function cms_font_ttf_weight_axis(string $fvar): ?string {
    if (strlen($fvar) < 16) {
        return null;
    }
    $start = cms_font_uint16($fvar, 4);
    $count = cms_font_uint16($fvar, 8);
    $size  = cms_font_uint16($fvar, 10);
    for ($i = 0; $i < $count; $i++) {
        $at = $start + $i * $size;
        if ($size < 16 || $at + 16 > strlen($fvar)) {
            return null;
        }
        if (substr($fvar, $at, 4) !== 'wght') {
            continue;
        }
        // Festkommazahlen mit 16 Nachkommabits: Minimum, Standard, Maximum.
        $values = unpack('Nmin/Ndefault/Nmax', substr($fvar, $at + 4, 12));
        $min    = max(1, min(1000, (int)round($values['min'] / 65536)));
        $max    = max(1, min(1000, (int)round($values['max'] / 65536)));
        return cms_font_weight($max > $min ? $min . ' ' . $max : (string)$min);
    }
    return null;
}

// ─── Import ───────────────────────────────────────────────────────────────────

/**
 * Importiert die Schriften einer ZIP. Je Familienordner gilt: Gibt es für einen
 * Stil eine variable Datei, werden die Einzelschnitte dieses Stils aus static/
 * übergangen, denn die variable Datei deckt ihre Stärken ab. Vorhandene
 * Schnitte werden nicht ersetzt.
 *
 * @return array{ok: true, imported: array<string, int>, covered: int, existing: int, problems: list<string>}
 *         |array{ok: false, code: string, error: string}
 */
function cms_font_zip_import(string $path): array {
    if (!class_exists('ZipArchive')) {
        return cms_fonts_error('no_zip', 'Auf diesem Server fehlt die PHP-Erweiterung „zip“. Lade die Schriftdateien einzeln hoch.');
    }
    $zip = new ZipArchive();
    if ((int)@filesize($path) > CMS_FONT_ZIP_MAX_SIZE || (int)@filesize($path) === 0 || $zip->open($path, ZipArchive::RDONLY) !== true) {
        return cms_fonts_error('invalid_zip', 'Die Datei ist keine lesbare ZIP-Datei oder größer als ' . (CMS_FONT_ZIP_MAX_SIZE / 1048576) . ' MB.');
    }
    try {
        return cms_font_zip_process($zip);
    } finally {
        $zip->close();
    }
}

function cms_font_zip_process(ZipArchive $zip): array {
    if ($zip->numFiles > CMS_FONT_ZIP_MAX_ENTRIES) {
        return cms_fonts_error('too_many', 'Die ZIP-Datei enthält mehr als ' . CMS_FONT_ZIP_MAX_ENTRIES . ' Einträge. Lade weniger Schriften auf einmal herunter.');
    }

    // Erster Durchgang: nur die Angaben sammeln, die Inhalte nicht behalten.
    $fonts    = [];
    $licenses = [];
    $problems = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false) {
            continue;
        }
        $name = (string)$stat['name'];
        $base = basename($name);
        // Verwaltungsdateien, die macOS beim Packen anlegt.
        if (str_ends_with($name, '/') || str_starts_with($base, '.') || str_starts_with($name, '__MACOSX/')) {
            continue;
        }
        $folder = dirname($name) === '.' ? '' : dirname($name);

        if (in_array(strtolower($base), CMS_FONT_LICENSE_NAMES, true)) {
            if ($stat['size'] <= CMS_FONT_LICENSE_MAX) {
                $licenses[$folder] = $i;
            }
            continue;
        }

        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if ($ext === 'woff2') {
            $problems[] = $base . ': .woff2 aus einer ZIP geht nicht, lade die Datei einzeln hoch.';
            continue;
        }
        if ($ext !== 'ttf') {
            continue;
        }
        if ($stat['size'] > CMS_FONT_MAX_SIZE) {
            $problems[] = $base . ': größer als ' . (CMS_FONT_MAX_SIZE / 1048576) . ' MB.';
            continue;
        }
        // Die Längenangabe der ZIP kann falsch sein, deshalb zusätzlich die
        // Grenze beim Lesen.
        $data = $zip->getFromIndex($i, CMS_FONT_MAX_SIZE + 1);
        $info = is_string($data) && strlen($data) <= CMS_FONT_MAX_SIZE ? cms_font_ttf_info($data, $base) : null;
        if ($info === null) {
            $problems[] = $base . ': keine lesbare TTF-Schrift.';
            continue;
        }
        if (cms_font_family_name($info['family']) === null) {
            $problems[] = $base . ': Der Schriftname „' . $info['family'] . '“ ist vergeben oder enthält nicht erlaubte Zeichen.';
            continue;
        }
        // Familienordner: bei Einzelschnitten der Ordner über static/.
        $in_static = preg_match('~(?:\A|/)static(?:/|\z)~i', $folder) === 1;
        $root      = $in_static ? rtrim((string)preg_replace('~(?:\A|/)static(?:/.*)?\z~i', '', $folder), '/') : $folder;
        $fonts[]   = ['index' => $i, 'name' => $base, 'root' => $root, 'static' => $in_static] + $info;
    }

    $variable = [];
    foreach ($fonts as $font) {
        if ($font['variable']) {
            $variable[$font['root'] . '|' . $font['style']] = true;
        }
    }
    $selected = array_values(array_filter($fonts, static fn(array $f): bool =>
        !($f['static'] && !$f['variable'] && isset($variable[$f['root'] . '|' . $f['style']]))));
    $covered = count($fonts) - count($selected);

    if ($selected === []) {
        return cms_fonts_error('no_fonts', 'In der ZIP-Datei ist keine Schrift, die sich importieren lässt.'
            . ($problems !== [] ? ' ' . implode(' ', array_slice($problems, 0, 5)) : ''));
    }
    if (count($selected) > CMS_FONT_ZIP_MAX_FILES) {
        return cms_fonts_error('too_many', 'Der Import umfasst ' . count($selected) . ' Schriftdateien, erlaubt sind '
            . CMS_FONT_ZIP_MAX_FILES . '. Lade weniger Schriften auf einmal herunter.');
    }

    $imported = [];
    $existing = 0;
    foreach ($selected as $font) {
        $data    = $zip->getFromIndex($font['index'], CMS_FONT_MAX_SIZE + 1);
        $license = isset($licenses[$font['root']]) ? $zip->getFromIndex($licenses[$font['root']], CMS_FONT_LICENSE_MAX) : false;
        $result  = is_string($data)
            ? cms_font_add($font['family'], $font['weight'], $font['style'], $font['name'], $data, is_string($license) ? $license : '')
            : cms_fonts_error('read_failed', 'Datei in der ZIP nicht lesbar.');
        if ($result['ok']) {
            $family            = $result['font']['family'];
            $imported[$family] = ($imported[$family] ?? 0) + 1;
        } elseif ($result['code'] === 'duplicate') {
            $existing++;
        } elseif (in_array($result['code'], ['write_failed', 'corrupt'], true)) {
            // Betrifft alle weiteren Dateien genauso.
            return $result;
        } else {
            $problems[] = $font['name'] . ': ' . $result['error'];
        }
    }

    return ['ok' => true, 'imported' => $imported, 'covered' => $covered, 'existing' => $existing, 'problems' => $problems];
}
