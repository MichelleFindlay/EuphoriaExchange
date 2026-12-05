<?php
declare(strict_types=1);

/*
 * A small QR code generator (byte mode, error correction level M, versions 1-9,
 * up to 180 bytes), used to show the authenticator app setup code as an SVG.
 *
 * Written for this project from the QR Code specification (ISO/IEC 18004), and
 * checked against the published Reed-Solomon example, the format/version
 * information tables, and a separate QR reader (format bits, mask, version bits,
 * every block's checksums, decoded text).
 */

const QR_BLOCKS_M = [ // version => [EC codewords per block, [[blocks, data codewords], ...]]
    1 => [10, [[1, 16]]], 2 => [16, [[1, 28]]], 3 => [26, [[1, 44]]],
    4 => [18, [[2, 32]]], 5 => [24, [[2, 43]]], 6 => [16, [[4, 27]]],
    7 => [18, [[4, 31]]], 8 => [22, [[2, 38], [2, 39]]], 9 => [22, [[3, 36], [2, 37]]],
];
const QR_ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
    6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46]];

/** GF(256) exp/log tables for Reed-Solomon (polynomial 0x11D). */
function qr_gf(): array
{
    static $t = null;
    if ($t === null) {
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        $t = [$exp, $log];
    }
    return $t;
}

function qr_gmul(int $a, int $b): int
{
    if ($a === 0 || $b === 0) {
        return 0;
    }
    [$exp, $log] = qr_gf();
    return $exp[$log[$a] + $log[$b]];
}

/** Reed-Solomon error correction codewords for one block. */
function qr_rs(array $data, int $n): array
{
    [$exp] = qr_gf();
    $g = [1];
    for ($i = 0; $i < $n; $i++) {
        $ng = array_fill(0, count($g) + 1, 0);
        foreach ($g as $j => $c) {
            $ng[$j] ^= $c;
            $ng[$j + 1] ^= qr_gmul($c, $exp[$i]);
        }
        $g = $ng;
    }
    $r = array_merge($data, array_fill(0, $n, 0));
    $len = count($data);
    for ($i = 0; $i < $len; $i++) {
        $c = $r[$i];
        if ($c !== 0) {
            for ($j = 1, $gl = count($g); $j < $gl; $j++) {
                $r[$i + $j] ^= qr_gmul($g[$j], $c);
            }
        }
    }
    return array_slice($r, $len);
}

/** Returns [version, final interleaved codewords]. */
function qr_codewords(string $text): array
{
    $data = array_values(unpack('C*', $text) ?: []);
    $version = 0;
    $cap = 0;
    for ($v = 1; $v <= 9; $v++) {
        $cap = 0;
        foreach (QR_BLOCKS_M[$v][1] as [$nb, $nd]) {
            $cap += $nb * $nd;
        }
        if (4 + 8 + 8 * count($data) <= $cap * 8) {
            $version = $v;
            break;
        }
    }
    if ($version === 0) {
        throw new RuntimeException('Text too long for this QR generator.');
    }

    $bits = [];
    $put = function (int $val, int $n) use (&$bits): void {
        for ($i = $n - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    };
    $put(4, 4);               // byte mode
    $put(count($data), 8);    // length (8 bits for versions 1-9)
    foreach ($data as $b) {
        $put($b, 8);
    }
    $put(0, min(4, $cap * 8 - count($bits))); // terminator
    while (count($bits) % 8 !== 0) {
        $bits[] = 0;
    }
    $cw = [];
    for ($i = 0, $n = count($bits); $i < $n; $i += 8) {
        $byte = 0;
        for ($j = 0; $j < 8; $j++) {
            $byte = ($byte << 1) | $bits[$i + $j];
        }
        $cw[] = $byte;
    }
    for ($k = 0; count($cw) < $cap; $k++) {
        $cw[] = $k % 2 === 0 ? 0xEC : 0x11;
    }

    [$ec, $groups] = QR_BLOCKS_M[$version];
    $blocks = [];
    $pos = 0;
    foreach ($groups as [$nb, $nd]) {
        for ($b = 0; $b < $nb; $b++) {
            $d = array_slice($cw, $pos, $nd);
            $pos += $nd;
            $blocks[] = [$d, qr_rs($d, $ec)];
        }
    }
    $out = [];
    $maxData = max(array_map(fn ($b) => count($b[0]), $blocks));
    for ($i = 0; $i < $maxData; $i++) {
        foreach ($blocks as [$d]) {
            if ($i < count($d)) {
                $out[] = $d[$i];
            }
        }
    }
    for ($i = 0; $i < $ec; $i++) {
        foreach ($blocks as [, $e]) {
            $out[] = $e[$i];
        }
    }
    return [$version, $out];
}

/*
 * The matrix is built with plain functions taking the arrays by reference. (An earlier version
 * used closures that captured the arrays by reference; PHP 8.4 could hang on that, see the
 * smoke test, while 8.1 was fine.)
 */

/** Sets one module and marks it as a function pattern (finder, timing, format...). */
function qr_set_function(array &$m, array &$fn, int $x, int $y, bool|int $dark): void
{
    $m[$y][$x] = $dark ? 1 : 0;
    $fn[$y][$x] = true;
}

/** Draws the format information (error correction level M and the mask). */
function qr_draw_format(array &$m, array &$fn, int $size, int $mask): void
{
    $data = (0 << 3) | $mask; // level M = 00
    $r = $data;
    for ($i = 0; $i < 10; $i++) {
        $r = ($r << 1) ^ (($r >> 9) * 0x537);
    }
    $bits = (($data << 10) | $r) ^ 0x5412;
    for ($i = 0; $i < 6; $i++) {
        qr_set_function($m, $fn, 8, $i, ($bits >> $i) & 1);
    }
    qr_set_function($m, $fn, 8, 7, ($bits >> 6) & 1);
    qr_set_function($m, $fn, 8, 8, ($bits >> 7) & 1);
    qr_set_function($m, $fn, 7, 8, ($bits >> 8) & 1);
    for ($i = 9; $i < 15; $i++) {
        qr_set_function($m, $fn, 14 - $i, 8, ($bits >> $i) & 1);
    }
    for ($i = 0; $i < 8; $i++) {
        qr_set_function($m, $fn, $size - 1 - $i, 8, ($bits >> $i) & 1);
    }
    for ($i = 8; $i < 15; $i++) {
        qr_set_function($m, $fn, 8, $size - 15 + $i, ($bits >> $i) & 1);
    }
    qr_set_function($m, $fn, 8, $size - 8, 1); // dark module
}

/** True where mask pattern $mask flips a module. */
function qr_mask_bit(int $mask, int $x, int $y): bool
{
    return match ($mask) {
        0 => ($x + $y) % 2 === 0,
        1 => $y % 2 === 0,
        2 => $x % 3 === 0,
        3 => ($x + $y) % 3 === 0,
        4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
        5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
        6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
        default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
    };
}

/** Flips the data modules for a mask (applying it twice undoes it). */
function qr_apply_mask(array &$m, array $fn, int $size, int $mask): void
{
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            if (!$fn[$y][$x] && qr_mask_bit($mask, $x, $y)) {
                $m[$y][$x] ^= 1;
            }
        }
    }
}

/** The specification's penalty score for a finished matrix (lower is easier to scan). */
function qr_penalty(array $m, int $size): int
{
    $p = 0;
    for ($pass = 0; $pass < 2; $pass++) { // runs of 5+ in rows, then columns
        for ($a = 0; $a < $size; $a++) {
            $run = 1;
            for ($k = 1; $k < $size; $k++) {
                $cur = $pass === 0 ? $m[$a][$k] : $m[$k][$a];
                $prev = $pass === 0 ? $m[$a][$k - 1] : $m[$k - 1][$a];
                if ($cur === $prev) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $p += $run - 2;
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $p += $run - 2;
            }
        }
    }
    for ($y = 0; $y < $size - 1; $y++) { // 2x2 blocks
        for ($x = 0; $x < $size - 1; $x++) {
            $c = $m[$y][$x];
            if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                $p += 3;
            }
        }
    }
    $dark = 0;
    foreach ($m as $row) {
        $dark += array_sum($row);
    }
    $p += intdiv(abs($dark * 20 - $size * $size * 10), $size * $size) * 10; // balance
    return $p;
}

/** Returns the module matrix: $m[y][x] = 1 for dark. */
function qr_matrix(string $text): array
{
    [$v, $cw] = qr_codewords($text);
    $size = 17 + 4 * $v;
    $m = array_fill(0, $size, array_fill(0, $size, 0));
    $fn = array_fill(0, $size, array_fill(0, $size, false));

    for ($i = 0; $i < $size; $i++) { // timing patterns
        qr_set_function($m, $fn, 6, $i, $i % 2 === 0);
        qr_set_function($m, $fn, $i, 6, $i % 2 === 0);
    }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as $centre) { // finders + separators
        $cx = $centre[0];
        $cy = $centre[1];
        // Counters start at 0 (offsets worked out inside): PHP 8.4's JIT never finished a loop
        // counting up from -4 here (seen in the smoke test), while 8.1 and 8.4 without JIT did.
        for ($row = 0; $row < 9; $row++) {
            for ($col = 0; $col < 9; $col++) {
                $dx = $col - 4;
                $dy = $row - 4;
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                    $d = max(abs($dx), abs($dy));
                    qr_set_function($m, $fn, $x, $y, $d !== 2 && $d !== 4);
                }
            }
        }
    }
    $al = QR_ALIGN[$v];
    $na = count($al);
    for ($i = 0; $i < $na; $i++) { // alignment patterns (not over the finders)
        for ($j = 0; $j < $na; $j++) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) {
                continue;
            }
            for ($row = 0; $row < 5; $row++) { // from 0 too, as above
                for ($col = 0; $col < 5; $col++) {
                    $dx = $col - 2;
                    $dy = $row - 2;
                    qr_set_function($m, $fn, $al[$i] + $dx, $al[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }
    qr_draw_format($m, $fn, $size, 0); // reserves the format areas before the data goes in

    if ($v >= 7) { // version information
        $r = $v;
        for ($i = 0; $i < 12; $i++) {
            $r = ($r << 1) ^ (($r >> 11) * 0x1F25);
        }
        $bits = ($v << 12) | $r;
        for ($i = 0; $i < 18; $i++) {
            $bt = ($bits >> $i) & 1;
            $a = $size - 11 + $i % 3;
            $c = intdiv($i, 3);
            qr_set_function($m, $fn, $a, $c, $bt);
            qr_set_function($m, $fn, $c, $a, $bt);
        }
    }

    // Data, in the zig-zag order (two columns at a time, skipping the vertical timing column).
    $i = 0;
    $total = count($cw) * 8;
    $right = $size - 1;
    while ($right >= 1) {
        if ($right === 6) {
            $right = 5;
        }
        $upward = (($right + 1) & 2) === 0;
        for ($vert = 0; $vert < $size; $vert++) {
            $y = $upward ? $size - 1 - $vert : $vert;
            for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                if (!$fn[$y][$x] && $i < $total) {
                    $m[$y][$x] = ($cw[$i >> 3] >> (7 - ($i & 7))) & 1;
                    $i++;
                }
            }
        }
        $right -= 2;
    }

    $best = null;
    $bestMask = 0;
    for ($mask = 0; $mask < 8; $mask++) {
        qr_apply_mask($m, $fn, $size, $mask);
        qr_draw_format($m, $fn, $size, $mask);
        $pen = qr_penalty($m, $size);
        if ($best === null || $pen < $best) {
            $best = $pen;
            $bestMask = $mask;
        }
        qr_apply_mask($m, $fn, $size, $mask); // undo
    }
    qr_apply_mask($m, $fn, $size, $bestMask);
    qr_draw_format($m, $fn, $size, $bestMask);
    return $m;
}

/** The QR code as an inline SVG (always black on white, with the required quiet zone). */
function qr_svg(string $text, int $pixels = 220, string $label = 'QR code'): string
{
    $m = qr_matrix($text);
    $n = count($m);
    $q = 4;
    $path = '';
    foreach ($m as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $path .= 'M' . ($x + $q) . ' ' . ($y + $q) . 'h1v1h-1z';
            }
        }
    }
    $box = $n + 2 * $q;
    return '<svg class="qr" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $box . ' ' . $box . '" width="' . $pixels
        . '" height="' . $pixels . '" shape-rendering="crispEdges" role="img" aria-label="' . e($label) . '">'
        . '<rect width="100%" height="100%" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
}
