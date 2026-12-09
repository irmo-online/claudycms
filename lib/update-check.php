<?php
declare(strict_types=1);

/**
 * Hinweis auf neue Versionen im Admin.
 *
 * Höchstens einmal am Tag fragt das CMS bei GitHub nach dem neuesten Release
 * und zeigt Admins einen Hinweis, wenn es neuer ist als die installierte
 * Version. Es lädt dabei nichts herunter und schreibt keinen Code, das Update
 * selbst bleibt Handarbeit (FTP oder ZIP-Upload, siehe lib/update.php).
 *
 * Die Anfrage läuft serverseitig beim Aufruf des Admins, nicht im Browser:
 * die Admin-CSP (connect-src 'self') bleibt dadurch unverändert, und GitHub
 * sieht nur die IP-Adresse des Servers. Ist GitHub nicht erreichbar, gibt es
 * keinen Hinweis, und der nächste Versuch kommt frühestens nach einer Stunde.
 *
 * Abschaltbar in den Einstellungen ('update_check_enabled').
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/** Neuestes veröffentlichtes Release, ohne Entwürfe und Vorabversionen. */
const CMS_UPDATE_CHECK_URL = 'https://api.github.com/repos/irmo-online/claudycms/releases/latest';

/** Nur Links unterhalb dieses Präfixes werden als Release-Link übernommen. */
const CMS_UPDATE_CHECK_REPO_URL = 'https://github.com/irmo-online/claudycms/';

/** Ersatz, wenn die Antwort keinen brauchbaren Release-Link enthält. */
const CMS_UPDATE_CHECK_RELEASES_URL = 'https://github.com/irmo-online/claudycms/releases';

/** Update-Anleitung im README. */
const CMS_UPDATE_CHECK_GUIDE_URL = 'https://github.com/irmo-online/claudycms#updates';

/** Steht dieser Marker in Titel oder Notizen eines Releases, gilt es als Sicherheitsupdate. */
const CMS_UPDATE_SECURITY_MARKER = '[Sicherheit]';

/** Abstand nach einer erfolgreichen Abfrage. */
const CMS_UPDATE_CHECK_INTERVAL = 86400;

/** Abstand nach einer fehlgeschlagenen Abfrage. */
const CMS_UPDATE_CHECK_RETRY = 3600;

/** Wartezeit auf GitHub in Sekunden. Der Admin soll dadurch nie spürbar langsamer werden. */
const CMS_UPDATE_CHECK_TIMEOUT = 3;

/** Obergrenze für die Antwort, ein Release-Eintrag ist deutlich kleiner. */
const CMS_UPDATE_CHECK_MAX_BYTES = 262144;

/** Zwischenspeicher, per config/.htaccess vor HTTP geschützt. */
const CMS_UPDATE_CHECK_CACHE = 'config/update-check.json';

/** Ist die Prüfung eingeschaltet? Fehlt der Schlüssel, gilt der Standard (an). */
function cms_update_check_enabled(array $cfg): bool {
    return ($cfg['update_check_enabled'] ?? true) === true;
}

/**
 * Wertet die Antwort der GitHub-API aus.
 *
 * @return array{version: string, url: string, security: bool}|null
 *         null, wenn die Antwort kein gültiges Release beschreibt.
 */
function cms_update_check_parse(string $json): ?array {
    $data = json_decode($json, true);
    if (!is_array($data) || !empty($data['draft']) || !empty($data['prerelease'])) {
        return null;
    }
    $tag = $data['tag_name'] ?? null;
    if (!is_string($tag)) {
        return null;
    }
    $version = preg_replace('/^v/', '', trim($tag));
    if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
        return null;
    }

    // Der Link landet im Admin als href. Nur Adressen aus dem eigenen Repo
    // übernehmen, alles andere auf die Release-Übersicht umbiegen.
    $url = $data['html_url'] ?? '';
    if (!is_string($url) || !str_starts_with($url, CMS_UPDATE_CHECK_REPO_URL)
        || preg_match('~^[A-Za-z0-9/:._\-]+$~', $url) !== 1) {
        $url = CMS_UPDATE_CHECK_RELEASES_URL;
    }

    $text = (is_string($data['name'] ?? null) ? $data['name'] : '') . "\n"
          . (is_string($data['body'] ?? null) ? $data['body'] : '');

    return [
        'version'  => $version,
        'url'      => $url,
        'security' => str_contains($text, CMS_UPDATE_SECURITY_MARKER),
    ];
}

/**
 * Holt die Antwort der GitHub-API. null bei jedem Fehler: kein Netz,
 * Timeout, HTTP-Status außer 200, allow_url_fopen aus.
 */
function cms_update_check_fetch(string $url): ?string {
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        error_log('claudyCMS: Update-Prüfung übersprungen, allow_url_fopen ist aus.');
        return null;
    }
    $context = stream_context_create(['http' => [
        'method'          => 'GET',
        'timeout'         => CMS_UPDATE_CHECK_TIMEOUT,
        // GitHub verlangt einen User-Agent. Bewusst ohne Versionsnummer und
        // ohne Domain der Website.
        'header'          => "User-Agent: ClaudyCMS-Update-Check\r\nAccept: application/vnd.github+json\r\n",
        'ignore_errors'   => true,
        'follow_location' => 0,
    ]]);
    $body = @file_get_contents($url, false, $context, 0, CMS_UPDATE_CHECK_MAX_BYTES);

    // Ab PHP 8.4 gibt es dafür eine Funktion, $http_response_header ist dort veraltet.
    $headers = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?? [])
        : ($http_response_header ?? []);
    $status = is_string($headers[0] ?? null) ? $headers[0] : '';
    if ($body === false || preg_match('~^HTTP/\S+\s+200\b~', $status) !== 1) {
        return null;
    }
    return $body;
}

/**
 * Liest den Zwischenspeicher. Eine fehlende oder kaputte Datei gilt als
 * leer, dann wird sofort neu abgefragt.
 *
 * @return array{next_check_at: int, latest: array{version: string, url: string, security: bool}|null}
 */
function cms_update_check_read_cache(string $raw): array {
    $data   = json_decode($raw, true);
    $latest = is_array($data) && is_array($data['latest'] ?? null) ? $data['latest'] : null;
    if ($latest !== null && (!is_string($latest['version'] ?? null) || !is_string($latest['url'] ?? null))) {
        $latest = null;
    }
    if ($latest !== null) {
        $latest = [
            'version'  => $latest['version'],
            'url'      => $latest['url'],
            'security' => ($latest['security'] ?? false) === true,
        ];
    }
    return [
        'next_check_at' => is_array($data) && is_int($data['next_check_at'] ?? null) ? $data['next_check_at'] : 0,
        'latest'        => $latest,
    ];
}

/**
 * Neuestes bekanntes Release, ohne Abfrage. Für die Anzeige auf der Seite
 * "Update", die selbst keine Anfrage auslösen soll.
 *
 * @return array{version: string, url: string, security: bool}|null
 */
function cms_update_check_cached_latest(string $root): ?array {
    $raw = @file_get_contents($root . '/' . CMS_UPDATE_CHECK_CACHE);
    return $raw === false ? null : cms_update_check_read_cache($raw)['latest'];
}

/**
 * Neuestes Release, aus dem Zwischenspeicher oder frisch von GitHub, wenn
 * der Speicher abgelaufen ist.
 *
 * Die Datei wird während der Abfrage gesperrt. Läuft schon eine Abfrage aus
 * einem anderen Request, wird nicht gewartet, sondern der alte Stand genutzt.
 * Nach einem Fehler bleibt das zuletzt bekannte Release stehen.
 *
 * @param callable(string): ?string $fetch Abruf der URL, austauschbar für Tests
 * @return array{version: string, url: string, security: bool}|null
 */
function cms_update_check_latest(string $root, ?callable $fetch = null, ?int $now = null): ?array {
    $fetch ??= cms_update_check_fetch(...);
    $now   ??= time();

    $handle = @fopen($root . '/' . CMS_UPDATE_CHECK_CACHE, 'c+');
    if ($handle === false) {
        return null;
    }
    try {
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            return cms_update_check_cached_latest($root);
        }
        $cache = cms_update_check_read_cache((string)stream_get_contents($handle));
        if ($now < $cache['next_check_at']) {
            return $cache['latest'];
        }

        $body   = $fetch(CMS_UPDATE_CHECK_URL);
        $parsed = $body === null ? null : cms_update_check_parse($body);
        $cache  = $parsed === null
            ? ['next_check_at' => $now + CMS_UPDATE_CHECK_RETRY, 'latest' => $cache['latest']]
            : ['next_check_at' => $now + CMS_UPDATE_CHECK_INTERVAL, 'latest' => $parsed];

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string)json_encode($cache, JSON_UNESCAPED_SLASHES));
        fflush($handle);
        return $cache['latest'];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Daten für den Hinweis im Admin, oder null, wenn keiner erscheinen soll:
 * Rolle ohne Einstellungsrecht, Prüfung aus, installierte Version unbekannt,
 * kein neueres Release oder GitHub nicht erreichbar.
 *
 * @param callable(string): ?string|null $fetch Abruf der URL, austauschbar für Tests
 * @return array{version: string, installed: string, url: string, guide: string, security: bool}|null
 */
function cms_update_notice(array $cfg, string $root, string $role, ?callable $fetch = null, ?int $now = null): ?array {
    if (!cms_role_can($role, 'settings') || !cms_update_check_enabled($cfg)) {
        return null;
    }
    $installed = cms_update_installed_version($root);
    if (preg_match('/^\d+\.\d+\.\d+$/', $installed) !== 1) {
        return null;
    }
    $latest = cms_update_check_latest($root, $fetch, $now);
    if ($latest === null || version_compare($latest['version'], $installed, '<=')) {
        return null;
    }
    return [
        'version'   => $latest['version'],
        'installed' => $installed,
        'url'       => $latest['url'],
        'guide'     => CMS_UPDATE_CHECK_GUIDE_URL,
        'security'  => $latest['security'],
    ];
}
