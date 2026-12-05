<?php
declare(strict_types=1);

/**
 * Profilbilder der Benutzer, sichtbar nur im Admin.
 *
 * Eigenes Verzeichnis assets/avatars/, getrennt von den Inhaltsbildern in
 * assets/images/: ein Profilbild gehört zu einem Benutzer, nicht zur Website,
 * und darf in der Medienverwaltung weder auftauchen noch dort gelöscht werden.
 *
 * Geprüft wird mit derselben Bildprüfung wie jeder andere Upload
 * (cms_validate_image_upload() in lib/media.php, muss vorher eingebunden
 * sein). SVG und GIF sind nicht erlaubt. Der Dateiname ist zufällig, damit
 * sich die Bilder anderer Benutzer nicht erraten lassen. In config/users.json
 * steht nur dieser Dateiname (Feld "avatar").
 *
 * assets/avatars/.htaccess verbietet die PHP-Ausführung, falls die Prüfung
 * doch einmal umgangen wird.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

if (!defined('AVATAR_DIR')) {
    define('AVATAR_DIR', dirname(__DIR__) . '/assets/avatars');
}

const CMS_AVATAR_MAX_SIZE = 1048576;
const CMS_AVATAR_EXT      = ['jpg', 'jpeg', 'png', 'webp'];

/** Gültiger Dateiname eines gespeicherten Profilbilds, sonst nichts. */
function cms_avatar_name_valid(string $filename): bool {
    return preg_match('/^[a-f0-9]{32}\.(jpg|jpeg|png|webp)$/', $filename) === 1;
}

/**
 * Prüft ein hochgeladenes Profilbild und speichert es unter einem
 * Zufallsnamen. Das alte Bild löscht der Aufrufer erst, wenn der neue
 * Dateiname in users.json steht, sonst zeigte der Benutzer bei einem
 * Schreibfehler auf eine Datei, die es nicht mehr gibt.
 *
 * @return array{ok: true, file: string}|array{ok: false, code: string, error: string}
 */
function cms_avatar_store(string $original_name, string $binary_data): array {
    $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
    if (!in_array($ext, CMS_AVATAR_EXT, true)) {
        return cms_media_error('invalid_extension', 'Ungültige Dateiendung. Erlaubt: JPG, PNG, WebP.');
    }

    $validation = cms_validate_image_upload($original_name, $binary_data, CMS_AVATAR_MAX_SIZE);
    if (!$validation['ok']) {
        return $validation;
    }

    if (!is_dir(AVATAR_DIR) && !@mkdir(AVATAR_DIR, 0755, true) && !is_dir(AVATAR_DIR)) {
        return cms_media_error('write_failed', 'Das Profilbild konnte nicht gespeichert werden.');
    }

    $file = bin2hex(random_bytes(16)) . '.' . $ext;
    if (file_put_contents(AVATAR_DIR . '/' . $file, $binary_data, LOCK_EX) === false) {
        return cms_media_error('write_failed', 'Das Profilbild konnte nicht gespeichert werden.');
    }
    return ['ok' => true, 'file' => $file];
}

/**
 * Löscht ein Profilbild. Ein ungültiger oder leerer Name löscht nichts und
 * gilt als erledigt: ein Benutzer ohne Bild hat nichts zum Aufräumen.
 */
function cms_avatar_delete(string $filename): bool {
    if (!cms_avatar_name_valid($filename)) {
        return true;
    }
    $path = AVATAR_DIR . '/' . $filename;
    return !file_exists($path) || @unlink($path);
}

/**
 * Relativer Pfad des Profilbilds für das Admin-Markup, oder '' ohne Bild.
 * Relativ wie admin_css_link(): der Admin kann über einen anderen Host als
 * die eingetragene Domain laufen.
 */
function cms_avatar_src(array $user): string {
    $file = (string)($user['avatar'] ?? '');
    if (!cms_avatar_name_valid($file) || !is_file(AVATAR_DIR . '/' . $file)) {
        return '';
    }
    return 'assets/avatars/' . $file . '?v=' . (int)@filemtime(AVATAR_DIR . '/' . $file);
}

/**
 * Initialen aus der E-Mail-Adresse, Ersatz für ein fehlendes Bild.
 * "anna.berg@…" wird zu "AB", "info@…" zu "I".
 */
function cms_user_initials(string $email): string {
    $local = strstr($email, '@', true);
    $local = $local === false ? $email : $local;
    $parts = preg_split('/[._\-+]+/', $local, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $initials = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $initials .= mb_strtoupper(mb_substr($part, 0, 1));
    }
    return $initials !== '' ? $initials : '?';
}
