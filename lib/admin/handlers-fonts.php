<?php
declare(strict_types=1);

/**
 * POST-Handler für den Tab "Schriften": Auswahl, ZIP-Import, Hochladen, Löschen.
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
    $result = cms_style_assign_fonts($changes);
    return $result['ok']
        ? HandlerResult::success('Schriftauswahl gespeichert.', 'fonts')
        : HandlerResult::failure($result['error'], 'fonts');
}

/**
 * Die hochgeladene Datei eines Felds oder der Fehlertext dazu.
 *
 * @return array{name: string, tmp_name: string}|string
 */
function admin_font_upload(string $field, string $missing): array|string {
    $file = $_FILES[$field] ?? null;
    $code = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
    return match ($code) {
        UPLOAD_ERR_OK => $file,
        UPLOAD_ERR_NO_FILE => $missing,
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Die Datei überschreitet das Upload-Limit des Servers (upload_max_filesize ' . ini_get('upload_max_filesize') . ').',
        default => 'Fehler beim Upload. Bitte versuche es erneut.',
    };
}

function handle_upload_font_zip(): HandlerResult {
    $error = guard('settings');
    if ($error !== null) {
        return HandlerResult::failure($error, 'fonts');
    }
    $file = admin_font_upload('font_zip', 'Bitte wähle eine ZIP-Datei aus.');
    if (is_string($file)) {
        return HandlerResult::failure($file, 'fonts');
    }
    $result = cms_font_zip_import($file['tmp_name']);
    if (!$result['ok']) {
        return HandlerResult::failure($result['error'], 'fonts');
    }

    $notes = [];
    if ($result['covered'] > 0) {
        $notes[] = $result['covered'] . ' Einzelschnitte übergangen, die variablen Dateien decken sie ab.';
    }
    if ($result['existing'] > 0) {
        $notes[] = $result['existing'] . ' Dateien waren schon installiert.';
    }
    if ($result['problems'] !== []) {
        $more    = count($result['problems']) - 5;
        $notes[] = 'Nicht importiert: ' . implode(' ', array_slice($result['problems'], 0, 5))
            . ($more > 0 ? ' Und ' . $more . ' weitere.' : '');
    }
    if ($result['imported'] === []) {
        return HandlerResult::failure(trim('Nichts importiert. ' . implode(' ', $notes)), 'fonts');
    }
    $families = [];
    foreach ($result['imported'] as $family => $count) {
        $families[] = $family . ' (' . $count . ($count === 1 ? ' Datei)' : ' Dateien)');
    }
    return HandlerResult::success(trim('Importiert: ' . implode(', ', $families) . '. ' . implode(' ', $notes)), 'fonts');
}

function handle_upload_font(): HandlerResult {
    $error = guard('settings');
    if ($error !== null) {
        return HandlerResult::failure($error, 'fonts');
    }
    $file = admin_font_upload('font_file', 'Bitte wähle eine Schriftdatei aus.');
    if (is_string($file)) {
        return HandlerResult::failure($file, 'fonts');
    }
    // Nur bis knapp über die Grenze lesen: das reicht, um "zu groß" zu melden.
    $data = file_get_contents($file['tmp_name'], false, null, 0, CMS_FONT_MAX_SIZE + 1);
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
