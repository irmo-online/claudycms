<?php
declare(strict_types=1);

/**
 * Protokoll sicherheitsrelevanter Änderungen und die Info-Mails dazu.
 *
 *   - security_event()  protokolliert ein Ereignis, benachrichtigt bei Bedarf
 *   - audit_read()      Einträge für den Tab "Protokoll", neueste zuerst
 *
 * Ablage: config/audit.jsonl, ein JSON-Objekt pro Zeile. Eine beschädigte
 * Zeile kostet so nur sich selbst. Der Ordner ist per config/.htaccess vom
 * HTTP-Zugriff ausgeschlossen. Im Admin lässt sich das Protokoll nur lesen:
 * wer einen Zugang übernommen hat, soll seine Spuren nicht löschen können.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

define('AUDIT_FILE', dirname(__DIR__, 2) . '/config/audit.jsonl');

/** Obergrenzen. Die Einträge enthalten IP-Adressen und sollen nicht ewig liegen. */
const AUDIT_MAX_ENTRIES = 500;
const AUDIT_MAX_AGE     = 7776000; // 90 Tage

/** Länger wartet eine Info-Mail nicht auf den Mailserver, der Klick soll nicht daran hängen. */
const AUDIT_MAIL_TIMEOUT = 10;

/**
 * Hält ein Ereignis fest. Verlangt es eine Info-Mail (AuditEvent::notifies()),
 * geht sie an alle aktiven Admins, auch an den Auslöser: ist dessen Sitzung
 * übernommen, erfährt er nur so davon.
 *
 * Der Eintrag wird vor dem Versand geschrieben, ein hängender Mailserver kann
 * ihn also nicht verhindern. Scheitert die Mail, steht das als eigener Eintrag
 * darunter. Beides hält die Aktion selbst nicht auf.
 *
 * @param array|null   $actor       Wer es war, null für den angemeldeten Nutzer
 * @param list<string> $also_notify Weitere Empfänger, z. B. die alte E-Mail-Adresse
 * @param array|null   $mail_cfg    Mailzugang, falls nicht der aktuelle
 */
function security_event(AuditEvent $event, string $detail = '', ?array $actor = null, array $also_notify = [], ?array $mail_cfg = null): void {
    $actor = $actor ?? current_user();
    $who   = (string)($actor['email'] ?? 'unbekannt');
    audit_write($event, $who, $detail);

    if (!$event->notifies()) {
        return;
    }
    $cfg = $mail_cfg ?? load_config();
    if (!smtp_configured($cfg)) {
        return;
    }
    $to = $also_notify;
    foreach (cms_load_users() as $user) {
        // Ohne Passwort ist die Einladung noch offen, die Adresse kann vertippt sein.
        if (($user['role'] ?? '') === Role::Admin->value && ($user['status'] ?? '') === UserStatus::Aktiv->value
            && ($user['password_hash'] ?? null) !== null) {
            $to[] = (string)$user['email'];
        }
    }
    $site = $cfg['site_title'] !== '' ? $cfg['site_title'] : 'deine Website';
    $body = "Auf {$site} gab es eine Änderung, die den Zugang betrifft.\n\n"
        . 'Was: ' . $event->label() . ($detail !== '' ? " ({$detail})" : '') . "\n"
        . "Wer: {$who}\n"
        . 'Wann: ' . date('d.m.Y, H:i') . ' Uhr (' . date('T') . ")\n"
        . 'IP-Adresse: ' . cms_client_ip() . "\n\n"
        . 'Weißt du davon, ist nichts zu tun. Sonst ändere sofort dein Passwort. '
        . 'Admins sehen unter "Einstellungen" im Reiter "Protokoll", was noch passiert ist.';
    if (!send_user_email($cfg, array_values(array_unique($to)), "Sicherheitshinweis für {$site}: " . $event->label(), $body, AUDIT_MAIL_TIMEOUT)) {
        audit_write(AuditEvent::MailFailed, $who, $event->label());
    }
}

/** Hängt einen Eintrag an und entfernt dabei alte. */
function audit_write(AuditEvent $event, string $who, string $detail): void {
    $line = json_encode([
        'at'     => time(),
        'event'  => $event->value,
        'who'    => $who,
        'ip'     => cms_client_ip(),
        'detail' => mb_substr($detail, 0, 300),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    $handle = @fopen(AUDIT_FILE, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        error_log('[CMS Protokoll] Eintrag nicht gespeichert: ' . $line);
        return;
    }
    $lines   = array_slice(audit_current_lines((string)stream_get_contents($handle)), -(AUDIT_MAX_ENTRIES - 1));
    $lines[] = $line;
    rewind($handle);
    ftruncate($handle, 0);
    fwrite($handle, implode("\n", $lines) . "\n");
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
}

/** @return list<string> Lesbare Zeilen, deren Frist noch läuft */
function audit_current_lines(string $raw): array {
    $cutoff = time() - AUDIT_MAX_AGE;
    return array_values(array_filter(explode("\n", $raw), static function (string $line) use ($cutoff): bool {
        $entry = json_decode($line, true);
        return is_array($entry) && (int)($entry['at'] ?? 0) >= $cutoff;
    }));
}

/** @return list<array{at: int, event: string, who: string, ip: string, detail: string}> Neueste zuerst */
function audit_read(): array {
    $entries = [];
    foreach (audit_current_lines((string)@file_get_contents(AUDIT_FILE)) as $line) {
        $entry = json_decode($line, true);
        $event = (string)($entry['event'] ?? '');
        $entries[] = [
            'at'     => (int)$entry['at'],
            // Ein Eintrag aus einer neueren Version bleibt mit seinem Rohwert sichtbar.
            'event'  => AuditEvent::tryFrom($event)?->label() ?? $event,
            'who'    => (string)($entry['who'] ?? ''),
            'ip'     => (string)($entry['ip'] ?? ''),
            'detail' => (string)($entry['detail'] ?? ''),
        ];
    }
    return array_reverse($entries);
}
