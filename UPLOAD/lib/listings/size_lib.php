<?php
declare(strict_types=1);

/*
 * Standard worldwide sizes for clothing, footwear and gender-affirming gear, offered
 * as dropdowns instead of blank boxes. Sizes are stored as plain labels such as
 * "UK 14", "EU 42" or "US W 8.5", so matching ("Might fit me", saved searches) works on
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

/** The catalogue: type => [group label => [size labels]]. */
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
            'Bra (UK)'                    => bra_sizes('UK ', range(28, 46, 2), ['AA', 'A', 'B', 'C', 'D', 'DD', 'E', 'F', 'FF', 'G', 'GG', 'H']),
            'Bra (EU)'                    => bra_sizes('EU ', range(60, 105, 5), ['AA', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H']),
            'Breast forms (cup)'          => ['Cup AA', 'Cup A', 'Cup B', 'Cup C', 'Cup D', 'Cup DD', 'Cup E', 'Cup F', 'Cup G', 'Cup H'],
        ],
    ];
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

/** A multi-select of standard sizes plus an "Other sizes" box, for one profile field. */
/**
 * The size buttons on Account → Sizes: every standard size as a button to press on or off
 * (tick boxes underneath, so it works by keyboard and without JavaScript), grouped by sizing
 * system, plus a box for other sizes. Groups with a size chosen start open.
 */
function size_profile_picker(string $name, string $stored, array $types, string $label): string
{
    [$standard, $other] = split_size_profile($stored);
    $html = '<fieldset class="size-buttons size-profile"><legend>' . e($label) . '</legend>'
        . '<p class="hint">Press every size that fits you. Press again to take it off.</p>';
    foreach (size_catalogue() as $type => $groups) {
        if ($types && !in_array($type, $types, true)) {
            continue;
        }
        foreach ($groups as $groupLabel => $sizes) {
            $chosen = count(array_intersect($sizes, $standard));
            $html .= '<details class="size-group"' . ($chosen ? ' open' : '') . '><summary>' . e($groupLabel)
                . ($chosen ? ' <span class="size-count">(' . $chosen . ' chosen)</span>' : '') . '</summary>'
                . '<div class="size-chips" role="group" aria-label="' . e($groupLabel) . '">';
            foreach ($sizes as $size) {
                $html .= '<label class="size-chip"><input type="checkbox" name="' . e($name) . '[]" value="' . e($size) . '"'
                    . (in_array($size, $standard, true) ? ' checked' : '') . '><span>' . e($size) . '</span></label>';
            }
            $html .= '</div></details>';
        }
    }
    return $html
        . '<label for="' . e($name) . '_other">Other ' . e(strtolower($label)) . ' <span class="hint">optional, separated by commas</span></label>'
        . '<input id="' . e($name) . '_other" name="' . e($name) . '_other" maxlength="200" value="' . e(implode(', ', $other)) . '">'
        . '</fieldset>';
}

/** Reads a profile size field back into the saved "UK 14, M" form (standard sizes first). */
function submitted_size_profile(array $in, string $name): string
{
    $picked = is_array($in[$name] ?? null) ? $in[$name] : [];
    $terms = array_values(array_filter(array_map('strval', $picked), 'is_standard_size'));
    foreach (preg_split('/[,;\r\n]+/u', input($in, $name . '_other', 200)) ?: [] as $term) {
        $term = trim($term);
        if ($term !== '' && mb_strlen($term) <= 60) {
            $terms[] = $term;
        }
    }
    return mb_substr(implode(', ', array_unique($terms)), 0, 255);
}
