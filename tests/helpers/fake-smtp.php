<?php
declare(strict_types=1);

/**
 * Kleiner SMTP-Server für tests/admin.php. Nimmt jede Anmeldung und jede Mail
 * an und hängt sie als JSON-Zeile {"to": [...], "data": "..."} an eine Datei an.
 * Er verschickt nichts.
 *
 * Aufruf: php tests/helpers/fake-smtp.php <port> <ausgabedatei>
 */
[, $port, $out] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:' . (int)$port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, $errstr . "\n");
    exit(1);
}
while (true) {
    $client = @stream_socket_accept($server, 600);
    if ($client === false) {
        exit(0);
    }
    stream_set_timeout($client, 10);
    $reply = static fn(string $line): int|false => fwrite($client, $line . "\r\n");
    $to    = [];
    $auth  = 0; // Zeilen, die nach AUTH LOGIN noch kommen: Benutzername, Passwort
    $reply('220 test');
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $verb = strtoupper(substr($line, 0, 4));
        if ($auth > 0) {
            $reply(--$auth > 0 ? '334 UGFzc3dvcmQ6' : '235 ok');
        } elseif ($verb === 'EHLO') {
            $reply('250-test');
            $reply('250 AUTH LOGIN');
        } elseif ($verb === 'AUTH') {
            $auth = 2;
            $reply('334 VXNlcm5hbWU6');
        } elseif ($verb === 'RCPT') {
            $to[] = preg_match('/<([^>]+)>/', $line, $m) ? $m[1] : '';
            $reply('250 ok');
        } elseif ($verb === 'DATA') {
            $reply('354 los');
            $data = '';
            while (($part = fgets($client)) !== false && rtrim($part, "\r\n") !== '.') {
                $data .= $part;
            }
            file_put_contents($out, json_encode(['to' => $to, 'data' => $data], JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND);
            $to = [];
            $reply('250 ok');
        } elseif ($verb === 'QUIT') {
            $reply('221 bye');
            break;
        } else {
            $reply('250 ok');
        }
    }
    fclose($client);
}
