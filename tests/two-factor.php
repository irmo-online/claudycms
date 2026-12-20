<?php
/**
 * Tests für lib/two-factor.php und lib/qr.php: Codes nach RFC 6238, Zustand
 * pro Nutzer, QR-Code.
 *
 * Aufruf:  php tests/two-factor.php
 * Rückgabe: Exit-Code 0 = alles grün, 1 = mindestens ein Fehlschlag.
 *
 * Der Weg durch Login und "Mein Profil" steht in tests/admin.php. Geschrieben
 * wird nur in eine Wegwerf-Datei, config/users.json bleibt unberührt.
 */

$tests_run    = 0;
$tests_failed = 0;

function is_same($actual, $expected, string $what): void {
    global $tests_run, $tests_failed;
    $tests_run++;
    if ($actual === $expected) {
        echo "  ok    " . $what . "\n";
        return;
    }
    $tests_failed++;
    echo "  FEHL  " . $what . "\n";
    echo "        erwartet: " . var_export($expected, true) . "\n";
    echo "        bekommen: " . var_export($actual, true) . "\n";
}

$users_file = sys_get_temp_dir() . '/cms-two-factor-test-' . getmypid() . '.json';
register_shutdown_function(static function () use ($users_file): void { @unlink($users_file); });

define('CMS_ENTRY', true);
define('CMS_USERS_FILE', $users_file);
require __DIR__ . '/../lib/security.php';
require __DIR__ . '/../lib/enums.php';
require __DIR__ . '/../lib/users.php';
require __DIR__ . '/../lib/two-factor.php';
require __DIR__ . '/../lib/qr.php';

echo "\nCodes nach RFC 6238\n";

// Testvektoren aus Anhang B, gekürzt auf 6 Stellen.
$rfc_secret = cms_base32_encode('12345678901234567890');
is_same($rfc_secret, 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'Base32 stimmt');
is_same(cms_base32_decode($rfc_secret), '12345678901234567890', 'und lässt sich zurückrechnen');
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
    is_same(cms_totp_code($rfc_secret, intdiv($time, 30)), $code, 'Zeitpunkt ' . $time);
}
is_same(strlen(cms_totp_generate_secret()), 32, 'ein neues Geheimnis hat 160 Bit');

$now  = 2000000000;
$step = intdiv($now, 30);
$code = static fn(int $offset): string => cms_totp_code($GLOBALS['rfc_secret'], $GLOBALS['step'] + $offset);
is_same(cms_totp_match($rfc_secret, $code(0), $now), $step, 'aktueller Code passt');
is_same(cms_totp_match($rfc_secret, $code(-1), $now), $step - 1, 'der vorige auch');
is_same(cms_totp_match($rfc_secret, $code(1), $now), $step + 1, 'der nächste auch');
is_same(cms_totp_match($rfc_secret, $code(-2), $now), null, 'der vorvorige nicht mehr');
is_same(cms_totp_match($rfc_secret, $code(2), $now), null, 'der übernächste noch nicht');
is_same(cms_totp_match($rfc_secret, $code(0), $now, $step), null, 'ein benutzter Zeitschritt gilt nicht noch einmal');
is_same(cms_totp_match('', cms_totp_code('', $step), $now), null, 'ohne Geheimnis passt kein Code');
is_same(cms_totp_match('nicht gültig!', cms_totp_code('', $step), $now), null, 'mit unlesbarem Geheimnis auch nicht');
is_same(
    cms_totp_uri('Café: Süd', 'a@b.de', 'ABC'),
    'otpauth://totp/Caf%C3%A9%20%20S%C3%BCd:a%40b.de?secret=ABC&issuer=Caf%C3%A9%20%20S%C3%BCd',
    'Adresse für die App, Doppelpunkt im Namen entfernt'
);

echo "\nZustand pro Nutzer\n";

$id   = cms_create_user('a@example.test', 'admin')['user']['id'];
$user = static fn(): array => cms_find_user_by_id($GLOBALS['id']);
is_same(cms_two_factor_enabled($user()), false, 'am Anfang aus');
is_same(cms_two_factor_verify($id, '123456', 5, 900, $now), 'error', 'ohne Einrichtung gilt kein Code');
is_same(cms_two_factor_remember_device($id), null, 'und kein Gerät lässt sich merken');
is_same(cms_two_factor_renew_recovery($id), null, 'und keine Notfallcodes erzeugen');
is_same(isset($user()['two_factor']), false, 'es entsteht dabei kein halber Eintrag');

$codes = cms_two_factor_enable($id, $rfc_secret, $step - 1);
is_same([count($codes), count(array_unique($codes))], [10, 10], 'zehn verschiedene Notfallcodes');
is_same(cms_two_factor_verify($id, $code(-1), 5, 900, $now), 'wrong', 'der Code der Einrichtung ist verbraucht');
is_same(cms_two_factor_verify($id, $code(0), 5, 900, $now), 'ok', 'der nächste gilt');
is_same(cms_two_factor_verify($id, $code(0), 5, 900, $now), 'wrong', 'aber nur einmal');
is_same(cms_two_factor_verify($id, strtolower(str_replace('-', ' ', $codes[3])), 5, 900, $now), 'recovery', 'Notfallcode gilt, auch klein und mit Leerzeichen');
is_same(cms_two_factor_verify($id, $codes[3], 5, 900, $now), 'wrong', 'aber nur einmal');
is_same(count($user()['two_factor']['recovery']), 9, 'neun bleiben übrig');
is_same(cms_two_factor_verify($id, '', 5, 900, $now), 'wrong', 'leere Eingabe ist falsch');
is_same(cms_two_factor_verify($id, 'x', 3, 900, $now), 'locked', 'der dritte Fehlversuch in Folge sperrt');
is_same(cms_two_factor_verify($id, $codes[4], 3, 900, $now + 899), 'locked', 'die Sperre gilt auch für Notfallcodes');
is_same(count($user()['two_factor']['recovery']), 9, 'und verbraucht dabei keinen');
is_same(cms_two_factor_verify($id, 'x', 3, 900, $now + 900), 'wrong', 'danach gibt es wieder volle Versuche');
is_same($user()['two_factor']['failed'], 1, 'gezählt wird von vorn');

$token = cms_two_factor_remember_device($id, $now);
is_same(cms_two_factor_device_known($user(), $token, $now + 30 * 86400 - 1), true, 'gemerktes Gerät gilt 30 Tage');
is_same(cms_two_factor_device_known($user(), $token, $now + 30 * 86400), false, 'danach nicht mehr');
is_same(cms_two_factor_device_known($user(), '', $now), false, 'ein leeres Cookie gilt nie');
is_same(cms_two_factor_device_known($user(), str_repeat('0', 64), $now), false, 'ein fremdes auch nicht');
for ($i = 0; $i < 10; $i++) {
    cms_two_factor_remember_device($id, $now);
}
is_same(count($user()['two_factor']['devices']), 10, 'mehr als zehn Geräte merkt sich ein Konto nicht');
is_same(cms_two_factor_device_known($user(), $token, $now), false, 'das älteste fällt heraus');
cms_set_user_password($id, 'egal');
is_same($user()['two_factor']['devices'], [], 'ein neues Passwort vergisst alle Geräte');
is_same($user()['two_factor']['secret'], $rfc_secret, 'die Zwei-Faktor-Anmeldung bleibt dabei an');

cms_two_factor_disable($id);
is_same(array_key_exists('two_factor', $user()), false, 'Ausschalten entfernt den ganzen Eintrag');
is_same([$user()['email'], $user()['password_hash']], ['a@example.test', 'egal'], 'und lässt das Konto sonst in Ruhe');
cms_set_user_password($id, 'neu');
is_same(array_key_exists('two_factor', $user()), false, 'ein neues Passwort legt keinen Eintrag an');
is_same(cms_modify_user('gibt-es-nicht', static fn(array $u): array => $u), false, 'unbekannter Nutzer lässt sich nicht ändern');

echo "\nQR-Code\n";

// Die Prüfsummen gehören zu Codes, die mit einem unabhängigen Leser geprüft
// sind (CIDetector von macOS). Ändert sich eine, muss das neue Bild wieder mit
// einem echten Scanner gelesen werden, bevor der Wert hier angepasst wird.
$fingerprint = static fn(string $text): string => substr(hash('sha256', implode("\n", array_map(
    static fn(array $row): string => implode('', array_map(static fn(bool $dark): string => $dark ? '1' : '0', $row)),
    cms_qr_matrix($text)
))), 0, 16);
is_same($fingerprint('Hallo'), 'b15a47022b0ab180', 'kurzer Text');
is_same($fingerprint(cms_totp_uri('Meine Website', 'max@example.org', $rfc_secret)), '830b65e00ff8f20c', 'Adresse für die App');
is_same($fingerprint(str_repeat('claudyCMS ', 40)), '07241dce35da6ae2', 'langer Text');
is_same(cms_qr_matrix(str_repeat('a', 667)), null, 'zu langer Text ergibt keinen Code');
is_same(cms_qr_matrix(''), null, 'leerer Text auch nicht');
is_same(count(cms_qr_matrix(str_repeat('a', 666))), 97, 'die größte Stufe hat 97 Module je Seite');
$svg = cms_qr_svg('Hallo', 'Ein "Titel"');
is_same(str_starts_with($svg, '<svg ') && @simplexml_load_string($svg) !== false, true, 'das SVG ist gültiges XML');
is_same(str_contains($svg, 'aria-label="Ein &quot;Titel&quot;"'), true, 'die Beschriftung ist escaped');

echo "\n" . str_repeat('─', 60) . "\n";
echo $tests_failed === 0
    ? "Alle {$tests_run} Pruefungen bestanden.\n"
    : "{$tests_failed} von {$tests_run} Pruefungen fehlgeschlagen.\n";
exit($tests_failed === 0 ? 0 : 1);
