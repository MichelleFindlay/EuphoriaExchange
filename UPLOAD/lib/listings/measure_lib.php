<?php
declare(strict_types=1);

/*
 * Clothing measurements. Sizes vary a lot between brands, so listers can add a garment's own
 * measurements (laid flat: armpit to armpit, waist, inside leg, length), and members can save the
 * same measurements from something that fits them well (Account → Sizes). "Fits me" and the
 * "Your size" tag then also match listings whose measurements are close to theirs, whatever
 * size is on the label.
 *
 * Stored in millimetres: listings.meas_* columns, and users.measurements as JSON
 * ({"chest": 520, "waist": 430}). Typed in centimetres or inches.
 */

/**
 * Each measurement: label, how to measure, the listings column, smallest and largest in mm,
 * and how far apart (mm) a listing's can be from a member's and still "fit" (null: shown, never matched).
 */
const MEASUREMENTS = [
    'chest'      => ['Pit to pit', 'Armpit to armpit, laid flat', 'meas_chest', 200, 1000, 25],
    'waist'      => ['Waist', 'Straight across the waist, laid flat', 'meas_waist', 200, 1000, 25],
    'inside_leg' => ['Inside leg', 'Crotch seam to the hem', 'meas_inside_leg', 300, 1200, 30],
    'length'     => ['Length', 'Top of the shoulder (or the waistband) to the hem', 'meas_length', 150, 2000, null],
];

/** Which measurements make sense for each kind of clothing ("category/subcategory"). */
const MEASUREMENTS_FOR = [
    'clothing/tops'       => ['chest', 'length'],
    'clothing/dresses'    => ['chest', 'waist', 'length'],
    'clothing/trousers'   => ['waist', 'inside_leg', 'length'],
    'clothing/formalwear' => ['chest', 'waist', 'inside_leg', 'length'],
    'clothing/outerwear'  => ['chest', 'length'],
    'clothing/nightwear'  => ['chest', 'waist', 'inside_leg'],
    'clothing/swimwear'   => ['chest', 'waist'],
    'clothing/underwear'  => ['waist'],
    'gear/binders'        => ['chest', 'length'],
    'gear/shapewear'      => ['chest', 'waist'],
];

/** The categories measurements are used in (for "Fits me"). */
const MEASURED_CATEGORIES = ['clothing', 'gear'];

const MM_PER_INCH = 25.4;

/** The measurements that apply to a category and subcategory ([] when none do). */
function measurements_for(string $cat, string $sub): array
{
    return MEASUREMENTS_FOR[$cat . '/' . $sub] ?? [];
}

/**
 * A typed measurement in millimetres, or null if it's blank. "52", "52.5", "52,5", "52cm",
 * "20.5in" or '20"'; $unit ('cm' or 'in') applies when none is typed. False if it can't be read.
 */
function measurement_mm(string $raw, string $unit = 'cm'): int|false|null
{
    $raw = strtolower(trim(str_replace(',', '.', $raw)));
    if ($raw === '') {
        return null;
    }
    if (!preg_match('/^(\d{1,3}(?:\.\d{1,2})?|\.\d{1,2})\s*(cm|in|inch|inches|")?$/', $raw, $m)) {
        return false;
    }
    $typedUnit = $m[2] ?? '';
    $inches = $typedUnit !== '' ? $typedUnit !== 'cm' : $unit === 'in';
    return (int) round((float) $m[1] * ($inches ? MM_PER_INCH : 10));
}

/** "52 cm (20½ in)": both units, rounded to half a centimetre and half an inch. */
function measurement_label(int $mm): string
{
    $cm = round($mm / 5) / 2;
    $inches = round($mm / MM_PER_INCH * 2) / 2;
    $whole = (int) floor($inches);
    return rtrim(rtrim(number_format($cm, 1), '0'), '.') . ' cm ('
        . ($inches - $whole >= 0.5 ? ($whole ? $whole : '') . '½' : (string) $whole) . ' in)';
}

/**
 * Measurements from a form (meas_<key> fields and meas_unit) for the given keys.
 * Returns [key => mm or null, ...] and errors (key => message).
 */
function submitted_measurements(array $in, array $keys): array
{
    $unit = ($in['meas_unit'] ?? '') === 'in' ? 'in' : 'cm';
    $values = [];
    $errors = [];
    foreach ($keys as $key) {
        if (!isset(MEASUREMENTS[$key])) {
            continue;
        }
        [$label, , , $min, $max] = MEASUREMENTS[$key];
        $mm = measurement_mm(is_string($in['meas_' . $key] ?? null) ? $in['meas_' . $key] : '', $unit);
        if ($mm === false) {
            $errors[$key] = $label . ': type a number, such as 52 or 20.5.';
            $mm = null;
        } elseif ($mm !== null && ($mm < $min || $mm > $max)) {
            $errors[$key] = $label . ' should be between ' . measurement_label($min) . ' and ' . measurement_label($max) . '. Measured laid flat?';
            $mm = null;
        }
        $values[$key] = $mm;
    }
    return [$values, $errors];
}

/** A listing's measurements: key => mm, only those it has. */
function listing_measurements(array $listing): array
{
    $out = [];
    foreach (MEASUREMENTS as $key => [, , $column]) {
        if (isset($listing[$column]) && (int) $listing[$column] > 0) {
            $out[$key] = (int) $listing[$column];
        }
    }
    return $out;
}

/** The member's saved measurements: key => mm (only ones used for matching). */
function member_measurements(?array $user): array
{
    $decoded = json_decode((string) ($user['measurements'] ?? ''), true);
    $out = [];
    foreach (is_array($decoded) ? $decoded : [] as $key => $mm) {
        if (isset(MEASUREMENTS[$key]) && MEASUREMENTS[$key][5] !== null && is_int($mm) && $mm >= MEASUREMENTS[$key][3] && $mm <= MEASUREMENTS[$key][4]) {
            $out[$key] = $mm;
        }
    }
    return $out;
}

/** JSON for users.measurements from key => mm (blanks left out). */
function encode_member_measurements(array $values): string
{
    $kept = array_filter($values, static fn ($mm, $key): bool => is_int($mm) && isset(MEASUREMENTS[$key]) && MEASUREMENTS[$key][5] !== null, ARRAY_FILTER_USE_BOTH);
    return $kept ? (string) json_encode($kept) : '';
}

/**
 * True when a listing's measurements are close to the member's: it shares at least one of them,
 * and every one they share is within that measurement's allowance.
 */
function measurements_fit(array $listingMeasurements, array $memberMeasurements): bool
{
    $shared = 0;
    foreach ($memberMeasurements as $key => $mm) {
        if (!isset($listingMeasurements[$key])) {
            continue;
        }
        $shared++;
        if (abs($listingMeasurements[$key] - $mm) > (int) MEASUREMENTS[$key][5]) {
            return false;
        }
    }
    return $shared > 0;
}

/** True when the listing is in a measured category and close to the member's measurements. */
function listing_fits_measurements(array $listing, array $user): bool
{
    $mine = member_measurements($user);
    return $mine && in_array((string) ($listing['category'] ?? ''), MEASURED_CATEGORIES, true)
        && measurements_fit(listing_measurements($listing), $mine);
}

/** The SQL for measurements_fit() on listings l: [sql, params], or ['', []] with none saved. */
function measurement_fit_filter(array $user): array
{
    $mine = member_measurements($user);
    if (!$mine) {
        return ['', []];
    }
    $any = [];
    $within = [];
    $params = MEASURED_CATEGORIES;
    foreach ($mine as $key => $mm) {
        $column = 'l.' . MEASUREMENTS[$key][2]; // from the constant, never the request
        $any[] = "{$column} IS NOT NULL";
        $within[] = "({$column} IS NULL OR {$column} BETWEEN ? AND ?)";
        $allowance = (int) MEASUREMENTS[$key][5];
        array_push($params, max(0, $mm - $allowance), $mm + $allowance);
    }
    return [
        '(l.category IN (' . implode(', ', array_fill(0, count(MEASURED_CATEGORIES), '?')) . ') AND ('
            . implode(' OR ', $any) . ') AND ' . implode(' AND ', $within) . ')',
        $params,
    ];
}

/** The measurements a wanted post can ask for in that category: the ones that are matched (not length). */
function wanted_measurement_keys(string $cat, string $sub): array
{
    return array_values(array_filter(measurements_for($cat, $sub), static fn (string $key): bool => MEASUREMENTS[$key][5] !== null));
}

/** Measurements that wanted posts can ask for, for each "category/subcategory" (for the form's script). */
function wanted_measurements_for(): array
{
    $out = [];
    foreach (MEASUREMENTS_FOR as $catSub => $keys) {
        $keys = array_values(array_filter($keys, static fn (string $key): bool => MEASUREMENTS[$key][5] !== null));
        if ($keys) {
            $out[$catSub] = $keys;
        }
    }
    return $out;
}

/**
 * SQL comparing the measurements on rows $want (a wanted post) and $item (a listing), from the
 * constants only: [shared, within]. shared: they have at least one measurement in common; within:
 * every one they have in common is close enough. Both are true SQL when nothing is measured.
 */
function measurement_pair_sql(string $want, string $item): array
{
    $shared = [];
    $within = [];
    foreach (MEASUREMENTS as [, , $column, , , $allowance]) {
        if ($allowance === null) {
            continue;
        }
        $w = $want . '.' . $column;
        $l = $item . '.' . $column;
        $shared[] = "({$w} IS NOT NULL AND {$l} IS NOT NULL)";
        // BETWEEN, not ABS(): subtracting unsigned columns can go below zero and fail.
        $within[] = "({$w} IS NULL OR {$l} IS NULL OR {$l} BETWEEN {$w} - {$allowance} AND {$w} + {$allowance})";
    }
    return ['(' . implode(' OR ', $shared) . ')', '(' . implode(' AND ', $within) . ')'];
}

/** The measurement boxes for the listing form, or the account's Sizes page. $values: key => mm. */
function measurement_fields(array $keys, array $values, string $unit, string $idPrefix, array $errors = []): string
{
    $html = '<div class="measure-fields">';
    foreach ($keys as $key) {
        [$label, $how] = MEASUREMENTS[$key];
        $mm = $values[$key] ?? null;
        $shown = $mm === null ? '' : rtrim(rtrim(number_format($unit === 'in' ? $mm / MM_PER_INCH : $mm / 10, 1, '.', ''), '0'), '.');
        $id = $idPrefix . '-' . $key;
        $html .= '<div class="measure-field" data-measure="' . e($key) . '">'
            . '<label for="' . e($id) . '">' . e($label) . ' <span class="hint">' . e($how) . '</span></label>'
            . '<input id="' . e($id) . '" name="meas_' . e($key) . '" inputmode="decimal" maxlength="8" value="' . e((string) $shown) . '" autocomplete="off"'
            . (isset($errors[$key]) ? ' aria-invalid="true"' : '') . '>'
            . (isset($errors[$key]) ? '<p class="field-error">' . e($errors[$key]) . '</p>' : '')
            . '</div>';
    }
    return $html . '<div class="measure-unit"><span class="measure-unit-label" id="' . e($idPrefix) . '-unit-label">In</span>'
        . '<label class="radio"><input type="radio" name="meas_unit" value="cm"' . ($unit !== 'in' ? ' checked' : '') . ' aria-describedby="' . e($idPrefix) . '-unit-label"> cm</label>'
        . '<label class="radio"><input type="radio" name="meas_unit" value="in"' . ($unit === 'in' ? ' checked' : '') . ' aria-describedby="' . e($idPrefix) . '-unit-label"> inches</label></div>'
        . '</div>';
}
