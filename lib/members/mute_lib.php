<?php
declare(strict_types=1);

/*
 * Muted words and categories: a member's private list of things they never want to see.
 * Listings that mention a muted word (in the title, description, swap terms, size or
 * details), or are in a muted category or subcategory, are left out of browsing, search,
 * member profiles, bundles, saved-search digests and wanted-post alerts. Nobody else
 * can see what a member has muted.
 *
 * Words match the start of a word, case-insensitively: "binder" also hides "binders",
 * but "bra" doesn't hide "zebra".
 */

const MUTED_WORDS_MAX = 50;
const MUTED_WORD_MAX_LENGTH = 40;

/** Turns the text a member typed (one per line, or separated by commas) into a clean list of words. */
function parse_muted_words(string $raw): array
{
    $words = [];
    foreach (preg_split('/[,;\r\n]+/u', $raw) ?: [] as $word) {
        $word = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $word) ?? ''));
        if (mb_strlen($word) < 2 || mb_strlen($word) > MUTED_WORD_MAX_LENGTH) {
            continue;
        }
        $words[$word] = true;
        if (count($words) >= MUTED_WORDS_MAX) {
            break;
        }
    }
    return array_keys($words);
}

/** The words a member has muted. */
function muted_words(?array $user): array
{
    return parse_muted_words(is_string($user['muted_words'] ?? null) ? $user['muted_words'] : '');
}

/**
 * Keeps only real "category" or "category/subcategory" choices. If a whole category is
 * muted, its subcategories don't need listing separately.
 */
function normalize_muted_categories(array $values, array $categories): array
{
    $whole = [];
    $subs = [];
    foreach ($values as $value) {
        if (!is_string($value)) {
            continue;
        }
        [$cat, $sub] = array_pad(explode('/', trim($value), 2), 2, '');
        if (!isset($categories[$cat])) {
            continue;
        }
        if ($sub === '') {
            $whole[$cat] = true;
        } elseif (isset($categories[$cat]['subs'][$sub])) {
            $subs[$cat . '/' . $sub] = $cat;
        }
    }
    $subs = array_keys(array_filter($subs, static fn (string $cat): bool => !isset($whole[$cat])));
    return [...array_keys($whole), ...$subs];
}

/** The categories ("clothing") and subcategories ("clothing/tops") a member has muted. */
function muted_categories(?array $user): array
{
    $raw = is_string($user['muted_categories'] ?? null) ? $user['muted_categories'] : '';
    return array_values(array_filter(array_map('trim', explode(',', $raw)),
        static fn (string $v): bool => (bool) preg_match('~^[a-z0-9-]{1,50}(/[a-z0-9-]{1,50})?$~', $v)));
}

/** Escapes a word for a MySQL regular expression (works on MySQL 5.7, 8 and MariaDB). */
function mysql_regex_quote(string $text): string
{
    return strtr($text, [
        '\\' => '\\\\', '.' => '\.', '^' => '\^', '$' => '\$', '*' => '\*',
        '+' => '\+', '?' => '\?', '(' => '\(', ')' => '\)', '[' => '\[',
        ']' => '\]', '{' => '\{', '}' => '\}', '|' => '\|',
    ]);
}

/**
 * SQL that leaves out listings (aliased "l") a member has muted, and its bindings.
 * Returns ['', []] when nothing is muted.
 */
function muted_listing_filter(?array $user): array
{
    return muted_filter_sql($user, 'l', "l.title, l.description, l.swap_for, l.size, COALESCE(l.details, '')");
}

/** The same for wanted posts (aliased "w") on the wanted board. */
function muted_wanted_filter(?array $user): array
{
    return muted_filter_sql($user, 'w', 'w.title, w.description, w.size');
}

/**
 * Builds the filter for a table alias ("l" or "w", fixed in code) and its text columns
 * (also fixed in code, never from a request).
 */
function muted_filter_sql(?array $user, string $alias, string $textColumns): array
{
    $clauses = [];
    $params = [];
    $words = muted_words($user);
    if ($words) {
        $clauses[] = "NOT (CONCAT_WS(' ', {$textColumns}) REGEXP ?)";
        $params[] = '(^|[^[:alnum:]])(' . implode('|', array_map('mysql_regex_quote', $words)) . ')';
    }
    $whole = [];
    $subs = [];
    foreach (muted_categories($user) as $value) {
        if (str_contains($value, '/')) {
            $subs[] = $value;
        } else {
            $whole[] = $value;
        }
    }
    if ($whole) {
        $clauses[] = "{$alias}.category NOT IN (" . implode(',', array_fill(0, count($whole), '?')) . ')';
        array_push($params, ...$whole);
    }
    if ($subs) {
        $clauses[] = "CONCAT({$alias}.category, '/', {$alias}.subcategory) NOT IN (" . implode(',', array_fill(0, count($subs), '?')) . ')';
        array_push($params, ...$subs);
    }
    return [$clauses ? implode(' AND ', $clauses) : '', $params];
}

/** True when the text contains one of the words at the start of a word (case-insensitive). */
function muted_text_matches(string $text, array $words): bool
{
    if (!$words || $text === '') {
        return false;
    }
    $pattern = '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)) . ')/iu';
    return (bool) preg_match($pattern, $text);
}

/** The same check as muted_listing_filter(), for one listing row already loaded. */
function listing_is_muted(array $listing, ?array $user): bool
{
    $categories = muted_categories($user);
    $cat = (string) ($listing['category'] ?? '');
    if ($cat !== '' && (in_array($cat, $categories, true) || in_array($cat . '/' . ($listing['subcategory'] ?? ''), $categories, true))) {
        return true;
    }
    $details = $listing['details'] ?? '';
    if (is_string($details) && $details !== '') {
        $decoded = json_decode($details, true);
        $details = is_array($decoded) ? implode(' ', array_filter($decoded, 'is_string')) : $details;
    } elseif (is_array($details)) {
        $details = implode(' ', array_filter($details, 'is_string'));
    }
    $text = implode(' ', [
        (string) ($listing['title'] ?? ''), (string) ($listing['description'] ?? ''),
        (string) ($listing['swap_for'] ?? ''), (string) ($listing['size'] ?? ''), (string) $details,
    ]);
    return muted_text_matches($text, muted_words($user));
}
