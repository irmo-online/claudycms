<?php
declare(strict_types=1);

/**
 * Zwei-Faktor-Anmeldung: Einmalcodes aus einer Authenticator-App.
 *
 * Enthält:
 *   - cms_totp_*()            Codes nach RFC 6238 (SHA-1, 6 Stellen, 30 Sekunden)
 *   - cms_two_factor_*()      Zustand pro Nutzer: einschalten, prüfen,
 *                             Notfallcodes, gemerkte Geräte, ausschalten
 *
 * Der Zustand liegt im Feld "two_factor" des Nutzers in config/users.json:
 *
 *   secret        Geheimnis in Base32. Muss lesbar gespeichert sein, sonst
 *                 ließe sich kein Code nachrechnen. Die Datei ist per
 *                 config/.htaccess gesperrt.
 *   enabled_at    Zeitpunkt der Einrichtung
 *   last_step     zuletzt benutzter Zeitschritt, damit kein Code zweimal gilt
 *   recovery      SHA-256-Hashes der unbenutzten Notfallcodes
 *   devices       gemerkte Geräte: SHA-256-Hash des Cookie-Werts und Ablauf
 *   failed        falsche Codes seit der letzten Anmeldung
 *   locked_until  Ende der Sperre nach zu vielen falschen Codes
 *
 * Fehlt das Feld, ist die Zwei-Faktor-Anmeldung für den Nutzer aus.
 *
 * Braucht lib/users.php (cms_modify_user()).
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

const CMS_TOTP_PERIOD = 30;
const CMS_TOTP_DIGITS = 6;

const CMS_RECOVERY_CODE_COUNT  = 10;
const CMS_RECOVERY_CODE_LENGTH = 12;

/** 32 Zeichen ohne 0/O und 1/I, die sich beim Abtippen verwechseln lassen. */
const CMS_RECOVERY_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

const CMS_DEVICE_LIFETIME = 30 * 86400;

/** Mehr Geräte merkt sich ein Konto nicht, das älteste fällt heraus. */
const CMS_DEVICE_LIMIT = 10;

// ─── Codes nach RFC 6238 ────────────────────────────────────────────────────

const CMS_BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function cms_base32_encode(string $bytes): string {
    $bits = '';
    foreach (str_split($bytes) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= CMS_BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

/** Gegenstück zu cms_base32_encode(). Ein ungültiges Zeichen ergibt ''. */
function cms_base32_decode(string $text): string {
    $bits = '';
    foreach (str_split(rtrim(strtoupper($text), '=')) as $char) {
        $value = $char === '' ? false : strpos(CMS_BASE32_ALPHABET, $char);
        if ($value === false) {
            return '';
        }
        $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $out .= chr((int)bindec($chunk));
        }
    }
    return $out;
}

/** Neues Geheimnis: 20 Byte Zufall, die empfohlene Länge für SHA-1. */
function cms_totp_generate_secret(): string {
    return cms_base32_encode(random_bytes(20));
}

function cms_totp_code(string $secret, int $step): string {
    // Der Zähler ist 64 Bit breit. Die obere Hälfte bleibt für Jahrtausende 0,
    // pack('J') bräuchte dagegen ein 64-Bit-PHP.
    $hash   = hash_hmac('sha1', pack('N2', 0, $step), cms_base32_decode($secret), true);
    $offset = ord($hash[19]) & 0x0f;
    $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;
    return str_pad((string)($number % 10 ** CMS_TOTP_DIGITS), CMS_TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/**
 * Zeitschritt, zu dem der Code passt, oder null.
 *
 * Erlaubt sind der aktuelle Schritt und je einer davor und danach, weil Handy
 * und Server selten auf die Sekunde gleich gehen. $after schließt jeden
 * Schritt aus, der schon benutzt wurde: ein mitgelesener Code gilt damit kein
 * zweites Mal.
 */
function cms_totp_match(string $secret, string $code, int $now, int $after = 0): ?int {
    if (cms_base32_decode($secret) === '') {
        return null; // mit leerem Schlüssel wäre der Code für jeden ausrechenbar
    }
    $current = intdiv($now, CMS_TOTP_PERIOD);
    $match   = null;
    foreach ([$current - 1, $current, $current + 1] as $step) {
        if (hash_equals(cms_totp_code($secret, $step), $code) && $step > $after) {
            $match = $step;
        }
    }
    return $match;
}

/**
 * Adresse für den QR-Code. $issuer (Name der Website) und $account (E-Mail)
 * zeigt die App als Beschriftung an. Der Doppelpunkt trennt beide und darf
 * deshalb in keinem der Werte stehen.
 */
function cms_totp_uri(string $issuer, string $account, string $secret): string {
    $clean   = static fn(string $s): string => trim(str_replace(':', ' ', $s));
    $issuer  = mb_substr($clean($issuer), 0, 40);
    $account = $clean($account);
    return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
        . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
}

// ─── Zustand pro Nutzer ─────────────────────────────────────────────────────

function cms_two_factor_enabled(array $user): bool {
    return (string)($user['two_factor']['secret'] ?? '') !== '';
}

/**
 * Neue Notfallcodes samt Hashes. Im Klartext gibt es sie nur hier.
 *
 * @return array{codes: list<string>, hashes: list<string>}
 */
function cms_recovery_codes_generate(): array {
    $codes = $hashes = [];
    for ($i = 0; $i < CMS_RECOVERY_CODE_COUNT; $i++) {
        $code = '';
        for ($j = 0; $j < CMS_RECOVERY_CODE_LENGTH; $j++) {
            $code .= CMS_RECOVERY_ALPHABET[random_int(0, 31)];
        }
        $codes[]  = implode('-', str_split($code, 4));
        $hashes[] = hash('sha256', $code);
    }
    return ['codes' => $codes, 'hashes' => $hashes];
}

/**
 * Schaltet die Zwei-Faktor-Anmeldung ein. $step ist der Zeitschritt des Codes,
 * mit dem die Einrichtung bestätigt wurde.
 *
 * @return list<string>|null Die Notfallcodes im Klartext, null bei Schreibfehler
 */
function cms_two_factor_enable(string $user_id, string $secret, int $step): ?array {
    $recovery = cms_recovery_codes_generate();
    $ok = cms_update_user_fields($user_id, ['two_factor' => [
        'secret'       => $secret,
        'enabled_at'   => date('c'),
        'last_step'    => $step,
        'recovery'     => $recovery['hashes'],
        'devices'      => [],
        'failed'       => 0,
        'locked_until' => 0,
    ]]);
    return $ok ? $recovery['codes'] : null;
}

/** Schaltet sie aus und verwirft Geheimnis, Notfallcodes und gemerkte Geräte. */
function cms_two_factor_disable(string $user_id): bool {
    return cms_modify_user($user_id, static function (array $user): array {
        unset($user['two_factor']);
        return $user;
    });
}

/**
 * Ändert Felder in "two_factor", aber nur bei eingeschalteter
 * Zwei-Faktor-Anmeldung. Sonst entstünde ein halber Eintrag ohne Geheimnis.
 */
function cms_two_factor_update(string $user_id, array $fields): bool {
    $enabled = false;
    $ok = cms_modify_user($user_id, static function (array $user) use ($fields, &$enabled): ?array {
        if (!cms_two_factor_enabled($user)) {
            return null;
        }
        $enabled = true;
        $user['two_factor'] = array_merge($user['two_factor'], $fields);
        return $user;
    });
    return $ok && $enabled;
}

/** @return list<string>|null Neue Notfallcodes, die alten gelten nicht mehr. */
function cms_two_factor_renew_recovery(string $user_id): ?array {
    $recovery = cms_recovery_codes_generate();
    return cms_two_factor_update($user_id, ['recovery' => $recovery['hashes']]) ? $recovery['codes'] : null;
}

/**
 * Prüft einen Code bei der Anmeldung, aus der App oder einen Notfallcode.
 *
 * Prüfen, Zählen und Entwerten laufen unter einem Lock auf users.json. Als
 * getrennte Schritte ließen sich mit parallelen Anfragen mehr Versuche
 * unterbringen als erlaubt, und ein Notfallcode gälte zweimal.
 *
 * Die Sperre hängt am Konto, nicht an IP oder Sitzung: an diese Stelle kommt
 * nur, wer das Passwort schon kennt, und der kann beides wechseln.
 *
 * @return string 'ok' | 'recovery' (Notfallcode verbraucht) | 'wrong' | 'locked' | 'error'
 */
function cms_two_factor_verify(string $user_id, string $input, int $max_attempts, int $lockout_time, ?int $now = null): string {
    $now    = $now ?? time();
    $input  = strtoupper((string)preg_replace('/[\s\-]+/', '', $input));
    $status = 'error';

    $written = cms_modify_user($user_id, static function (array $user) use ($input, $max_attempts, $lockout_time, $now, &$status): ?array {
        if (!cms_two_factor_enabled($user)) {
            return null;
        }
        $state = $user['two_factor'];
        if ((int)($state['locked_until'] ?? 0) > $now) {
            $status = 'locked';
            return null;
        }
        if ((int)($state['locked_until'] ?? 0) > 0) {
            $state['failed'] = 0; // Sperre abgelaufen, neue Versuche
            $state['locked_until'] = 0;
        }

        $step     = null;
        $recovery = false;
        if (preg_match('/^\d{' . CMS_TOTP_DIGITS . '}$/', $input) === 1) {
            $step = cms_totp_match((string)$state['secret'], $input, $now, (int)($state['last_step'] ?? 0));
        } elseif (strlen($input) === CMS_RECOVERY_CODE_LENGTH) {
            $recovery = array_search(hash('sha256', $input), (array)($state['recovery'] ?? []), true);
        }

        if ($step !== null) {
            $status = 'ok';
            $state['last_step'] = $step;
        } elseif ($recovery !== false) {
            $status = 'recovery';
            unset($state['recovery'][$recovery]);
            $state['recovery'] = array_values($state['recovery']);
        } else {
            $status = 'wrong';
            $state['failed'] = (int)($state['failed'] ?? 0) + 1;
            if ($state['failed'] >= max(1, $max_attempts)) {
                $status = 'locked';
                $state['locked_until'] = $now + $lockout_time;
            }
        }
        if ($status === 'ok' || $status === 'recovery') {
            $state['failed'] = 0;
            $state['locked_until'] = 0;
        }
        $user['two_factor'] = $state;
        return $user;
    });

    // Ließ sich der Versuch nicht festhalten, zählt er nicht: ein Code, der
    // nicht als benutzt gespeichert ist, gälte sonst noch einmal.
    return $written ? $status : 'error';
}

// ─── Gemerkte Geräte ────────────────────────────────────────────────────────

/** Merkt ein Gerät. Rückgabe: der Wert für das Cookie, gespeichert wird nur der Hash. */
function cms_two_factor_remember_device(string $user_id, ?int $now = null): ?string {
    $now     = $now ?? time();
    $pair    = cms_generate_user_token();
    $enabled = false;
    $ok = cms_modify_user($user_id, static function (array $user) use ($pair, $now, &$enabled): ?array {
        if (!cms_two_factor_enabled($user)) {
            return null;
        }
        $enabled   = true;
        $devices   = cms_two_factor_devices($user, $now);
        $devices[] = ['hash' => $pair['hash'], 'expires_at' => $now + CMS_DEVICE_LIFETIME];
        $user['two_factor']['devices'] = array_slice($devices, -CMS_DEVICE_LIMIT);
        return $user;
    });
    return $ok && $enabled ? $pair['token'] : null;
}

/** @return list<array{hash: string, expires_at: int}> Geräte, deren Frist noch läuft */
function cms_two_factor_devices(array $user, ?int $now = null): array {
    $now = $now ?? time();
    return array_values(array_filter(
        (array)($user['two_factor']['devices'] ?? []),
        static fn($device): bool => is_array($device) && (int)($device['expires_at'] ?? 0) > $now
    ));
}

function cms_two_factor_device_known(array $user, string $token, ?int $now = null): bool {
    if ($token === '') {
        return false;
    }
    $hash = hash('sha256', $token);
    foreach (cms_two_factor_devices($user, $now) as $device) {
        if (hash_equals((string)($device['hash'] ?? ''), $hash)) {
            return true;
        }
    }
    return false;
}
