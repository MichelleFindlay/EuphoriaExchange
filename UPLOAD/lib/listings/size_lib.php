<?php
declare(strict_types=1);

/*
 * Standard worldwide sizes for clothing, footwear and gender-affirming gear, offered
 * as dropdowns instead of blank boxes. Sizes are stored as plain labels such as
 * "UK 14", "EU 42" or "US W 8.5", so matching ("Fits me", saved searches) works on
 * whole sizes. "Other…" allows anything non-standard (e.g. "Adjustable"), and older
 * free-text sizes stay valid.
 */

const SIZE_OTHER = '__other';

/** Which size lists apply to each listing category (others don't use sizes). */
const CATEGORY_SIZE_TYPES = [
    'clothing'    => ['clothing'],
    'shoes'       => ['footwear'],
    'gear'        => ['gear', 'clothing'],
    'accessories' => ['clothing'],
];

/** Number range as labels: size_range('UK ', 4, 32, 2) => ['UK 4', 'UK 6', ...]. */
function size_range(string $prefix, float $from, float $to, float $step, string $suffix = ''): array
{
    $out = [];
    for ($n = $from; $n <= $to + 0.0001; $n += $step) {
        $num = fmod($n, 1.0) === 0.0 ? (string) (int) $n : rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
        $out[] = $prefix . $num . $suffix;
    }
    return $out;
}

/** Bra sizes: every band with every cup, e.g. "UK 34DD". */
function bra_sizes(string $prefix, array $bands, array $cups): array
{
    $out = [];
    foreach ($bands as $band) {
        foreach ($cups as $cup) {
            $out[] = $prefix . $band . $cup;
        }
    }
    return $out;
}

/**
 * Size lists switched off for now: the site offers UK and US sizes (plus letter sizes and
 * inches). Take a list out of here to offer it again; sizes already saved from these lists
 * are kept as they are (shown as other sizes).
 */
const SIZE_GROUPS_OFF = [
    "Women's EU / France", "Women's Italy", "Women's Australia / NZ", "Women's Japan",
    "Men's EU suits and jackets", 'EU', 'Japan / Mondopoint (cm)', 'Bra (EU)',
];

/** The catalogue: type => [group label => [size labels]], without the lists in SIZE_GROUPS_OFF. */
function size_catalogue(): array
{
    static $cat = null;
    if ($cat !== null) {
        return $cat;
    }
    $cat = [
        'clothing' => [
            'Letter sizes'                => ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL', '6XL', 'One size'],
            "Women's UK"                  => size_range('UK ', 4, 32, 2),
            "Women's US"                  => ['US 00', ...size_range('US ', 0, 30, 2)],
            "Women's EU / France"         => size_range('EU ', 30, 62, 2),
            "Women's Italy"               => size_range('IT ', 36, 64, 2),
            "Women's Australia / NZ"      => size_range('AU ', 4, 32, 2),
            "Women's Japan"               => size_range('JP ', 3, 25, 2),
            "Men's chest (inches)"        => size_range('Chest ', 32, 60, 2, 'in'),
            "Men's EU suits and jackets"  => size_range('EU ', 42, 66, 2, " (men's)"),
            'Waist (inches)'              => size_range('W', 24, 50, 1),
            'Shirt collar (inches)'       => size_range('Collar ', 14, 20, 0.5, 'in'),
        ],
        'footwear' => [
            'UK'                          => size_range('UK ', 1, 15, 0.5),
            'EU'                          => size_range('EU ', 33, 50, 0.5),
            "US women's"                  => size_range('US W ', 4, 15, 0.5),
            "US men's"                    => size_range('US M ', 4, 17, 0.5),
            'Japan / Mondopoint (cm)'     => size_range('JP ', 21, 32, 0.5, 'cm'),
        ],
        'gear' => [
            'Bra (UK)'                    => bra_sizes('UK ', SIZE_BRA_BANDS, SIZE_BRA_CUPS),
            'Bra (EU)'                    => bra_sizes('EU ', range(50, 140, 5), ['AA', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H']),
            'Breast forms (cup)'          => ['Cup AA', 'Cup A', 'Cup B', 'Cup C', 'Cup D', 'Cup DD', 'Cup E', 'Cup F', 'Cup G', 'Cup H'],
        ],
    ];
    foreach ($cat as $type => $groups) {
        $cat[$type] = array_diff_key($groups, array_flip(SIZE_GROUPS_OFF));
    }
    return $cat;
}

/** Every standard size label (for checking submitted values). */
function all_size_labels(): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (size_catalogue() as $groups) {
            foreach ($groups as $labels) {
                foreach ($labels as $label) {
                    $all[$label] = true;
                }
            }
        }
    }
    return $all;
}

function is_standard_size(string $label): bool
{
    return isset(all_size_labels()[$label]);
}

/**
 * <option>s for a size dropdown, grouped by system. $types limits which lists appear
 * (empty = all). Each group carries data-size-type, so the page can show only the lists
 * that fit the chosen category.
 */
function size_options(string $selected, array $types = [], bool $multiple = false, array $selectedMany = []): string
{
    $html = '';
    foreach (size_catalogue() as $type => $groups) {
        if ($types && !in_array($type, $types, true)) {
            continue;
        }
        foreach ($groups as $label => $sizes) {
            $html .= '<optgroup label="' . e($label) . '" data-size-type="' . e($type) . '">';
            foreach ($sizes as $size) {
                $on = $multiple ? in_array($size, $selectedMany, true) : $size === $selected;
                $html .= '<option value="' . e($size) . '"' . ($on ? ' selected' : '') . '>' . e($size) . '</option>';
            }
            $html .= '</optgroup>';
        }
    }
    return $html;
}

/**
 * A single size picker for forms: a dropdown of standard sizes plus "Other…" with a text
 * box. $name is the field name; the text box is "{$name}_other".
 */
function size_picker(string $name, string $value, array $types = [], string $id = ''): string
{
    $id = $id !== '' ? $id : $name;
    $isOther = $value !== '' && !is_standard_size($value);
    return '<div class="size-picker" data-size-picker>'
        . '<select id="' . e($id) . '" name="' . e($name) . '" data-size-select>'
        . '<option value="">Not specified</option>'
        . size_options($isOther ? '' : $value, $types)
        . '<option value="' . SIZE_OTHER . '"' . ($isOther ? ' selected' : '') . '>Other…</option>'
        . '</select>'
        . '<input class="size-other" name="' . e($name) . '_other" maxlength="60" value="' . e($isOther ? $value : '') . '"'
        . ' placeholder="e.g. Adjustable, or a brand size" aria-label="Other size"' . ($isOther ? '' : ' hidden') . '>'
        . '</div>';
}

/** Reads a size picker's submitted value: a standard size, the "Other…" text, or ''. */
function submitted_size(array $in, string $name): string
{
    $v = input($in, $name, 60);
    if ($v === SIZE_OTHER) {
        return input($in, $name . '_other', 60);
    }
    return $v === '' || is_standard_size($v) ? $v : input($in, $name, 60);
}

/**
 * The SQL and parameter for "listing size is exactly this size" (as a whole size, so
 * "UK 1" doesn't match "UK 14", but does match "UK 1 (wide fit)"). Returns [sql, param].
 */
function size_filter_clause(string $size, string $column = 'l.size'): array
{
    $quoted = preg_quote($size, '/');
    return [$column . ' REGEXP ?', '(^|[^[:alnum:].])' . $quoted . '([^[:alnum:].]|$)'];
}

/* ---------- Saved sizes on a member's profile (several per field) ---------- */

/** Splits a saved "UK 14, M, Adjustable" string into [standard sizes, other sizes]. */
function split_size_profile(string $stored): array
{
    $standard = $other = [];
    foreach (preg_split('/[,;\r\n]+/u', $stored) ?: [] as $term) {
        $term = trim($term);
        if ($term === '') {
            continue;
        }
        if (is_standard_size($term)) {
            $standard[] = $term;
        } else {
            $other[] = $term;
        }
    }
    return [$standard, $other];
}

/**
 * Account → Sizes as a tile per kind of clothing, per field: [icon, name, [size list => row heading]].
 * A tile opens its sizes. Sizes saved from lists not here are kept, under "Anything else".
 */
const SIZE_PROFILE_ITEMS = [
    'size_clothing' => [
        ['dress', 'Dresses & skirts', ["Women's UK" => 'UK dress size']],
        ['top', 'Tops & hoodies', ['Letter sizes' => 'Letter size']],
        ['jacket', 'Jackets & suits', ["Men's chest (inches)" => 'Chest, inches']],
        ['trousers', 'Trousers & jeans', ['Waist (inches)' => 'Waist, inches']],
        ['shirt', 'Shirts', ['Shirt collar (inches)' => 'Collar, inches']],
        ['us', 'US sizes', ["Women's US" => "Women's US"]],
    ],
    'size_shoes' => [
        ['shoe', 'Shoes', ['UK' => 'UK shoe size']],
        ['us', 'US shoe sizes', ["US women's" => "US women's", "US men's" => "US men's"]],
    ],
    'size_gear' => [
        ['bra', 'Bras', ['Bra (UK)' => '']],
        ['form', 'Breast forms', ['Breast forms (cup)' => 'Cup']],
        ['binder', 'Binders, gaffs & shapewear', ['Letter sizes' => 'Letter size', "Women's UK" => 'UK dress size']],
    ],
];

/** Line icons for the tiles, on a 24×24 grid. */
const SIZE_ITEM_ICONS = [
    'dress'    => 'M9 3h6M9 3l1 4-4 14h12l-4-14 1-4',
    'top'      => 'M8 4 4 7l2 4 2-1v10h8V10l2 1 2-4-4-3a4 4 0 0 1-8 0z',
    'jacket'   => 'M8 4 4 7v13h5V9l3 4 3-4v11h5V7l-4-3-4 5z',
    'trousers' => 'M6 3h12l1 18h-5l-2-11-2 11H5zM6 7h12',
    'shirt'    => 'M8 4l4 4 4-4M8 4 4 7v13h16V7l-4-3M12 8v12',
    'us'       => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18',
    'shoe'     => 'M3 16v-5l4-1 3 3 9 2a2 2 0 0 1 2 2v1H3zM3 19h18',
    'bra'      => 'M3 9c0 5 3 7 5.5 7S12 13 12 11c0 2 1 5 3.5 5S21 14 21 9M3 9l3-5M21 9l-3-5',
    'form'     => 'M4 16a8 8 0 0 1 16 0zM12 13h.01',
    'binder'   => 'M6 5h12v14H6zM6 9h12M6 15h12',
    'other'    => 'M4 20h4L19 9l-4-4L4 16zM14 6l4 4',
];

/** UK bra bands, every size from 24 to 60 (EU 50 to 140). */
const SIZE_BRA_BANDS = [24, 26, 28, 30, 32, 34, 36, 38, 40, 42, 44, 46, 48, 50, 52, 54, 56, 58, 60];
const SIZE_BRA_CUPS = ['AA', 'A', 'B', 'C', 'D', 'DD', 'E', 'F', 'FF', 'G', 'GG', 'H'];

/** UK bra sizes in a saved list, as [bands, cups]: "UK 34DD" gives 34 and DD. */
function size_profile_bra_parts(array $standard): array
{
    $bands = $cups = [];
    foreach ($standard as $size) {
        if (preg_match('/^UK (\d\d)([A-H]{1,2})$/', $size, $m) && in_array((int) $m[1], SIZE_BRA_BANDS, true) && in_array($m[2], SIZE_BRA_CUPS, true)) {
            $bands[(int) $m[1]] = true;
            $cups[$m[2]] = true;
        }
    }
    return [array_keys($bands), array_keys($cups)];
}

/**
 * The size picker on Account → Sizes: a "Chosen" line, then a tile for each kind of clothing
 * (an icon, its name and what's chosen in it) that opens its size buttons, just the numbers.
 * Bras are a band row and a cup row. Tiles are <details>, so it all works without JavaScript;
 * tick boxes underneath, so it works by keyboard and screen reader.
 */
function size_profile_picker(string $name, string $stored, array $types, string $label): string
{
    [$standard, $other] = split_size_profile($stored);
    $lists = [];
    foreach (size_catalogue() as $type => $groups) {
        if (!$types || in_array($type, $types, true)) {
            $lists += $groups;
        }
    }
    // Sizes set automatically from the UK sizes chosen (US, letter size, breast-form cup): shown
    // ticked and locked, as they're matched anyway. Equivalent => the UK size it comes from.
    $auto = [];
    foreach ($standard as $size) {
        foreach (array_slice(size_equivalents($size, $types), 1) as $equivalent) {
            $auto[$equivalent] ??= $size;
        }
    }
    $chips = static function (string $field, array $values, array $chosen, bool $cups = false) use ($auto, $types): string {
        $out = '';
        foreach ($values as $value) {
            $value = (string) $value;
            $text = (string) preg_replace(['/^(UK|Cup|US [WM]|US|Chest|Collar) /', '/^W(\d+)$/'], ['', '$1'], $value);
            // What pressing this sets automatically, for the page's script.
            $equiv = $cups ? (is_standard_size('Cup ' . $value) ? ['Cup ' . $value] : []) : array_slice(size_equivalents($value, $types), 1);
            $from = $auto[$value] ?? null;
            $out .= '<label class="size-chip' . ($from !== null ? ' is-auto' : '') . '"' . ($from !== null ? ' title="Set from ' . e($from) . '"' : '') . '>'
                . '<input type="checkbox" name="' . e($field) . '[]" value="' . e($value) . '"'
                . ($from !== null ? ' checked disabled' . (in_array($value, $chosen, true) ? ' data-was="1"' : '') : (in_array($value, $chosen, true) ? ' checked' : ''))
                . ($equiv ? ' data-equiv="' . e(implode('|', $equiv)) . '"' : '')
                . '><span>' . e($text) . '</span>'
                // Chosen by the member as well: kept saved, so it stays if the UK size comes off.
                . ($from !== null && in_array($value, $chosen, true) ? '<input type="hidden" name="' . e($field) . '[]" value="' . e($value) . '" data-kept>' : '')
                . '</label>';
        }
        return $out;
    };
    $row = static function (string $heading, string $chipsHtml, string $hint = ''): string {
        return '<div class="size-row" role="group" aria-label="' . e($heading) . '">'
            . ($heading !== '' ? '<span class="size-row-label">' . e($heading) . ($hint !== '' ? ' <span class="hint">' . e($hint) . '</span>' : '') . '</span>' : '')
            . '<div class="size-chips">' . $chipsHtml . '</div></div>';
    };
    $shown = [];
    $tiles = '';
    foreach (SIZE_PROFILE_ITEMS[$name] ?? [] as [$icon, $itemName, $itemLists]) {
        $body = '';
        $inItem = [];
        foreach ($itemLists as $list => $heading) {
            if ($list === 'Bra (UK)' && isset($lists[$list])) {
                // 120 band-and-cup buttons, as two short rows: every band and cup chosen go together.
                [$bands, $cups] = size_profile_bra_parts($standard);
                $body .= $row('Band (UK)', $chips($name . '_band', SIZE_BRA_BANDS, array_map('strval', $bands)))
                    . $row('Cup (UK)', $chips($name . '_cup', SIZE_BRA_CUPS, $cups, true), 'each band goes with each cup');
                $inItem = array_merge($inItem, array_values(array_intersect($lists[$list], $standard)));
                $shown = array_merge($shown, $lists[$list]);
            } elseif (isset($lists[$list])) {
                $body .= $row($heading, $chips($name, $lists[$list], $standard));
                $inItem = array_merge($inItem, array_values(array_intersect($lists[$list], array_merge($standard, array_keys($auto)))));
                $shown = array_merge($shown, $lists[$list]);
            }
        }
        if ($body === '') {
            continue;
        }
        $body = size_measure_guide($icon) . $body;
        if ($icon === 'us') {
            $body = '<p class="hint">Set for you from your UK sizes (marked “auto”). Press others here only if a size chart has let you down.</p>' . $body;
        }
        $tiles .= '<details class="size-item' . ($inItem ? ' has-chosen' : '') . '" data-size-item><summary>'
            . '<span class="size-item-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" focusable="false"><path d="' . SIZE_ITEM_ICONS[$icon] . '"/></svg></span>'
            . '<span class="size-item-name">' . e($itemName) . '</span>'
            . '<span class="size-item-chosen" data-size-item-chosen>' . e(implode(', ', array_unique($inItem))) . '</span>'
            . '</summary><div class="size-item-body">' . $body . '</div></details>';
    }
    // Saved sizes from lists that aren't offered here stay, in "Anything else".
    foreach ($standard as $size) {
        if (!in_array($size, $shown, true)) {
            $other[] = $size;
            $standard = array_values(array_diff($standard, [$size]));
        }
    }
    // The last tile: any other size, typed (a brand's own size, "Adjustable"…).
    $otherText = implode(', ', $other);
    $tiles .= '<details class="size-item size-item-other' . ($other ? ' has-chosen' : '') . '" data-size-item><summary>'
        . '<span class="size-item-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" focusable="false"><path d="' . SIZE_ITEM_ICONS['other'] . '"/></svg></span>'
        . '<span class="size-item-name">Anything else</span>'
        . '<span class="size-item-chosen" data-size-item-chosen>' . e($otherText) . '</span>'
        . '</summary><div class="size-item-body">'
        . '<label class="size-other-label" for="' . e($name) . '_other">Other sizes <span class="hint">separated by commas, e.g. Adjustable, or a brand\'s own size</span></label>'
        . '<input id="' . e($name) . '_other" name="' . e($name) . '_other" maxlength="200" value="' . e($otherText) . '">'
        . '</div></details>';
    $chosen = array_merge($standard, $other);
    return '<fieldset class="size-buttons size-profile" data-size-profile><legend>' . e($label) . '</legend>'
        . '<p class="size-chosen" aria-live="polite" data-size-chosen>' . ($chosen ? 'Chosen: ' . e(implode(', ', $chosen)) : 'None chosen yet.') . '</p>'
        . '<div class="size-items">' . $tiles . '</div>'
        . '</fieldset>';
}

/** Reads a profile size field back into the saved "UK 14, M" form (standard sizes first). */
function submitted_size_profile(array $in, string $name): string
{
    $picked = is_array($in[$name] ?? null) ? $in[$name] : [];
    $terms = array_values(array_filter(array_map('strval', $picked), 'is_standard_size'));
    // Bras: every band chosen with every cup chosen ("34" and "DD" make UK 34DD).
    $bands = is_array($in[$name . '_band'] ?? null) ? $in[$name . '_band'] : [];
    $cups = is_array($in[$name . '_cup'] ?? null) ? $in[$name . '_cup'] : [];
    foreach ($bands as $band) {
        foreach ($cups as $cup) {
            $bra = 'UK ' . (int) $band . (string) $cup;
            if (in_array((int) $band, SIZE_BRA_BANDS, true) && in_array((string) $cup, SIZE_BRA_CUPS, true) && is_standard_size($bra)) {
                $terms[] = $bra;
            }
        }
    }
    foreach (preg_split('/[,;\r\n]+/u', input($in, $name . '_other', 200)) ?: [] as $term) {
        $term = trim($term);
        if ($term !== '' && mb_strlen($term) <= 60) {
            $terms[] = $term;
        }
    }
    return mb_substr(implode(', ', array_unique($terms)), 0, 255);
}

/* ---------- UK sizes, matched in every other system ---------- */

/*
 * Members choose their UK sizes on Account → Sizes, and "Fits me" and the "Your size" tag
 * also match the same size in the other systems offered (US for now, see SIZE_GROUPS_OFF;
 * conversions to lists that are switched off are skipped). Conversions are the usual chart equivalents, so they're a good guide, not exact:
 * brands differ. What's saved is only what the member chose.
 */

/** Women's UK dress size => the letter size it usually is. */
const SIZE_UK_LETTERS = [
    4 => 'XXS', 6 => 'XS', 8 => 'S', 10 => 'S', 12 => 'M', 14 => 'M', 16 => 'L', 18 => 'L',
    20 => 'XL', 22 => 'XL', 24 => 'XXL', 26 => 'XXL', 28 => '3XL', 30 => '4XL', 32 => '5XL',
];

/** UK bra cup => EU cup (from DD the letters part ways). */
const SIZE_BRA_CUPS_UK_EU = [
    'AA' => 'AA', 'A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D', 'DD' => 'E',
    'E' => 'F', 'F' => 'G', 'FF' => 'H', 'G' => 'I', 'GG' => 'J', 'H' => 'K',
];

/** A size number as it's written in labels: 7, 7.5. */
function size_number(float $n): string
{
    return fmod($n, 1.0) === 0.0 ? (string) (int) $n : rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
}

/** Rounds to the nearest half size. */
function size_half(float $n): float
{
    return round($n * 2) / 2;
}

/**
 * The same size in every system, for one saved size: the size itself, then its usual
 * equivalents (only ones in the size lists). $types are the size lists that apply
 * (clothing, footwear, gear), because "UK 8" is a dress size or a shoe size.
 */
function size_equivalents(string $size, array $types): array
{
    $out = [$size];
    $add = static function (string $label) use (&$out): void {
        if (is_standard_size($label) && !in_array($label, $out, true)) {
            $out[] = $label;
        }
    };
    if (in_array('clothing', $types, true)) {
        if (preg_match('/^UK (\d+)$/', $size, $m) && (int) $m[1] % 2 === 0 && (int) $m[1] >= 4 && (int) $m[1] <= 32) {
            $n = (int) $m[1];
            $add('US ' . ($n - 4));
            $add('EU ' . ($n + 28));
            $add('IT ' . ($n + 32));
            $add('AU ' . $n);
            $add('JP ' . ($n + 1));
            if (isset(SIZE_UK_LETTERS[$n])) {
                $add(SIZE_UK_LETTERS[$n]);
            }
        } elseif (preg_match('/^Chest (\d+)in$/', $size, $m)) {
            $add('EU ' . ((int) $m[1] + 10) . " (men's)");
        }
    }
    if (in_array('footwear', $types, true) && preg_match('/^UK (\d+(?:\.5)?)$/', $size, $m)) {
        $uk = (float) $m[1];
        $add('EU ' . size_number(size_half($uk * 4 / 3 + 31 + 1 / 3)));
        $add('US W ' . size_number($uk + 2));
        $add('US M ' . size_number($uk + 1));
        $add('JP ' . size_number(size_half($uk * 0.85 + 19.75)) . 'cm');
    }
    if (in_array('gear', $types, true) && preg_match('/^UK (\d\d)([A-H]{1,2})$/', $size, $m) && isset(SIZE_BRA_CUPS_UK_EU[$m[2]])) {
        $band = (int) $m[1];
        $add('EU ' . (60 + intdiv($band - 28, 2) * 5) . SIZE_BRA_CUPS_UK_EU[$m[2]]);
        $add('Cup ' . $m[2]);
    }
    return $out;
}

/* ---------- How to measure (in each tile's pop-up on Account → Sizes) ---------- */

/** Bra cups by how many inches the bust is over the band: 0 = AA, 1 = A … */
const SIZE_BRA_CUP_BY_INCHES = ['AA', 'A', 'B', 'C', 'D', 'DD', 'E', 'F', 'FF', 'G', 'GG', 'H'];

/** A women's UK dress size's usual bust, waist and hips, in inches (about 2in a size). */
function size_dress_measurements(int $uk): array
{
    return ['bust' => $uk + 24, 'waist' => $uk + 17, 'hips' => $uk + 27];
}

/** "34in (86cm)". */
function size_inches_text(float $inches): string
{
    return size_number($inches) . 'in (' . (int) round($inches * 2.54) . 'cm)';
}

/** The usual foot length, in cm, for a UK shoe size (the same chart as the Japanese sizes). */
function size_foot_cm(float $uk): float
{
    return size_half($uk * 0.85 + 19.75);
}

/** The UK shoe size for a foot length in cm, to the nearest half size (1 to 15), or null if it's outside that. */
function size_shoe_for_foot(float $cm): ?float
{
    $uk = size_half(($cm - 19.75) / 0.85);
    return $uk >= 1 && $uk <= 15 ? $uk : null;
}

/**
 * The UK bra size for an underbust and bust measurement in inches: the band is the underbust
 * rounded to the nearest even number (24 to 60); each inch the bust is over that is a cup size.
 * [band, cup], or null if it's outside the sizes offered.
 */
function size_bra_for(float $underbust, float $bust): ?array
{
    $band = (int) (round($underbust / 2) * 2);
    $over = (int) round($bust - $band);
    if (!in_array($band, SIZE_BRA_BANDS, true) || $over > count(SIZE_BRA_CUP_BY_INCHES) - 1) {
        return null;
    }
    return [$band, SIZE_BRA_CUP_BY_INCHES[max(0, $over)]];
}

/** A small table for a guide. */
function size_measure_table(string $caption, array $head, array $rows): string
{
    $html = '<div class="size-measure-table"><table><caption>' . e($caption) . '</caption><thead><tr>';
    foreach ($head as $h) {
        $html .= '<th scope="col">' . e($h) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach (array_values($row) as $i => $cell) {
            $html .= $i === 0 ? '<th scope="row">' . e((string) $cell) . '</th>' : '<td>' . e((string) $cell) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/**
 * The "How to measure" guide for a tile (by its icon name), or ''. In a tile it's folded, with
 * the calculators; $inTile false gives just the guide, for the page's own "How to measure".
 */
function size_measure_guide(string $item, bool $inTile = true): string
{
    $tape = 'Use a soft tape measure, kept level and snug but not tight, over thin clothing or none.';
    $p = static fn (string $text): string => '<p>' . e($text) . '</p>';
    switch ($item) {
        case 'dress':
            $rows = [];
            foreach (range(4, 32, 2) as $uk) {
                $m = size_dress_measurements($uk);
                $rows[] = ['UK ' . $uk, size_inches_text($m['bust']), size_inches_text($m['waist']), size_inches_text($m['hips'])];
            }
            $body = $p($tape) . $p('Measure your bust (around the fullest part), your waist (the narrowest part, usually just above your belly button) and your hips (around the fullest part of your bottom). Choose the size closest to your measurements. If they fall across two sizes, go by the biggest, or choose both.')
                . size_measure_table('Usual UK dress sizes', ['Size', 'Bust', 'Waist', 'Hips'], $rows);
            break;
        case 'top':
            $rows = [];
            foreach (SIZE_UK_LETTERS as $uk => $letter) {
                $bust = size_dress_measurements($uk)['bust'];
                $rows[$letter] = isset($rows[$letter]) ? [$letter, $rows[$letter][1] . '–' . size_number($bust) . 'in'] : [$letter, size_number($bust)];
            }
            foreach ($rows as $letter => $row) {
                $rows[$letter][1] = str_contains((string) $row[1], 'in') ? $row[1] : $row[1] . 'in';
            }
            $body = $p($tape) . $p('Letter sizes go by your bust or chest: measure around the fullest part, under your arms. Brands vary, so if you\'re between two, choose both.')
                . size_measure_table('Usual letter sizes', ['Size', 'Bust or chest'], array_values($rows));
            break;
        case 'jacket':
            $body = $p($tape) . $p('Measure around the fullest part of your chest, under your arms, with your arms relaxed by your sides. Your jacket size is that number in inches; if it\'s an odd number, choose the even size above (a 39in chest is a 40).');
            break;
        case 'trousers':
            $body = $p($tape) . $p('Measure around your waist where your trousers usually sit, with a finger\'s room under the tape. Your waist size is that number in inches, rounded up.');
            break;
        case 'shirt':
            $body = $p($tape) . $p('Measure around the base of your neck, where a shirt collar sits, with a finger\'s room under the tape. Your collar size is that number in inches, rounded up to the next half inch.');
            break;
        case 'shoe':
            $rows = [];
            foreach (range(2, 14) as $uk) {
                $rows[] = ['UK ' . $uk, size_number(size_foot_cm($uk)) . 'cm'];
            }
            $body = $p('Stand on a sheet of paper with your heel against a wall, and mark the tip of your longest toe. Measure from the wall to the mark in centimetres. Do both feet, late in the day when feet are biggest, and use the longer one.')
                . (!$inTile ? $p('The Shoes tile has a calculator: type your foot length and it finds your size.') : '<div class="size-calc" data-shoe-calc hidden><label>Your foot length, in cm <input type="number" inputmode="decimal" min="15" max="35" step="0.1" data-calc-foot></label>'
                . '<p class="size-calc-result" aria-live="polite" data-calc-result></p></div>')
                . size_measure_table('Usual foot length for each UK size (halfway between is a half size)', ['Size', 'Foot length'], $rows);
            break;
        case 'bra':
            $cups = [];
            foreach (SIZE_BRA_CUP_BY_INCHES as $inches => $cup) {
                $cups[] = $inches . 'in: ' . $cup;
            }
            $body = $p('Band: breathe out and measure snugly around your ribcage, just under your bust, in inches. Round to the nearest even number: that\'s your band (31in is a 32).')
                . $p('Cup: measure loosely around the fullest part of your bust, standing up straight. Take your band away from it: each inch is one cup size. ' . implode(', ', $cups) . '.')
                . (!$inTile ? $p('The Bras tile has a calculator: type your two measurements, in inches or cm, and it works out your size.') : '<div class="size-calc" data-bra-calc hidden>'
                . '<label>Under your bust <input type="number" inputmode="decimal" min="20" max="160" step="0.5" data-calc-under></label>'
                . '<label>Fullest part <input type="number" inputmode="decimal" min="20" max="180" step="0.5" data-calc-bust></label>'
                . '<label>In <select data-calc-unit><option value="in">inches</option><option value="cm">cm</option></select></label>'
                . '<p class="size-calc-result" aria-live="polite" data-calc-result></p></div>')
                . $p('Fit varies between brands and styles, and many people find their size with a fitting. Choose more than one band or cup if you wear them.');
            break;
        case 'form':
            $body = $p('Breast forms are sized by cup. Choose your bra cup (see Bras), or the cup you\'d like to wear.');
            break;
        case 'binder':
            $body = $p($tape) . $p('Binders go by your chest, measured around the fullest part; gaffs and shapewear by your waist and hips. Each brand has its own chart, so check theirs. The dress sizes are a rough match.')
                . '<p class="size-measure-safety">' . e('Never size down to bind tighter: a binder that\'s too small can hurt your ribs and your breathing. Take it off if it hurts, and don\'t wear one for more than about 8 hours.') . '</p>';
            break;
        default:
            return '';
    }
    return $inTile ? '<details class="size-measure"><summary>How to measure</summary>' . $body . '</details>' : $body;
}

/**
 * The Sizes page's own "How to measure": a button (a link to Help without JavaScript) and a
 * pop-up with a button for each kind of clothing that shows how to measure for it.
 */
function size_measure_guide_all(): string
{
    $items = [];
    foreach (SIZE_PROFILE_ITEMS as $fieldItems) {
        foreach ($fieldItems as [$icon, $name]) {
            if (!isset($items[$icon]) && size_measure_guide($icon, false) !== '') {
                $items[$icon] = $name;
            }
        }
    }
    $icon = static fn (string $key): string => '<svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" focusable="false"><path d="' . SIZE_ITEM_ICONS[$key] . '"/></svg>';
    $tabs = $panels = '';
    $first = true;
    foreach ($items as $key => $name) {
        $tabs .= '<button type="button" class="measure-tab" role="tab" id="measure-tab-' . e($key) . '" aria-controls="measure-' . e($key) . '" aria-selected="' . ($first ? 'true' : 'false') . '"'
            . ($first ? '' : ' tabindex="-1"') . ' data-measure-tab>' . $icon($key) . '<span>' . e($name) . '</span></button>';
        $panels .= '<section class="measure-panel size-measure" role="tabpanel" id="measure-' . e($key) . '" aria-labelledby="measure-tab-' . e($key) . '"' . ($first ? '' : ' hidden') . '>'
            . '<h4>' . e($name) . '</h4>' . size_measure_guide($key, false) . '</section>';
        $first = false;
    }
    return '<a class="button ghost measure-open" href="help#measuring-for-your-sizes" data-measure-open>'
        . '<svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" focusable="false"><path d="M3 8h18v8H3zM7 8v3M11 8v4M15 8v3M19 8v4"/></svg>How to measure</a>'
        . '<dialog class="size-dialog measure-dialog" aria-labelledby="measure-title" data-measure-dialog>'
        . '<div class="size-dialog-head"><h3 class="size-dialog-title" id="measure-title">How to measure</h3>'
        . '<button type="button" class="size-dialog-close" aria-label="Close" data-measure-close>&times;</button></div>'
        . '<p class="size-dialog-chosen">Choose what you\'re measuring for. Use a soft tape measure; your measurements aren\'t saved anywhere.</p>'
        . '<div class="measure-tabs" role="tablist" aria-label="What you\'re measuring for">' . $tabs . '</div>'
        . '<div class="size-dialog-body">' . $panels . '</div>'
        . '<div class="size-dialog-foot"><button type="button" class="button" data-measure-close>Done</button></div>'
        . '</dialog>';
}
