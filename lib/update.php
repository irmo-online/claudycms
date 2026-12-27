<?php
declare(strict_types=1);

/**
 * Update per ZIP-Upload im Admin.
 *
 * Ein Admin lädt die offizielle Release-ZIP hoch, das CMS prüft sie und
 * ersetzt danach nur Kerndateien. Das CMS lädt dabei selbst nichts herunter.
 *
 * Wer einen Admin-Zugang übernimmt, könnte hiermit eigenen PHP-Code auf den
 * Server bringen. Deshalb ist die Funktion aus, bis in config/config.php
 * 'update_upload_enabled' => true steht. Dieser Schlüssel lässt sich nur per
 * FTP setzen, kein Admin-Formular und kein MCP-Werkzeug schreibt ihn.
 *
 * Ablauf (cms_update_run()):
 *   1. ZIP prüfen, ohne etwas zu schreiben: Aufbau, Pfade, VERSION, Größe.
 *   2. Kerndateien in ein gesperrtes Temp-Verzeichnis unter config/ entpacken.
 *   3. Schreibrechte prüfen.
 *   4. Die Dateien sichern, die ersetzt werden (config/update-backup/).
 *   5. Kopieren. Scheitert das mittendrin, wird die Sicherung zurückgespielt.
 *
 * Ersetzt werden nur Pfade aus der Positivliste unten. Inhalte, Config,
 * Bilder, eigene Schriften, Branding, Profilbilder, style.css, custom.css,
 * Erweiterungen und install.php bleiben unangetastet. Es wird nur kopiert,
 * nie gelöscht: eine Datei, die ein neues Release nicht mehr enthält, bleibt
 * liegen und schadet nicht.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/** Alle Einträge einer Release-ZIP liegen unter diesem Ordner (git archive --prefix). */
const CMS_UPDATE_ZIP_PREFIX = 'claudycms/';

/** Obergrenze für die hochgeladene ZIP. Ein Release ist deutlich kleiner. */
const CMS_UPDATE_ZIP_MAX_SIZE = 20 * 1024 * 1024;

/**
 * Kerndateien, die ein Update ersetzt. Neue Dateien außerhalb von
 * CMS_UPDATE_CORE_DIRS müssen hier eingetragen werden, sonst kommen sie mit
 * einem Update nie an. tests/update.php gleicht die Liste gegen das Repo ab.
 */
const CMS_UPDATE_CORE_FILES = [
    'index.php', 'admin.php', 'api.php', 'mcp.php',
    '.htaccess', 'VERSION', 'README.md', 'LICENSE', 'SECURITY.md', 'CONTRIBUTING.md',
    'assets/admin.css', 'assets/core.css',
    'assets/images/.htaccess', 'assets/branding/.htaccess',
    'assets/user-fonts/.htaccess', 'assets/avatars/.htaccess',
    'config/.htaccess', 'config/config.example.php', 'extensions/.htaccess',
];

/**
 * Verzeichnisse, deren Inhalt ein Update vollständig ersetzt. assets/fonts
 * enthält nur die mitgelieferten Schriften, eigene liegen in
 * assets/user-fonts/.
 */
const CMS_UPDATE_CORE_DIRS = ['lib', 'assets/fonts'];

/** Sicherung des letzten Updates, per config/.htaccess vor HTTP geschützt. */
const CMS_UPDATE_BACKUP_DIR = 'config/update-backup';

/**
 * Fehler-Rückgabe im Format der übrigen lib-Funktionen.
 *
 * @return array{ok: false, code: string, error: string}
 */
function cms_update_error(string $code, string $message): array {
    return ['ok' => false, 'code' => $code, 'error' => $message];
}

/** Ist die Funktion in config/config.php freigeschaltet? */
function cms_update_enabled(array $cfg): bool {
    return ($cfg['update_upload_enabled'] ?? false) === true;
}

/** Installierte Version aus der Datei VERSION, '' wenn sie fehlt. */
function cms_update_installed_version(string $root): string {
    $raw = @file_get_contents($root . '/VERSION');
    return $raw === false ? '' : trim($raw);
}

/** Gehört ein relativer Pfad zu den Kerndateien? */
function cms_update_is_core(string $rel): bool {
    if (in_array($rel, CMS_UPDATE_CORE_FILES, true)) {
        return true;
    }
    foreach (CMS_UPDATE_CORE_DIRS as $dir) {
        if (str_starts_with($rel, $dir . '/')) {
            return true;
        }
    }
    return false;
}

/**
 * Prüft einen Eintragsnamen aus der ZIP und liefert den Pfad relativ zum
 * Release-Ordner, '' für den Ordner selbst, oder null bei einem unzulässigen
 * Namen. Unzulässig ist alles außerhalb des Release-Ordners, jedes ".."- oder
 * "."-Segment, Backslashes, Nullbytes und absolute Pfade (Zip-Slip).
 */
function cms_update_entry_rel(string $name): ?string {
    if (!str_starts_with($name, CMS_UPDATE_ZIP_PREFIX)
        || str_contains($name, '\\') || str_contains($name, "\0")) {
        return null;
    }
    $rel = substr($name, strlen(CMS_UPDATE_ZIP_PREFIX));
    if ($rel === '') {
        return '';
    }
    foreach (explode('/', rtrim($rel, '/')) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return null;
        }
    }
    return $rel;
}

/**
 * Öffnet und prüft die ZIP, ohne etwas zu schreiben.
 *
 * Abgelehnt wird eine ältere Version als die installierte. Die gleiche
 * Version nur mit $allow_same, damit man eine beschädigte Installation
 * reparieren kann, aber nicht aus Versehen dasselbe Release erneut einspielt.
 *
 * @return array{ok: true, version: string, entries: array<int, array{index: int, rel: string}>}|array{ok: false, code: string, error: string}
 */
function cms_update_inspect(ZipArchive $zip, string $installed_version, bool $allow_same): array {
    $entries  = [];
    $has_core = ['VERSION' => false, 'index.php' => false, 'admin.php' => false, 'lib' => false];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $rel  = $name === false ? null : cms_update_entry_rel($name);
        if ($rel === null) {
            return cms_update_error('invalid_structure', 'Die ZIP ist keine Release-ZIP von claudyCMS (unzulässiger Pfad: '
                . ($name === false ? '?' : $name) . ').');
        }
        if ($rel === '' || str_ends_with($rel, '/')) {
            continue;
        }
        if (isset($has_core[$rel])) {
            $has_core[$rel] = true;
        }
        if (str_starts_with($rel, 'lib/')) {
            $has_core['lib'] = true;
        }
        if (cms_update_is_core($rel)) {
            $entries[] = ['index' => $i, 'rel' => $rel];
        }
    }

    if (in_array(false, $has_core, true)) {
        return cms_update_error('invalid_structure', 'Die ZIP ist keine Release-ZIP von claudyCMS (VERSION, index.php, admin.php oder lib/ fehlt).');
    }

    $version = trim((string)$zip->getFromName(CMS_UPDATE_ZIP_PREFIX . 'VERSION'));
    if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
        return cms_update_error('invalid_version', 'Die Datei VERSION in der ZIP enthält keine gültige Versionsnummer.');
    }

    $compare = $installed_version === '' ? 1 : version_compare($version, $installed_version);
    if ($compare < 0) {
        return cms_update_error('older_version', "Die ZIP enthält Version {$version}, installiert ist {$installed_version}. Ältere Versionen werden nicht eingespielt.");
    }
    if ($compare === 0 && !$allow_same) {
        return cms_update_error('same_version', "Version {$version} ist bereits installiert. Zum erneuten Einspielen die Bestätigung setzen.");
    }

    return ['ok' => true, 'version' => $version, 'entries' => $entries];
}

/** Löscht ein Verzeichnis rekursiv. */
function cms_update_remove_dir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

/** Schreibt eine Datei und legt fehlende Verzeichnisse an. */
function cms_update_write(string $path, string $data): bool {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    return @file_put_contents($path, $data, LOCK_EX) !== false;
}

/**
 * Prüft vor dem ersten Schreiben, ob PHP in alle Zielverzeichnisse schreiben
 * darf. Sonst bräche das Kopieren erst mittendrin ab.
 *
 * @param array<int, string> $rels
 * @return array<int, string> Verzeichnisse ohne Schreibrecht
 */
function cms_update_unwritable_dirs(string $root, array $rels): array {
    $failed = [];
    foreach (array_unique(array_map(static fn(string $r): string => dirname($r), $rels)) as $rel_dir) {
        $dir = $rel_dir === '.' ? $root : $root . '/' . $rel_dir;
        while (!is_dir($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        $probe = $dir . '/.cms-update-probe-' . bin2hex(random_bytes(6));
        if (@file_put_contents($probe, '') === false) {
            $failed[] = $rel_dir;
            continue;
        }
        @unlink($probe);
    }
    return $failed;
}

/**
 * Spielt die Sicherung unter config/update-backup/ zurück. Genutzt für den
 * automatischen Rückweg bei einem Fehler und für "Sicherung wiederherstellen"
 * im Admin.
 *
 * @return array{ok: true, version: string, count: int}|array{ok: false, code: string, error: string}
 */
function cms_update_restore(string $root): array {
    $backup   = $root . '/' . CMS_UPDATE_BACKUP_DIR;
    $manifest = json_decode((string)@file_get_contents($backup . '/manifest.json'), true);
    if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
        return cms_update_error('no_backup', 'Es gibt keine Sicherung, die sich wiederherstellen ließe.');
    }

    $count = 0;
    foreach ($manifest['files'] as $rel) {
        if (!is_string($rel) || !cms_update_is_core($rel) || cms_update_entry_rel(CMS_UPDATE_ZIP_PREFIX . $rel) === null) {
            continue;
        }
        $data = @file_get_contents($backup . '/files/' . $rel);
        if ($data === false || !cms_update_write($root . '/' . $rel, $data)) {
            return cms_update_error('restore_failed', "Wiederherstellen fehlgeschlagen bei {$rel}. Bitte per FTP prüfen.");
        }
        $count++;
    }
    cms_update_reset_opcache();
    return ['ok' => true, 'version' => (string)($manifest['version'] ?? ''), 'count' => $count];
}

/** Angaben zur vorhandenen Sicherung für die Anzeige, oder null. */
function cms_update_backup_info(string $root): ?array {
    $manifest = json_decode((string)@file_get_contents($root . '/' . CMS_UPDATE_BACKUP_DIR . '/manifest.json'), true);
    if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
        return null;
    }
    return [
        'version'    => (string)($manifest['version'] ?? ''),
        'created_at' => (string)($manifest['created_at'] ?? ''),
        'count'      => count($manifest['files']),
    ];
}

/**
 * Geänderter PHP-Code soll sofort gelten, nicht erst nach Ablauf des OPcache.
 *
 * Manche Hoster sperren opcache_reset(). PHP prüft dann jede Datei für sich erst
 * nach opcache.revalidate_freq Sekunden neu, bis dahin träfe alter Code auf neue
 * Vorlagen. Diese Zeit wartet das Update ab. Auf der Kommandozeile gibt es
 * keinen Cache, der den nächsten Aufruf überdauert.
 */
function cms_update_reset_opcache(): void {
    if (function_exists('opcache_reset') && @opcache_reset()) {
        return;
    }
    if (PHP_SAPI !== 'cli' && ini_get('opcache.enable')) {
        sleep(min(10, (int)ini_get('opcache.revalidate_freq') + 1));
    }
}

/**
 * Spielt eine hochgeladene Release-ZIP ein. $fail_after ist nur für Tests:
 * nach so vielen kopierten Dateien wird ein Schreibfehler simuliert.
 *
 * @return array{ok: true, old_version: string, version: string, count: int}|array{ok: false, code: string, error: string}
 */
function cms_update_run(string $zip_path, string $root, bool $allow_same = false, ?int $fail_after = null): array {
    if (!class_exists('ZipArchive')) {
        return cms_update_error('no_zip', 'Auf diesem Server fehlt die PHP-Erweiterung zip. Das Update muss per FTP laufen.');
    }
    $size = (int)@filesize($zip_path);
    if ($size === 0 || $size > CMS_UPDATE_ZIP_MAX_SIZE) {
        return cms_update_error('invalid_size', 'Die Datei ist leer oder größer als ' . (CMS_UPDATE_ZIP_MAX_SIZE / 1024 / 1024) . ' MB.');
    }

    $zip = new ZipArchive();
    if ($zip->open($zip_path, ZipArchive::RDONLY) !== true) {
        return cms_update_error('invalid_zip', 'Die Datei ist keine lesbare ZIP.');
    }

    $old_version = cms_update_installed_version($root);
    $inspect = cms_update_inspect($zip, $old_version, $allow_same);
    if (!$inspect['ok']) {
        $zip->close();
        return $inspect;
    }

    // Entpacken in ein Temp-Verzeichnis unter config/: dort sperrt die
    // .htaccess jeden HTTP-Zugriff, anders als im Temp-Ordner des Systems ist
    // das auf jedem Shared-Hosting beschreibbar. Jeder Eintrag einzeln, mit
    // dem schon geprüften Pfad, statt extractTo() der ganzen ZIP.
    $tmp = $root . '/config/update-tmp-' . bin2hex(random_bytes(8));
    $rels = [];
    foreach ($inspect['entries'] as $entry) {
        $data = $zip->getFromIndex($entry['index']);
        if ($data === false || !cms_update_write($tmp . '/' . $entry['rel'], $data)) {
            $zip->close();
            cms_update_remove_dir($tmp);
            return cms_update_error('extract_failed', 'Die ZIP ließ sich nicht entpacken. Es wurde nichts geändert.');
        }
        $rels[] = $entry['rel'];
    }
    $zip->close();

    $unwritable = cms_update_unwritable_dirs($root, $rels);
    if ($unwritable !== []) {
        cms_update_remove_dir($tmp);
        return cms_update_error('not_writable', 'Keine Schreibrechte für: ' . implode(', ', $unwritable) . '. Es wurde nichts geändert.');
    }

    // Sicherung: nur die Dateien, die gleich ersetzt werden und schon da sind.
    // Eine ältere Sicherung wird vorher entfernt, es gibt immer nur eine.
    $backup = $root . '/' . CMS_UPDATE_BACKUP_DIR;
    cms_update_remove_dir($backup);
    $backed_up = [];
    foreach ($rels as $rel) {
        if (!is_file($root . '/' . $rel)) {
            continue;
        }
        $data = @file_get_contents($root . '/' . $rel);
        if ($data === false || !cms_update_write($backup . '/files/' . $rel, $data)) {
            cms_update_remove_dir($tmp);
            cms_update_remove_dir($backup);
            return cms_update_error('backup_failed', "Sicherung fehlgeschlagen bei {$rel}. Es wurde nichts geändert.");
        }
        $backed_up[] = $rel;
    }
    $manifest = json_encode([
        'version'    => $old_version,
        'created_at' => date('Y-m-d H:i:s'),
        'files'      => $backed_up,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($manifest === false || !cms_update_write($backup . '/manifest.json', $manifest)) {
        cms_update_remove_dir($tmp);
        cms_update_remove_dir($backup);
        return cms_update_error('backup_failed', 'Sicherung fehlgeschlagen. Es wurde nichts geändert.');
    }

    $count = 0;
    foreach ($rels as $rel) {
        $data = @file_get_contents($tmp . '/' . $rel);
        $ok   = $data !== false && ($fail_after === null || $count < $fail_after) && cms_update_write($root . '/' . $rel, $data);
        if (!$ok) {
            cms_update_remove_dir($tmp);
            $restore = cms_update_restore($root);
            return cms_update_error('apply_failed', $restore['ok']
                ? "Kopieren fehlgeschlagen bei {$rel}. Der vorige Stand wurde wiederhergestellt."
                : "Kopieren fehlgeschlagen bei {$rel}, und das Zurückspielen der Sicherung ebenfalls. Bitte per FTP prüfen.");
        }
        $count++;
    }

    cms_update_remove_dir($tmp);
    cms_update_reset_opcache();
    return ['ok' => true, 'old_version' => $old_version, 'version' => $inspect['version'], 'count' => $count];
}
