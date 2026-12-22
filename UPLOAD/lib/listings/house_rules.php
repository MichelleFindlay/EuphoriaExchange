<?php
declare(strict_types=1);

function house_rules(): array
{
    $rules = [
        'No swapping or selling of hormones or any prescription medication, because it\'s unsafe and illegal.',
        'No needles or sharps.',
        config('binders_gaffs_new_only')
            ? 'Binders and gaffs must be new.'
            : 'Binders and gaffs should be washed, with their condition described honestly.',
        'Underwear and cosmetics should be new or sealed only.',
    ];
    if (lifts_enabled()) {
        $rules[] = 'Lifts to appointments must be free favours: no money, petrol money or anything else in return.';
    }
    return $rules;
}

/** The switched-on lift subcategories, as "category/subcategory" values. */
function lift_category_values(): array
{
    $values = [];
    foreach (enabled_categories() as $cslug => $c) {
        foreach ($c['subs'] as $sslug => $s) {
            if (subcategory_rules($cslug, $sslug)['lift']) {
                $values[] = "$cslug/$sslug";
            }
        }
    }
    return $values;
}

/** Whether the "Lifts to appointments" subcategory is switched on. */
function lifts_enabled(): bool
{
    return lift_category_values() !== [];
}

/**
 * Lifts to appointments: a paid lift could count as a taxi or private hire journey (which
 * needs a licence and hire-and-reward insurance), and an ordinary car policy may not cover
 * lifts arranged through a website. So lifts must be free, and drivers check their insurance.
 */
function lift_rules(): array
{
    return [
        'Lifts must be completely free. No money can change hands: no fare, no petrol or parking money, no tips, and nothing else in return.',
        'Taking any kind of payment could make it a taxi or private hire journey, which needs a licence and hire-and-reward insurance. Without them a driver could be breaking the law, and their insurance may not pay out after an accident.',
        'Drivers: before offering a lift, check with your insurer that your policy covers giving free lifts to people you\'ve arranged to meet through a website. If you\'re not sure you\'re covered, please don\'t offer lifts.',
        'Passengers: please don\'t offer the driver money or anything else. Tell a friend about the journey, and you can always say no.',
    ];
}

/**
 * The lift rules as a boxed note, for lift listings and wanted posts ('' for anything else).
 * $short gives a one-line reminder, for conversations.
 */
function lift_notice(string $cat, string $sub, bool $short = false): string
{
    if (!subcategory_rules($cat, $sub)['lift']) {
        return '';
    }
    if ($short) {
        return '<p class="flash flash-info lift-notice-short" role="note"><strong>Lifts must be free:</strong> no money, petrol money or anything else can change hands, '
            . 'and drivers need to check their car insurance covers giving lifts arranged here. <a href="help#lifts-to-appointments">More about lifts</a></p>';
    }
    $items = '';
    foreach (lift_rules() as $rule) {
        $items .= '<li>' . e($rule) . '</li>';
    }
    return '<div class="lift-notice" role="note"><p><strong>Lifts are free favours, never paid</strong></p><ul>'
        . $items . '</ul><p><a href="help#lifts-to-appointments">More about lifts</a></p></div>';
}

function safety_tips(): array
{
    return [
        'Meet somewhere public and busy: a café, library or community centre. Never share your home address until you\'re comfortable.',
        'Tell a friend where you\'re going and who you\'re meeting.',
        'Keep chatting here on the site rather than handing out your phone number straight away.',
        'Check items before you hand over money or your swap. Cash or a bank transfer on the spot is simplest.',
        'Never pay before you meet. Watch out for anyone asking for a deposit, gift cards, "PayPal friends and family", or a courier to collect. These are common scams, and the site will warn you about messages like this.',
        'You never have to explain why you\'re after something. If anyone makes you feel unsafe, walk away.',
        'Need to leave this site quickly? Use the red "Exit site" button on the right, or press Esc twice. It opens a weather page and replaces this one in your history, but earlier pages may still be there. Use a private or incognito window if someone else might check your browser.',
    ];
}

/**
 * Words that stop a listing, bundle or wanted post being saved. Admins can change the list
 * (Admin → Settings → Word lists); until they do, it's default_banned_terms().
 * Matched as whole words, case-insensitive.
 */
function banned_terms(): array
{
    $saved = function_exists('setting') ? setting('banned_terms') : null;
    return $saved === null ? default_banned_terms() : parse_word_list($saved);
}

/**
 * Words that send a listing or bundle to the Review tab before it goes live, even when
 * listing review is off (Admin → Settings → Word lists). Empty by default.
 */
function review_terms(): array
{
    return parse_word_list(function_exists('setting') ? (string) setting('review_terms') : '');
}

/** One word or phrase per line (or comma-separated), lower-cased, without duplicates. */
function parse_word_list(string $raw): array
{
    $words = [];
    foreach (preg_split('/[,\r\n]+/u', $raw) ?: [] as $word) {
        $word = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $word) ?? ''));
        if ($word !== '' && mb_strlen($word) <= 60) {
            $words[$word] = true;
        }
    }
    return array_slice(array_keys($words), 0, 500);
}

/** The words or phrases from $list found in $text (whole words, case-insensitive). */
function find_terms_in(string $text, array $list): array
{
    if (!$list || trim($text) === '') {
        return [];
    }
    // One pattern for the whole list (built once per list per page), rather than one per word.
    static $patterns = [];
    $key = md5(implode("\n", $list));
    $patterns[$key] ??= '/(?<![\p{L}\p{N}])(' . implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $list)) . ')(?![\p{L}\p{N}])/iu';
    if (!preg_match_all($patterns[$key], $text, $matches)) {
        return [];
    }
    $hits = array_flip(array_map('mb_strtolower', $matches[1]));
    // Keep the list's own order and spelling, once each.
    return array_values(array_filter($list, static fn (string $term): bool => isset($hits[mb_strtolower($term)])));
}

/**
 * For testing word lists before saving them (Admin → Settings → Word lists): which words in each
 * list would catch $text, and which appear only inside longer words, so don't (as whole words
 * are matched: "spiro" doesn't catch "spirograph").
 */
function word_list_test(string $text, array $banned, array $review): array
{
    $result = ['banned' => find_terms_in($text, $banned), 'review' => find_terms_in($text, $review), 'partial' => []];
    foreach (array_unique([...$banned, ...$review]) as $term) {
        if (!in_array($term, $result['banned'], true) && !in_array($term, $result['review'], true) && mb_stripos($text, $term) !== false) {
            $result['partial'][] = $term;
        }
    }
    return $result;
}

/** Review words found in the text (see review_terms()). */
function find_review_terms(string $text): array
{
    return find_terms_in($text, review_terms());
}

/**
 * The built-in list: words that suggest a listing breaks the medication / sharps rules.
 */
function default_banned_terms(): array
{
    return [
        // Hormones and anti-androgens
        'hormone', 'hormones', 'hrt', 'estradiol', 'oestradiol', 'estrogen', 'oestrogen', 'estrofem',
        'progynova', 'evorel', 'sandrena', 'oestrogel', 'estrogel', 'progesterone', 'utrogestan',
        'testosterone', 'testogel', 'tostran', 'testim', 'sustanon', 'nebido', 'androgel',
        'spironolactone', 'spiro', 'cyproterone', 'androcur', 'bicalutamide', 'finasteride',
        'dutasteride', 'gnrh', 'decapeptyl', 'triptorelin', 'leuprorelin', 'prostap', 'zoladex',
        'puberty blockers',
        // Medication generally
        'prescription', 'prescribed', 'medication', 'meds',
        // Needles and sharps
        'needle', 'needles', 'syringe', 'syringes', 'sharps', 'lancet', 'lancets', 'injection',
        'injections', 'injectable', 'vial', 'vials', 'ampoule', 'ampoules',
    ];
}

/** Returns the banned terms found in the given text. */
function find_banned_terms(string $text): array
{
    return find_terms_in($text, banned_terms());
}

/**
 * Validates listing form input.
 * Returns [array $data, array $errors]. $data is ready to save (minus photo).
 */
function validate_listing(array $in): array
{
    $errors = [];
    $cats = enabled_categories();

    $catSub = input($in, 'category', 100);
    [$cat, $sub] = array_pad(explode('/', $catSub, 2), 2, '');
    if (!isset($cats[$cat]['subs'][$sub])) {
        $errors['category'] = 'Choose a category.';
        $rules = ['new_only' => false, 'washed' => false, 'service' => false, 'lift' => false, 'lendable' => false];
    } else {
        $rules = subcategory_rules($cat, $sub);
    }

    $title = input($in, 'title', 120);
    $description = input($in, 'description', 5000);
    $size = submitted_size($in, 'size'); // standard size from the dropdown, or the "Other…" text
    $area = input($in, 'area', 100);
    $kind = input($in, 'kind', 10);
    $condition = input($in, 'item_condition', 20);
    $swapFor = input($in, 'swap_for', 300);
    $priceRaw = input($in, 'price', 20);
    $washed = !empty($in['washed']);
    $detailValues = [];
    $rawDetails = is_array($in['details'] ?? null) ? $in['details'] : [];
    foreach (listing_detail_fields($cat, $sub) as $key => $field) {
        $raw = $rawDetails[$key] ?? '';
        if (!is_string($raw)) {
            $errors['details_' . $key] = 'Enter this detail as text.';
            continue;
        }
        $value = trim($raw);
        $maxLength = (int) ($field['max'] ?? 160);
        if (mb_strlen($value) > $maxLength) {
            $errors['details_' . $key] = 'Keep this detail to ' . $maxLength . ' characters or fewer.';
        } elseif ($value !== '') {
            $detailValues[$key] = $value;
        }
    }

    if (mb_strlen($title) < 3) {
        $errors['title'] = 'Give your listing a title (at least 3 characters).';
    }
    if (mb_strlen($description) < 10) {
        $errors['description'] = 'Add a short description (at least 10 characters).';
    }
    // Showing a "meet around" area is optional (off unless ticked). Not shown means not stored.
    $showArea = !empty($in['show_area']);
    if ($showArea && $area === '') {
        $errors['area'] = 'Say roughly where you can meet, e.g. a town or neighbourhood, or untick the box.';
    }
    // How much of the area to show: just the town (the default) or as typed. The town is worked
    // out from the place list (lib/core/places_lib.php); if it can't be, the member is asked.
    $areaPrecision = ($in['area_precision'] ?? '') === 'exact' ? 'exact' : 'town';
    $areaShown = '';
    if ($showArea && $area !== '') {
        if ($areaPrecision === 'exact') {
            $areaShown = $area;
        } elseif (($town = place_round_to_town($area)) !== null) {
            $areaShown = $town;
        } else {
            $errors['area'] = 'We couldn\'t tell which town “' . $area . '” is in. Add the town, e.g. “' . $area . ', Bristol”, or choose to show it as you\'ve written it.';
        }
    }
    if (!$showArea) {
        $area = '';
    }

    if ($rules['service']) {
        $kind = 'time';
        $condition = null;
        $washed = false;
    } else {
        if (!isset(LISTING_KINDS[$kind]) || $kind === 'time') {
            $errors['kind'] = 'Choose whether you\'re selling, swapping or giving it away.';
        } elseif ($kind === 'lend' && !$rules['lendable']) {
            $errors['kind'] = 'Only books can be lent. Choose whether you\'re selling, swapping or giving it away.';
        }
        if (!isset(CONDITIONS[$condition])) {
            $errors['item_condition'] = 'Choose the item\'s condition.';
        } elseif ($rules['new_only'] && $condition !== 'new') {
            $errors['item_condition'] = 'House rule: items in this category must be new, unworn or sealed.';
        }
        if ($rules['washed'] && !$washed) {
            $errors['washed'] = 'House rule: binders and gaffs must be washed. Tick the box to confirm.';
        }
        if ($rules['washed'] && mb_strlen($description) < 30) {
            $errors['description'] = 'House rule: describe the condition of binders and gaffs honestly (at least 30 characters), e.g. any stretching, pilling or marks.';
        }
        if (!$rules['washed']) {
            $washed = false;
        }
    }

    // Books: lent (kind 'lend'), or for sale and lendable too ("both"), for up to a chosen length.
    [$lendable, $loanDays] = [0, null];
    if ($rules['lendable'] && ($kind === 'lend' || ($kind === 'sell' && !empty($in['lendable'])))) {
        $lendable = 1;
        $loanDays = (int) ($in['loan_max_days'] ?? BOOK_LOAN_DEFAULT_DAYS);
        if (!isset(BOOK_LOAN_LENGTHS[$loanDays])) {
            $errors['loan_max_days'] = 'Choose how long people can borrow it for.';
            $loanDays = BOOK_LOAN_DEFAULT_DAYS;
        }
    }
    if (isset($detailValues['isbn'])) {
        $isbn = isbn_normalise($detailValues['isbn']);
        if (!isbn_valid($isbn)) {
            $errors['details_isbn'] = 'That ISBN doesn\'t look right: it\'s 10 or 13 digits (the last can be an X), usually on the back by the barcode.';
        } else {
            $detailValues['isbn'] = $isbn;
        }
    }

    $price = null;
    if ($kind === 'sell') {
        $price = parse_money($priceRaw);
        if ($price === null || $price <= 0) {
            $errors['price'] = 'Enter a price, e.g. 5 or 7.50.';
        }
    }
    if ($kind === 'free' || $kind === 'lend') {
        $swapFor = '';
    }
    // Lifts must be free: nothing is asked for in return, and the lister confirms they
    // understand that and have checked their insurance (lift_rules()). Asked each time.
    if ($rules['lift']) {
        $swapFor = '';
        if (empty($in['lift_terms'])) {
            $errors['lift_terms'] = 'Lifts must be free, and your insurance must cover them. Tick the box to confirm.';
        }
    }

    [$charityId, $charityPercent, $donationErrors] = validate_donation($in, $kind);
    $errors += $donationErrors;

    // Clothing measurements (measure_lib.php): only the ones for this kind of item are kept.
    $measured = [];
    if (function_exists('measurements_for')) {
        [$measured, $measureErrors] = submitted_measurements($in, measurements_for($cat, $sub));
        if ($measureErrors) {
            $errors['measurements'] = implode(' ', $measureErrors);
        }
    }

    $banned = find_banned_terms($title . ' ' . $description . ' ' . $swapFor . ' ' . implode(' ', $detailValues));
    if ($banned) {
        $errors['rules'] = 'Listings can\'t include hormones, prescription medication, needles or sharps (flagged: '
            . implode(', ', $banned) . '). If this was a false alarm, try rewording it.';
    }

    $data = [
        'category'       => $cat,
        'subcategory'    => $sub,
        'title'          => $title,
        'description'    => $description,
        'kind'           => $kind,
        'price_pence'    => $price,
        'swap_for'       => $swapFor,
        'item_condition' => $condition,
        'washed'         => $washed ? 1 : 0,
        'size'           => $size,
        'details'        => $detailValues,
        'area'           => $area,
        'show_area'      => $showArea ? 1 : 0,
        'area_precision' => $areaPrecision,
        'area_shown'     => $areaShown,
        'charity_id'     => $charityId,
        'charity_percent'=> $charityPercent,
        'lendable'       => $lendable,
        'loan_max_days'  => $loanDays,
    ];
    if (defined('MEASUREMENTS')) {
        foreach (MEASUREMENTS as $measureKey => [, , $measureColumn]) {
            $data[$measureColumn] = $measured[$measureKey] ?? null;
        }
    }
    return [$data, $errors];
}

/**
 * Makes validated listing data safe to keep as a draft: only a title is required, so anything
 * left out or not valid yet is stored as "not chosen" (it's all checked again on publishing).
 */
function draft_listing_data(array $data): array
{
    if (!isset(enabled_categories()[$data['category']]['subs'][$data['subcategory']])) {
        $data['category'] = $data['subcategory'] = '';
    }
    if (!isset(LISTING_KINDS[$data['kind']]) || ($data['kind'] === 'lend' && $data['category'] !== BOOK_CATEGORY)) {
        $data['kind'] = 'sell';
    }
    if ($data['category'] !== BOOK_CATEGORY) {
        $data['lendable'] = 0;
        $data['loan_max_days'] = null;
    }
    if ($data['item_condition'] !== null && !isset(CONDITIONS[$data['item_condition']])) {
        $data['item_condition'] = null;
    }
    if ($data['charity_id'] !== null && ($data['charity_percent'] === null || !find_charity((int) $data['charity_id']))) {
        $data['charity_id'] = $data['charity_percent'] = null;
    }
    return $data;
}

/** The area and meet-up choices from a member's most recent listing (for starting a new one), or null. */
function last_listing_choices(int $userId): ?array
{
    $stmt = db()->prepare("SELECT id, area, show_area, area_precision FROM listings
        WHERE user_id = ? AND status <> 'removed' ORDER BY created_at DESC, id DESC LIMIT 1");
    $stmt->execute([$userId]);
    return $stmt->fetch() ?: null;
}
