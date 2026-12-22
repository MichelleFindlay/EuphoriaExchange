<?php
declare(strict_types=1);

const LISTING_KINDS = [
    'sell' => 'For sale',
    'swap' => 'To swap',
    'free' => 'Free',
    'time' => 'Time-swap',
    'lend' => 'To borrow', // books only (book_lib.php): lent, not given
];

const CONDITIONS = [
    'new'      => 'New, unworn or sealed',
    'like_new' => 'Like new',
    'good'     => 'Good, light wear',
    'fair'     => 'Fair, visible wear',
];

/** Short condition names for listing cards. */
const CONDITIONS_SHORT = [
    'new'      => 'New',
    'like_new' => 'Like new',
    'good'     => 'Good',
    'fair'     => 'Fair',
];

/**
 * Category tree.
 *
 * Category flags:
 *   service  – skills and services; listings are always time-swaps with no condition or price.
 * Subcategory flags:
 *   group    – books only: the section it's listed under in the book menus.
 *   new_only – must be new / sealed (house rule).
 *   washed   – must be washed, with the condition described honestly (house rule).
 */
function categories(): array
{
    return [
        'clothing' => ['name' => 'Clothing', 'subs' => [
            'tops'        => ['name' => 'Tops, shirts and blouses'],
            'dresses'     => ['name' => 'Dresses and skirts'],
            'trousers'    => ['name' => 'Trousers, jeans and shorts'],
            'formalwear'  => ['name' => 'Suits, blazers and formalwear'],
            'outerwear'   => ['name' => 'Outerwear: coats and jackets'],
            'nightwear'   => ['name' => 'Nightwear and loungewear'],
            'swimwear'    => ['name' => 'Swimwear'],
            'underwear'   => ['name' => 'Underwear (new or unworn only)', 'new_only' => true],
        ]],
        'shoes' => ['name' => 'Shoes', 'subs' => [
            'womens-large' => ['name' => "Larger-size women's shoes"],
            'mens-small'   => ['name' => "Smaller-size men's shoes"],
            'boots-heels'  => ['name' => 'Boots, heels, trainers and flats'],
        ]],
        'gear' => ['name' => 'Gender-affirming gear', 'subs' => [
            'binders'      => ['name' => 'Binders and compression tops', 'washed' => true],
            'gaffs'        => ['name' => 'Gaffs and tucking underwear', 'washed' => true],
            'breast-forms' => ['name' => 'Breast forms and padded bras'],
            'packers'      => ['name' => 'Packers and STPs'],
            'hip-pads'     => ['name' => 'Hip and bum pads'],
            'shapewear'    => ['name' => 'Shapewear'],
        ]],
        'beauty' => ['name' => 'Hair and beauty', 'subs' => [
            'wigs'         => ['name' => 'Wigs, toppers and wig stands'],
            'makeup'       => ['name' => 'Makeup (unopened or sealed)', 'new_only' => true],
            'skincare'     => ['name' => 'Skincare and hair care (unopened)', 'new_only' => true],
            'hair-removal' => ['name' => 'Hair removal tools and devices'],
            'grooming'     => ['name' => 'Beard and grooming kits'],
        ]],
        'accessories' => ['name' => 'Accessories', 'subs' => [
            'jewellery' => ['name' => 'Jewellery'],
            'bags'      => ['name' => 'Bags and purses'],
            'scarves'   => ['name' => 'Scarves, hats and belts'],
            'glasses'   => ['name' => 'Glasses frames'],
            'watches'   => ['name' => 'Watches'],
        ]],
        // Books: 'group' sorts them into sections in the book menus (book_genre_groups(), book_lib.php).
        // The first three and the last two are older; keep their slugs, as listings use them.
        'books' => ['name' => 'Books and media', 'subs' => [
            'memoirs'               => ['name' => 'Trans memoirs and fiction', 'group' => 'Community'],
            'self-help'             => ['name' => 'Self-help, voice training and transition guides', 'group' => 'Community'],
            'zines'                 => ['name' => 'Zines and comics', 'group' => 'Community'],
            'general-fiction'       => ['name' => 'General & Literary Fiction', 'group' => 'Fiction'],
            'crime-thriller'        => ['name' => 'Crime & Thriller', 'group' => 'Fiction'],
            'sci-fi-fantasy-horror' => ['name' => 'Sci-Fi, Fantasy & Horror', 'group' => 'Fiction'],
            'romance'               => ['name' => 'Romance', 'group' => 'Fiction'],
            'historical-fiction'    => ['name' => 'Historical Fiction', 'group' => 'Fiction'],
            'classics'              => ['name' => 'Classics', 'group' => 'Fiction'],
            'graphic-novels'        => ['name' => 'Graphic Novels & Manga', 'group' => 'Fiction'],
            'poetry-plays'          => ['name' => 'Poetry & Plays', 'group' => 'Fiction'],
            'biography-memoir'      => ['name' => 'Biography & Memoir', 'group' => 'Non-fiction'],
            'history-politics'      => ['name' => 'History & Politics', 'group' => 'Non-fiction'],
            'science-nature'        => ['name' => 'Science, Nature & Technology', 'group' => 'Non-fiction'],
            'health-wellbeing'      => ['name' => 'Health & Wellbeing', 'group' => 'Non-fiction'],
            'food-drink'            => ['name' => 'Food & Drink', 'group' => 'Non-fiction'],
            'home-garden-crafts'    => ['name' => 'Home, Garden & Crafts', 'group' => 'Non-fiction'],
            'art-music-film'        => ['name' => 'Art, Music & Film', 'group' => 'Non-fiction'],
            'travel-maps'           => ['name' => 'Travel & Maps', 'group' => 'Non-fiction'],
            'sport-hobbies'         => ['name' => 'Sport & Hobbies', 'group' => 'Non-fiction'],
            'religion-philosophy'   => ['name' => 'Religion & Philosophy', 'group' => 'Non-fiction'],
            'business-money'        => ['name' => 'Business & Money', 'group' => 'Non-fiction'],
            'humour-gifts'          => ['name' => 'Humour & Gift Books', 'group' => 'Non-fiction'],
            'baby-picture'          => ['name' => 'Baby & Picture Books (0-5)', 'group' => 'Children\'s & Young Adult'],
            'early-readers'         => ['name' => 'Early Readers (5-8)', 'group' => 'Children\'s & Young Adult'],
            'middle-grade'          => ['name' => 'Middle Grade (8-12)', 'group' => 'Children\'s & Young Adult'],
            'young-adult'           => ['name' => 'Young Adult (12+)', 'group' => 'Children\'s & Young Adult'],
            'childrens-nonfiction'  => ['name' => 'Children\'s Non-fiction & Activity', 'group' => 'Children\'s & Young Adult'],
            'textbooks'             => ['name' => 'Textbooks & Study Guides', 'group' => 'Other'],
            'languages'             => ['name' => 'Languages & Dictionaries', 'group' => 'Other'],
            'local-interest'        => ['name' => 'Local Interest', 'group' => 'Other'],
            'rare-collectable'      => ['name' => 'Rare & Collectable', 'group' => 'Other'],
            'job-lots'              => ['name' => 'Job Lots & Bundles', 'group' => 'Other'],
            'films'                 => ['name' => 'Films and games', 'group' => 'Other'],
            'other-books'           => ['name' => 'Other books', 'group' => 'Other'],
        ]],
        'home' => ['name' => 'Home and living', 'subs' => [
            'furniture'  => ['name' => 'Furniture, kitchenware and bedding'],
            'appliances' => ['name' => 'Small appliances'],
            'decor'      => ['name' => 'Decor and pride flags'],
        ]],
        'skills' => ['name' => 'Skills and services (time-swap)', 'service' => true, 'subs' => [
            'makeup-lessons' => ['name' => 'Makeup lessons'],
            'voice'          => ['name' => 'Voice practice buddies'],
            'alterations'    => ['name' => 'Clothes alterations and tailoring'],
            'haircuts'       => ['name' => 'Haircuts'],
            'name-change'    => ['name' => 'Help with name-change paperwork'],
            'cv'             => ['name' => 'CV and job-hunting help'],
            'lifts'          => ['name' => 'Lifts to appointments', 'lift' => true], // free favours only: see lift_rules()
        ]],
        'tech' => ['name' => 'Tech and hobbies', 'subs' => [
            'phones'      => ['name' => 'Phones, laptops and accessories'],
            'craft'       => ['name' => 'Craft supplies'],
            'sports'      => ['name' => 'Sports and fitness kit'],
            'instruments' => ['name' => 'Musical instruments'],
        ]],
    ];
}

/**
 * Browse menu sections: the tabs along the top, each with its categories down the left and
 * the chosen category's subcategories on the right. A category left out here (or added later)
 * appears under "More", so nothing goes missing from the menu.
 */
const CATEGORY_SECTIONS = [
    'wear'   => ['name' => 'Clothing & shoes', 'cats' => ['clothing', 'shoes', 'accessories']],
    'gear'   => ['name' => 'Gear & beauty', 'cats' => ['gear', 'beauty']],
    'home'   => ['name' => 'Home & hobbies', 'cats' => ['home', 'tech', 'books']],
    'skills' => ['name' => 'Skills & services', 'cats' => ['skills']],
];

/** Icons for the Browse menu (24x24 outline paths). */
const CATEGORY_ICONS = [
    'clothing'    => 'M8 3 3 6l2 5 3-1v11h8V10l3 1 2-5-5-3a4 4 0 0 1-8 0z',
    'shoes'       => 'M3 17v-7l5 1 3-4 3 3c2 2 5 3 7 4v3zM3 20h18',
    'gear'        => 'M12 20s-7-4.5-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.5-7 10-7 10z',
    'beauty'      => 'M9 21v-9h6v9zM10 12V7l4-3v8',
    'accessories' => 'M5 8h14l-1 12H6zM9 8V6a3 3 0 0 1 6 0v2',
    'books'       => 'M4 4h6a2 2 0 0 1 2 2v14a2 2 0 0 0-2-2H4zM20 4h-6a2 2 0 0 0-2 2v14a2 2 0 0 1 2-2h6z',
    'home'        => 'M3 11l9-7 9 7M5 10v10h14V10M10 20v-5h4v5',
    'skills'      => 'm12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z',
    'tech'        => 'M4 5h16v10H4zM2 19h20',
];
const CATEGORY_ICON_DEFAULT = 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z';

/**
 * The Browse menu's sections for these (enabled) categories: [slug => [name, cats => [slug => category]]].
 * Empty sections are dropped; categories in no section go under "More".
 */
function category_sections(array $cats): array
{
    $sections = [];
    $placed = [];
    foreach (CATEGORY_SECTIONS as $slug => $section) {
        $in = [];
        foreach ($section['cats'] as $catSlug) {
            if (isset($cats[$catSlug]) && !isset($placed[$catSlug])) {
                $in[$catSlug] = $cats[$catSlug];
                $placed[$catSlug] = true;
            }
        }
        if ($in) {
            $sections[$slug] = ['name' => $section['name'], 'cats' => $in];
        }
    }
    $rest = array_diff_key($cats, $placed);
    if ($rest) {
        $sections['more'] = ['name' => 'More', 'cats' => $rest];
    }
    return $sections;
}

/** Icons for listings without a photo, where they say more than the menu's (24x24 outline paths). */
const PLACEHOLDER_ICONS = [
    'clothing'     => 'M12 7a2 2 0 1 1 2 2c-1 0-2 .6-2 1.5v.5l9 6v1H3v-1l9-6', // a hanger
    'skills'       => 'M8 13V6a1.5 1.5 0 0 1 3 0v5M11 11V4.5a1.5 1.5 0 0 1 3 0V11M14 11V6a1.5 1.5 0 0 1 3 0v6M17 10a1.5 1.5 0 0 1 3 0v5a6 6 0 0 1-6 6h-1a6 6 0 0 1-5-2.7l-3-4.5a1.5 1.5 0 0 1 2.5-1.6L8 13', // a hand
    'skills/lifts' => 'M3 16v-4l2-5h14l2 5v4zM7 16v3M17 16v3M3 12h18M7.5 14h.01M16.5 14h.01', // a car
];

/** The soft colour behind a placeholder: one for each part of the Browse menu. */
function placeholder_tone(string $cat): string
{
    foreach (CATEGORY_SECTIONS as $slug => $section) {
        if (in_array($cat, $section['cats'], true)) {
            return $slug;
        }
    }
    return 'more';
}

/**
 * What a listing without a photo shows instead: its category's icon on a soft tint (decorative;
 * the title says what it is). Fills the photo's box.
 */
function listing_placeholder(string $cat, string $sub = ''): string
{
    $path = PLACEHOLDER_ICONS[$cat . '/' . $sub] ?? PLACEHOLDER_ICONS[$cat] ?? CATEGORY_ICONS[$cat] ?? CATEGORY_ICON_DEFAULT;
    return '<span class="photo-placeholder tone-' . e(placeholder_tone($cat)) . '" aria-hidden="true">'
        . '<svg viewBox="0 0 24 24" focusable="false"><path d="' . e($path) . '"/></svg></span>';
}

/** A Browse menu icon (decorative). */
function category_icon_svg(string $path): string
{
    return '<svg class="mega-icon" aria-hidden="true" viewBox="0 0 24 24" width="22" height="22"><path d="' . e($path) . '"/></svg>';
}

/** Optional details shown for the selected category and subcategory. */
function listing_detail_field_catalog(): array
{
    return [
        'clothing' => [
            'brand' => ['label' => 'Brand', 'placeholder' => 'e.g. Uniqlo'],
            'colour' => ['label' => 'Colour', 'placeholder' => 'e.g. navy blue'],
            'fit' => ['label' => 'Fit', 'placeholder' => 'e.g. relaxed, slim, oversized'],
            'material' => ['label' => 'Material', 'placeholder' => 'e.g. cotton and linen'],
            'measurements' => ['label' => 'Garment measurements', 'type' => 'textarea', 'max' => 400,
                'placeholder' => 'e.g. chest 48 cm, inseam 76 cm'],
        ],
        'shoes' => [
            'brand' => ['label' => 'Brand', 'placeholder' => 'e.g. Dr. Martens'],
            'width' => ['label' => 'Width', 'placeholder' => 'e.g. narrow, regular, wide'],
            'fastening' => ['label' => 'Fastening', 'placeholder' => 'e.g. laces, zip, slip-on'],
            'heel_height' => ['label' => 'Heel height', 'placeholder' => 'e.g. flat, 5 cm'],
            'fit_notes' => ['label' => 'Fit notes', 'type' => 'textarea', 'max' => 400,
                'placeholder' => 'Anything useful about fit or comfort'],
        ],
        'gear' => [
            'brand_model' => ['label' => 'Brand or model', 'placeholder' => 'If known'],
            'gear_measurements' => ['label' => 'Item measurements', 'placeholder' => 'Optional; avoid personal measurements'],
            'included_parts' => ['label' => 'Included parts', 'placeholder' => 'e.g. straps, harness, case'],
            'cleaning_wear' => ['label' => 'Cleaning and wear details', 'type' => 'textarea', 'max' => 500,
                'placeholder' => 'Describe cleaning, use, wear, or anything else to know'],
        ],
        'beauty' => [
            'brand' => ['label' => 'Brand', 'placeholder' => 'If known'],
            'shade' => ['label' => 'Shade or colour', 'placeholder' => 'e.g. warm brown'],
            'hair_length_cap_size' => ['label' => 'Hair length and cap size', 'placeholder' => 'e.g. shoulder length, average cap',
                'subcategories' => ['wigs']],
            'heat_safe' => ['label' => 'Heat-safe?', 'placeholder' => 'Yes, no, or unknown',
                'subcategories' => ['wigs']],
            'device_status_accessories' => ['label' => 'Device condition and included accessories', 'type' => 'textarea', 'max' => 400,
                'placeholder' => 'Say whether it works and what is included',
                'subcategories' => ['hair-removal', 'grooming']],
            'expiry' => ['label' => 'Expiry or best-before date', 'placeholder' => 'If shown on the packaging',
                'subcategories' => ['makeup', 'skincare']],
        ],
        'accessories' => [
            'brand' => ['label' => 'Brand or maker', 'placeholder' => 'e.g. Loungefly'],
            'accessory_material' => ['label' => 'Material', 'placeholder' => 'e.g. leather, stainless steel'],
            'accessory_colour' => ['label' => 'Colour', 'placeholder' => 'e.g. silver'],
            'accessory_dimensions' => ['label' => 'Dimensions or strap/chain length', 'placeholder' => 'e.g. 25 cm wide, 90 cm strap'],
        ],
        'books' => [
            'author' => ['label' => 'Author or creator', 'placeholder' => 'If known'],
            'isbn' => ['label' => 'ISBN', 'placeholder' => 'e.g. 9781234567897, on the back or by the barcode', 'max' => 20,
                // Every kind of book; not films and games.
                'subcategories' => array_values(array_diff(array_keys(categories()['books']['subs']), ['films']))],
            'format' => ['label' => 'Format', 'placeholder' => 'e.g. paperback, DVD, digital code'],
            'language' => ['label' => 'Language', 'placeholder' => 'e.g. English'],
            'edition' => ['label' => 'Edition', 'placeholder' => 'e.g. first edition, 2022'],
        ],
        'home' => [
            'brand' => ['label' => 'Brand or maker', 'placeholder' => 'If known'],
            'home_dimensions' => ['label' => 'Dimensions', 'placeholder' => 'e.g. 120 x 80 x 40 cm'],
            'collection_notes' => ['label' => 'Collection or transport notes', 'type' => 'textarea', 'max' => 400,
                'placeholder' => 'e.g. needs a van, collection only'],
            'appliance_tested' => ['label' => 'Appliance tested?', 'placeholder' => 'Yes, no, or not applicable',
                'subcategories' => ['appliances']],
            'home_included_parts' => ['label' => 'Included parts', 'placeholder' => 'e.g. cables, shelves, instructions'],
        ],
        'skills' => [
            'service_mode' => ['label' => 'Online or in person', 'placeholder' => 'e.g. either, online only'],
            'availability' => ['label' => 'Availability', 'placeholder' => 'e.g. weekday evenings'],
            'session_length' => ['label' => 'Typical session length', 'placeholder' => 'e.g. about one hour'],
            'experience' => ['label' => 'Relevant experience', 'type' => 'textarea', 'max' => 500,
                'placeholder' => 'Share any useful background'],
            'accessibility' => ['label' => 'Accessibility details', 'type' => 'textarea', 'max' => 400,
                'placeholder' => 'e.g. step-free venue, breaks available'],
        ],
        'tech' => [
            'make_model' => ['label' => 'Make and model', 'placeholder' => 'e.g. model number',
                'subcategories' => ['phones', 'instruments']],
            'compatibility' => ['label' => 'Compatibility', 'placeholder' => 'e.g. device or operating system',
                'subcategories' => ['phones', 'instruments']],
            'key_specs' => ['label' => 'Key specifications', 'type' => 'textarea', 'max' => 400,
                'placeholder' => 'e.g. storage, materials, or tuning',
                'subcategories' => ['phones', 'instruments']],
            'device_status' => ['label' => 'Working and battery status', 'placeholder' => 'e.g. tested, battery holds charge',
                'subcategories' => ['phones']],
            'instrument_status' => ['label' => 'Working condition', 'placeholder' => 'e.g. tested, all keys work',
                'subcategories' => ['instruments']],
            'included_accessories' => ['label' => 'Included accessories', 'placeholder' => 'e.g. charger, case, strap',
                'subcategories' => ['phones', 'instruments']],
            'brand' => ['label' => 'Brand', 'placeholder' => 'If known',
                'subcategories' => ['craft', 'sports']],
            'craft_quantity_material' => ['label' => 'Material and quantity', 'placeholder' => 'e.g. wool, 4 balls',
                'subcategories' => ['craft']],
            'sport_size_fit' => ['label' => 'Size or fit', 'placeholder' => 'e.g. 5-a-side, adult medium',
                'subcategories' => ['sports']],
        ],
    ];
}

/** Details relevant to one category/subcategory pair. */
function listing_detail_fields(string $category, string $subcategory): array
{
    if (!isset(categories()[$category]['subs'][$subcategory])) {
        return [];
    }
    $fields = listing_detail_field_catalog()[$category] ?? [];
    foreach ($fields as $key => $field) {
        if (isset($field['subcategories']) && !in_array($subcategory, $field['subcategories'], true)) {
            unset($fields[$key]);
        }
    }
    return $fields;
}

/**
 * The make shown on listing cards: the brand, maker, model or author if the lister gave
 * one, otherwise the subcategory (e.g. "Bags and purses").
 */
function listing_make(array $listing): string
{
    try {
        $details = listing_detail_values($listing);
    } catch (Throwable) {
        $details = [];
    }
    foreach (['brand', 'brand_model', 'make_model', 'author'] as $key) {
        if (trim($details[$key] ?? '') !== '') {
            return trim($details[$key]);
        }
    }
    return subcategory_name((string) ($listing['category'] ?? ''), (string) ($listing['subcategory'] ?? ''));
}

/** Decodes optional details stored with a listing. */
function listing_detail_values(array $listing): array
{
    $raw = $listing['details'] ?? null;
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $values = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    return is_array($values) ? array_filter($values, 'is_string') : [];
}

/** Category slugs an admin has switched off (admin → Settings). */
function disabled_categories(): array
{
    $v = setting('disabled_categories') ?? '';
    return $v === '' ? [] : array_values(array_intersect(explode(',', $v), array_keys(categories())));
}

/** Subcategory keys an admin has switched off (admin → Settings), in category/subcategory form. */
function disabled_subcategories(): array
{
    $all = [];
    foreach (categories() as $cat => $category) {
        foreach (array_keys($category['subs']) as $sub) {
            $all[] = "$cat/$sub";
        }
    }
    $v = setting('disabled_subcategories') ?? '';
    return $v === '' ? [] : array_values(array_intersect(explode(',', $v), $all));
}

/** Enabled categories and subcategories, used for browsing, listing and the rules page. */
function enabled_categories(): array
{
    $disabledCategories = array_flip(disabled_categories());
    $disabledSubcategories = [];
    foreach (disabled_subcategories() as $key) {
        [$cat, $sub] = explode('/', $key, 2);
        $disabledSubcategories[$cat][$sub] = true;
    }
    $enabled = [];
    foreach (categories() as $slug => $category) {
        if (isset($disabledCategories[$slug])) {
            continue;
        }
        $category['subs'] = array_diff_key($category['subs'], $disabledSubcategories[$slug] ?? []);
        if ($category['subs']) {
            $enabled[$slug] = $category;
        }
    }
    return $enabled;
}

function category_name(string $cat): string
{
    return categories()[$cat]['name'] ?? $cat;
}

function subcategory_name(string $cat, string $sub): string
{
    return categories()[$cat]['subs'][$sub]['name'] ?? $sub;
}

function is_service_category(string $cat): bool
{
    return !empty(categories()[$cat]['service']);
}

/** Returns the effective rule flags for a subcategory, taking site config into account. */
function subcategory_rules(string $cat, string $sub): array
{
    $s = categories()[$cat]['subs'][$sub] ?? [];
    $washed = !empty($s['washed']);
    $newOnly = !empty($s['new_only']) || ($washed && config('binders_gaffs_new_only'));
    return [
        'new_only' => $newOnly,
        'washed'   => $washed && !$newOnly,
        'service'  => is_service_category($cat),
        'lift'     => !empty($s['lift']),
        // Books can be lent as well as sold (the Booknook, book_lib.php), unless an admin switched it off.
        'lendable' => $cat === BOOK_CATEGORY && (!function_exists('feature_on') || feature_on('bookshelf')),
    ];
}
