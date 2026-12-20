<?php
/**
 * Tests für lib/update-check.php (Hinweis auf neue Versionen)
 *
 * Aufruf:  php tests/update-check.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Fragt nie bei GitHub an: jeder Test reicht eine eigene Abruf-Funktion
 * durch, die Antworten liefert und mitzählt. Die Anzeige im Admin (Rolle,
 * Schalter, Speichern) liegt in tests/admin.php.
 */

define('CMS_ENTRY', true);
require dirname(__DIR__) . '/lib/config.php';
require dirname(__DIR__) . '/lib/enums.php';
require dirname(__DIR__) . '/lib/users.php';
require dirname(__DIR__) . '/lib/update.php';
require dirname(__DIR__) . '/lib/update-check.php';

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

$work = sys_get_temp_dir() . '/cms-update-check-test-' . getmypid();
register_shutdown_function(static function () use ($work): void {
    cms_update_remove_dir($work);
});

/** Wegwerf-Installation mit VERSION und leerem config/. */
function make_root(string $version): string {
    global $work;
    static $n = 0;
    $root = $work . '/root' . (++$n);
    mkdir($root . '/config', 0755, true);
    file_put_contents($root . '/VERSION', $version . "\n");
    return $root;
}

/** Antwort der GitHub-API im Aufbau von /releases/latest. */
function release_json(string $tag, string $body = '', string $name = '', ?string $url = null): string {
    return (string)json_encode([
        'tag_name'   => $tag,
        'name'       => $name !== '' ? $name : 'ClaudyCMS ' . ltrim($tag, 'v'),
        'html_url'   => $url ?? 'https://github.com/irmo-online/claudycms/releases/tag/' . $tag,
        'body'       => $body,
        'draft'      => false,
        'prerelease' => false,
    ]);
}

/**
 * Abruf-Funktion für die Tests. Zählt jeden Aufruf in $calls und liefert
 * $response (null = Quelle nicht erreichbar).
 */
function fake_fetch(?string $response, int &$calls, ?string &$requested = null): Closure {
    return static function (string $url) use ($response, &$calls, &$requested): ?string {
        $calls++;
        $requested = $url;
        return $response;
    };
}

$admin_cfg = ['update_check_enabled' => true];
$t0        = 1_800_000_000;

// ─── Antwort auswerten ──────────────────────────────────────────────────────

group('Antwort von GitHub auswerten');

$p = cms_update_check_parse(release_json('v1.2.0'));
ok(($p['version'] ?? '') === '1.2.0', 'v vor der Versionsnummer wird entfernt');
ok(($p['url'] ?? '') === 'https://github.com/irmo-online/claudycms/releases/tag/v1.2.0', 'Release-Link wird übernommen');
ok(($p['security'] ?? null) === false, 'ohne Marker kein Sicherheitsupdate');

ok((cms_update_check_parse(release_json('1.2.0'))['version'] ?? '') === '1.2.0', 'Versionsnummer ohne v wird akzeptiert');
ok(cms_update_check_parse('kein json') === null, 'kaputtes JSON ergibt kein Release');
ok(cms_update_check_parse('{"message":"API rate limit exceeded"}') === null, 'Fehlerantwort ohne tag_name ergibt kein Release');
ok(cms_update_check_parse(release_json('v1.2')) === null, 'unvollständige Versionsnummer wird abgelehnt');
ok(cms_update_check_parse(release_json('v1.2.0-beta')) === null, 'Vorabversion im Tag wird abgelehnt');
ok(cms_update_check_parse((string)json_encode(['tag_name' => 'v1.2.0', 'prerelease' => true])) === null, 'als Vorabversion markiertes Release wird abgelehnt');
ok(cms_update_check_parse((string)json_encode(['tag_name' => ['v1.2.0']])) === null, 'tag_name als Liste wird abgelehnt');

$p = cms_update_check_parse(release_json('v1.2.0', '', '', 'https://boese.example/claudycms'));
ok(($p['url'] ?? '') === CMS_UPDATE_CHECK_RELEASES_URL, 'fremder Link wird durch die Release-Übersicht ersetzt');
$p = cms_update_check_parse(release_json('v1.2.0', '', '', 'https://github.com/irmo-online/claudycms/"><script>'));
ok(($p['url'] ?? '') === CMS_UPDATE_CHECK_RELEASES_URL, 'Link mit Sonderzeichen wird durch die Release-Übersicht ersetzt');
$p = cms_update_check_parse(release_json('v1.2.0', '', '', 'https://github.com/irmo-online/claudycms-fake/releases'));
ok(($p['url'] ?? '') === CMS_UPDATE_CHECK_RELEASES_URL, 'Link auf ein anderes Repo mit gleichem Anfang wird ersetzt');

ok((cms_update_check_parse(release_json('v1.2.1', "## Änderungen\n* [Sicherheit] Login-Sperre repariert"))['security'] ?? false) === true, 'Marker in den Notizen ergibt Sicherheitsupdate');
ok((cms_update_check_parse(release_json('v1.2.1', '', 'ClaudyCMS 1.2.1 [Sicherheit]'))['security'] ?? false) === true, 'Marker im Titel ergibt Sicherheitsupdate');
ok((cms_update_check_parse(release_json('v1.2.1', 'Sicherheit verbessert'))['security'] ?? true) === false, 'das Wort ohne Klammern ist kein Marker');

// ─── Abfrage und Zwischenspeicher ───────────────────────────────────────────

group('Abfrage und Zwischenspeicher');

$root  = make_root('1.1.0');
$calls = 0;
$url   = null;
$fetch = fake_fetch(release_json('v1.2.0'), $calls, $url);

$latest = cms_update_check_latest($root, $fetch, $t0);
ok(($latest['version'] ?? '') === '1.2.0', 'erste Abfrage liefert das Release');
ok($calls === 1, 'erste Abfrage fragt genau einmal');
ok($url === CMS_UPDATE_CHECK_URL, 'gefragt wird die GitHub-API des Repos');
ok(is_file($root . '/' . CMS_UPDATE_CHECK_CACHE), 'Zwischenspeicher wird angelegt');

cms_update_check_latest($root, $fetch, $t0 + 60);
cms_update_check_latest($root, $fetch, $t0 + CMS_UPDATE_CHECK_INTERVAL - 1);
ok($calls === 1, 'innerhalb eines Tages keine weitere Anfrage');
ok((cms_update_check_cached_latest($root)['version'] ?? '') === '1.2.0', 'Zwischenspeicher lässt sich ohne Abfrage lesen');

cms_update_check_latest($root, $fetch, $t0 + CMS_UPDATE_CHECK_INTERVAL);
ok($calls === 2, 'nach einem Tag wird neu gefragt');

group('Quelle nicht erreichbar');

$root    = make_root('1.1.0');
$calls   = 0;
$offline = fake_fetch(null, $calls);
ok(cms_update_check_latest($root, $offline, $t0) === null, 'ohne Antwort kein Release');
cms_update_check_latest($root, $offline, $t0 + CMS_UPDATE_CHECK_RETRY - 1);
ok($calls === 1, 'nach einem Fehler keine Anfrage innerhalb der nächsten Stunde');
cms_update_check_latest($root, $offline, $t0 + CMS_UPDATE_CHECK_RETRY);
ok($calls === 2, 'nach einer Stunde neuer Versuch');

$calls  = 0;
$online = fake_fetch(release_json('v1.2.0'), $calls);
cms_update_check_latest($root, $online, $t0 + 2 * CMS_UPDATE_CHECK_RETRY);
$broken = fake_fetch('<html>Fehler</html>', $calls);
$latest = cms_update_check_latest($root, $broken, $t0 + 2 * CMS_UPDATE_CHECK_RETRY + CMS_UPDATE_CHECK_INTERVAL);
ok(($latest['version'] ?? '') === '1.2.0', 'nach einem Fehler bleibt das zuletzt bekannte Release stehen');

$root = make_root('1.1.0');
file_put_contents($root . '/' . CMS_UPDATE_CHECK_CACHE, '{kaputt');
$calls = 0;
cms_update_check_latest($root, fake_fetch(release_json('v1.2.0'), $calls), $t0);
ok($calls === 1, 'kaputter Zwischenspeicher führt zu neuer Anfrage');

group('Gleichzeitige Abfrage');

$root  = make_root('1.1.0');
$calls = 0;
cms_update_check_latest($root, fake_fetch(release_json('v1.2.0'), $calls), $t0);
$lock = fopen($root . '/' . CMS_UPDATE_CHECK_CACHE, 'c+');
flock($lock, LOCK_EX);
$latest = cms_update_check_latest($root, fake_fetch(release_json('v1.3.0'), $calls), $t0 + CMS_UPDATE_CHECK_INTERVAL);
flock($lock, LOCK_UN);
fclose($lock);
ok($calls === 1, 'läuft schon eine Abfrage, wird nicht doppelt gefragt');
ok(($latest['version'] ?? '') === '1.2.0', 'stattdessen gilt der alte Stand');

// ─── Jetzt prüfen ───────────────────────────────────────────────────────────

group('Jetzt prüfen');

$root  = make_root('1.1.0');
$calls = 0;
cms_update_check_latest($root, fake_fetch(release_json('v1.1.0'), $calls), $t0);
$r = cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.2.0'), $calls), $t0 + 60);
ok($calls === 2, 'fragt GitHub, obwohl der Zwischenspeicher noch gilt');
ok($r['ok'] && str_contains($r['message'], 'Version 1.2.0 ist verfügbar'), 'meldet die neue Version');
ok((cms_update_check_cached_latest($root)['version'] ?? '') === '1.2.0', 'neue Version steht im Zwischenspeicher');
ok(cms_update_check_last_checked($root) === $t0 + 60, 'Zeitpunkt der Prüfung wird gespeichert');
ok(cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(null, $calls), $t0 + 61) !== null && $calls === 2, 'Hinweis erscheint danach ohne weitere Anfrage');

$r = cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.3.0'), $calls), $t0 + 119);
ok($calls === 2 && !$r['ok'] && str_contains($r['message'], 'weniger als eine Minute'), 'zweiter Klick innerhalb einer Minute fragt nicht');
cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.2.0'), $calls), $t0 + 120);
ok($calls === 3, 'nach einer Minute geht es wieder');

$before = cms_update_check_last_checked($root);
$r = cms_update_check_now($admin_cfg, $root, fake_fetch(null, $calls), $t0 + 300);
ok(!$r['ok'] && str_contains($r['message'], 'nicht erreichbar'), 'GitHub nicht erreichbar wird gemeldet');
ok((cms_update_check_cached_latest($root)['version'] ?? '') === '1.2.0', 'das zuletzt bekannte Release bleibt stehen');
ok(cms_update_check_last_checked($root) === $before, 'ein Fehlversuch zählt nicht als letzte Prüfung');
$calls = 0;
cms_update_check_now($admin_cfg, $root, fake_fetch(null, $calls), $t0 + 310);
ok($calls === 0, 'auch nach einem Fehlversuch gilt die Minute');
cms_update_check_latest($root, fake_fetch(release_json('v1.2.0'), $calls), $t0 + 300 + CMS_UPDATE_CHECK_RETRY);
ok($calls === 1, 'die automatische Prüfung versucht es nach einer Stunde wieder');

$root  = make_root('1.1.0');
$calls = 0;
cms_update_check_latest($root, fake_fetch(null, $calls), $t0);
cms_update_check_now($admin_cfg, $root, fake_fetch(null, $calls), $t0 + CMS_UPDATE_CHECK_RETRY - 60);
cms_update_check_latest($root, fake_fetch(null, $calls), $t0 + CMS_UPDATE_CHECK_RETRY);
ok($calls === 3, 'ein gescheiterter Klick verschiebt die automatische Prüfung nicht nach hinten');

$root = make_root('1.2.0');
$r = cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.2.0'), $calls), $t0);
ok($r['ok'] && str_contains($r['message'], 'Du hast die neueste Version (1.2.0)'), 'aktuelle Installation wird gemeldet');
$root = make_root('unbekannt');
$r = cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.2.0'), $calls), $t0);
ok($r['ok'] && str_contains($r['message'], 'installierte Version ist unbekannt'), 'ohne gültige installierte Version keine falsche Aussage');

$root  = make_root('1.1.0');
$calls = 0;
file_put_contents($root . '/' . CMS_UPDATE_CHECK_CACHE, (string)json_encode([
    'next_check_at' => $t0 + 5000,
    'latest'        => ['version' => '1.1.0', 'url' => CMS_UPDATE_CHECK_RELEASES_URL, 'security' => false],
]));
ok(cms_update_check_last_checked($root) === 0, 'alter Zwischenspeicher: Zeitpunkt ist unbekannt');
ok((cms_update_check_latest($root, fake_fetch(null, $calls), $t0)['version'] ?? '') === '1.1.0' && $calls === 0, 'alter Zwischenspeicher gilt weiter');
cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.2.0'), $calls), $t0);
ok($calls === 1, 'alter Zwischenspeicher sperrt den Knopf nicht');
cms_update_check_now($admin_cfg, $root, fake_fetch(release_json('v1.2.0'), $calls), $t0 - 5000);
ok($calls === 2, 'zurückgestellte Serveruhr sperrt den Knopf nicht');

$calls = 0;
$r = cms_update_check_now(['update_check_enabled' => false], $root, fake_fetch(release_json('v1.2.0'), $calls), $t0 + 9000);
ok(!$r['ok'] && $calls === 0, 'abgeschaltete Prüfung: keine Anfrage');

// ─── Hinweis ────────────────────────────────────────────────────────────────

group('Hinweis im Admin');

$root   = make_root('1.1.0');
$calls  = 0;
$notice = cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(release_json('v1.2.0'), $calls), $t0);
ok(($notice['version'] ?? '') === '1.2.0' && ($notice['installed'] ?? '') === '1.1.0', 'neuere Version ergibt einen Hinweis');
ok(($notice['guide'] ?? '') === CMS_UPDATE_CHECK_GUIDE_URL, 'Hinweis verlinkt die Update-Anleitung');
ok(($notice['security'] ?? true) === false, 'normales Release ist kein Sicherheitsupdate');

$root = make_root('1.2.0');
ok(cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(release_json('v1.2.0'), $calls), $t0) === null, 'gleiche Version ergibt keinen Hinweis');
$root = make_root('1.3.0');
ok(cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(release_json('v1.2.0'), $calls), $t0) === null, 'ältere Version ergibt keinen Hinweis');
$root = make_root('1.10.0');
ok(cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(release_json('v1.9.0'), $calls), $t0) === null, 'Versionen werden numerisch verglichen (1.10 ist neuer als 1.9)');

$root  = make_root('1.1.0');
$calls = 0;
ok(cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(null, $calls), $t0) === null, 'Quelle nicht erreichbar ergibt keinen Hinweis');

$root  = make_root('1.1.0');
$calls = 0;
$notice = cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(release_json('v1.1.1', '[Sicherheit] Lücke geschlossen'), $calls), $t0);
ok(($notice['security'] ?? false) === true, 'Sicherheitsupdate wird im Hinweis markiert');

group('Kein Hinweis und keine Anfrage');

$root  = make_root('1.1.0');
$calls = 0;
ok(cms_update_notice($admin_cfg, $root, 'content_creator', fake_fetch(release_json('v1.2.0'), $calls), $t0) === null, 'Content Creator sieht keinen Hinweis');
ok(cms_update_notice($admin_cfg, $root, '', fake_fetch(release_json('v1.2.0'), $calls), $t0) === null, 'ohne Rolle kein Hinweis');
ok(cms_update_notice(['update_check_enabled' => false], $root, 'admin', fake_fetch(release_json('v1.2.0'), $calls), $t0) === null, 'abgeschaltete Prüfung ergibt keinen Hinweis');
ok($calls === 0, 'in diesen Fällen wird GitHub gar nicht gefragt');

$root = make_root('unbekannt');
ok(cms_update_notice($admin_cfg, $root, 'admin', fake_fetch(release_json('v1.2.0'), $calls), $t0) === null, 'ohne gültige installierte Version kein Hinweis');
ok($calls === 0, 'und auch keine Anfrage');

ok(cms_update_check_enabled([]) === true, 'fehlt der Schlüssel, ist die Prüfung an');
ok((CMS_CONFIG_DEFAULTS['update_check_enabled'] ?? null) === true, 'Standardwert in CMS_CONFIG_DEFAULTS ist an');

// ─── Ergebnis ────────────────────────────────────────────────────────────────

echo "\n" . str_repeat('─', 60) . "\n";
if ($tests_failed === 0) {
    echo "Alle {$tests_run} Pruefungen bestanden.\n";
    exit(0);
}
echo "{$tests_failed} von {$tests_run} Pruefungen fehlgeschlagen.\n";
exit(1);
