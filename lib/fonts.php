<?php
declare(strict_types=1);

/**
 * Verwaltung selbst hochgeladener Schriftarten.
 *
 * Die Dateien liegen in assets/user-fonts/, daneben das daraus erzeugte
 * fonts.css mit den @font-face-Regeln und der Schriftauswahl. Das Frontend
 * bindet fonts.css ein, sobald es die Datei gibt. Die Schriftdaten stehen in
 * config/fonts.json:
 *
 *   files       Einträge {id, family, weight, style, file, license, size,
 *               created_at}. Dateien mit gleichem family-Wert bilden eine
 *               Familie. license ist der Dateiname des Lizenztexts, den die
 *               Familie teilt, oder ''.
 *   assignments Familie je Bereich (CMS_FONT_SLOTS), '' = keine Auswahl. Dann
 *               gilt, was assets/style.css vorgibt.
 *
 * Beides liegt bewusst nicht in assets/style.css oder assets/fonts/: die
 * werden bei einem Update per FTP überschrieben.
 *
 *   - cms_fonts_load()            Daten lesen, bereinigt
 *   - cms_font_families()         Dateien nach Familie gruppiert
 *   - cms_font_family_name()      Familienname prüfen
 *   - cms_font_weight()           Stärke oder Stärkebereich prüfen
 *   - cms_font_validate_binary()  Dateiinhalt prüfen (WOFF2, TTF)
 *   - cms_font_add()              Datei speichern und eintragen
 *   - cms_font_delete()           Datei und Eintrag löschen
 *   - cms_fonts_assign()          Schriftauswahl speichern
 *   - cms_font_choices()          wählbare Familien
 *   - cms_fonts_css()             Inhalt von fonts.css erzeugen
 *
 * Schriftname, Stärke und Dateiname landen ungeschützt im erzeugten CSS.
 * Deshalb gilt für alle drei eine enge Zeichen-Whitelist, beim Schreiben und
 * noch einmal beim Lesen.
 *
 * Braucht FontStyle aus lib/enums.php. HTTP-Zugriff auf diesen Ordner ist per
 * lib/.htaccess gesperrt.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

// ─── Konfiguration ────────────────────────────────────────────────────────────

// Überschreibbar per !defined()-Guard, damit Testskripte gegen ein
// Wegwerf-Verzeichnis arbeiten können.
if (!defined('CMS_FONTS_DIR')) {
    define('CMS_FONTS_DIR', dirname(__DIR__) . '/assets/user-fonts');
}
if (!defined('CMS_FONTS_FILE')) {
    define('CMS_FONTS_FILE', dirname(__DIR__) . '/config/fonts.json');
}

const CMS_FONT_MAX_SIZE   = 2 * 1024 * 1024;
const CMS_FONT_SLOTS      = ['heading', 'body', 'site_name'];
const CMS_FONT_NAME_MAX   = 60;
const CMS_FONT_EXTENSIONS = ['woff2', 'ttf'];

/** Die mitgelieferten Schriften aus assets/style.css, ebenfalls wählbar. */
const CMS_FONT_BUILTIN  = ['League Spartan', 'Quicksand'];
const CMS_FONT_FALLBACK = "'Helvetica Neue', Helvetica, Arial, sans-serif";

/**
 * Namen, die eine eigene Schrift nicht tragen darf: die mitgelieferten
 * Schriften (sonst gäbe es zwei Definitionen) und die generischen
 * CSS-Familien.
 */
const CMS_FONT_RESERVED_NAMES = [
    'league spartan', 'quicksand',
    'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui',
    'inherit', 'initial', 'unset', 'revert',
];

/** Einheitliches Fehlerformat, analog cms_redirects_error(). */
function cms_fonts_error(string $code, string $message): array {
    return ['ok' => false, 'code' => $code, 'error' => $message];
}

// ─── Eingaben prüfen ──────────────────────────────────────────────────────────

/** Der bereinigte Familienname oder null, wenn er nicht erlaubt ist. */
function cms_font_family_name(string $name): ?string {
    $name = trim($name);
    // \z statt $: $ ließe einen abschließenden Zeilenumbruch durch.
    if (strlen($name) > CMS_FONT_NAME_MAX || preg_match('/^[A-Za-z0-9]+(?:[ _-][A-Za-z0-9]+)*\z/', $name) !== 1) {
        return null;
    }
    return in_array(strtolower($name), CMS_FONT_RESERVED_NAMES, true) ? null : $name;
}

/**
 * Eine Stärke ("400") oder bei variablen Schriften ein Bereich ("100 700",
 * auch als "100-700" eingegeben). Rückgabe in CSS-Schreibweise oder null.
 */
function cms_font_weight(string $weight): ?string {
    if (preg_match('/^(\d{1,4})(?:(?:\s*[-–]\s*|\s+)(\d{1,4}))?\z/u', trim($weight), $m) !== 1) {
        return null;
    }
    $from = (int)$m[1];
    $to   = isset($m[2]) ? (int)$m[2] : null;
    if ($from < 1 || $from > 1000) {
        return null;
    }
    if ($to === null) {
        return (string)$from;
    }
    return ($to > $from && $to <= 1000) ? $from . ' ' . $to : null;
}

/**
 * Prüft Endung, Größe und Aufbau einer Schriftdatei. Die Endung allein sagt
 * nichts aus, deshalb wird der Dateikopf gelesen: bei WOFF2 Kennung und
 * Längenangabe, bei TTF zusätzlich das Tabellenverzeichnis. Das ist keine
 * vollständige Schriftprüfung, hält aber fremde und abgeschnittene Dateien ab.
 *
 * @return array{ok: true, ext: string}|array{ok: false, code: string, error: string}
 */
function cms_font_validate_binary(string $filename, string $data): array {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, CMS_FONT_EXTENSIONS, true)) {
        return cms_fonts_error('invalid_extension', 'Erlaubt sind nur .woff2- und .ttf-Dateien.');
    }
    if (strlen($data) > CMS_FONT_MAX_SIZE) {
        return cms_fonts_error('too_large', 'Die Datei ist größer als ' . (CMS_FONT_MAX_SIZE / 1048576) . ' MB.');
    }
    $valid = $ext === 'woff2' ? cms_font_is_woff2($data) : cms_font_is_ttf($data);
    return $valid
        ? ['ok' => true, 'ext' => $ext]
        : cms_fonts_error('invalid_content', 'Die Datei ist keine gültige .' . $ext . '-Schriftdatei.');
}

function cms_font_is_woff2(string $data): bool {
    // Der Kopf ist 48 Bytes lang: Kennung, Schriftart, Gesamtlänge, Anzahl Tabellen.
    if (strlen($data) <= 48 || !str_starts_with($data, 'wOF2')) {
        return false;
    }
    $head = unpack('Nlength/ntables', substr($data, 8, 6));
    return in_array(substr($data, 4, 4), ["\x00\x01\x00\x00", 'OTTO', 'true'], true)
        && $head['length'] === strlen($data)
        && $head['tables'] > 0;
}

function cms_font_is_ttf(string $data): bool {
    $size = strlen($data);
    if ($size < 12 || !in_array(substr($data, 0, 4), ["\x00\x01\x00\x00", 'true'], true)) {
        return false;
    }
    $tables = unpack('n', substr($data, 4, 2))[1];
    if ($tables < 1 || 12 + $tables * 16 > $size) {
        return false;
    }
    $tags = [];
    for ($i = 0; $i < $tables; $i++) {
        $record = unpack('a4tag/Nchecksum/Noffset/Nlength', substr($data, 12 + $i * 16, 16));
        if ($record['offset'] + $record['length'] > $size) {
            return false;
        }
        $tags[] = $record['tag'];
    }
    // Ohne Zeichenzuordnung und Kopftabelle kann kein Browser die Schrift nutzen.
    return in_array('cmap', $tags, true) && in_array('head', $tags, true);
}

// ─── Lesen ────────────────────────────────────────────────────────────────────

function cms_fonts_empty(): array {
    return ['files' => [], 'assignments' => array_fill_keys(CMS_FONT_SLOTS, '')];
}

/**
 * Bringt die dekodierten Daten in die erwartete Form. Einträge, die nicht den
 * Regeln entsprechen (etwa nach Änderungen von Hand), fallen weg, damit nie
 * ungeprüfte Werte ins CSS gelangen.
 */
function cms_fonts_normalize(array $data): array {
    $out = cms_fonts_empty();
    foreach (is_array($data['files'] ?? null) ? $data['files'] : [] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        foreach (['id', 'family', 'weight', 'style', 'file'] as $key) {
            if (!is_string($entry[$key] ?? null)) {
                continue 2;
            }
        }
        if (cms_font_family_name($entry['family']) !== $entry['family']
            || cms_font_weight($entry['weight']) !== $entry['weight']
            || FontStyle::tryFrom($entry['style']) === null
            || preg_match('/^[a-z0-9-]+\.(woff2|ttf)\z/', $entry['file']) !== 1) {
            continue;
        }
        $license = $entry['license'] ?? '';
        $out['files'][] = [
            'id'         => $entry['id'],
            'family'     => $entry['family'],
            'weight'     => $entry['weight'],
            'style'      => $entry['style'],
            'file'       => $entry['file'],
            'license'    => is_string($license) && preg_match('/^license-[a-z0-9-]+\.txt\z/', $license) === 1 ? $license : '',
            'size'       => (int)($entry['size'] ?? 0),
            'created_at' => (string)($entry['created_at'] ?? ''),
        ];
    }
    $choices = cms_font_choices($out['files']);
    foreach (CMS_FONT_SLOTS as $slot) {
        $value = $data['assignments'][$slot] ?? '';
        $out['assignments'][$slot] = in_array($value, $choices, true) ? $value : '';
    }
    return $out;
}

/** Aktueller Stand, leer wenn es noch keine Datei gibt oder sie unlesbar ist. */
function cms_fonts_load(): array {
    $raw  = is_file(CMS_FONTS_FILE) ? (string)@file_get_contents(CMS_FONTS_FILE) : '';
    $data = json_decode($raw, true);
    return is_array($data) ? cms_fonts_normalize($data) : cms_fonts_empty();
}

/**
 * Die Dateien nach Familie gruppiert, Familien nach Name, Schnitte nach Stil
 * und Stärke sortiert.
 *
 * @return array<string, list<array>>
 */
function cms_font_families(array $files): array {
    $families = [];
    foreach ($files as $file) {
        $families[$file['family']][] = $file;
    }
    ksort($families, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($families as &$cuts) {
        usort($cuts, static fn(array $a, array $b): int =>
            [$a['style'] !== 'normal', (int)$a['weight']] <=> [$b['style'] !== 'normal', (int)$b['weight']]);
    }
    unset($cuts);
    return $families;
}

/**
 * Alle Familien, die sich zuweisen lassen: erst die mitgelieferten, dann die
 * hochgeladenen.
 *
 * @return list<string>
 */
function cms_font_choices(array $files): array {
    // strval: ein rein numerischer Familienname wird als Array-Schlüssel zu int.
    return array_merge(CMS_FONT_BUILTIN, array_map('strval', array_keys(cms_font_families($files))));
}

// ─── CSS ──────────────────────────────────────────────────────────────────────

/** Der vollständige Wert für font-family, mit Ersatzschriften. */
function cms_font_stack(string $family): string {
    return "'" . $family . "', " . CMS_FONT_FALLBACK;
}

/** Gibt es etwas auszugeben? Sonst braucht das Frontend kein fonts.css. */
function cms_fonts_has_css(array $state): bool {
    return $state['files'] !== [] || array_filter($state['assignments']) !== [];
}

/**
 * Die @font-face-Regeln (URLs relativ zu fonts.css) und die Schriftauswahl.
 * fonts.css wird nach style.css geladen, gleich starke Regeln gewinnen also.
 * custom.css kommt danach und behält das letzte Wort.
 */
function cms_fonts_css(array $state): string {
    $css = "/* Automatisch erzeugt. Änderungen hier gehen beim nächsten Speichern verloren. */\n";
    foreach (cms_font_families($state['files']) as $family => $cuts) {
        foreach ($cuts as $cut) {
            $format = str_ends_with($cut['file'], '.woff2') ? 'woff2' : 'truetype';
            $css .= "\n@font-face {\n"
                . "    font-family: '" . $family . "';\n"
                . '    font-style: ' . $cut['style'] . ";\n"
                . '    font-weight: ' . $cut['weight'] . ";\n"
                . "    font-display: swap;\n"
                . "    src: url('" . $cut['file'] . "') format('" . $format . "');\n"
                . "}\n";
        }
    }

    $variables = '';
    foreach (['heading' => '--font-heading', 'body' => '--font-body'] as $slot => $variable) {
        if ($state['assignments'][$slot] !== '') {
            $variables .= '    ' . $variable . ': ' . cms_font_stack($state['assignments'][$slot]) . ";\n";
        }
    }
    if ($variables !== '') {
        $css .= "\n:root {\n" . $variables . "}\n";
    }
    if ($state['assignments']['site_name'] !== '') {
        $css .= "\n.site-name {\n    font-family: " . cms_font_stack($state['assignments']['site_name']) . ";\n}\n";
    }
    return $css;
}

/** fonts.css passend zum Stand schreiben oder entfernen. */
function cms_fonts_write_css(array $state): bool {
    $path = CMS_FONTS_DIR . '/fonts.css';
    if (!cms_fonts_has_css($state)) {
        return !is_file($path) || @unlink($path);
    }
    return cms_fonts_ensure_dir() && @file_put_contents($path, cms_fonts_css($state), LOCK_EX) !== false;
}

// ─── Schreiben ────────────────────────────────────────────────────────────────

/**
 * Führt $change unter exklusiver Sperre auf dem aktuellen Stand aus und
 * schreibt Ergebnis und fonts.css. So überschreiben sich gleichzeitige
 * Änderungen nicht. $change gibt den neuen Stand zurück oder einen Fehler aus
 * cms_fonts_error(), dann wird nichts geschrieben.
 *
 * @param callable(array): array $change
 * @return array{ok: true}|array{ok: false, code: string, error: string}
 */
function cms_fonts_update(callable $change): array {
    $write_error = cms_fonts_error('write_failed', 'Speichern nicht möglich. Prüfe die Schreibrechte auf config/ und assets/user-fonts/.');

    $dir = dirname(CMS_FONTS_FILE);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return $write_error;
    }
    $handle = @fopen(CMS_FONTS_FILE, 'c+');
    if ($handle === false) {
        return $write_error;
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            return $write_error;
        }
        $raw  = (string)stream_get_contents($handle);
        $data = trim($raw) === '' ? [] : json_decode($raw, true);
        // Eine beschädigte Datei nicht mit einem leeren Stand überschreiben.
        if (!is_array($data)) {
            return cms_fonts_error('corrupt', 'config/fonts.json ist beschädigt. Es wurde nichts geändert.');
        }

        $next = $change(cms_fonts_normalize($data));
        if (($next['ok'] ?? null) === false) {
            return $next;
        }

        $json = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || !cms_fonts_write_css($next)) {
            return $write_error;
        }
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
            return $write_error;
        }
        return ['ok' => true];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function cms_fonts_ensure_dir(): bool {
    return is_dir(CMS_FONTS_DIR) || @mkdir(CMS_FONTS_DIR, 0755, true) || is_dir(CMS_FONTS_DIR);
}

/**
 * Speichert eine Schriftdatei. Der Dateiname wird hier erzeugt, der
 * Originalname dient nur zur Bestimmung der Endung. Ein mitgegebener
 * Lizenztext wird einmal je Familie neben den Schriften abgelegt, damit er mit
 * den ausgelieferten Dateien zusammenbleibt.
 *
 * @return array{ok: true, font: array}|array{ok: false, code: string, error: string}
 */
function cms_font_add(string $family, string $weight, string $style, string $original_name, string $data, string $license_text = ''): array {
    $name = cms_font_family_name($family);
    if ($name === null) {
        return cms_fonts_error('invalid_family', 'Ungültiger Schriftname. Erlaubt sind bis zu ' . CMS_FONT_NAME_MAX
            . ' Zeichen: Buchstaben ohne Umlaute, Ziffern und einzelne Leerzeichen, Binde- oder Unterstriche dazwischen. '
            . 'League Spartan, Quicksand und allgemeine CSS-Namen wie „serif“ sind vergeben.');
    }
    $weight_css = cms_font_weight($weight);
    if ($weight_css === null) {
        return cms_fonts_error('invalid_weight', 'Ungültige Stärke. Gib eine Zahl von 1 bis 1000 an (z. B. 400) oder bei variablen Schriften einen Bereich (z. B. 100-700).');
    }
    if (FontStyle::tryFrom($style) === null) {
        return cms_fonts_error('invalid_style', 'Ungültiger Schriftstil.');
    }
    $check = cms_font_validate_binary($original_name, $data);
    if (!$check['ok']) {
        return $check;
    }

    $font    = null;
    $created = [];
    $result  = cms_fonts_update(static function (array $state) use ($name, $weight_css, $style, $check, $data, $license_text, &$font, &$created): array {
        $license = '';
        foreach ($state['files'] as $existing) {
            if (strcasecmp($existing['family'], $name) !== 0) {
                continue;
            }
            // Die Schreibweise der vorhandenen Familie gilt, sonst entstünden
            // "Roboto Mono" und "roboto mono" nebeneinander.
            $name    = $existing['family'];
            $license = $existing['license'] !== '' ? $existing['license'] : $license;
            if ($existing['weight'] === $weight_css && $existing['style'] === $style) {
                return cms_fonts_error('duplicate', 'Für „' . $name . '“ gibt es diese Kombination aus Stärke und Stil schon. Lösche zuerst die vorhandene Datei.');
            }
        }
        $id   = bin2hex(random_bytes(8));
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $file = $slug . '-' . str_replace(' ', '-', $weight_css) . '-' . $style . '-' . $id . '.' . $check['ext'];
        if (!cms_fonts_ensure_dir() || @file_put_contents(CMS_FONTS_DIR . '/' . $file, $data, LOCK_EX) !== strlen($data)) {
            return cms_fonts_error('write_failed', 'Die Schriftdatei lässt sich nicht speichern. Prüfe die Schreibrechte auf assets/user-fonts/.');
        }
        $created[] = CMS_FONTS_DIR . '/' . $file;
        if ($license === '' && trim($license_text) !== '') {
            $license = 'license-' . $slug . '-' . $id . '.txt';
            if (@file_put_contents(CMS_FONTS_DIR . '/' . $license, $license_text, LOCK_EX) !== strlen($license_text)) {
                return cms_fonts_error('write_failed', 'Der Lizenztext lässt sich nicht speichern. Prüfe die Schreibrechte auf assets/user-fonts/.');
            }
            $created[] = CMS_FONTS_DIR . '/' . $license;
            // Auch schon vorhandene Dateien der Familie verweisen darauf.
            foreach ($state['files'] as &$sibling) {
                if ($sibling['family'] === $name) {
                    $sibling['license'] = $license;
                }
            }
            unset($sibling);
        }
        $font = [
            'id'         => $id,
            'family'     => $name,
            'weight'     => $weight_css,
            'style'      => $style,
            'file'       => $file,
            'license'    => $license,
            'size'       => strlen($data),
            'created_at' => date('c'),
        ];
        $state['files'][] = $font;
        return $state;
    });

    if (!$result['ok']) {
        foreach ($created as $path) {
            @unlink($path);
        }
        return $result;
    }
    return ['ok' => true, 'font' => $font];
}

/**
 * Löscht eine Schriftdatei. Die letzte Datei einer Familie bleibt, solange die
 * Familie einem Bereich zugewiesen ist.
 *
 * @return array{ok: true, font: array}|array{ok: false, code: string, error: string}
 */
function cms_font_delete(string $id): array {
    $font           = null;
    $license_unused = false;
    $result         = cms_fonts_update(static function (array $state) use ($id, &$font, &$license_unused): array {
        $remaining = [];
        foreach ($state['files'] as $entry) {
            if ($entry['id'] === $id) {
                $font = $entry;
            } else {
                $remaining[] = $entry;
            }
        }
        if ($font === null) {
            return cms_fonts_error('not_found', 'Schriftdatei nicht gefunden.');
        }
        if (in_array($font['family'], $state['assignments'], true)
            && !in_array($font['family'], array_column($remaining, 'family'), true)) {
            return cms_fonts_error('in_use', '„' . $font['family'] . '“ wird noch verwendet. Wähle dort zuerst eine andere Schrift.');
        }
        $license_unused = $font['license'] !== '' && !in_array($font['license'], array_column($remaining, 'license'), true);
        $state['files'] = $remaining;
        return $state;
    });

    if (!$result['ok']) {
        return $result;
    }
    // Erst nach dem Speichern löschen: sonst könnte ein Eintrag auf eine
    // fehlende Datei zeigen.
    @unlink(CMS_FONTS_DIR . '/' . $font['file']);
    if ($license_unused) {
        @unlink(CMS_FONTS_DIR . '/' . $font['license']);
    }
    return ['ok' => true, 'font' => $font];
}

/**
 * Speichert die Schriftauswahl. Nicht genannte Bereiche bleiben unverändert,
 * '' hebt eine Auswahl auf.
 *
 * @param array<string, string> $changes Bereich => Familie
 * @return array{ok: true}|array{ok: false, code: string, error: string}
 */
function cms_fonts_assign(array $changes): array {
    return cms_fonts_update(static function (array $state) use ($changes): array {
        // Geprüft wird unter der Sperre: die Schrift könnte gerade gelöscht
        // worden sein.
        $choices = cms_font_choices($state['files']);
        foreach ($changes as $slot => $family) {
            if (!in_array($slot, CMS_FONT_SLOTS, true)) {
                return cms_fonts_error('invalid_slot', 'Unbekannter Bereich für eine Schrift.');
            }
            if ($family !== '' && !in_array($family, $choices, true)) {
                return cms_fonts_error('unknown_font', 'Die gewählte Schrift ist nicht (mehr) installiert.');
            }
            $state['assignments'][$slot] = $family;
        }
        return $state;
    });
}
