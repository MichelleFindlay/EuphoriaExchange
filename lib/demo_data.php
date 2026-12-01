<?php
declare(strict_types=1);

/*
 * Example data for the read-only demo (demo.php). None of it is stored in the
 * database and nothing on the demo pages can change real data.
 * Dates are worked out from "now" so the demo always looks fresh.
 */

function demo_ago(int $hours): string
{
    return gmdate('Y-m-d H:i:s', time() - $hours * 3600);
}

/** Example members (by key). */
function demo_members(): array
{
    return [
        'sam'    => ['display_name' => 'Sam', 'pronouns' => 'they/them', 'since' => '-14 months'],
        'alex'   => ['display_name' => 'Alex', 'pronouns' => 'she/her', 'since' => '-8 months'],
        'jordan' => ['display_name' => 'Jordan', 'pronouns' => 'he/him', 'since' => '-2 years'],
        'riley'  => ['display_name' => 'Riley', 'pronouns' => 'she/they', 'since' => '-5 months'],
        'kit'    => ['display_name' => 'Kit', 'pronouns' => 'he/they', 'since' => '-1 year'],
    ];
}

/** Example events and places. */
function demo_meetups(): array
{
    $sat = new DateTimeImmutable('next saturday', site_tz());
    return [
        1 => ['id' => 1, 'kind' => 'event', 'name' => 'Winter Clothes Swap (example)',
            'location' => 'Community hall, Gloucester city centre',
            'when' => $sat->format('D j M') . ', 11:00–15:00', 'day' => $sat->format('j'), 'month' => $sat->format('M'),
            'repeats' => false,
            'description' => "Bring coats, jumpers and boots you don't wear any more and swap them for something that fits. Changing room available. Step-free access."],
        2 => ['id' => 2, 'kind' => 'event', 'name' => 'First Saturday Swap Shop (example)',
            'location' => 'Community centre, Stroud',
            'when' => 'First Saturday of the month, 12:00–16:00', 'day' => $sat->modify('+4 weeks')->format('j'),
            'month' => $sat->modify('+4 weeks')->format('M'), 'repeats' => true,
            'description' => 'A monthly swap with tea, cake and a quiet room. Books, clothes and gear all welcome.'],
        3 => ['id' => 3, 'kind' => 'place', 'name' => 'Friendly café meeting point (example)',
            'location' => 'Café near the bus station, Cheltenham',
            'when' => '', 'day' => '', 'month' => '', 'repeats' => false,
            'description' => 'Busy, well-lit and staff know us. A good spot for quick hand-overs during opening hours.'],
    ];
}

/** Example listings, shaped like rows from the listings table. */
function demo_listings(): array
{
    $l = function (int $id, string $member, string $cat, string $sub, string $title, string $kind, ?int $pence,
                   string $swapFor, ?string $condition, string $size, string $area, int $hoursAgo,
                   string $description, array $meetups = [], ?array $donation = null, bool $washed = false): array {
        return [
            'id' => $id, 'member' => $member, 'category' => $cat, 'subcategory' => $sub, 'title' => $title,
            'kind' => $kind, 'price_pence' => $pence, 'swap_for' => $swapFor, 'item_condition' => $condition,
            'size' => $size, 'area' => $area, 'show_area' => $area !== '' ? 1 : 0, 'created_at' => demo_ago($hoursAgo), 'description' => $description,
            'photo' => null,
            'charity_id' => null, 'charity_percent' => null, 'washed' => $washed ? 1 : 0,
            'status' => 'active', 'meetups' => $meetups, 'demo_favourites' => [0, 4, 8, 12, 3, 25, 0, 36, 2, 14, 1, 7][$id % 12],
            'demo_donation' => $donation ? ['percent' => $donation[0], 'charity' => ['name' => $donation[1]]] : null,
        ];
    };
    $charity = 'Local trans support group (example)';
    return [
        $l(1, 'alex', 'shoes', 'womens-large', 'Black ankle boots, UK 9', 'sell', 1200, '', 'like_new', 'UK 9 (wide fit)',
            'Kingsholm, Gloucester', 3, "Worn twice, just not my style after all. Block heel, comfy for walking. Happy to bring them to the clothes swap.", [1], [25, $charity]),
        $l(2, 'sam', 'gear', 'binders', 'Half-length binder, size M', 'free', null, '', 'good', 'M', 'Stroud', 7,
            "Washed and in good condition. A little stretched at the hem but still firm. It's no longer the right size for me, so I'd love it to go to someone who needs it.", [2], null, true),
        $l(3, 'jordan', 'clothing', 'formalwear', 'Navy blazer, 40R', 'swap', null, 'Smart trousers, 32" waist', 'good', '40R',
            'Gloucester city centre', 20, 'Great for interviews. Dry-cleaned and ready to go.', [1]),
        $l(4, 'riley', 'beauty', 'wigs', 'Shoulder-length auburn wig with stand', 'sell', 2500, '', 'like_new', 'Average cap',
            'Cheltenham', 26, "Heat-friendly synthetic fibre, washed and brushed out. The stand is included. I can meet at the café.", [3], [50, $charity]),
        $l(5, 'kit', 'books', 'memoirs', 'Bundle of five trans memoirs', 'swap', null, 'Any fiction by trans authors', 'good', '',
            'Tewkesbury', 30, 'A mix of paperbacks, all read once. Happy to split the bundle.', [2]),
        $l(6, 'alex', 'skills', 'makeup-lessons', 'Beginner makeup lesson (1 hour)', 'time', null, 'A coffee, or help with my CV', null, '',
            'Kingsholm, Gloucester', 40, "I'll show you the basics with your own makeup or mine (I bring new sponges and brushes). Relaxed and judgement-free.", [3]),
        $l(7, 'sam', 'home', 'furniture', 'Bedding set and two pans for a new place', 'free', null, '', 'good', 'Double',
            'Stroud', 52, "Moving out and these need a good home. Ideal if you're setting up somewhere new.", [2]),
        $l(8, 'jordan', 'accessories', 'glasses', 'Clear round glasses frames', 'sell', 500, '', 'like_new', '',
            'Gloucester city centre', 70, 'Frames only, so just add your own lenses at an optician. Medium size.'),
        $l(9, 'riley', 'clothing', 'dresses', 'Green wrap dress, size 16', 'sell', 800, '', 'good', 'UK 16',
            'Cheltenham', 96, 'Stretchy jersey, very flattering. Washed and ironed.', [1, 3], [10, $charity]),
        $l(10, 'kit', 'skills', 'voice', 'Voice practice buddy', 'time', null, 'Practice swaps: I help you, you help me', null, '',
            'Online or Tewkesbury', 120, 'Looking for someone to practise with once a week. Happy to share the exercises I use.'),
        $l(11, 'alex', 'tech', 'craft', 'Box of knitting wool and needles', 'free', null, '', 'good', '',
            'Kingsholm, Gloucester', 150, 'Lots of colours, plus a few patterns. Collection only.'),
        $l(12, 'sam', 'beauty', 'makeup', 'Sealed foundation, shade light-medium', 'sell', 600, '', 'new', '',
            'Stroud', 170, "Bought the wrong shade. Still sealed in the box, so it's within the house rules.", [2]),
    ];
}
