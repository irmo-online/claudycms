<?php
declare(strict_types=1);

/**
 * QR-Code als SVG, ohne Bibliothek und ohne fremden Dienst.
 *
 * Gebraucht wird er für die Einrichtung der Zwei-Faktor-Anmeldung. Der Inhalt
 * ist dort ein Geheimnis und darf den eigenen Server nicht verlassen.
 *
 * Umgesetzt ist der nötige Teil von ISO/IEC 18004: Byte-Modus, Fehlerkorrektur
 * M, Versionen 1 bis 20 (bis 666 Zeichen).
 *
 *   - cms_qr_svg()      fertiges <svg>
 *   - cms_qr_matrix()   Module als zweidimensionale Liste, true ist dunkel
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/** Je Version: [Fehlerkorrektur-Codewörter pro Block, Anzahl Blöcke] für Stufe M. */
const CMS_QR_BLOCKS = [
    1 => [10, 1], [16, 1], [26, 1], [18, 2], [24, 2], [16, 4], [18, 4], [22, 4], [22, 5], [26, 5],
    [30, 5], [22, 8], [22, 9], [24, 9], [24, 10], [28, 10], [28, 11], [26, 13], [26, 14], [26, 16],
];

/** Anzahl der Codewörter (Daten und Fehlerkorrektur), die in eine Version passen. */
function cms_qr_codeword_count(int $version): int {
    $bits = (16 * $version + 128) * $version + 64;
    if ($version >= 2) {
        $align = intdiv($version, 7) + 2;
        $bits -= (25 * $align - 10) * $align - 55;
        if ($version >= 7) {
            $bits -= 36;
        }
    }
    return intdiv($bits, 8);
}

/** Multiplikation in GF(2^8) mit dem Polynom 0x11D. */
function cms_qr_gf_multiply(int $x, int $y): int {
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = ($z << 1) ^ (($z >> 7) * 0x11d);
        $z ^= (($y >> $i) & 1) * $x;
    }
    return $z;
}

/**
 * Reed-Solomon-Fehlerkorrektur für einen Datenblock.
 *
 * @param list<int> $data
 * @return list<int>
 */
function cms_qr_error_correction(array $data, int $degree): array {
    $divisor = array_fill(0, $degree, 0);
    $divisor[$degree - 1] = 1;
    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        for ($j = 0; $j < $degree; $j++) {
            $divisor[$j] = cms_qr_gf_multiply($divisor[$j], $root);
            if ($j + 1 < $degree) {
                $divisor[$j] ^= $divisor[$j + 1];
            }
        }
        $root = cms_qr_gf_multiply($root, 2);
    }

    $result = array_fill(0, $degree, 0);
    foreach ($data as $byte) {
        $factor   = $byte ^ array_shift($result);
        $result[] = 0;
        foreach ($divisor as $i => $coefficient) {
            $result[$i] ^= cms_qr_gf_multiply($coefficient, $factor);
        }
    }
    return $result;
}

/**
 * Text in Codewörter, auf Blöcke verteilt und verschränkt.
 *
 * @return list<int>
 */
function cms_qr_codewords(string $text, int $version): array {
    [$ecc_length, $block_count] = CMS_QR_BLOCKS[$version];
    $total    = cms_qr_codeword_count($version);
    $capacity = $total - $ecc_length * $block_count;

    // Modus "Byte" (0100), Länge, Daten, Abschluss, dann auffüllen.
    $bits = '0100' . str_pad(decbin(strlen($text)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    foreach (str_split($text) as $char) {
        $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    }
    $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    $data = array_map('bindec', str_split($bits, 8));
    for ($pad = 0xec; count($data) < $capacity; $pad ^= 0xec ^ 0x11) {
        $data[] = $pad;
    }

    // Geht die Teilung nicht auf, sind die hinteren Blöcke ein Byte länger.
    $short_blocks = $block_count - $total % $block_count;
    $short_length = intdiv($total, $block_count) - $ecc_length;
    $blocks = $ecc = [];
    $offset = 0;
    for ($i = 0; $i < $block_count; $i++) {
        $length   = $short_length + ($i < $short_blocks ? 0 : 1);
        $blocks[] = array_slice($data, $offset, $length);
        $ecc[]    = cms_qr_error_correction($blocks[$i], $ecc_length);
        $offset  += $length;
    }

    $result = [];
    for ($i = 0; $i <= $short_length; $i++) {
        foreach ($blocks as $block) {
            if (isset($block[$i])) {
                $result[] = $block[$i];
            }
        }
    }
    for ($i = 0; $i < $ecc_length; $i++) {
        foreach ($ecc as $block) {
            $result[] = $block[$i];
        }
    }
    return $result;
}

/** @return list<int> Mittelpunkte der Ausrichtungsmuster auf beiden Achsen */
function cms_qr_alignment_positions(int $version): array {
    if ($version === 1) {
        return [];
    }
    $count  = intdiv($version, 7) + 2;
    $step   = intdiv($version * 8 + $count * 3 + 5, $count * 4 - 4) * 2;
    $result = [];
    for ($pos = $version * 4 + 10; count($result) < $count - 1; $pos -= $step) {
        array_unshift($result, $pos);
    }
    array_unshift($result, 6);
    return $result;
}

/** Ob die Maske $mask das Modul in Spalte $x, Zeile $y umkehrt. */
function cms_qr_mask(int $mask, int $x, int $y): bool {
    return match ($mask) {
        0 => ($x + $y) % 2 === 0,
        1 => $y % 2 === 0,
        2 => $x % 3 === 0,
        3 => ($x + $y) % 3 === 0,
        4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
        5 => $x * $y % 2 + $x * $y % 3 === 0,
        6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
        7 => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
    };
}

/** Trägt die Formatangabe (Stufe M und Maske) doppelt ein. @param array<int, array<int, bool>> $grid */
function cms_qr_draw_format(array &$grid, int $mask): void {
    $size      = count($grid);
    $remainder = $mask; // Stufe M hat die Kennung 00, übrig bleibt die Maske
    for ($i = 0; $i < 10; $i++) {
        $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
    }
    $bits = (($mask << 10) | $remainder) ^ 0x5412;
    $bit  = static fn(int $i): bool => (($bits >> $i) & 1) === 1;

    for ($i = 0; $i <= 5; $i++) {
        $grid[$i][8] = $bit($i);
    }
    $grid[7][8] = $bit(6);
    $grid[8][8] = $bit(7);
    $grid[8][7] = $bit(8);
    for ($i = 9; $i < 15; $i++) {
        $grid[8][14 - $i] = $bit($i);
    }
    for ($i = 0; $i < 8; $i++) {
        $grid[8][$size - 1 - $i] = $bit($i);
    }
    for ($i = 8; $i < 15; $i++) {
        $grid[$size - 15 + $i][8] = $bit($i);
    }
    $grid[$size - 8][8] = true;
}

/**
 * Bewertet die Lesbarkeit, kleiner ist besser: lange gleichfarbige Reihen,
 * 2×2-Blöcke, Folgen wie in den Suchmustern und ein ungleiches Verhältnis von
 * hell und dunkel kosten Punkte.
 *
 * @param array<int, array<int, bool>> $grid
 */
function cms_qr_penalty(array $grid): int {
    $size  = count($grid);
    $lines = [];
    $dark  = 0;
    for ($i = 0; $i < $size; $i++) {
        $row = $column = '';
        for ($j = 0; $j < $size; $j++) {
            $row    .= $grid[$i][$j] ? '1' : '0';
            $column .= $grid[$j][$i] ? '1' : '0';
        }
        $dark   += substr_count($row, '1');
        $lines[] = $row;
        $lines[] = $column;
    }

    $penalty = 0;
    foreach ($lines as $line) {
        preg_match_all('/0{5,}|1{5,}/', $line, $runs);
        foreach ($runs[0] as $run) {
            $penalty += strlen($run) - 2;
        }
        // Lookahead, damit überlappende Treffer zählen.
        $penalty += 40 * preg_match_all('/(?=10111010000|00001011101)/', $line);
    }
    for ($y = 0; $y < $size - 1; $y++) {
        for ($x = 0; $x < $size - 1; $x++) {
            $color = $grid[$y][$x];
            if ($color === $grid[$y][$x + 1] && $color === $grid[$y + 1][$x] && $color === $grid[$y + 1][$x + 1]) {
                $penalty += 3;
            }
        }
    }
    return $penalty + 10 * (int)floor(abs($dark * 20 - $size * $size * 10) / ($size * $size));
}

/**
 * @return list<list<bool>>|null Zeilen mit Modulen, null wenn der Text zu lang ist
 */
function cms_qr_matrix(string $text): ?array {
    $version = null;
    foreach (CMS_QR_BLOCKS as $candidate => [$ecc_length, $block_count]) {
        $capacity = cms_qr_codeword_count($candidate) - $ecc_length * $block_count;
        if (strlen($text) + ($candidate < 10 ? 2 : 3) <= $capacity) {
            $version = $candidate;
            break;
        }
    }
    if ($version === null || $text === '') {
        return null;
    }

    $size  = $version * 4 + 17;
    $grid  = array_fill(0, $size, array_fill(0, $size, false));
    $fixed = $grid; // Module, die keine Daten tragen und nicht maskiert werden
    $set = static function (int $x, int $y, bool $dark) use (&$grid, &$fixed, $size): void {
        if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
            $grid[$y][$x]  = $dark;
            $fixed[$y][$x] = true;
        }
    };

    // Taktlinien, danach die Suchmuster in drei Ecken samt hellem Rand.
    for ($i = 0; $i < $size; $i++) {
        $set(6, $i, $i % 2 === 0);
        $set($i, 6, $i % 2 === 0);
    }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $distance = max(abs($dx), abs($dy));
                $set($cx + $dx, $cy + $dy, $distance !== 2 && $distance !== 4);
            }
        }
    }
    // Ausrichtungsmuster, außer dort, wo schon ein Suchmuster sitzt.
    $positions = cms_qr_alignment_positions($version);
    $last      = count($positions) - 1;
    foreach ($positions as $i => $cx) {
        foreach ($positions as $j => $cy) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                continue;
            }
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }
    // Platz für die Formatangabe, eingetragen wird sie mit der Maske.
    for ($i = 0; $i < 9; $i++) {
        $set(8, $i, $i === 6 || $grid[$i][8]);
        $set($i, 8, $i === 6 || $grid[8][$i]);
    }
    for ($i = 0; $i < 8; $i++) {
        $set($size - 1 - $i, 8, false);
        $set(8, $size - 1 - $i, false);
    }
    if ($version >= 7) {
        $remainder = $version;
        for ($i = 0; $i < 12; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1f25);
        }
        $bits = ($version << 12) | $remainder;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a    = $size - 11 + $i % 3;
            $b    = intdiv($i, 3);
            $set($a, $b, $dark);
            $set($b, $a, $dark);
        }
    }

    // Daten im Zickzack von rechts unten, je zwei Spalten breit. Die Spalte
    // der senkrechten Taktlinie wird übersprungen.
    $codewords = cms_qr_codewords($text, $version);
    $bit_count = count($codewords) * 8;
    $i = 0;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5;
        }
        for ($vertical = 0; $vertical < $size; $vertical++) {
            for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $y = (($right + 1) & 2) === 0 ? $size - 1 - $vertical : $vertical;
                if (!$fixed[$y][$x] && $i < $bit_count) {
                    $grid[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                    $i++;
                }
            }
        }
    }

    $best = null;
    $best_penalty = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $masked = $grid;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if (!$fixed[$y][$x] && cms_qr_mask($mask, $x, $y)) {
                    $masked[$y][$x] = !$masked[$y][$x];
                }
            }
        }
        cms_qr_draw_format($masked, $mask);
        $penalty = cms_qr_penalty($masked);
        if ($penalty < $best_penalty) {
            $best = $masked;
            $best_penalty = $penalty;
        }
    }
    return $best;
}

/**
 * QR-Code als <svg>, '' wenn der Text zu lang ist. Der weiße Rand von vier
 * Modulen gehört zum Standard, ohne ihn finden manche Kameras den Code nicht.
 * Farben stehen als Attribute im Markup, weil die CSP im Admin keine
 * Inline-Styles erlaubt.
 */
function cms_qr_svg(string $text, string $label): string {
    $matrix = cms_qr_matrix($text);
    if ($matrix === null) {
        return '';
    }
    $path = '';
    foreach ($matrix as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
            }
        }
    }
    $size = count($matrix) + 8;
    return '<svg class="qr-code" viewBox="0 0 ' . $size . ' ' . $size . '" role="img" aria-label="' . e($label) . '"'
        . ' shape-rendering="crispEdges"><rect width="' . $size . '" height="' . $size . '" fill="#fff"/>'
        . '<path d="' . $path . '" fill="#000"/></svg>';
}
