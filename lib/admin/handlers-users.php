<?php
declare(strict_types=1);

/**
 * POST-Handler für "Mein Profil" und den Tab "Benutzer".
 *
 * Jeder Handler gibt ein HandlerResult zurück, admin.php ruft ihn über die
 * Handler-Map auf (admin_post_handlers()).
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

// ─── "Mein Profil": eigene E-Mail + eigenes Passwort ────────────
// Eigene Seite für jede Rolle (action=profile), deshalb guard(null) — die
// Route ist für jeden eingeloggten Nutzer legitim, jeder ändert nur sich
// selbst (current_user()). Website-/SMTP-/Sicherheits-Felder gehören
// inzwischen zu "Website & SEO" bzw. "Einstellungen" und tauchen hier gar
// nicht erst auf.
function handle_save_profile(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }

    $me = current_user();
    $new_email = trim(post_str('profile_email'));
    $email_changed = $new_email !== '' && strtolower($new_email) !== strtolower($me['email']);
    $new_pw = post_str('new_password');

    // Beide Änderungen verlangen das aktuelle Passwort zur Bestätigung.
    if ($email_changed || $new_pw !== '') {
        $error = verify_current_password($me);
        if ($error !== null) {
            return HandlerResult::failure($error, 'profile');
        }
    }

    // E-Mail ändern (optional). Der Hinweis geht auch an die alte Adresse,
    // sonst bliebe eine fremde Änderung für den Nutzer unsichtbar.
    if ($email_changed) {
        $email_result = cms_update_user_email($me['id'], $new_email);
        if (!$email_result['ok']) {
            return HandlerResult::failure($email_result['error'], 'profile');
        }
        security_event(AuditEvent::EmailChanged, $me['email'] . ' → ' . $new_email, $me, [$me['email']]);
    }

    // Passwort ändern (optional) — identische Regeln wie im vollen
    // Einstellungen-Formular.
    $password_changed = false;
    if ($new_pw !== '') {
        $new_pw2 = post_str('new_password_confirm');
        if ($new_pw !== $new_pw2) {
            return HandlerResult::failure('Neues Passwort und Bestätigung stimmen nicht überein.', 'profile');
        }
        if (strlen($new_pw) < 12) {
            return HandlerResult::failure('Das neue Passwort muss mindestens 12 Zeichen lang sein.', 'profile');
        }
        if (!cms_set_user_password($me['id'], cms_hash_password($new_pw))) {
            return HandlerResult::failure('Passwort konnte nicht gespeichert werden.', 'profile');
        }
        $password_changed = true;
        security_event(AuditEvent::PasswordChanged, '', null, [$email_changed ? $new_email : $me['email']]);
    }

    if (!$email_changed && !$password_changed) {
        return HandlerResult::failure('Keine Änderung eingegeben.', 'profile');
    }
    return HandlerResult::success('Profil aktualisiert.', 'profile');
}

// Eigenen MCP-Connector-Token neu generieren — jeder eingeloggte
// Nutzer für sich selbst, unabhängig von der Rolle. Anders als
// regenerate_user_token unten (nur admin, für beliebige Nutzer) kein
// Rollen-Recht nötig: hier kann niemand einen fremden Token treffen,
// user_id kommt nicht aus dem Formular, sondern aus current_user(). Eine
// Bestätigung braucht es trotzdem: der Token überlebt die Sitzung und wäre
// für jemanden an einer fremden Sitzung ein bleibender Zugang.
function handle_regenerate_own_token(): HandlerResult {
    $error = guard_confirmed(null, 'MCP-Token erzeugen', 'profile');
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $me = current_user();
    $new_token = $me !== null ? cms_regenerate_user_mcp_token($me['id']) : null;
    if ($new_token === null) {
        return HandlerResult::failure('Token konnte nicht erzeugt werden.', 'profile');
    }
    security_event(AuditEvent::TokenRenewed, $me['email']);
    return HandlerResult::success(
        'Neuer MCP-Token: ' . rtrim(SITE_URL, '/') . '/mcp.php/' . $new_token
            . ' — jetzt kopieren, er wird nicht erneut angezeigt.',
        'profile'
    );
}

// ─── "Mein Profil": Profilbild ──────────────────────────────────────────────
// Jeder ändert nur sein eigenes Bild (current_user()), deshalb guard(null)
// wie beim Profil oben. Das alte Bild wird erst gelöscht, wenn der neue
// Dateiname in users.json steht.

function handle_upload_avatar(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $file = $_FILES['avatar'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
        return HandlerResult::failure('Fehler beim Upload. Bitte versuche es erneut.', 'profile');
    }
    $binary_data = file_get_contents($file['tmp_name']);
    if ($binary_data === false) {
        return HandlerResult::failure('Fehler beim Upload. Bitte versuche es erneut.', 'profile');
    }

    $stored = cms_avatar_store((string)($file['name'] ?? ''), $binary_data);
    if (!$stored['ok']) {
        return HandlerResult::failure($stored['error'], 'profile');
    }

    $me  = current_user();
    $old = (string)($me['avatar'] ?? '');
    if (!cms_update_user_fields($me['id'], ['avatar' => $stored['file']])) {
        cms_avatar_delete($stored['file']);
        return HandlerResult::failure('Das Profilbild konnte nicht gespeichert werden.', 'profile');
    }
    cms_avatar_delete($old);
    return HandlerResult::success('Profilbild gespeichert.', 'profile');
}

function handle_delete_avatar(): HandlerResult {
    $error = guard(null);
    if ($error !== null) {
        return HandlerResult::failure($error, 'profile');
    }
    $me  = current_user();
    $old = (string)($me['avatar'] ?? '');
    if ($old === '') {
        return HandlerResult::failure('Es ist kein Profilbild gesetzt.', 'profile');
    }
    if (!cms_update_user_fields($me['id'], ['avatar' => ''])) {
        return HandlerResult::failure('Das Profilbild konnte nicht entfernt werden.', 'profile');
    }
    cms_avatar_delete($old);
    return HandlerResult::success('Profilbild entfernt.', 'profile');
}

// ─── Tab "Benutzer": Einladen, Sperren/Entsperren, Löschen, Token ─
//
// Jeder Handler prüft die Rolle 'users' über guard_confirmed() selbst —
// nicht nur der zentrale $action==='users'-Check in admin.php, weil diese
// POST-Ziele wie die anderen Aktions-Handler ohne ?action=users in der URL
// auskommen (das Formular postet auf admin.php). Alle verlangen eine frische
// Bestätigung: über jeden von ihnen ließe sich ein Zugang verteilen oder nehmen.

function handle_invite_user(): HandlerResult {
    $error = guard_confirmed('users', 'Nutzer einladen', 'users');
    if ($error !== null) {
        return HandlerResult::failure($error, 'users');
    }
    $result = invite_user(post_str('invite_email'), post_str('invite_role', Role::ContentCreator->value));
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'users');
    }
    security_event(AuditEvent::UserInvited, $result['user']['email'] . ', ' . Role::from($result['user']['role'])->label());
    return HandlerResult::success(
        $result['mail_sent']
            ? 'Nutzer angelegt. Einladungs-Mail verschickt.'
            : 'Nutzer angelegt, aber die Einladungs-Mail konnte nicht verschickt werden. Über "Einladung erneut senden" in der Liste erneut versuchen.',
        'users'
    );
}

// Einladung erneut senden ODER Passwort manuell zurücksetzen —
// serverseitig identisch: beides erzeugt einen frischen Token und verschickt
// denselben Link, nur der Button-Text im Tab unterscheidet sich je nachdem,
// ob der Nutzer schon ein Passwort hat.
function handle_send_user_token(): HandlerResult {
    $error = guard_confirmed('users', 'Link zum Festlegen des Passworts senden', 'users');
    if ($error !== null) {
        return HandlerResult::failure($error, 'users');
    }
    $target = cms_find_user_by_id(post_str('user_id'));
    if ($target === null) {
        return HandlerResult::failure('Nutzer nicht gefunden.', 'users');
    }
    security_event(AuditEvent::UserLinkSent, $target['email']);
    return send_invite_mail($target)
        ? HandlerResult::success('Link an ' . $target['email'] . ' verschickt.', 'users')
        : HandlerResult::failure('E-Mail-Versand ist aktuell nicht möglich. Bitte versuch es später erneut.', 'users');
}

// MCP-Token regenerieren, auch für andere Nutzer. Anders als beim
// eigenen Connector-Token unter "Mein Profil" gibt es keine Mail an sich
// selbst — der Admin sieht den neuen Link direkt hier und gibt ihn manuell
// weiter. Es wird nur der Hash gespeichert (lib/users.php), der Klartext ist
// nach dieser einen Anzeige nicht wiederherstellbar.
function handle_regenerate_user_token(): HandlerResult {
    $error = guard_confirmed('users', 'MCP-Token eines Nutzers erzeugen', 'users');
    if ($error !== null) {
        return HandlerResult::failure($error, 'users');
    }
    $target    = cms_find_user_by_id(post_str('user_id'));
    $new_token = $target !== null ? cms_regenerate_user_mcp_token($target['id']) : null;
    if ($new_token === null) {
        return HandlerResult::failure('Token konnte nicht erzeugt werden.', 'users');
    }
    security_event(AuditEvent::TokenRenewed, $target['email']);
    return HandlerResult::success(
        'Neuer MCP-Token für ' . $target['email'] . ': '
            . rtrim(SITE_URL, '/') . '/mcp.php/' . $new_token
            . ' — jetzt kopieren, er wird nicht erneut angezeigt.',
        'users'
    );
}

// Sperren/Entsperren — cms_set_user_status() verweigert das Sperren des
// letzten Admin-Accounts selbst, hier keine doppelte Prüfung nötig.
function handle_toggle_user_status(): HandlerResult {
    $error = guard_confirmed('users', 'Nutzer sperren oder entsperren', 'users');
    if ($error !== null) {
        return HandlerResult::failure($error, 'users');
    }
    $target = cms_find_user_by_id(post_str('user_id'));
    $result = cms_set_user_status(post_str('user_id'), post_str('new_status'));
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'users');
    }
    security_event(
        post_str('new_status') === UserStatus::Gesperrt->value ? AuditEvent::UserLocked : AuditEvent::UserUnlocked,
        (string)($target['email'] ?? '')
    );
    return HandlerResult::success('Status geändert.', 'users');
}

// Löschen — cms_delete_user() verweigert das Löschen des letzten
// Admin-Accounts selbst. Das Profilbild wird hier aufgeräumt und nicht in
// lib/users.php, weil api.php und mcp.php die Nutzerverwaltung ohne
// lib/avatars.php einbinden.
function handle_delete_user(): HandlerResult {
    $error = guard_confirmed('users', 'Nutzer löschen', 'users');
    if ($error !== null) {
        return HandlerResult::failure($error, 'users');
    }
    $user_id = post_str('user_id');
    $target  = cms_find_user_by_id($user_id);
    $result  = cms_delete_user($user_id);
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'users');
    }
    cms_avatar_delete((string)($target['avatar'] ?? ''));
    security_event(AuditEvent::UserDeleted, (string)($target['email'] ?? ''));
    return HandlerResult::success('Nutzer gelöscht.', 'users');
}
