<?php
declare(strict_types=1);

/**
 * POST-Handler für den Tab "Schriften": Auswahl, Hochladen, Löschen.
 *
 * Jeder Handler prüft die Rolle 'settings' über guard() selbst — die Formulare
 * posten ohne ?action=fonts in der URL auf admin.php.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function handle_save_font_assignments(): HandlerResult {
    $error = guard('settings');
    if ($error !== null) {
        return HandlerResult::failure($error, 'fonts');
    }
    $changes = [];
    foreach (CMS_FONT_SLOTS as $slot) {
        // Ein fehlendes Feld lässt den Bereich, wie er ist.
        if (is_string($_POST['font_slot_' . $slot] ?? null)) {
            $changes[$slot] = post_str('font_slot_' . $slot);
        }
    }
    $result = cms_fonts_assign($changes);
    return $result['ok']
        ? HandlerResult::success('Schriftauswahl gespeichert.', 'fonts')
        : HandlerResult::failure($result['error'], 'fonts');
}

function handle_upload_font(): HandlerResult {
    $error = guard('settings');
    if ($error !== null) {
        return HandlerResult::failure($error, 'fonts');
    }
    $file = $_FILES['font_file'] ?? null;
    $code = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
        return HandlerResult::failure('Die Datei überschreitet das Upload-Limit des Servers.', 'fonts');
    }
    if ($code === UPLOAD_ERR_NO_FILE) {
        return HandlerResult::failure('Bitte wähle eine Schriftdatei aus.', 'fonts');
    }
    // Nur bis knapp über die Grenze lesen: das reicht, um "zu groß" zu melden.
    $data = $code === UPLOAD_ERR_OK
        ? file_get_contents($file['tmp_name'], false, null, 0, CMS_FONT_MAX_SIZE + 1)
        : false;
    if ($data === false) {
        return HandlerResult::failure('Fehler beim Upload. Bitte versuche es erneut.', 'fonts');
    }

    $result = cms_font_add(
        post_str('font_family'),
        post_str('font_weight'),
        post_str('font_style'),
        (string)$file['name'],
        $data
    );
    return $result['ok']
        ? HandlerResult::success('Schrift „' . $result['font']['family'] . '“ gespeichert.', 'fonts')
        : HandlerResult::failure($result['error'], 'fonts');
}

function handle_delete_font(): HandlerResult {
    $error = guard('settings');
    if ($error !== null) {
        return HandlerResult::failure($error, 'fonts');
    }
    $result = cms_font_delete(post_str('font_id'));
    return $result['ok']
        ? HandlerResult::success('Schriftdatei gelöscht.', 'fonts')
        : HandlerResult::failure($result['error'], 'fonts');
}
