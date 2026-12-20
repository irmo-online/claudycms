<?php
declare(strict_types=1);

/**
 * POST-Handler für das Update per ZIP-Upload (Tab "Update" unter
 * "Einstellungen").
 *
 * Hochladen und Wiederherstellen verlangen neben der Admin-Rolle den Schalter
 * 'update_upload_enabled' in config/config.php und das aktuelle Passwort.
 * Den Schalter setzt nur, wer per FTP Zugriff hat, ein übernommener
 * Admin-Zugang allein reicht also nicht, um Code einzuspielen.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * Gemeinsame Vorprüfung: Rolle, CSRF, Schalter, Passwort. Liefert den
 * Fehlertext oder null.
 */
function admin_update_precheck(): ?string {
    $error = guard('settings');
    if ($error !== null) {
        return $error;
    }
    if (!cms_update_enabled(load_config())) {
        return 'Das Update per ZIP ist auf dieser Installation nicht freigeschaltet.';
    }
    $me = current_user();
    if ($me === null || !password_verify(post_str('current_password'), (string)($me['password_hash'] ?? ''))) {
        return 'Aktuelles Passwort ist falsch.';
    }
    return null;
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

    $result = cms_update_run($file['tmp_name'], dirname(__DIR__, 2), post_bool('allow_same_version'));
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'update');
    }
    return HandlerResult::success(
        "Update eingespielt: Version {$result['version']} (vorher {$result['old_version']}), {$result['count']} Dateien ersetzt.",
        'update'
    );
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
    $error = admin_update_precheck();
    if ($error !== null) {
        return HandlerResult::failure($error, 'update');
    }
    $result = cms_update_restore(dirname(__DIR__, 2));
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'update');
    }
    return HandlerResult::success(
        "Sicherung wiederhergestellt: Version {$result['version']}, {$result['count']} Dateien zurückgespielt.",
        'update'
    );
}
