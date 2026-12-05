<?php
/**
 * Tests für lib/update.php (Update per ZIP-Upload)
 *
 * Aufruf:  php tests/update.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Baut echte ZIPs im Aufbau einer Release-ZIP und spielt sie in eine
 * Wegwerf-Installation ein. Der Weg über das Admin-Formular (Schalter,
 * Rolle, Passwort) liegt in tests/admin.php.
 */

define('CMS_ENTRY', true);
require dirname(__DIR__) . '/lib/update.php';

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

$work = sys_get_temp_dir() . '/cms-update-test-' . getmypid();
register_shutdown_function(static function () use ($work): void {
    cms_update_remove_dir($work);
});

/** ZIP aus [Name => Inhalt] bauen, Namen ohne Präfix werden ergänzt. */
function make_zip(array $files, bool $prefix = true): string {
    global $work;
    @mkdir($work, 0755, true);
    $path = $work . '/release-' . bin2hex(random_bytes(4)) . '.zip';
    $zip  = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    foreach ($files as $name => $data) {
        $zip->addFromString(($prefix ? CMS_UPDATE_ZIP_PREFIX : '') . $name, $data);
    }
    $zip->close();
    return $path;
}

/** Release mit Version $version und Markierung $mark in jeder Kerndatei. */
function release_files(string $version, string $mark): array {
    return [
        'VERSION'                 => $version . "\n",
        'index.php'               => "<?php // index {$mark}",
        'admin.php'               => "<?php // admin {$mark}",
        'lib/content.php'         => "<?php // content {$mark}",
        'lib/neu/modul.php'       => "<?php // neu {$mark}",
        'assets/core.css'         => "/* core {$mark} */",
        'assets/style.css'        => "/* style aus dem Release {$mark} */",
        'content/home.md'         => "Beispielinhalt {$mark}",
        'config/config.php'       => "<?php return ['aus dem release' => true];",
        'install.php'             => "<?php // installer {$mark}",
        'extensions/x/bootstrap.php' => "<?php // extension {$mark}",
    ];
}

/** Frische Installation mit Version $version. */
function make_install(string $version): string {
    global $work;
    $root = $work . '/site-' . bin2hex(random_bytes(4));
    foreach ([
        'VERSION'           => $version . "\n",
        'index.php'         => '<?php // index alt',
        'admin.php'         => '<?php // admin alt',
        'lib/content.php'   => '<?php // content alt',
        'lib/verwaist.php'  => '<?php // nur in der alten Version',
        'assets/core.css'   => '/* core alt */',
        'assets/style.css'  => '/* eigenes Design */',
        'content/home.md'   => 'Mein Inhalt',
        'config/config.php' => "<?php return ['meine' => 'config'];",
    ] as $rel => $data) {
        cms_update_write($root . '/' . $rel, $data);
    }
    return $root;
}

function file_of(string $root, string $rel): string {
    clearstatcache();
    return (string)@file_get_contents($root . '/' . $rel);
}

// ─── Pfade und Positivliste ─────────────────────────────────────────────────

group('Pfade in der ZIP');

ok(cms_update_entry_rel('claudycms/lib/a.php') === 'lib/a.php', 'normaler Pfad unter dem Release-Ordner');
ok(cms_update_entry_rel('claudycms/') === '', 'der Release-Ordner selbst');
foreach ([
    'lib/a.php'                  => 'ohne Release-Ordner',
    'claudycms/../evil.php'      => 'mit ..',
    'claudycms/lib/../../x.php'  => '.. in der Mitte',
    'claudycms/./x.php'          => 'mit .',
    'claudycms/lib\\x.php'       => 'mit Backslash',
    "claudycms/x\0.php"          => 'mit Nullbyte',
    '/claudycms/x.php'           => 'absolut',
    'claudycms//x.php'           => 'leeres Segment',
] as $name => $what) {
    ok(cms_update_entry_rel($name) === null, 'abgelehnt: ' . $what);
}

group('Positivliste der Kerndateien');

ok(cms_update_is_core('index.php') && cms_update_is_core('lib/admin/x.php') && cms_update_is_core('assets/fonts/a.woff2'), 'Kerndateien und Kernordner zählen');
foreach (['install.php', 'content/home.md', 'config/config.php', 'assets/style.css', 'assets/custom.css',
          'assets/images/a.png', 'assets/user-fonts/a.woff2', 'assets/branding/logo.png',
          'assets/avatars/a.png', 'extensions/x/bootstrap.php', 'libx/a.php'] as $rel) {
    ok(!cms_update_is_core($rel), 'bleibt unangetastet: ' . $rel);
}

// Jede Datei im Repo ist entweder Kerndatei oder gehört bewusst nicht dazu.
// Fällt hier eine neue Datei auf, gehört sie in CMS_UPDATE_CORE_FILES.
$repo = dirname(__DIR__);
exec('git -C ' . escapeshellarg($repo) . ' ls-files 2>/dev/null', $tracked, $git_status);
if ($git_status === 0 && $tracked !== []) {
    $not_core = array_filter($tracked, static fn(string $rel): bool =>
        !cms_update_is_core($rel)
        && !preg_match('~^(content|tests|\.github)/~', $rel)
        && !in_array($rel, ['.gitignore', 'install.php', 'assets/style.css'], true));
    ok($not_core === [], 'jede Datei im Repo ist Kerndatei oder bewusst ausgenommen'
        . ($not_core === [] ? '' : ': ' . implode(', ', $not_core)));
} else {
    echo "  --    kein git verfügbar, Abgleich mit dem Repo übersprungen\n";
}

// ─── Erfolgreiches Update ───────────────────────────────────────────────────

group('Update von 1.0.1 auf 1.1.0');

$root   = make_install('1.0.1');
$result = cms_update_run(make_zip(release_files('1.1.0', 'neu')), $root);
ok($result['ok'] ?? false, 'Update meldet Erfolg');
ok(($result['old_version'] ?? '') === '1.0.1' && ($result['version'] ?? '') === '1.1.0', 'alte und neue Version stehen im Ergebnis');
ok(trim(file_of($root, 'VERSION')) === '1.1.0', 'VERSION ist ersetzt');
ok(file_of($root, 'index.php') === '<?php // index neu' && file_of($root, 'lib/content.php') === '<?php // content neu', 'Kerndateien sind ersetzt');
ok(file_of($root, 'lib/neu/modul.php') === '<?php // neu neu', 'neue Kerndatei in neuem Ordner ist angelegt');
ok(file_of($root, 'lib/verwaist.php') === '<?php // nur in der alten Version', 'eine Datei, die das Release nicht mehr hat, bleibt liegen');
ok(file_of($root, 'assets/style.css') === '/* eigenes Design */', 'style.css bleibt unverändert');
ok(file_of($root, 'content/home.md') === 'Mein Inhalt', 'Inhalte bleiben unverändert');
ok(str_contains(file_of($root, 'config/config.php'), "'meine' => 'config'"), 'config.php bleibt unverändert');
ok(!file_exists($root . '/install.php'), 'install.php kommt nicht zurück');
ok(!file_exists($root . '/extensions/x/bootstrap.php'), 'Erweiterungen aus der ZIP werden nicht angelegt');
ok(glob($root . '/config/update-tmp-*') === [], 'das Temp-Verzeichnis ist aufgeräumt');

$info = cms_update_backup_info($root);
ok(($info['version'] ?? '') === '1.0.1', 'Sicherung trägt die alte Version');
ok(file_of($root, CMS_UPDATE_BACKUP_DIR . '/files/index.php') === '<?php // index alt', 'Sicherung enthält die alte Fassung');
ok(!file_exists($root . '/' . CMS_UPDATE_BACKUP_DIR . '/files/lib/neu/modul.php'), 'neue Dateien stehen nicht in der Sicherung');

group('Sicherung wiederherstellen');

$restore = cms_update_restore($root);
ok(($restore['ok'] ?? false) && ($restore['version'] ?? '') === '1.0.1', 'Wiederherstellen meldet Erfolg und die alte Version');
ok(trim(file_of($root, 'VERSION')) === '1.0.1' && file_of($root, 'index.php') === '<?php // index alt', 'alter Stand ist zurück');
ok(file_of($root, 'content/home.md') === 'Mein Inhalt', 'Inhalte bleiben auch dabei unverändert');
ok(!(cms_update_restore(make_install('1.0.1'))['ok'] ?? true), 'ohne Sicherung gibt es nichts wiederherzustellen');

// ─── Abgelehnt, ohne etwas zu ändern ────────────────────────────────────────

group('Abgelehnte ZIPs ändern nichts');

$cases = [
    'ältere Version'           => [make_zip(release_files('1.0.0', 'alt')), 'older_version'],
    'gleiche Version'          => [make_zip(release_files('1.0.1', 'gleich')), 'same_version'],
    'ohne Release-Ordner'      => [make_zip(release_files('1.1.0', 'x'), false), 'invalid_structure'],
    'Pfad mit ..'              => [make_zip(release_files('1.1.0', 'x') + ['../../boese.php' => '<?php']), 'invalid_structure'],
    'ohne VERSION'             => [make_zip(array_diff_key(release_files('1.1.0', 'x'), ['VERSION' => 1])), 'invalid_structure'],
    'ohne lib/'                => [make_zip(array_diff_key(release_files('1.1.0', 'x'), ['lib/content.php' => 1, 'lib/neu/modul.php' => 1])), 'invalid_structure'],
    'kaputte Versionsnummer'   => [make_zip(['VERSION' => "1.1\n"] + release_files('1.1.0', 'x')), 'invalid_version'],
];
$keine_zip = $work . '/keine.zip';
file_put_contents($keine_zip, 'das ist keine zip');
$cases['keine ZIP'] = [$keine_zip, 'invalid_zip'];
$leer = $work . '/leer.zip';
file_put_contents($leer, '');
$cases['leere Datei'] = [$leer, 'invalid_size'];

foreach ($cases as $what => [$zip_path, $code]) {
    $root   = make_install('1.0.1');
    $result = cms_update_run($zip_path, $root);
    ok(!($result['ok'] ?? true) && ($result['code'] ?? '') === $code, $what . ': abgelehnt (' . $code . ')');
    ok(file_of($root, 'index.php') === '<?php // index alt' && !file_exists($root . '/' . CMS_UPDATE_BACKUP_DIR), $what . ': nichts geändert, keine Sicherung');
}
ok(!file_exists(dirname($work) . '/boese.php') && !file_exists($work . '/boese.php'), 'die Datei mit .. ist nirgends gelandet');

$root = make_install('1.0.1');
ok(cms_update_run(make_zip(release_files('1.0.1', 'gleich')), $root, true)['ok'] ?? false, 'gleiche Version mit Bestätigung wird eingespielt');

// ─── Fehler mitten im Kopieren ──────────────────────────────────────────────

group('Fehler beim Kopieren führt zurück');

$root   = make_install('1.0.1');
$result = cms_update_run(make_zip(release_files('1.1.0', 'neu')), $root, false, 2);
ok(!($result['ok'] ?? true) && ($result['code'] ?? '') === 'apply_failed', 'Fehler wird gemeldet');
ok(str_contains($result['error'] ?? '', 'wiederhergestellt'), 'Meldung sagt, dass der vorige Stand zurück ist');
ok(trim(file_of($root, 'VERSION')) === '1.0.1', 'VERSION ist wieder die alte');
foreach (['index.php' => '<?php // index alt', 'admin.php' => '<?php // admin alt', 'lib/content.php' => '<?php // content alt', 'assets/core.css' => '/* core alt */'] as $rel => $old) {
    ok(file_of($root, $rel) === $old, $rel . ' ist wieder die alte Fassung');
}

// ─── Ergebnis ────────────────────────────────────────────────────────────────

echo "\n" . str_repeat('─', 60) . "\n";
if ($tests_failed === 0) {
    echo "Alle {$tests_run} Pruefungen bestanden.\n";
    exit(0);
}
echo "{$tests_failed} von {$tests_run} Pruefungen fehlgeschlagen.\n";
exit(1);
