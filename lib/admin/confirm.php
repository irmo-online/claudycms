<?php
declare(strict_types=1);

/**
 * Erneute Bestätigung für Aktionen, die den Zugang zur Website verändern.
 *
 *   - guard_confirmed()          guard() plus Bestätigung, für ganze Handler
 *   - require_confirmation()     nur die Bestätigung, mitten in einem Handler
 *   - confirm_identity()         prüft Passwort und Code
 *   - verify_current_password()  prüft nur das Passwort aus dem Formular
 *
 * Eine offene Sitzung belegt nur, dass sich hier irgendwann jemand angemeldet
 * hat. Wer Nutzer anlegt, den Mailserver umstellt oder Zugänge verteilt, gibt
 * deshalb noch einmal sein Passwort ein, bei eingeschalteter
 * Zwei-Faktor-Anmeldung auch einen Code. Ein gemerktes Gerät ersetzt den Code
 * hier nicht.
 *
 * Fehlt die Bestätigung, erscheint eine Zwischenseite, die das abgeschickte
 * Formular in versteckten Feldern mitführt. Nach der richtigen Eingabe läuft
 * die Aktion sofort, niemand muss etwas doppelt ausfüllen.
 *
 * Braucht lib/admin/auth.php, lib/admin/two-factor.php und lib/admin/audit.php,
 * alles erst zur Laufzeit.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/** So lange gilt eine Bestätigung. Überschreibbar für Tests, wie SESSION_IDLE_TIMEOUT. */
if (!defined('ADMIN_CONFIRM_TIME')) {
    define('ADMIN_CONFIRM_TIME', 600);
}

// ─── Schranke ───────────────────────────────────────────────────────────────

/**
 * Wie guard(), verlangt danach aber eine frische Bestätigung. Rolle und
 * CSRF-Token kommen zuerst: ein fremder POST soll die Passwortabfrage nicht
 * einmal zu sehen bekommen.
 *
 * @param string $label Was bestätigt wird, z. B. "Nutzer einladen"
 * @param string $back  Tab, zu dem "Abbrechen" führt
 * @return string|null null wenn alles passt, sonst der Fehlertext fürs Formular
 */
function guard_confirmed(?string $permission, string $label, string $back): ?string {
    $error = guard($permission);
    if ($error === null) {
        require_confirmation($label, $back);
    }
    return $error;
}

/**
 * Kehrt nur zurück, wenn eine gültige Bestätigung vorliegt oder mit diesem
 * Request gekommen ist. Sonst gibt sie die Zwischenseite aus und beendet den
 * Request. Setzt ein geprüftes CSRF-Token voraus.
 */
function require_confirmation(string $label, string $back): void {
    $me = current_user();
    if ($me === null) {
        fail_403();
    }
    if (is_confirmed($me)) {
        return;
    }
    $error = null;
    if (isset($_POST['confirm_password'])) {
        $error = confirm_identity($me, post_str('confirm_password'), post_str('confirm_code'));
        if ($error === null) {
            $_SESSION['confirmed'] = [
                'user_id'  => $me['id'],
                'at'       => time(),
                'password' => hash('sha256', (string)$me['password_hash']),
            ];
            return;
        }
    }
    admin_render_auth('confirm', 'Bestätigen', [
        'error'      => $error,
        'label'      => $label,
        'back'       => $back,
        'needs_code' => two_factor_required($me),
        'fields'     => confirm_carried_fields(),
    ]);
    exit;
}

/** Gilt die letzte Bestätigung noch? Ein Passwortwechsel beendet sie sofort. */
function is_confirmed(array $me): bool {
    $confirmed = $_SESSION['confirmed'] ?? null;
    return is_array($confirmed)
        && $confirmed['user_id'] === $me['id']
        && time() - (int)$confirmed['at'] < ADMIN_CONFIRM_TIME
        && hash_equals((string)$confirmed['password'], hash('sha256', (string)$me['password_hash']));
}

/**
 * Die Felder des angehaltenen Formulars. Arrays fallen weg, die Handler lesen
 * über post_str() ohnehin nur Strings.
 *
 * @return array<string, string>
 */
function confirm_carried_fields(): array {
    $own = ['csrf_token' => true, 'confirm_password' => true, 'confirm_code' => true];
    return array_filter(array_diff_key($_POST, $own), 'is_string');
}

// ─── Prüfung ────────────────────────────────────────────────────────────────

/**
 * Prüft Passwort und, falls eingeschaltet, den zweiten Faktor. Das Passwort
 * kommt zuerst, damit ein Tippfehler darin keinen Code verbraucht.
 *
 * @return string|null Fehlertext, null wenn beides stimmt
 */
function confirm_identity(array $me, string $password, string $code): ?string {
    $error = confirm_password_error($me, $password);
    if ($error !== null) {
        return $error;
    }
    if (two_factor_required($me)) {
        if (trim($code) === '') {
            return 'Bitte gib auch den Code aus deiner App ein.';
        }
        $status = cms_two_factor_verify($me['id'], $code, MAX_LOGIN_ATTEMPTS, LOGIN_LOCKOUT_TIME);
        if ($status !== 'ok' && $status !== 'recovery') {
            if ($status !== 'error') {
                confirm_count_failure($me);
            }
            return match ($status) {
                'locked' => 'Zu viele falsche Codes. Bitte warte ' . two_factor_lockout_minutes($me['id']) . ' Minuten.',
                'wrong'  => 'Der Code ist falsch oder wurde schon benutzt. Warte auf den nächsten und versuch es noch einmal.',
                default  => 'Die Bestätigung ist gerade nicht möglich. Bitte versuch es erneut.',
            };
        }
    }
    unset($_SESSION['confirm_failures']);
    return null;
}

/** Für Formulare mit eigenem Feld "Aktuelles Passwort". @return string|null Fehlertext */
function verify_current_password(array $me): ?string {
    $error = confirm_password_error($me, post_str('current_password'));
    if ($error === null) {
        unset($_SESSION['confirm_failures']);
    }
    return $error;
}

/** Ein leeres Feld ist kein Rateversuch und zählt deshalb nicht. */
function confirm_password_error(array $me, string $password): ?string {
    if (password_verify($password, (string)($me['password_hash'] ?? ''))) {
        return null;
    }
    if ($password !== '') {
        confirm_count_failure($me);
    }
    return 'Aktuelles Passwort ist falsch.';
}

/**
 * Zählt eine falsche Eingabe und beendet die Sitzung, sobald die Grenze der
 * Anmeldung erreicht ist. Dann kehrt die Funktion nicht zurück.
 *
 * Der Zähler liegt in der Session: raten kann hier nur, wer sie hat, und PHP
 * bearbeitet Anfragen derselben Session nacheinander. Parallele Versuche
 * zählen damit alle.
 */
function confirm_count_failure(array $me): void {
    $_SESSION['confirm_failures'] = (int)($_SESSION['confirm_failures'] ?? 0) + 1;
    error_log(sprintf('[CMS Bestätigung] Falsche Eingabe: E-Mail=%s IP=%s', $me['email'], cms_client_ip()));
    if ($_SESSION['confirm_failures'] < MAX_LOGIN_ATTEMPTS) {
        return;
    }
    security_event(AuditEvent::SessionEnded, 'Zu viele falsche Eingaben', $me);
    destroy_session();
    header('Location: admin.php?session=ended', true, 303);
    exit;
}
