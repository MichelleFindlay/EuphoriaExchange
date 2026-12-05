<?php
declare(strict_types=1);

/*
 * Builds database/places.tsv (place names the area boxes suggest as people type, with where each
 * is) and database/towns.tsv (towns and cities, used to round a listing's area to its town), see
 * lib/core/places_lib.php, from a GeoNames country download.
 *
 *   1. Download https://download.geonames.org/export/dump/GB.zip (or another country's file)
 *   2. php tools/build-places.php GB.zip
 *
 * Options:
 *   --country=GB          only places in this country (useful with the worldwide cities files)
 *   --min-population=0    leave out smaller places (many villages and suburbs have no figure, so 0 keeps them)
 *   --out=database/places.tsv       (towns.tsv is written next to it)
 *
 * GeoNames data is licensed CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/); the
 * README's Credits section credits it. The file needs no database and doesn't load the site.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** GeoNames feature codes kept: cities, towns, villages, suburbs and localities (not historical or abandoned places). */
const PLACE_FEATURE_CODES = ['PPL', 'PPLA', 'PPLA2', 'PPLA3', 'PPLA4', 'PPLC', 'PPLG', 'PPLL', 'PPLS', 'PPLX'];
/** A town, for rounding areas: a place (not part of one, PPLX) with at least this many people. Must match places_lib.php. */
const BUILD_TOWN_MIN_POPULATION = 5000;

$args = array_slice($argv, 1);
$options = ['country' => 'GB', 'min-population' => '0', 'out' => dirname(__DIR__) . '/database/places.tsv'];
$source = '';
foreach ($args as $arg) {
    if (preg_match('/^--(country|min-population|out)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif ($source === '' && !str_starts_with($arg, '--')) {
        $source = $arg;
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(1);
    }
}
if ($source === '' || !is_file($source)) {
    fwrite(STDERR, "Usage: php tools/build-places.php GB.zip|GB.txt [--country=GB] [--min-population=0] [--out=database/places.tsv]\n");
    exit(1);
}
$country = strtoupper($options['country']);
$minPopulation = max(0, (int) $options['min-population']);

// A .zip from GeoNames holds one .txt file named after the country (plus a readme).
$handle = null;
if (str_ends_with(strtolower($source), '.zip')) {
    if (!class_exists('ZipArchive')) {
        fwrite(STDERR, "PHP's zip extension isn't available: unzip the file and pass the .txt instead.\n");
        exit(1);
    }
    $zip = new ZipArchive();
    if ($zip->open($source) !== true) {
        fwrite(STDERR, "Couldn't open {$source}.\n");
        exit(1);
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (str_ends_with($name, '.txt') && !str_contains(strtolower($name), 'readme')) {
            $handle = $zip->getStream($name);
            $sourceName = $name;
            break;
        }
    }
} else {
    $handle = fopen($source, 'rb');
    $sourceName = basename($source);
}
if (!$handle) {
    fwrite(STDERR, "Couldn't read the place names from {$source}.\n");
    exit(1);
}

/** The text searched: lower case, single spaces. */
function place_build_key(string $text): string
{
    return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
}

// GeoNames columns: 0 id, 1 name, 2 ascii name, 3 alternate names, 4 lat, 5 lng, 6 feature class,
// 7 feature code, 8 country, 9 cc2, 10-13 admin codes, 14 population, ...
$places = []; // lower-case name => [name, key, population, feature code, latitude, longitude, places with this name]
$towns = [];  // every town, including ones sharing a name: [name, population, latitude, longitude]
$rows = 0;
while (($line = fgets($handle)) !== false) {
    $rows++;
    $col = explode("\t", rtrim($line, "\r\n"));
    if (count($col) < 15 || $col[6] !== 'P' || !in_array($col[7], PLACE_FEATURE_CODES, true) || $col[8] !== $country) {
        continue;
    }
    $name = trim($col[1]);
    $population = (int) $col[14];
    if ($name === '' || mb_strlen($name) > 100 || $population < $minPopulation) {
        continue;
    }
    $id = mb_strtolower($name);
    $lat = round((float) $col[4], 4);
    $lng = round((float) $col[5], 4);
    $sameName = ($places[$id][6] ?? 0) + 1;
    // The same name in several places (there are many Newports): one suggestion, ranked by the
    // biggest, remembering how many there are (so rounding an area knows when a name is ambiguous).
    if (!isset($places[$id]) || $population > $places[$id][2]) {
        $places[$id] = [$name, place_build_key(trim($col[2]) !== '' ? $col[2] : $name), $population, $col[7], $lat, $lng, $sameName];
    } else {
        $places[$id][6] = $sameName;
    }
    if ($col[7] !== 'PPLX' && $population >= BUILD_TOWN_MIN_POPULATION) {
        $towns[] = [$name, $population, $lat, $lng];
    }
}
fclose($handle);

// Biggest first, so a search can stop at the first few matches and still show the likeliest places.
usort($places, static fn (array $a, array $b): int => [$b[2], $a[0]] <=> [$a[2], $b[0]]);

$out = "# Place names from GeoNames (geonames.org), licensed CC BY 4.0. Built by tools/build-places.php from {$sourceName}"
    . " ({$country}" . ($minPopulation ? ", population {$minPopulation}+" : '') . ") on " . gmdate('Y-m-d') . ".\n"
    . "# name<TAB>search text<TAB>population<TAB>GeoNames feature code<TAB>latitude<TAB>longitude<TAB>places with this name, biggest first\n";
foreach ($places as $place) {
    $out .= implode("\t", $place) . "\n";
}
usort($towns, static fn (array $a, array $b): int => [$b[1], $a[0], $a[2]] <=> [$a[1], $b[0], $b[2]]);
$townsOut = "# Towns and cities from GeoNames (geonames.org), licensed CC BY 4.0: places of " . BUILD_TOWN_MIN_POPULATION . "+ people."
    . " Built by tools/build-places.php from {$sourceName} on " . gmdate('Y-m-d') . ".\n"
    . "# name<TAB>population<TAB>latitude<TAB>longitude, biggest first\n";
foreach ($towns as $town) {
    $townsOut .= implode("\t", $town) . "\n";
}
$townsFile = dirname($options['out']) . '/towns.tsv';
if (file_put_contents($options['out'], $out, LOCK_EX) === false || file_put_contents($townsFile, $townsOut, LOCK_EX) === false) {
    fwrite(STDERR, "Couldn't write {$options['out']} or {$townsFile}.\n");
    exit(1);
}
echo 'Read ' . number_format($rows) . ' rows; wrote ' . number_format(count($places)) . " places to {$options['out']}"
    . ' and ' . number_format(count($towns)) . " towns to {$townsFile}.\n";
