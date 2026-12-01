<?php
declare(strict_types=1);

/*
 * Optional charity donations on items for sale.
 * Admins switch the feature on, write a note for sellers and keep a list of charities.
 */

function charity_enabled(): bool
{
    return setting('charity_enabled') === '1';
}

/** Note shown to sellers, e.g. how to make the donation. */
function charity_info(): string
{
    return setting('charity_info') ?? '';
}

function active_charities(): array
{
    return db()->query('SELECT * FROM charities WHERE active = 1 ORDER BY name')->fetchAll();
}

/** Every charity, for the admin panel, with how many live listings use it. */
function all_charities(): array
{
    return db()->query(
        "SELECT c.*, (SELECT COUNT(*) FROM listings l WHERE l.charity_id = c.id AND l.status = 'active') AS listing_count
         FROM charities c ORDER BY c.active DESC, c.name"
    )->fetchAll();
}

function find_charity(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM charities WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/**
 * The donation on a listing, or null when there's nothing to show
 * (feature off, not for sale, or the charity was removed or hidden).
 * Returns ['percent' => int, 'charity' => array].
 */
function listing_donation(array $listing): ?array
{
    if (!charity_enabled() || $listing['kind'] !== 'sell' || !$listing['charity_id'] || !$listing['charity_percent']) {
        return null;
    }
    static $cache = [];
    $id = (int) $listing['charity_id'];
    $cache[$id] ??= find_charity($id) ?: false;
    if (!$cache[$id] || !$cache[$id]['active']) {
        return null;
    }
    return ['percent' => (int) $listing['charity_percent'], 'charity' => $cache[$id]];
}

/** Confirmed seller-reported donations, grouped by the charity name at the time. */
function charity_impact_totals(): array
{
    return db()->query(
        'SELECT charity_name, SUM(amount_pence) AS amount_pence, COUNT(*) AS donation_count
         FROM charity_donations GROUP BY charity_name ORDER BY charity_name'
    )->fetchAll();
}

/** Quick-pick percentages offered on the listing form (plus "No thanks" and "Other"). */
const DONATION_PRESETS = [10, 25, 50, 100];

/**
 * Reads the donation question from the listing form. Sellers must answer it
 * (even if the answer is "No thanks") whenever donations are switched on.
 * Returns [?int $charityId, ?int $percent, array $errors].
 */
function validate_donation(array $in, string $kind): array
{
    if ($kind !== 'sell' || !charity_enabled()) {
        return [null, null, []];
    }
    $charities = active_charities();
    if (!$charities) {
        return [null, null, []];
    }

    $choice = input($in, 'charity_choice', 10);
    if ($choice === '') {
        return [null, null, ['charity_choice' => 'Please choose whether to donate part of the sale. "No thanks" is fine.']];
    }
    if ($choice === '0') {
        return [null, null, []];
    }

    $errors = [];
    $pct = $choice === 'other' ? input($in, 'charity_other', 5) : $choice;
    if (!ctype_digit($pct) || (int) $pct < 1 || (int) $pct > 100) {
        $errors['charity_percent'] = 'Enter a percentage from 1 to 100.';
    }

    $charityId = count($charities) === 1 ? (int) $charities[0]['id'] : (int) input($in, 'charity_id', 10);
    if (!in_array($charityId, array_map('intval', array_column($charities, 'id')), true)) {
        $errors['charity_id'] = 'Choose which charity you\'re donating to.';
    }

    return [$charityId ?: null, ctype_digit($pct) ? (int) $pct : null, $errors];
}

/** Validates the admin add/edit charity form. Returns [array $data, array $errors]. */
function validate_charity(array $in): array
{
    $errors = [];
    $data = [
        'name'        => input($in, 'name', 120),
        'number'      => input($in, 'number', 40),
        'website'     => input($in, 'website', 255),
        'description' => input($in, 'description', 2000),
    ];
    if (mb_strlen($data['name']) < 2) {
        $errors['name'] = 'Enter the charity\'s name.';
    }
    if ($data['website'] !== '') {
        if (!preg_match('~^https?://~i', $data['website'])) {
            $data['website'] = 'https://' . $data['website'];
        }
        if (!filter_var($data['website'], FILTER_VALIDATE_URL)) {
            $errors['website'] = 'That doesn\'t look like a web address.';
        }
    }
    return [$data, $errors];
}
