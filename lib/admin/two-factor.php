<?php
declare(strict_types=1);

/**
 * Zwei-Faktor-Anmeldung in der Session: der Schritt zwischen Passwort und
 * Anmeldung, gemerkte Geräte und die laufende Einrichtung.
 *
 * Nach dem richtigen Passwort steht nur $_SESSION['two_factor_pending'],
 * nicht $_SESSION['user_id']. is_logged_in() sieht den Nutzer damit als nicht
 * angemeldet, kein Handler und keine View ist erreichbar.
 *
 * Notausgang: Sind Handy und Notfallcodes weg und kann kein anderer Admin
 * zurücksetzen, schaltet 'two_factor_bypass' => true in config/config.php die
 * Codeabfrage für alle Nutzer aus. Die Zeile lässt sich nur per FTP setzen.
 * Wer das kann, hat ohnehin vollen Zugriff auf die Installation.
 *
 * Braucht lib/two-factor.php sowie complete_login() und verify_csrf() aus
 * lib/admin/auth.php, letztere erst zur Laufzeit.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/** So lange gilt das richtige Passwort, bis der Code kommen muss. */
const TWO_FACTOR_PENDING_TIME = 600;

/** So lange bleibt ein angezeigter QR-Code gültig, wenn die Einrichtung nicht abgeschlossen wird. */
const TWO_FACTOR_SETUP_TIME = 1800;

/**
 * Bewusst ohne Eintrag in CMS_CONFIG_DEFAULTS: der nächste Klick auf
 * "Speichern" schriebe ihn sonst als false in die config.php, und eine von
 * Hand darüber eingetragene Zeile bliebe wirkungslos.
 */
function two_factor_bypassed(): bool {
    return (load_config()['two_factor_bypass'] ?? false) === true;
}

/** Ob die Anmeldung dieses Nutzers einen Code verlangt. */
function two_factor_required(array $user): bool {
    return cms_two_factor_enabled($user) && !two_factor_bypassed();
}

// ─── Zwischen Passwort und Code ─────────────────────────────────────────────

/** Merkt, dass das Passwort stimmte. Eine bestehende Anmeldung in dieser Session endet damit. */
function begin_two_factor_login(array $user, string $notice = ''): void {
    session_regenerate_id(true);
    unset($_SESSION['user_id'], $_SESSION['login_time'], $_SESSION['last_activity']);
    $_SESSION['two_factor_pending'] = [
        'user_id'    => $user['id'],
        'expires_at' => time() + TWO_FACTOR_PENDING_TIME,
        'password'   => hash('sha256', (string)$user['password_hash']),
        'notice'     => $notice,
    ];
}

/**
 * Der Nutzer, dessen Code noch fehlt, oder null.
 *
 * Läuft bei jedem Aufruf neu: Ist die Frist um, das Konto gesperrt, das
 * Passwort inzwischen geändert oder die Zwei-Faktor-Anmeldung aus, beginnt die
 * Anmeldung von vorn.
 */
function two_factor_pending_user(): ?array {
    $pending = $_SESSION['two_factor_pending'] ?? null;
    if (!is_array($pending)) {
        return null;
    }
    $user = cms_find_user_by_id((string)$pending['user_id']);
    if ($user === null
        || (int)$pending['expires_at'] < time()
        || ($user['status'] ?? '') !== UserStatus::Aktiv->value
        || !hash_equals((string)$pending['password'], hash('sha256', (string)$user['password_hash']))
        || !two_factor_required($user)) {
        unset($_SESSION['two_factor_pending']);
        return null;
    }
    return $user;
}

function two_factor_pending_notice(): string {
    return (string)($_SESSION['two_factor_pending']['notice'] ?? '');
}

/**
 * Verarbeitet den POST der Codeabfrage. Bei Erfolg leitet die Funktion weiter
 * und kehrt nicht zurück, sonst gibt sie den Fehlertext zurück.
 *
 * Die Meldungen dürfen genauer sein als beim Login: wer hier ankommt, kennt
 * das Passwort und damit auch das Konto.
 */
function handle_two_factor_request(array $user): string {
    if (!verify_csrf()) {
        return ADMIN_CSRF_ERROR;
    }
    $status = cms_two_factor_verify($user['id'], post_str('two_factor_code'), MAX_LOGIN_ATTEMPTS, LOGIN_LOCKOUT_TIME);

    if ($status === 'ok' || $status === 'recovery') {
        if (post_bool('remember_device')) {
            two_factor_remember_device($user);
        }
        complete_login($user);
        // Nach einem Notfallcode fehlt meist das Handy, deshalb direkt dorthin,
        // wo sich die App neu einrichten lässt.
        header('Location: admin.php' . ($status === 'recovery' ? '?action=profile' : ''));
        exit;
    }

    error_log(sprintf('[CMS Login] Falscher Zwei-Faktor-Code: E-Mail=%s IP=%s Status=%s', $user['email'], cms_client_ip(), $status));
    return match ($status) {
        'locked' => 'Zu viele falsche Codes. Bitte warte ' . two_factor_lockout_minutes($user['id']) . ' Minuten.',
        'wrong'  => get_str('method') === 'recovery'
            ? 'Der Notfallcode ist falsch oder wurde schon benutzt.'
            : 'Der Code ist falsch oder wurde schon benutzt. Warte auf den nächsten und versuch es noch einmal.',
        default  => 'Die Anmeldung ist gerade nicht möglich. Bitte versuch es erneut.',
    };
}

function two_factor_lockout_minutes(string $user_id): int {
    $until = (int)(cms_find_user_by_id($user_id)['two_factor']['locked_until'] ?? 0);
    return max(1, (int)ceil(($until - time()) / 60));
}

// ─── Gemerkte Geräte ────────────────────────────────────────────────────────

/** Eigenes Cookie je Nutzer, damit sich zwei Konten im selben Browser nicht verdrängen. */
function two_factor_cookie_name(string $user_id): string {
    return 'cms_device_' . substr(hash('sha256', $user_id), 0, 12);
}

function two_factor_device_trusted(array $user): bool {
    $token = $_COOKIE[two_factor_cookie_name($user['id'])] ?? '';
    return is_string($token) && cms_two_factor_device_known($user, $token);
}

/** Klappt das Merken nicht, kommt beim nächsten Mal einfach wieder die Codeabfrage. */
function two_factor_remember_device(array $user): void {
    $token = cms_two_factor_remember_device($user['id']);
    if ($token === null) {
        return;
    }
    setcookie(two_factor_cookie_name($user['id']), $token, [
        'expires'  => time() + CMS_DEVICE_LIFETIME,
        'path'     => '/',
        'httponly' => true,
        'secure'   => cms_is_https(),
        'samesite' => 'Lax',
    ]);
}

// ─── Laufende Einrichtung ───────────────────────────────────────────────────
//
// Das neue Geheimnis liegt bis zur Bestätigung nur in der Session. Gespeichert
// wird es erst, wenn ein Code daraus gepasst hat, sonst sperrte sich aus, wer
// die Einrichtung mittendrin abbricht.

function two_factor_setup_begin(array $user): void {
    $_SESSION['two_factor_setup'] = [
        'user_id'    => $user['id'],
        'secret'     => cms_totp_generate_secret(),
        'expires_at' => time() + TWO_FACTOR_SETUP_TIME,
    ];
}

/** Geheimnis der laufenden Einrichtung, '' wenn keine läuft. */
function two_factor_setup_secret(array $user): string {
    $setup = $_SESSION['two_factor_setup'] ?? null;
    if (!is_array($setup) || $setup['user_id'] !== $user['id'] || (int)$setup['expires_at'] < time()) {
        unset($_SESSION['two_factor_setup']);
        return '';
    }
    return (string)$setup['secret'];
}

function two_factor_setup_end(): void {
    unset($_SESSION['two_factor_setup']);
}

/** Gibt neue Notfallcodes über die Weiterleitung hinweg an "Mein Profil". @param list<string> $codes */
function two_factor_flash_codes(array $user, array $codes): void {
    $_SESSION['two_factor_codes'] = ['user_id' => $user['id'], 'codes' => $codes];
}

/** Die Notfallcodes zum Anzeigen, genau einmal. @return list<string> */
function two_factor_take_codes(array $user): array {
    $flash = $_SESSION['two_factor_codes'] ?? null;
    unset($_SESSION['two_factor_codes']);
    return is_array($flash) && $flash['user_id'] === $user['id'] ? $flash['codes'] : [];
}
