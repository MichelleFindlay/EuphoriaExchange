<?php
declare(strict_types=1);

/*
 * Pride flags for the stripes under the header and above the footer. Admins choose one for each
 * (Settings → Site branding), or have them picked at random on each page from a set they tick.
 * The colours (left to right) are the commonly published ones; the matching CSS classes
 * (.flag-<key>) are in css/style.css, and a regression test checks every flag has one.
 * Flags with a symbol (intersex, demisexual, polyamory) are shown as stripes of their colours.
 */

/** key => [name, designer and year, colours left to right]. */
const PRIDE_FLAGS = [
    'rainbow' => ['Rainbow', 'Gilbert Baker, 1978 (six-stripe version, 1979)', ['E40303', 'FF8C00', 'FFED00', '008026', '24408E', '732982']],
    'rainbow8' => ['Original eight-stripe rainbow', 'Gilbert Baker, 1978', ['FF69B4', 'FF0000', 'FF8E00', 'FFFF00', '008E00', '00C0C0', '400098', '8E008E']],
    'philadelphia' => ['Philadelphia pride', 'Philadelphia Office of LGBT Affairs, 2017', ['000000', '784F17', 'E40303', 'FF8C00', 'FFED00', '008026', '24408E', '732982']],
    'progress' => ['Progress Pride', 'Daniel Quasar, 2018', ['000000', '784F17', '5BCEFA', 'F5A9B8', 'FFFFFF', 'E40303', 'FF8C00', 'FFED00', '008026', '24408E', '732982']],
    'progress_intersex' => ['Intersex-inclusive Progress Pride', 'Valentino Vecchietti, 2021', ['FFD800', '7902AA', 'FFFFFF', 'F5A9B8', '5BCEFA', '784F17', '000000', 'E40303', 'FF8C00', 'FFED00', '008026', '24408E', '732982']],
    'trans' => ['Transgender', 'Monica Helms, 1999', ['5BCEFA', 'F5A9B8', 'FFFFFF', 'F5A9B8', '5BCEFA']],
    'nonbinary' => ['Non-binary', 'Kye Rowan, 2014', ['FCF434', 'FFFFFF', '9C59D1', '2C2C2C']],
    'genderqueer' => ['Genderqueer', 'Marilyn Roxie, 2011', ['B57EDC', 'FFFFFF', '4A8123']],
    'genderfluid' => ['Genderfluid', 'JJ Poole, 2012', ['FF76A4', 'FFFFFF', 'C011D7', '000000', '2F3CBE']],
    'agender' => ['Agender', 'Salem X, 2014', ['000000', 'BCC4C7', 'FFFFFF', 'B7F684', 'FFFFFF', 'BCC4C7', '000000']],
    'bigender' => ['Bigender', 'community flag', ['C479A2', 'EDA5CD', 'D6C7E8', 'FFFFFF', 'D6C7E8', '9AC7E8', '6D82D1']],
    'demigirl' => ['Demigirl', 'community flag', ['7F7F7F', 'C4C4C4', 'FFAEC9', 'FFFFFF', 'FFAEC9', 'C4C4C4', '7F7F7F']],
    'demiboy' => ['Demiboy', 'community flag', ['7F7F7F', 'C4C4C4', '9AD9EB', 'FFFFFF', '9AD9EB', 'C4C4C4', '7F7F7F']],
    'androgyne' => ['Androgyne', 'community flag', ['FE007F', '9832FF', '00B8E7']],
    'intersex' => ['Intersex', 'Morgan Carpenter, 2013 (a purple ring on yellow, shown as stripes)', ['FFD800', 'FFD800', '7902AA', 'FFD800', 'FFD800']],
    'lesbian' => ['Lesbian', 'Emily Gwen, 2018', ['D52D00', 'EF7627', 'FF9A56', 'FFFFFF', 'D162A4', 'B55690', 'A30262']],
    'gay' => ['Gay men', 'community flag, 2019', ['078D70', '26CEAA', '98E8C1', 'FFFFFF', '7BADE2', '5049CC', '3D1A78']],
    'bisexual' => ['Bisexual', 'Michael Page, 1998', ['D60270', 'D60270', '9B4F96', '0038A8', '0038A8']],
    'pansexual' => ['Pansexual', 'Jasper V, 2010', ['FF218C', 'FFD800', '21B1FF']],
    'polysexual' => ['Polysexual', 'community flag, 2012', ['F714BA', '01D66A', '1594F6']],
    'omnisexual' => ['Omnisexual', 'community flag, 2015', ['FE9ACE', 'FF53BF', '200044', '6760FE', '8EA6FF']],
    'asexual' => ['Asexual', 'AVEN community, 2010', ['000000', 'A3A3A3', 'FFFFFF', '800080']],
    'demisexual' => ['Demisexual', 'AVEN community, 2010 (black chevron shown as a stripe)', ['000000', 'FFFFFF', '6E0070', 'D2D2D2']],
    'graysexual' => ['Graysexual', 'community flag', ['740194', 'AEB1AA', 'FFFFFF', 'AEB1AA', '740194']],
    'aromantic' => ['Aromantic', 'Cameron Whimsy, 2014', ['3DA542', 'A7D379', 'FFFFFF', 'A9A9A9', '000000']],
    'aroace' => ['Aromantic asexual (aroace)', 'community flag', ['E28C00', 'ECCD00', 'FFFFFF', '62AEDC', '203856']],
    'abrosexual' => ['Abrosexual', 'community flag, 2015', ['46D294', 'A3E9CA', 'FFFFFF', 'F78BB3', 'EE1766']],
    'polyamory' => ['Polyamory', 'community vote, 2022 (heart left out)', ['009FE3', 'E50051', '340C46']],
];

/** What the stripes show until an admin chooses: the trans flag on top and the non-binary flag below. */
const PRIDE_FLAG_DEFAULTS = ['header' => 'trans', 'footer' => 'nonbinary'];

/** The flags ticked for "Random" (all of them when none are ticked). */
function pride_flag_random_set(): array
{
    $set = array_values(array_intersect(explode(',', (string) (setting('flag_random_set') ?? '')), array_keys(PRIDE_FLAGS)));
    return $set ?: array_keys(PRIDE_FLAGS);
}

/**
 * The flag to show at the 'header' or 'footer' on this page: the one an admin chose, or one
 * picked at random from the set when they chose "Random" (the header and footer differ when
 * the set has more than one flag).
 */
function pride_flag(string $where): string
{
    static $picked = [];
    if (isset($picked[$where])) {
        return $picked[$where];
    }
    $choice = (string) (setting('flag_' . $where) ?? '');
    if ($choice === 'random') {
        $set = array_values(array_diff(pride_flag_random_set(), array_values($picked)));
        $set = $set ?: pride_flag_random_set();
        return $picked[$where] = $set[random_int(0, count($set) - 1)];
    }
    return $picked[$where] = isset(PRIDE_FLAGS[$choice]) ? $choice : PRIDE_FLAG_DEFAULTS[$where];
}
