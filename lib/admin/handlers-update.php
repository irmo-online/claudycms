<?php
declare(strict_types=1);

/**
 * POST-Handler für das Update per ZIP-Upload (Tab "Update" unter
 * "Einstellungen").
 *
 * Hochladen und Wiederherstellen verlangen neben der Admin-Rolle den Schalter
 * 'update_upload_enabled' in config/config.php, das aktuelle Passwort und bei
 * eingeschalteter Zwei-Faktor-Anmeldung einen Code. Beides gilt nur für diesen
 * einen Vorgang, eine frische Bestätigung von einer anderen Aktion reicht nicht.
 * Den Schalter setzt nur, wer per FTP Zugriff hat, ein übernommener
 * Admin-Zugang allein reicht also nicht, um Code einzuspielen.
 *
 * Nach dem Austausch der Dateien läuft dieser Request noch mit dem alten Code,
 * auf der Platte liegen schon die neuen Vorlagen. Die passen nicht unbedingt
 * zusammen, deshalb zeigt erst der nächste Aufruf das Ergebnis.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/** Gemeinsame Vorprüfung: Rolle, CSRF, Schalter. Liefert den Fehlertext oder null. */
function admin_update_precheck(): ?string {
    $error = guard('settings');
    if ($error !== null) {
        return $error;
    }
    return cms_update_enabled(load_config())
        ? null
        : 'Das Update per ZIP ist auf dieser Installation nicht freigeschaltet.';
}

/** Passwort und Code aus dem Update-Formular. Liefert den Fehlertext oder null. */
function admin_update_confirm(): ?string {
    return confirm_identity(current_user(), post_str('current_password'), post_str('confirm_code'));
}

function handle_update_upload(): HandlerResult {
    $error = admin_update_precheck();
    if ($error !== null) {
        return HandlerResult::failure($error, 'update');
    }
    $file = $_FILES['update_zip'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
        return HandlerResult::failure('Fehler beim Upload. Bitte versuche es erneut.', 'update');
    }
    // Erst jetzt, damit ein fehlgeschlagener Upload keinen Code verbraucht.
    $error = admin_update_confirm();
    if ($error !== null) {
        return HandlerResult::failure($error, 'update');
    }

    $result = cms_update_run($file['tmp_name'], dirname(__DIR__, 2), post_bool('allow_same_version'));
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'update');
    }
    security_event(AuditEvent::UpdateInstalled, "Version {$result['old_version']} → {$result['version']}");
    admin_flash("Update eingespielt: Version {$result['version']} (vorher {$result['old_version']}), {$result['count']} Dateien ersetzt.");
    return HandlerResult::redirect('admin.php?action=update');
}

// "Jetzt prüfen": fragt nur nach der neuesten Version und ändert keinen Code,
// deshalb ohne Passwort und ohne den FTP-Schalter.
function handle_update_check_now(): HandlerResult {
    $error = guard('settings');
    if ($error !== null) {
        return HandlerResult::failure($error, 'update');
    }
    $result = cms_update_check_now(load_config(), dirname(__DIR__, 2));
    return $result['ok']
        ? HandlerResult::success($result['message'], 'update')
        : HandlerResult::failure($result['message'], 'update');
}

function handle_update_restore(): HandlerResult {
    $error = admin_update_precheck() ?? admin_update_confirm();
    if ($error !== null) {
        return HandlerResult::failure($error, 'update');
    }
    $result = cms_update_restore(dirname(__DIR__, 2));
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'update');
    }
    security_event(AuditEvent::UpdateRestored, "Version {$result['version']}");
    $message = "Sicherung wiederhergestellt: Version {$result['version']}, {$result['count']} Dateien zurückgespielt.";
    // Bis 1.1.1 kennt der Admin admin_flash() nicht, die Meldung ginge verloren.
    // Dessen Vorlagen kommen aber mit dem jetzigen Code zurecht.
    if (version_compare($result['version'], '1.1.1', '<=')) {
        return HandlerResult::success($message, 'update');
    }
    admin_flash($message);
    return HandlerResult::redirect('admin.php?action=update');
}
