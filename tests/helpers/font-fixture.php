<?php
/**
 * Baut kleine TTF-Dateien mit genau den Tabellen, die lib/fonts.php und
 * lib/font-zip.php lesen. Zum Darstellen taugen sie nicht.
 *
 * Liegt in einem Unterordner, damit die Testläufe über tests/*.php die Datei
 * nicht für ein Testskript halten.
 *
 * @param array{0: int, 1: int}|null $axis Bereich der Achse "wght" bei variablen Schriften
 */
function font_fixture(string $family, int $weight, bool $italic = false, ?array $axis = null): string {
    $text   = mb_convert_encoding($family, 'UTF-16BE', 'UTF-8');
    $tables = [
        'OS/2' => pack('nnn', 4, 0, $weight) . str_repeat("\0", 56) . pack('n', $italic ? 1 : 0),
        'cmap' => str_repeat("\0", 4),
        'head' => str_repeat("\0", 54),
        'name' => pack('nnn', 0, 1, 18) . pack('nnnnnn', 3, 1, 0x409, 1, strlen($text), 0) . $text,
    ];
    if ($axis !== null) {
        $tables['fvar'] = pack('nnnnnnnn', 1, 0, 16, 2, 1, 20, 0, 0)
            . 'wght' . pack('NNNnn', $axis[0] << 16, $weight << 16, $axis[1] << 16, 0, 256);
    }
    $offset    = 12 + 16 * count($tables);
    $directory = '';
    $body      = '';
    foreach ($tables as $tag => $content) {
        $directory .= $tag . pack('NNN', 0, $offset + strlen($body), strlen($content));
        $body      .= $content . str_repeat("\0", (4 - strlen($content) % 4) % 4);
    }
    return "\x00\x01\x00\x00" . pack('nnnn', count($tables), 0, 0, 0) . $directory . $body;
}
