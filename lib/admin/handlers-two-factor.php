<?php
declare(strict_types=1);

/**
 * POST-Handler der Zwei-Faktor-Anmeldung: Einrichten und Verwalten unter
 * "Mein Profil", Zurücksetzen im Tab "Benutzer".
 *
 * Unter "Mein Profil" ändert jeder nur sich selbst, deshalb guard(null). Alles,
 * was den Schutz verändert, verlangt das aktuelle Passwort: eine fremde Hand an
 * einer offenen Sitzung darf ihn weder ausschalten noch auf ein anderes Handy
 * umziehen.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function handle_two_factor_start(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $me = current_user();
    if (cms_two_factor_enabled($me)) {
        return HandlerResult::failure('Die Zwei-Faktor-Anmeldung ist schon eingeschaltet.', 'profile');
    }
    two_factor_setup_begin($me);
    return HandlerResult::redirect('admin.php?action=profile#zwei-faktor');
}

function handle_two_factor_cancel(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    two_factor_setup_end();
    return HandlerResult::success('Einrichtung abgebrochen. Den Eintrag in deiner App kannst du löschen.', 'profile');
}

function handle_two_factor_enable(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $me = current_user();
    if (cms_two_factor_enabled($me)) {
        return HandlerResult::failure('Die Zwei-Faktor-Anmeldung ist schon eingeschaltet.', 'profile');
    }
    $secret = two_factor_setup_secret($me);
    if ($secret === '') {
        return HandlerResult::failure('Die Einrichtung ist abgelaufen. Bitte fang noch einmal an.', 'profile');
    }
    $error = verify_current_password($me);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $code = (string)preg_replace('/\s+/', '', post_str('two_factor_setup_code'));
    $step = cms_totp_match($secret, $code, time());
    if ($step === null) {
        return HandlerResult::failure('Der Code passt nicht. Nimm den aktuellen Code aus der App und prüfe, ob die Uhrzeit auf deinem Handy stimmt.', 'profile');
    }
    $codes = cms_two_factor_enable($me['id'], $secret, $step);
    if ($codes === null) {
        return HandlerResult::failure('Speichern ist gerade nicht möglich. Bitte versuch es erneut.', 'profile');
    }
    two_factor_setup_end();
    security_event(AuditEvent::TwoFactorEnabled);
    two_factor_flash_codes($me, $codes);
    return HandlerResult::redirect('admin.php?action=profile#zwei-faktor');
}

function handle_two_factor_recovery(): HandlerResult {
    $me = current_user();
    $error = guard(null) ?? verify_current_password($me);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $codes = cms_two_factor_renew_recovery($me['id']);
    if ($codes === null) {
        return HandlerResult::failure('Neue Notfallcodes konnten nicht erzeugt werden.', 'profile');
    }
    security_event(AuditEvent::RecoveryRenewed);
    two_factor_flash_codes($me, $codes);
    return HandlerResult::redirect('admin.php?action=profile#zwei-faktor');
}

/** Ohne Passwort: danach wird häufiger nach dem Code gefragt, nicht seltener. */
function handle_two_factor_devices(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    return cms_two_factor_update(current_user()['id'], ['devices' => []])
        ? HandlerResult::success('Alle gemerkten Geräte sind vergessen. Die nächste Anmeldung fragt überall nach dem Code.', 'profile')
        : HandlerResult::failure('Die Geräte konnten nicht entfernt werden.', 'profile');
}

function handle_two_factor_disable(): HandlerResult {
    $me = current_user();
    $error = guard(null) ?? verify_current_password($me);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    if (!cms_two_factor_disable($me['id'])) {
        return HandlerResult::failure('Ausschalten ist gerade nicht möglich. Bitte versuch es erneut.', 'profile');
    }
    security_event(AuditEvent::TwoFactorDisabled, '', null, [$me['email']]);
    return HandlerResult::success('Zwei-Faktor-Anmeldung ausgeschaltet. Den Eintrag in deiner App kannst du löschen.', 'profile');
}

/**
 * Tab "Benutzer": schaltet die Zwei-Faktor-Anmeldung eines anderen Nutzers aus,
 * zum Beispiel bei verlorenem Handy. Für das eigene Konto gilt der Weg über
 * "Mein Profil" mit Passwort, sonst wäre er hier umgangen.
 *
 * Der Nutzer bekommt eine Mail, damit ein Zurücksetzen hinter seinem Rücken
 * auffällt. Scheitert der Versand, bleibt es trotzdem beim Zurücksetzen.
 */
function handle_two_factor_reset_user(): HandlerResult {
    $error = guard_confirmed('users', 'Zwei-Faktor-Anmeldung zurücksetzen', 'users');
    if ($error !== null) {
        return HandlerResult::failure($error, 'users');
    }
    $target = cms_find_user_by_id(post_str('user_id'));
    if ($target === null) {
        return HandlerResult::failure('Nutzer nicht gefunden.', 'users');
    }
    if ($target['id'] === current_user()['id']) {
        return HandlerResult::failure('Deine eigene Zwei-Faktor-Anmeldung änderst du unter "Mein Profil".', 'users');
    }
    if (!cms_two_factor_disable($target['id'])) {
        return HandlerResult::failure('Zurücksetzen ist gerade nicht möglich. Bitte versuch es erneut.', 'users');
    }
    security_event(AuditEvent::TwoFactorReset, $target['email']);
    $cfg  = load_config();
    $site = $cfg['site_title'] !== '' ? $cfg['site_title'] : 'deine Website';
    send_user_email(
        $cfg,
        $target['email'],
        'Deine Zwei-Faktor-Anmeldung wurde zurückgesetzt',
        "Ein Admin hat die Zwei-Faktor-Anmeldung deines Kontos für {$site} ausgeschaltet. "
            . "Zur Anmeldung reicht jetzt dein Passwort.\n\n"
            . 'Du kannst sie unter "Mein Profil" neu einrichten. Hast du nicht darum gebeten, frag bitte nach.'
    );
    return HandlerResult::success('Zwei-Faktor-Anmeldung von ' . $target['email'] . ' ausgeschaltet. Die Anmeldung geht jetzt nur mit Passwort.', 'users');
}
