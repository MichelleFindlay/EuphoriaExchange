<?php
declare(strict_types=1);

/*
 * Place-name suggestions for area boxes, from database/places.tsv: UK cities, towns, villages
 * and suburbs from GeoNames (CC BY 4.0), built by tools/build-places.php. The file is kept on the
 * site and searched here (place-search.php), so what people type never goes to another service.
 * The same data rounds a listing's area down to its town (place_round_to_town()), so listers can
 * show "Gloucester" rather than their neighbourhood.
 */

const PLACE_SEARCH_LIMIT = 8;       // suggestions per search
const PLACE_QUERY_MIN = 2;          // characters before searching

function places_file(): string
{
    return dirname(__DIR__, 2) . '/database/places.tsv';
}

/** The text compared: lower case, single spaces. */
function place_search_key(string $text): string
{
    return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
}

/**
 * Places whose name starts with what was typed, biggest first, then (to fill up) places with a
 * later word starting with it, so "tyne" finds "Newcastle upon Tyne". Matches the name as written
 * and without accents ("Ynys Mon" finds "Ynys Môn").
 */
function place_search(string $query, int $limit = PLACE_SEARCH_LIMIT): array
{
    $q = place_search_key($query);
    if (mb_strlen($q) < PLACE_QUERY_MIN || !is_file(places_file())) {
        return [];
    }
    $handle = @fopen(places_file(), 'rb');
    if (!$handle) {
        return [];
    }
    $starts = $words = [];
    // The file is biggest first, so the first matches found are the likeliest places.
    while (count($starts) < $limit && ($line = fgets($handle)) !== false) {
        if ($line[0] === '#') {
            continue;
        }
        $col = explode("\t", rtrim($line, "\r\n"));
        if (count($col) < 2) {
            continue;
        }
        $name = $col[0];
        $lowerName = mb_strtolower($name);
        if (str_starts_with($lowerName, $q) || str_starts_with($col[1], $q)) {
            $starts[] = $name;
        } elseif (count($words) < $limit
            && (str_contains(' ' . strtr($lowerName, '-', ' '), ' ' . $q) || str_contains(' ' . strtr($col[1], '-', ' '), ' ' . $q))) {
            $words[] = $name;
        }
    }
    fclose($handle);
    return array_slice([...$starts, ...$words], 0, $limit);
}

/* ---------- Rounding a listing's area to its town (Area privacy) ---------- */

/** A town: a place (not part of one) with at least this many people. Must match tools/build-places.php. */
const PLACE_TOWN_MIN_POPULATION = 5000;
/** A bigger town takes in a place when it has at least this many times its people. */
const PLACE_ABSORB_RATIO = 3;

function towns_file(): string
{
    return dirname(__DIR__, 2) . '/database/towns.tsv';
}

/** Every town: [[name, population, latitude, longitude], ...]. */
function place_towns(): array
{
    static $towns = null;
    if ($towns !== null) {
        return $towns;
    }
    $towns = [];
    foreach (is_file(towns_file()) ? (file(towns_file(), FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        $col = explode("\t", $line);
        if ($line !== '' && $line[0] !== '#' && count($col) >= 4) {
            $towns[] = [$col[0], (int) $col[1], (float) $col[2], (float) $col[3]];
        }
    }
    return $towns;
}

/** Distance between two points in kilometres. */
function place_distance_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 6371 * 2 * asin(min(1, sqrt($a)));
}

/** How far a town's pull reaches: 5 km, plus more for bigger places (about 35 km for London). */
function place_catchment_km(int $population): float
{
    return 5 + sqrt($population) / 100;
}

/** "Gloucester city centre" -> "gloucester": leaves out words that aren't part of a place's name. */
function place_clean_part(string $part): string
{
    $part = (string) preg_replace(
        '/\b(?:city|town)\s+cent(?:re|er)\b|\bcent(?:re|er)\b|\bcentral\b|\bnear\b|\barea\b|\boutskirts\b|\b(?:north|south|east|west)(?:ern)?\b|\bnr\.?(?=\s|$)|\bthe\b/u',
        ' ',
        place_search_key($part)
    );
    return trim(place_search_key($part), ' .-');
}

/** Looks up several place names at once: [cleaned name => [name, population, code, lat, lng, places with this name]]. */
function place_lookup(array $names): array
{
    $wanted = array_fill_keys(array_filter($names, static fn (string $n): bool => $n !== ''), true);
    $found = [];
    if (!$wanted || !is_file(places_file()) || !($handle = @fopen(places_file(), 'rb'))) {
        return [];
    }
    while (count($found) < count($wanted) && ($line = fgets($handle)) !== false) {
        if ($line[0] === '#') {
            continue;
        }
        $col = explode("\t", rtrim($line, "\r\n"));
        if (count($col) < 7) {
            continue;
        }
        foreach ([mb_strtolower($col[0]), $col[1]] as $id) {
            if (isset($wanted[$id]) && !isset($found[$id])) {
                $found[$id] = [$col[0], (int) $col[2], $col[3], (float) $col[4], (float) $col[5], (int) $col[6]];
            }
        }
    }
    fclose($handle);
    return $found;
}

/**
 * Rounds an area to its town for showing on a listing: "Kingsholm, Gloucester" and "Kingsholm"
 * become "Gloucester"; a village becomes "near Stroud"; a neighbourhood of a city ("Didsbury")
 * becomes the city. Returns null when it can't tell (an unknown name, or one shared by several
 * places, like "Clifton"), so the member can add their town instead of the site guessing.
 */
function place_round_to_town(string $area): ?string
{
    // Each part as typed ("North Shields"), and without words like "centre" or "near" in case that
    // finds it instead ("Gloucester city centre").
    $typed = [];
    foreach (explode(',', $area) as $raw) {
        $asTyped = trim(place_search_key($raw), ' .-');
        if ($asTyped !== '') {
            $typed[] = [$asTyped, place_clean_part($raw)];
        }
    }
    if (!$typed) {
        return null;
    }
    $lookedUp = place_lookup(array_merge(...$typed));
    $found = [];
    $parts = [];
    foreach ($typed as $i => [$asTyped, $cleaned]) {
        $parts[] = $i;
        if (isset($lookedUp[$asTyped])) {
            $found[$i] = $lookedUp[$asTyped];
        } elseif ($cleaned !== '' && isset($lookedUp[$cleaned])) {
            $found[$i] = $lookedUp[$cleaned];
        }
    }
    $isTown = static fn (array $p): bool => $p[2] !== 'PPLX' && $p[1] >= PLACE_TOWN_MIN_POPULATION;

    // A town named in the area (the biggest, if several) ...
    $place = null;
    foreach ($parts as $part) {
        if (isset($found[$part]) && $isTown($found[$part]) && ($place === null || $found[$part][1] > $place[1])) {
            $place = $found[$part];
        }
    }
    $ownName = $place[0] ?? null;
    // ... or else a neighbourhood or village, as long as only one place has that name (the last part first).
    if ($place === null) {
        foreach (array_reverse($parts) as $part) {
            if (isset($found[$part]) && $found[$part][5] === 1) {
                $place = $found[$part];
                break;
            }
        }
    }
    if ($place === null) {
        return null;
    }
    [, $population, , $lat, $lng] = $place;
    $ownPopulation = $ownName !== null ? $population : 0;

    // A much bigger town whose pull reaches it takes it in (the biggest such town).
    $best = null;
    foreach (place_towns() as $town) {
        if ($town[1] >= PLACE_ABSORB_RATIO * max($ownPopulation, 1)
            && place_distance_km($lat, $lng, $town[2], $town[3]) <= place_catchment_km($town[1])
            && ($best === null || $town[1] > $best[1])) {
            $best = $town;
        }
    }
    if ($best !== null) {
        return $best[0];
    }
    if ($ownName !== null) {
        return $ownName;
    }
    // A village outside every town's pull: "near" whichever town draws it most (bigger and closer).
    $near = null;
    $nearScore = -1.0;
    foreach (place_towns() as $town) {
        $d = max(1.0, place_distance_km($lat, $lng, $town[2], $town[3]));
        if (($score = $town[1] / ($d * $d)) > $nearScore) {
            [$near, $nearScore] = [$town[0], $score];
        }
    }
    return $near !== null ? 'near ' . $near : null;
}
