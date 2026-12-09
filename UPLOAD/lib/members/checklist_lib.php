<?php
declare(strict_types=1);

/*
 * The first-visit checklist: a small panel for new members on the browse page and My
 * Listings (add your sizes, turn on push, read the safety tips, list your first item).
 * It goes away once every step is done, or when the member dismisses it.
 * Progress is kept in users.checklist ("safety", "dismissed").
 */

/** The member's checklist flags. */
function checklist_flags(array $user): array
{
    return array_values(array_filter(explode(',', (string) ($user['checklist'] ?? ''))));
}

/** Adds a flag ("safety" or "dismissed") to the member's checklist. */
function checklist_mark(int $userId, string $flag): void
{
    if (!in_array($flag, ['safety', 'dismissed'], true)) {
        return;
    }
    // Only flags from the fixed list above are ever stored.
    db()->prepare("UPDATE users SET checklist = TRIM(BOTH ',' FROM CONCAT(checklist, ',', ?))
                   WHERE id = ? AND FIND_IN_SET(?, checklist) = 0")->execute([$flag, $userId, $flag]);
}

/**
 * The steps for this member: [key => ['label', 'url', 'done']], or [] when the panel
 * shouldn't show (dismissed, or everything done).
 */
function checklist_steps(?array $user): array
{
    if ($user === null || !is_approved($user) || in_array('dismissed', checklist_flags($user), true)) {
        return [];
    }
    $uid = (int) $user['id'];
    $stmt = db()->prepare(
        "SELECT (SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?) AS push,
                (SELECT COUNT(*) FROM listings WHERE user_id = ? AND status NOT IN ('removed', 'draft')) AS listing_count"
    );
    $stmt->execute([$uid, $uid]);
    $counts = $stmt->fetch();
    $steps = [
        'sizes' => ['Add your sizes, so “Might fit me” can find things for you', 'account?section=sizes',
            trim(($user['size_clothing'] ?? '') . ($user['size_shoes'] ?? '') . ($user['size_gear'] ?? '')) !== ''],
        'push' => ['Turn on alerts for new messages on this phone or computer', 'account?section=notifications#push-notifications', (int) ($counts['push'] ?? 0) > 0],
        'safety' => ['Read the safety tips for meeting up', 'rules#safety', in_array('safety', checklist_flags($user), true)],
        'listing' => ['List your first item or skill', 'listing-form', (int) ($counts['listing_count'] ?? 0) > 0],
    ];
    if (!array_filter($steps, static fn (array $s): bool => !$s[2])) {
        return []; // all done
    }
    return array_map(static fn (array $s): array => ['label' => $s[0], 'url' => $s[1], 'done' => $s[2]], $steps);
}

/** The checklist panel. Already escaped; '' when there's nothing to show. */
/** Sections that can be folded away; which are folded is remembered on the device (a cookie, set by app.js). */
const COLLAPSIBLE_SECTIONS = ['checklist', 'recent', 'impact'];

/** True when this device has folded that section away. */
function section_collapsed(string $key): bool
{
    $folded = is_string($_COOKIE['collapsed'] ?? null) ? explode(',', $_COOKIE['collapsed']) : [];
    return in_array($key, COLLAPSIBLE_SECTIONS, true) && in_array($key, $folded, true);
}

function render_checklist(?array $user, string $return): string
{
    $steps = checklist_steps($user);
    if (!$steps) {
        return '';
    }
    $done = count(array_filter($steps, static fn (array $s): bool => $s['done']));
    // A <details>, so it can be folded away (it works without JavaScript; app.js remembers the choice).
    $html = '<details class="checklist collapsible" data-collapsible="checklist"' . (section_collapsed('checklist') ? '' : ' open') . '>'
        . '<summary class="checklist-head"><h2 id="checklist-title">Getting started</h2>'
        . '<span class="meta">' . $done . ' of ' . count($steps) . ' done</span></summary><ul>';
    foreach ($steps as $step) {
        $html .= '<li class="' . ($step['done'] ? 'is-done' : '') . '">'
            . '<span class="checklist-mark" aria-hidden="true">' . ($step['done'] ? '&#10003;' : '') . '</span>'
            . ($step['done']
                ? '<span>' . e($step['label']) . ' <span class="sr-only">(done)</span></span>'
                : '<a href="' . e($step['url']) . '">' . e($step['label']) . '</a>')
            . '</li>';
    }
    return $html . '</ul><form method="post" action="checklist-action" class="inline">' . csrf_field()
        . '<input type="hidden" name="return" value="' . e($return) . '">'
        . '<button type="submit" class="link-button" name="action" value="dismiss">Hide this</button></form></details>';
}
