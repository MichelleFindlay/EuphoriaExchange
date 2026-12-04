<?php
declare(strict_types=1);

/*
 * Removes hidden metadata (EXIF, XMP, comments, text chunks: which can include where and
 * when a photo was taken, and on what device) from images that are stored as uploaded
 * rather than re-encoded: GIFs and animated PNG/WebP files, whose frames GD would lose.
 *
 * Each function rebuilds the file from an allowlist of the parts needed to display it,
 * drops anything after the end of the image, and returns null if the file can't be
 * parsed (the upload is then refused rather than kept with its metadata).
 */

function strip_image_metadata(string $bytes, int $imageType): ?string
{
    return match ($imageType) {
        IMAGETYPE_GIF => strip_gif_metadata($bytes),
        IMAGETYPE_PNG => strip_png_metadata($bytes),
        IMAGETYPE_WEBP => strip_webp_metadata($bytes),
        default => null,
    };
}

/** Keeps image data, frame timing and the looping extension; drops comments and other application data (e.g. XMP). */
function strip_gif_metadata(string $b): ?string
{
    $len = strlen($b);
    if ($len < 14 || !in_array(substr($b, 0, 6), ['GIF87a', 'GIF89a'], true)) {
        return null;
    }
    $packed = ord($b[10]);
    $pos = 13 + (($packed & 0x80) ? 3 * (2 << ($packed & 7)) : 0);
    if ($pos > $len) {
        return null;
    }
    $out = substr($b, 0, $pos);

    // Reads data sub-blocks starting at $p; returns the offset just past the terminator, or null.
    $subBlocksEnd = static function (int $p) use ($b, $len): ?int {
        while ($p < $len) {
            $size = ord($b[$p]);
            $p += 1 + $size;
            if ($size === 0) {
                return $p <= $len ? $p : null;
            }
        }
        return null;
    };

    while ($pos < $len) {
        $marker = $b[$pos];
        if ($marker === "\x3B") { // trailer
            return $out . "\x3B";
        }
        if ($marker === "\x2C") { // image descriptor, optional local colour table, LZW data
            if ($pos + 11 > $len) {
                return null;
            }
            $packed = ord($b[$pos + 9]);
            $dataStart = $pos + 10 + (($packed & 0x80) ? 3 * (2 << ($packed & 7)) : 0) + 1; // +1: LZW minimum code size
            $end = $dataStart <= $len ? $subBlocksEnd($dataStart) : null;
            if ($end === null) {
                return null;
            }
            $out .= substr($b, $pos, $end - $pos);
            $pos = $end;
            continue;
        }
        if ($marker === "\x21" && $pos + 2 <= $len) { // extension
            $label = ord($b[$pos + 1]);
            $end = $subBlocksEnd($pos + 2);
            if ($end === null) {
                return null;
            }
            $keep = $label === 0xF9 || $label === 0x01; // graphic control (frame timing), plain text
            if ($label === 0xFF) { // application extension: keep only animation looping
                $id = substr($b, $pos + 3, 11);
                $keep = ord($b[$pos + 2]) === 11 && in_array($id, ['NETSCAPE2.0', 'ANIMEXTS1.0'], true);
            }
            if ($keep) {
                $out .= substr($b, $pos, $end - $pos);
            }
            $pos = $end;
            continue;
        }
        return null;
    }
    return null; // no trailer
}

/** Keeps the chunks needed to show a PNG or APNG; drops eXIf, text, time and unknown chunks. */
function strip_png_metadata(string $b): ?string
{
    static $keep = [
        'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP',
        'mDCv', 'cLLi', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT',
    ];
    $len = strlen($b);
    if ($len < 8 || substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return null;
    }
    $out = substr($b, 0, 8);
    $pos = 8;
    while ($pos + 12 <= $len) {
        $size = unpack('N', substr($b, $pos, 4))[1];
        $type = substr($b, $pos + 4, 4);
        $chunkLength = 12 + $size;
        if ($size > 0x7FFFFFFF || $pos + $chunkLength > $len) {
            return null;
        }
        if (in_array($type, $keep, true)) {
            $out .= substr($b, $pos, $chunkLength);
        }
        $pos += $chunkLength;
        if ($type === 'IEND') {
            return $out;
        }
    }
    return null; // no IEND
}

/** Keeps the chunks needed to show a WebP (still or animated); drops EXIF, XMP and unknown chunks. */
function strip_webp_metadata(string $b): ?string
{
    static $keep = ['VP8X', 'ICCP', 'ANIM', 'ANMF', 'ALPH', 'VP8 ', 'VP8L'];
    $len = strlen($b);
    if ($len < 20 || substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WEBP') {
        return null;
    }
    $riffEnd = 8 + unpack('V', substr($b, 4, 4))[1];
    if ($riffEnd > $len) {
        return null;
    }
    $body = '';
    $pos = 12;
    while ($pos + 8 <= $riffEnd) {
        $type = substr($b, $pos, 4);
        $size = unpack('V', substr($b, $pos + 4, 4))[1];
        $chunkLength = 8 + $size + ($size & 1); // chunks are padded to an even length
        if ($pos + 8 + $size > $riffEnd) {
            return null;
        }
        if (in_array($type, $keep, true)) {
            $chunk = substr($b, $pos, min($chunkLength, $riffEnd - $pos));
            if ($type === 'VP8X' && $size >= 1) {
                $chunk[8] = chr(ord($chunk[8]) & ~0x0C); // clear the "has EXIF" and "has XMP" flags
            }
            if (strlen($chunk) & 1) {
                $chunk .= "\0";
            }
            $body .= $chunk;
        }
        $pos += $chunkLength;
    }
    if ($pos !== $riffEnd && $pos !== $riffEnd + 1) {
        return null;
    }
    if ($body === '') {
        return null;
    }
    return 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
}
