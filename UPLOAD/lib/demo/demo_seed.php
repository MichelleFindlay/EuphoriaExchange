<?php
declare(strict_types=1);

/*
 * Example data for the demo (written to the demo_ tables only; see demo_lib.php).
 * Everything here is made up. Emails use the reserved example.invalid domain, and the
 * accounts have random passwords, so nobody can sign in to them directly.
 * Dates are relative to now, and the data is rebuilt daily.
 */

function demo_seed(PDO $pdo): void
{
    $ago = fn (float $hours): string => gmdate('Y-m-d H:i:s', (int) (time() - $hours * 3600));
    $ahead = fn (float $hours): string => gmdate('Y-m-d H:i:s', (int) (time() + $hours * 3600));
    $ins = function (string $table, array $row) use ($pdo): int {
        $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        return (int) $pdo->lastInsertId();
    };

    /* ---------- Settings for the demo world ---------- */
    foreach ([
        'wanted_enabled' => '1', 'charity_enabled' => '1', 'public_meetups' => '1', 'members_only' => '0',
        'require_approval' => '0', 'require_member_approval' => '0', 'demo_enabled' => '1',
        'smtp_enabled' => '0', 'contact_email' => 'hello@example.invalid',
    ] as $name => $value) {
        $ins('settings', ['name' => $name, 'value' => $value]);
    }

    /* ---------- Members (the first is the example profile visitors use) ---------- */
    $member = function (string $username, string $name, string $pronouns, string $area, string $about, float $joinedDaysAgo, array $extra = []) use ($ins, $ago): int {
        return $ins('users', array_merge([
            'username' => $username, 'email' => $username . '@example.invalid',
            'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            'display_name' => $name, 'pronouns' => $pronouns, 'area' => $area, 'profile_text' => $about,
            'profile_area_visible' => 1, 'approval' => 'approved', 'email_verified_at' => $ago($joinedDaysAgo * 24),
            'created_at' => $ago($joinedDaysAgo * 24), 'last_seen_at' => $ago(1),
        ], $extra));
    };
    $alex = $member('alex_demo', 'Alex', 'she/they', 'Kingsholm, Gloucester',
        'Hi! I swap clothes and make-up I no longer use, and I give voice practice sessions. Happy to meet at swap events.', 240,
        ['size_clothing' => 'UK 14, M', 'size_shoes' => 'UK 8, EU 42', 'size_gear' => 'M', 'profile_photo' => 'demo-avatar-alex.svg']);
    $sam = $member('sam_demo', 'Sam', 'they/them', 'Stroud', 'Clearing out after a move. Everything washed and honestly described.', 420, ['profile_photo' => 'demo-avatar-sam.svg']);
    $jordan = $member('jordan_demo', 'Jordan', 'he/him', 'Gloucester city centre', 'Suits, books and tech. Always happy to help with CVs.', 700, ['profile_photo' => 'demo-avatar-jordan.svg']);
    $riley = $member('riley_demo', 'Riley', 'she/her', 'Cheltenham', 'Wig fan and craft hoarder. Ask me anything about wig care!', 150, ['profile_photo' => 'demo-avatar-riley.svg']);
    $kit = $member('kit_demo', 'Kit', 'he/they', 'Tewkesbury', 'Musician, voice practice buddy and occasional lift-giver.', 365, ['profile_photo' => 'demo-avatar-kit.svg']);

    /* ---------- Charity, events and places ---------- */
    $charity = $ins('charities', ['name' => 'Local trans support group (example)', 'number' => '1234567',
        'website' => 'https://example.invalid', 'description' => 'An example charity for the demo.']);
    $nextSat = new DateTimeImmutable('next saturday 11:00', site_tz());
    $winterSwap = $ins('meetups', ['kind' => 'event', 'name' => 'Winter Clothes Swap', 'location' => 'Community hall, Gloucester city centre',
        'description' => 'Bring clothes you no longer wear and swap them for something that fits. Changing room available. Step-free access.',
        'starts_at' => $nextSat->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'ends_at' => $nextSat->modify('+4 hours')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
    $monthly = $ins('meetups', ['kind' => 'event', 'name' => 'First Saturday Swap Shop', 'location' => 'Community centre, Stroud',
        'description' => 'A monthly swap with tea, cake and a quiet room.', 'repeat_rule' => 'monthly', 'repeat_weekday' => 6,
        'repeat_week' => 1, 'start_time' => '12:00:00', 'end_time' => '16:00:00']);
    $cafe = $ins('meetups', ['kind' => 'place', 'name' => 'Friendly café meeting point', 'location' => 'Café near the bus station, Cheltenham',
        'description' => 'Busy, well-lit and the staff know us. Good for quick hand-overs during opening hours.']);

    /* ---------- Listings in every category ---------- */
    $listing = function (int $owner, string $cat, string $sub, string $title, string $kind, ?int $pence, string $condition, string $size,
                         string $description, float $hoursAgo, array $details = [], array $extra = []) use ($ins, $ago): int {
        return $ins('listings', array_merge([
            'user_id' => $owner, 'category' => $cat, 'subcategory' => $sub, 'title' => $title, 'description' => $description,
            'kind' => $kind, 'price_pence' => $kind === 'sell' ? $pence : null, 'item_condition' => $condition !== '' ? $condition : null,
            'size' => $size, 'details' => $details ? json_encode($details) : null, 'area' => '', 'show_area' => 0, 'status' => 'active',
            'created_at' => $ago($hoursAgo), 'updated_at' => $ago($hoursAgo), 'availability_confirmed_at' => $ago($hoursAgo),
        ], $extra));
    };
    $at = fn (string $area) => ['area' => $area, 'show_area' => 1, 'area_precision' => 'exact', 'area_shown' => $area];
    $L = [];
    // Clothing
    $L['blazer'] = $listing($jordan, 'clothing', 'formalwear', 'Navy blazer, perfect for interviews', 'sell', 1500, 'good', '40R', 'Dry-cleaned and ready to go. Fits true to size.', 20, ['brand' => 'Next', 'colour' => 'navy']);
    $L['dress'] = $listing($riley, 'clothing', 'dresses', 'Green wrap dress', 'sell', 800, 'good', 'UK 16', 'Stretchy jersey, very flattering. Washed and ironed.', 96, ['brand' => 'Monki', 'colour' => 'green'], $at('Cheltenham'));
    $L['jeans'] = $listing($alex, 'clothing', 'trousers', 'High-waisted mom jeans', 'swap', null, 'like_new', 'UK 14', 'Worn twice. Would love a top or a skirt in return.', 30, ['brand' => "Levi's", 'colour' => 'light blue'], ['swap_for' => 'A top or skirt, size 14']);
    $L['coat'] = $listing($sam, 'clothing', 'outerwear', 'Warm winter parka', 'free', null, 'fair', 'L', 'A few marks on the cuffs but very warm. Free to a good home.', 50, ['colour' => 'olive']);
    $L['pyjamas'] = $listing($kit, 'clothing', 'nightwear', 'Soft flannel pyjama set', 'sell', 600, 'like_new', 'M', 'Barely worn, washed.', 140, ['brand' => 'Primark', 'colour' => 'tartan']);
    // Shoes
    $L['boots'] = $listing($alex, 'shoes', 'womens-large', 'Black ankle boots', 'sell', 1200, 'like_new', 'UK 9', 'Worn twice, just not my style after all. Block heel, comfy for walking.', 3, ['brand' => 'Dr. Martens', 'heel_height' => '4 cm'], $at('Kingsholm, Gloucester') + ['charity_id' => $charity, 'charity_percent' => 25]);
    $L['loafers'] = $listing($jordan, 'shoes', 'mens-small', 'Brown leather loafers', 'sell', 1000, 'good', 'UK 6', 'Smart and comfortable. Re-soled last year.', 70, ['brand' => 'Clarks']);
    $L['heels'] = $listing($riley, 'shoes', 'boots-heels', 'Silver party heels', 'swap', null, 'good', 'EU 43', 'Worn to one party. Would swap for flats in the same size.', 110, ['heel_height' => '8 cm'], ['swap_for' => 'Flats, EU 43']);
    // Gender-affirming gear
    $L['binder'] = $listing($sam, 'gear', 'binders', 'Half-length binder', 'free', null, 'good', 'M', 'Washed and in good condition. A little stretched at the hem but still firm. No longer my size.', 7, ['brand_model' => 'gc2b'], ['washed' => 1]);
    $L['forms'] = $listing($riley, 'gear', 'breast-forms', 'Silicone breast forms', 'sell', 2500, 'like_new', 'Cup C', 'Used a handful of times, cleaned and stored in their case.', 60, ['included_parts' => 'Storage case']);
    $L['gaff'] = $listing($kit, 'gear', 'gaffs', 'Tucking gaff, washed', 'sell', 500, 'good', 'S', 'Washed, elastic still firm, no marks.', 200, [], ['washed' => 1]);
    // Hair and beauty
    $L['wig'] = $listing($riley, 'beauty', 'wigs', 'Shoulder-length auburn wig with stand', 'sell', 2500, 'like_new', '', 'Heat-friendly fibre, washed and brushed out. Stand included.', 26, ['brand' => 'Ellen Wille', 'hair_length_cap_size' => 'Shoulder, average cap', 'heat_safe' => 'Yes'], $at('Cheltenham') + ['charity_id' => $charity, 'charity_percent' => 50]);
    $L['foundation'] = $listing($alex, 'beauty', 'makeup', 'Sealed foundation, light-medium', 'sell', 600, 'new', '', 'Bought the wrong shade. Still sealed, so within the house rules.', 170, ['brand' => 'Maybelline', 'shade' => 'Light-medium']);
    $L['trimmer'] = $listing($jordan, 'beauty', 'grooming', 'Beard trimmer kit', 'free', null, 'good', '', 'Works perfectly, all combs included.', 80, ['brand' => 'Philips', 'device_status_accessories' => 'Tested, all combs and charger']);
    // Accessories
    $L['bag'] = $listing($riley, 'accessories', 'bags', 'Mini backpack with sequin bow', 'sell', 3000, 'like_new', '', 'Gorgeous and roomy. Barely used.', 40, ['brand' => 'Loungefly', 'accessory_colour' => 'pink']);
    $L['glasses'] = $listing($jordan, 'accessories', 'glasses', 'Clear round glasses frames', 'sell', 500, 'like_new', '', 'Frames only, add your own lenses. Medium size.', 90);
    $L['necklace'] = $listing($sam, 'accessories', 'jewellery', 'Silver key pendant necklace', 'sell', 1500, 'good', '', 'Sterling silver, 45 cm chain.', 120, ['accessory_material' => 'Sterling silver']);
    // Books and media
    $L['memoirs'] = $listing($kit, 'books', 'memoirs', 'Bundle of five trans memoirs', 'swap', null, 'good', '', 'Paperbacks, all read once. Happy to split the bundle.', 30, ['author' => 'Various', 'format' => 'Paperback'], ['swap_for' => 'Any fiction by trans authors']);
    $L['voicebook'] = $listing($alex, 'books', 'self-help', 'Voice training workbook', 'free', null, 'good', '', 'Some pencil notes inside. Really helped me.', 210, ['format' => 'Paperback']);
    $L['zines'] = $listing($riley, 'books', 'zines', 'Hand-made zine collection', 'sell', 400, 'good', '', 'Six local zines from the last two years.', 260);
    // Home and living
    $L['bedding'] = $listing($sam, 'home', 'furniture', 'Double bedding set and two pans', 'free', null, 'good', 'Double', 'Moving out. Ideal if you are setting up somewhere new.', 52, [], $at('Stroud'));
    $L['kettle'] = $listing($jordan, 'home', 'appliances', 'Cordless kettle', 'sell', 800, 'good', '', 'Descaled and working well.', 150, ['brand' => 'Russell Hobbs', 'appliance_tested' => 'Yes']);
    $L['flag'] = $listing($kit, 'home', 'decor', 'Large trans pride flag', 'free', null, 'like_new', '', 'Flown once at a march. 150 x 90 cm.', 45);
    // Skills and services (time-swaps)
    $L['voice'] = $listing($alex, 'skills', 'voice', 'Voice practice buddy', 'time', null, '', '', 'Happy to practise together once a week, online or at the café.', 15, ['service_mode' => 'Either', 'availability' => 'Weekday evenings'], ['swap_for' => 'A coffee, or help with my CV']);
    $L['cv'] = $listing($jordan, 'skills', 'cv', 'CV and interview help', 'time', null, '', '', 'I review CVs and run mock interviews. Ten years in recruitment.', 100, ['service_mode' => 'Online', 'session_length' => 'About an hour']);
    $L['lift'] = $listing($kit, 'skills', 'lifts', 'Lifts to appointments', 'time', null, '', '', 'Can drive to clinics in Gloucester and Cheltenham on weekdays.', 75, ['availability' => 'Weekdays']);
    // Tech and hobbies
    $L['keyboard'] = $listing($jordan, 'tech', 'phones', 'Gaming keyboard', 'sell', 2000, 'good', '', 'Mechanical, RGB, all keys work.', 35, ['make_model' => 'Razer BlackWidow', 'device_status' => 'Tested']);
    $L['wool'] = $listing($riley, 'tech', 'craft', 'Box of knitting wool and needles', 'free', null, 'good', '', 'Lots of colours, plus a few patterns.', 150, ['craft_quantity_material' => 'Wool, about 20 balls']);
    $L['ukulele'] = $listing($kit, 'tech', 'instruments', 'Soprano ukulele', 'sell', 1800, 'good', '', 'Holds tune well, comes with a soft case.', 65, ['make_model' => 'Mahalo', 'instrument_status' => 'Tested, new strings']);
    $L['sold'] = $listing($alex, 'clothing', 'tops', 'Striped Breton top', 'sell', 500, 'good', 'M', 'Sold at the last swap.', 400, [], ['status' => 'done']);
    // A draft Alex is still writing (only Alex sees it: "View drafts" on the listing form).
    $listing($alex, 'clothing', 'outerwear', 'Purple faux-fur coat', 'sell', 2000, 'good', 'UK 14', 'Really warm, one button a bit loose. Still deciding on the price.', 6, ['colour' => 'purple'], ['status' => 'draft']);
    // Recent price drops ("was £30"), so the price history shows on cards and listings.
    $pdo->prepare('UPDATE listings SET was_price_pence = ?, price_dropped_at = ? WHERE id = ?')->execute([3000, $ago(20), $L['wig']]);
    $pdo->prepare('UPDATE listings SET was_price_pence = ?, price_dropped_at = ? WHERE id = ?')->execute([2500, $ago(70), $L['keyboard']]);

    // Photos: a built-in illustration for every example listing (images/demo/demo-<name>.svg).
    $setPhoto = $pdo->prepare('UPDATE listings SET photo = ? WHERE id = ?');
    $addPhoto = $pdo->prepare('INSERT INTO listing_photos (listing_id, file, alt_text, position) VALUES (?, ?, ?, 0)');
    // Photo descriptions for screen readers, as listers would write them (the rest use the generated text).
    $photoDescriptions = [
        'boots' => 'Black leather ankle boots with a chunky block heel, side view',
        'binder' => 'Black half-length binder laid flat, slight stretching at the hem',
        'wig' => 'Shoulder-length auburn wig with a soft wave, on a white stand',
        'dress' => 'Green jersey wrap dress on a hanger',
        'heels' => 'Pair of silver strappy heels',
        'bag' => 'Small pink backpack with a sequin bow on the front',
        'blazer' => 'Navy single-breasted blazer, front view',
    ];
    foreach ($L as $key => $listingId) {
        $file = 'demo-' . ($key === 'sold' ? 'breton' : $key) . '.svg';
        if (is_file(dirname(__DIR__, 2) . '/images/demo/' . $file)) {
            $setPhoto->execute([$file, $listingId]);
            $addPhoto->execute([$listingId, $file, $photoDescriptions[$key] ?? '']);
        }
    }
    // Two more photos for every listing (three in all), so the gallery, thumbnails and photo viewer have something to show.
    $addMorePhotos = $pdo->prepare('INSERT INTO listing_photos (listing_id, file, alt_text, position) VALUES (?, ?, ?, ?)');
    foreach ([
        'blazer' => [['demo-blazer-2.svg', 'The label inside the blazer: Next, size 40R'],
                     ['demo-blazer-3.svg', 'The back of the blazer, with its single centre vent']],
        'dress' => [['demo-dress-2.svg', 'The back of the dress on its hanger'],
                    ['demo-dress-3.svg', 'Close-up of the wrap tie at the waist']],
        'jeans' => [['demo-jeans-2.svg', 'The back of the jeans, showing both back pockets'],
                    ['demo-jeans-3.svg', 'The leather patch on the back waistband, size 14']],
        'coat' => [['demo-coat-2.svg', 'Close-up of the cuff, with a few small marks'],
                   ['demo-coat-3.svg', 'The inside of the parka, showing the warm quilted lining']],
        'pyjamas' => [['demo-pyjamas-2.svg', 'The pyjama top laid out, with its buttons and chest pocket'],
                      ['demo-pyjamas-3.svg', 'Close-up of the soft red tartan flannel']],
        'boots' => [['demo-boots-2.svg', 'The boots from behind, showing the block heel and grippy tread'],
                    ['demo-boots-3.svg', 'One boot from the side, showing the full-length zip']],
        'loafers' => [['demo-loafers-2.svg', 'The soles, re-soled last year with plenty of tread'],
                      ['demo-loafers-3.svg', 'The loafers from above, showing the leather strap across each']],
        'heels' => [['demo-heels-2.svg', 'The pair of silver heels from the front, showing the straps'],
                    ['demo-heels-3.svg', 'The soles, showing only light wear from one party']],
        'binder' => [['demo-binder-2.svg', 'The back of the binder, laid flat'],
                     ['demo-binder-3.svg', 'Close-up of the hem, where it has stretched a little']],
        'forms' => [['demo-forms-2.svg', 'The purple storage case the forms come in'],
                    ['demo-forms-3.svg', 'One form from the side, showing its natural shape']],
        'gaff' => [['demo-gaff-2.svg', 'The back of the gaff'],
                   ['demo-gaff-3.svg', 'The waistband stretched out, showing the elastic is still firm']],
        'wig' => [['demo-wig-2.svg', 'The wig from the side, showing the soft wave'],
                  ['demo-wig-3.svg', 'The wig stand on its own, which is included']],
        'foundation' => [['demo-foundation-2.svg', 'The back of the bottle, with the seal still unbroken'],
                         ['demo-foundation-3.svg', 'A swatch of the shade, Light-medium, on the box']],
        'trimmer' => [['demo-trimmer-2.svg', 'All the combs that come with the trimmer'],
                      ['demo-trimmer-3.svg', 'The trimmer standing in its charging stand, with the cable']],
        'bag' => [['demo-bag-2.svg', 'The back of the backpack, with its padded straps'],
                  ['demo-bag-3.svg', 'Inside the backpack: one roomy section and a zip pocket']],
        'glasses' => [['demo-glasses-2.svg', 'The frames from the side, showing the arm and hinge'],
                      ['demo-glasses-3.svg', 'The frames in a hard case']],
        'necklace' => [['demo-necklace-2.svg', 'Close-up of the silver key pendant'],
                       ['demo-necklace-3.svg', 'The clasp, stamped 925 for sterling silver']],
        'memoirs' => [['demo-memoirs-2.svg', 'The five spines, all in good condition'],
                      ['demo-memoirs-3.svg', 'One of the books open, with clean pages']],
        'voicebook' => [['demo-voicebook-2.svg', 'Inside the workbook, with a few pencil notes in the margin'],
                        ['demo-voicebook-3.svg', 'The back cover of the workbook']],
        'zines' => [['demo-zines-2.svg', 'All six zines laid out'],
                    ['demo-zines-3.svg', 'One zine open, with hand-drawn pages']],
        'bedding' => [['demo-bedding-2.svg', 'The duvet cover and pillowcases, folded'],
                      ['demo-bedding-3.svg', 'The two pans, which have plenty of life left']],
        'kettle' => [['demo-kettle-2.svg', 'Inside the kettle, freshly descaled'],
                     ['demo-kettle-3.svg', 'The power base and its cable']],
        'flag' => [['demo-flag-2.svg', 'The flag laid flat, showing its full size'],
                   ['demo-flag-3.svg', 'Close-up of the brass eyelets for hanging']],
        'voice' => [['demo-voice-2.svg', 'A video call on a laptop: practising online'],
                    ['demo-voice-3.svg', 'Two coffees on a café table: practising in person']],
        'cv' => [['demo-cv-2.svg', 'A table set up for a mock interview, with two chairs'],
                 ['demo-cv-3.svg', 'A CV on screen with suggested changes marked up']],
        'lift' => [['demo-lift-2.svg', 'A map with a route to the clinic'],
                   ['demo-lift-3.svg', 'A calendar with weekdays marked as available']],
        'keyboard' => [['demo-keyboard-2.svg', 'Close-up of the keys, lit up in rainbow colours'],
                       ['demo-keyboard-3.svg', 'The keyboard from the side, with its braided cable']],
        'wool' => [['demo-wool-2.svg', 'The box, full of wool in lots of colours'],
                   ['demo-wool-3.svg', 'The knitting patterns that come with the wool']],
        'ukulele' => [['demo-ukulele-2.svg', 'The ukulele in its soft black case'],
                      ['demo-ukulele-3.svg', 'Close-up of the tuning pegs and new strings']],
        'sold' => [['demo-breton-2.svg', 'The back of the striped top'],
                   ['demo-breton-3.svg', 'Close-up of the wide boat neckline']],
    ] as $key => $morePhotos) {
        foreach ($morePhotos as $i => [$file, $description]) {
            if (isset($L[$key]) && is_file(dirname(__DIR__, 2) . '/images/demo/' . $file)) {
                $addMorePhotos->execute([$L[$key], $file, $description, $i + 1]);
            }
        }
    }

    $link = $pdo->prepare('INSERT INTO listing_meetups (listing_id, meetup_id) VALUES (?, ?)');
    foreach ([[$L['boots'], $winterSwap], [$L['jeans'], $winterSwap], [$L['binder'], $monthly], [$L['wig'], $cafe], [$L['voice'], $cafe], [$L['memoirs'], $monthly]] as [$lid, $mid]) {
        $link->execute([$lid, $mid]);
    }

    /* ---------- Favourites (the counts on the hearts) ---------- */
    $fav = $pdo->prepare('INSERT INTO saved_listings (user_id, listing_id) VALUES (?, ?)');
    foreach ([
        [$alex, $L['wig']], [$alex, $L['bag']], [$alex, $L['binder']], [$alex, $L['ukulele']],
        [$sam, $L['boots']], [$jordan, $L['boots']], [$riley, $L['boots']], [$kit, $L['bag']], [$sam, $L['bag']],
        [$jordan, $L['wig']], [$kit, $L['wig']], [$sam, $L['voice']], [$riley, $L['keyboard']],
    ] as $pair) {
        $fav->execute($pair);
    }

    /* ---------- Conversations, an offer and meet-up plans ---------- */
    $msg = function (int $listingId, int $from, int $to, string $body, float $hoursAgo, bool $read = true, string $flags = '') use ($ins, $ago): void {
        $ins('messages', ['listing_id' => $listingId, 'sender_id' => $from, 'recipient_id' => $to, 'body' => $body,
            'risk_flags' => $flags, 'created_at' => $ago($hoursAgo), 'read_at' => $read ? $ago($hoursAgo - 0.1) : null]);
    };
    // Alex asks Sam about the binder; a meet-up is planned and completed.
    $msg($L['binder'], $alex, $sam, 'Hi Sam! Is the binder still available? I could come to the swap shop.', 30);
    $samYes = $ins('messages', ['listing_id' => $L['binder'], 'sender_id' => $sam, 'recipient_id' => $alex,
        'body' => 'Yes it is! See you at the First Saturday Swap Shop? I\'ll be by the door from 11.', 'created_at' => $ago(29), 'read_at' => $ago(28.9)]);
    $ins('message_stars', ['user_id' => $alex, 'message_id' => $samYes, 'created_at' => $ago(28.9)]); // the agreed time, starred
    $ins('message_reactions', ['message_id' => $samYes, 'user_id' => $alex, 'reaction' => '🙏', 'created_at' => $ago(28.9)]);
    $msg($L['binder'], $alex, $sam, 'Perfect, see you there. Thank you!', 28);
    // GIFs (the GIF button by the message box): real ones from GIPHY when the site has a key, or the demo's own.
    $gifs = demo_gifs();
    $gifMessage = function (int $listingId, int $from, int $to, array $gif, float $hoursAgo) use ($ins, $ago): void {
        $id = $ins('messages', ['listing_id' => $listingId, 'sender_id' => $from, 'recipient_id' => $to, 'body' => '',
            'created_at' => $ago($hoursAgo), 'read_at' => $ago($hoursAgo - 0.1)]);
        $ins('message_photos', ['message_id' => $id, 'file' => $gif[0], 'alt_text' => $gif[1], 'position' => 0]);
    };
    $gifMessage($L['binder'], $sam, $alex, $gifs['party'], 27.9);
    $proposal = $ins('meetup_proposals', ['listing_id' => $L['binder'], 'proposer_id' => $alex, 'recipient_id' => $sam, 'meetup_id' => $monthly,
        'meetup_name' => 'First Saturday Swap Shop', 'starts_at' => $ago(6), 'location' => 'Community centre, Stroud',
        'status' => 'completed', 'proposer_completed_at' => $ago(4), 'recipient_completed_at' => $ago(3), 'created_at' => $ago(28)]);
    $ins('swap_feedback', ['proposal_id' => $proposal, 'from_user_id' => $sam, 'to_user_id' => $alex]);
    // Jordan makes an offer on Alex's boots, and Alex has countered.
    $msg($L['boots'], $jordan, $alex, 'Hi Alex, love these boots! Would you take £9?', 5, true);
    $first = $ins('listing_offers', ['listing_id' => $L['boots'], 'buyer_id' => $jordan, 'seller_id' => $alex, 'made_by' => 'buyer',
        'amount_pence' => 900, 'status' => 'countered', 'created_at' => $ago(5), 'responded_at' => $ago(4)]);
    // Each offer is shown as a card on its message (offer_id), where it's answered.
    $ins('messages', ['listing_id' => $L['boots'], 'sender_id' => $jordan, 'recipient_id' => $alex, 'offer_id' => $first,
        'body' => 'Offer: Jordan offered £9 for “Black ankle boots” (asking £12).', 'created_at' => $ago(5), 'read_at' => $ago(4.9)]);
    $counter = $ins('listing_offers', ['listing_id' => $L['boots'], 'buyer_id' => $jordan, 'seller_id' => $alex, 'made_by' => 'seller',
        'amount_pence' => 1100, 'status' => 'pending', 'parent_id' => $first, 'created_at' => $ago(4)]);
    $ins('messages', ['listing_id' => $L['boots'], 'sender_id' => $alex, 'recipient_id' => $jordan, 'offer_id' => $counter,
        'body' => 'Counter-offer: Alex suggested £11 for “Black ankle boots” instead of £9.', 'created_at' => $ago(4), 'read_at' => $ago(3.9)]);
    // Someone pushing an unsafe payment, so the scam warning shows.
    $msg($L['jeans'], $kit, $alex, 'Hey, can you send a £5 deposit first by PayPal friends and family to hold them?', 2, false, 'deposit,unsafe_payment');
    // ...with a link to another website: clicking it shows the "You're leaving" warning page.
    $msg($L['jeans'], $kit, $alex, 'Or pay here, it\'s quicker: https://paypal-checkout.example/deposit?ref=jeans', 1.9, false, 'deposit,link');

    // Alex asks Riley about her party bundle (and her wig); they've met at the café, so
    // Alex sees the "How did your meet-up go?" check-in.
    $bundle = $ins('bundles', ['user_id' => $riley, 'title' => 'Party outfit bundle', 'price_pence' => 3500,
        'description' => 'Dress, heels and bag that go together. I\'d love them to go as a set.', 'created_at' => $ago(36)]);
    foreach ([$L['dress'], $L['heels'], $L['bag']] as $position => $listingId) {
        $ins('bundle_listings', ['bundle_id' => $bundle, 'listing_id' => $listingId, 'position' => $position]);
    }
    $ins('messages', ['listing_id' => $L['dress'], 'sender_id' => $alex, 'recipient_id' => $riley,
        'body' => 'Hi Riley! I\'d love the whole bundle, and could I see the wig too?', 'listing_refs' => (string) $L['wig'],
        'bundle_id' => $bundle, 'created_at' => $ago(9), 'read_at' => $ago(8.5)]);
    $msg($L['dress'], $riley, $alex, 'Of course! Shall we meet at the café this afternoon?', 8);
    // Riley shares the café as a card (the pin by the message box), and Alex has starred it.
    $cafeCard = $ins('messages', ['listing_id' => $L['dress'], 'sender_id' => $riley, 'recipient_id' => $alex,
        'body' => '📍 Friendly café meeting point', 'meetup_id' => $cafe, 'created_at' => $ago(7.9), 'read_at' => $ago(7.8)]);
    $ins('message_stars', ['user_id' => $alex, 'message_id' => $cafeCard, 'created_at' => $ago(7.8)]);
    $ins('message_reactions', ['message_id' => $cafeCard, 'user_id' => $alex, 'reaction' => '🎉', 'created_at' => $ago(7.8)]);
    $msg($L['dress'], $alex, $riley, 'Perfect, see you there.', 7.5);
    $gifMessage($L['dress'], $riley, $alex, $gifs['hearts'], 7.45);
    $ins('meetup_proposals', ['listing_id' => $L['dress'], 'proposer_id' => $riley, 'recipient_id' => $alex, 'meetup_id' => $cafe,
        'meetup_name' => 'Friendly café meeting point', 'starts_at' => $ago(2), 'location' => 'Café near the bus station, Cheltenham',
        'status' => 'accepted', 'checkin_sent_at' => $ago(1), 'created_at' => $ago(7.5), 'updated_at' => $ago(7)]);
    // An older conversation Alex has archived.
    $msg($L['sold'], $sam, $alex, 'Is the Breton top still around?', 380);
    $msg($L['sold'], $alex, $sam, 'Sorry, it went at the swap!', 379);
    $ins('conversation_states', ['user_id' => $alex, 'listing_id' => $L['sold'], 'other_id' => $sam, 'archived' => 1, 'updated_at' => $ago(300)]);
    // A conversation Alex has snoozed until tomorrow (Messages → Snoozed), about Alex's own boots (the Selling filter).
    $msg($L['boots'], $sam, $alex, 'If Jordan doesn\'t take the boots, could I have first refusal?', 3);
    $ins('conversation_states', ['user_id' => $alex, 'listing_id' => $L['boots'], 'other_id' => $sam, 'archived' => 0, 'updated_at' => $ago(2.5),
        'snoozed_until' => $ahead(18), 'snoozed_at' => $ago(2.5)]);
    // Alex's own quick replies, shown first under the message box (Quick replies → Edit your replies).
    // Jordan links another of Alex's listings, which shows as a card; Alex keeps a private note.
    $msg($L['boots'], $jordan, $alex, 'Also, is this still going? listing?id=' . $L['foundation'], 3.5);
    $ins('conversation_states', ['user_id' => $alex, 'listing_id' => $L['boots'], 'other_id' => $jordan, 'archived' => 0,
        'updated_at' => '2000-01-01 00:00:00', 'note' => 'Prefers Saturdays. Said they\'d bring a bag for the boots.']);
    // Alex has muted Kit's pushy conversation: the unread count shows grey and isn't in the badge.
    $ins('conversation_states', ['user_id' => $alex, 'listing_id' => $L['jeans'], 'other_id' => $kit, 'archived' => 0,
        'updated_at' => '2000-01-01 00:00:00', 'muted' => 1]);
    $ins('member_quick_replies', ['user_id' => $alex, 'body' => 'Still available! I can meet at the swap shop on Saturday.', 'created_at' => $ago(200)]);
    $ins('member_quick_replies', ['user_id' => $alex, 'body' => 'I\'m on a break this week, back in touch soon.', 'created_at' => $ago(150)]);

    /* ---------- An announcement ---------- */
    $ins('announcements', ['body' => 'The Winter Clothes Swap is next Saturday at the community hall, with a changing room and free tea.',
        'link_url' => 'meetups', 'audience' => 'everyone', 'created_at' => $ago(12)]);

    /* ---------- Wanted posts ---------- */
    $wanted = $ins('wanted_posts', ['user_id' => $alex, 'category' => 'beauty', 'subcategory' => 'wigs', 'title' => 'Wig stand or foam head',
        'description' => 'Looking for a wig stand, any style. Happy to swap or pay a little.', 'size' => '', 'area' => 'Gloucester',
        'needed_by' => (new DateTimeImmutable('+14 days', site_tz()))->format('Y-m-d'), 'created_at' => $ago(48)]);
    $ins('wanted_offers', ['wanted_id' => $wanted, 'listing_id' => $L['wig'], 'user_id' => $riley]);
    $ins('wanted_posts', ['user_id' => $riley, 'category' => 'gear', 'subcategory' => 'binders', 'title' => 'Binder, size L',
        'description' => 'Any colour, half or full length.', 'size' => 'L', 'area' => 'Cheltenham', 'created_at' => $ago(20)]);
    $ins('wanted_posts', ['user_id' => $jordan, 'category' => 'skills', 'subcategory' => 'lifts', 'title' => 'Lift to a clinic appointment',
        'description' => 'Need a lift to Gloucester Royal on a weekday morning next week.', 'area' => 'Gloucester', 'created_at' => $ago(10)]);

    /* ---------- The example member's other bits ---------- */
    $ins('saved_searches', ['user_id' => $alex, 'name' => 'Size UK 9 shoes', 'criteria' => json_encode(['cat' => 'shoes', 'size' => 'UK 9'])]);
    foreach ([[$alex, $riley], [$alex, $kit], [$sam, $alex]] as [$from, $to]) {
        $ins('member_follows', ['follower_id' => $from, 'followed_id' => $to]);
    }
    foreach ([
        ['new_message', 'New message', 'Kit sent you a message about “High-waisted mom jeans”.', 'messages?listing=' . $L['jeans'] . '&with=' . $kit, 2, false],
        ['new_message', 'New offer', 'Jordan offered £9 for your “Black ankle boots”.', 'messages?listing=' . $L['boots'] . '&with=' . $jordan, 5, false],
        ['wanted', 'Someone can help with your wanted post', 'Riley offered a wig with stand.', 'listing?id=' . $L['wig'], 24, true],
        ['listing_approved', 'Listing approved', 'Your listing “Voice practice buddy” is live.', 'listing?id=' . $L['voice'], 15, true],
        ['meetup_checkin', 'How did your meet-up go?', 'Did your meet-up about “Green wrap dress” go OK? Let us know privately.', 'messages?listing=' . $L['dress'] . '&with=' . $riley . '#checkin', 1, false],
        ['price_drop', 'Price drop on a favourite', 'Shoulder-length auburn wig with stand: now £25 (was £30)', 'listing?id=' . $L['wig'], 20, false],
        ['saved_search', 'New match for “Size UK 9 shoes”', 'Black ankle boots, UK 9', 'listing?id=' . $L['boots'], 3, true],
        ['meetup_reminder', 'Meet-up reminder', 'The Winter Clothes Swap is on Saturday. You said you\'re going.', 'meetups', 30, true],
        ['listing_sold', 'Marked as sold', 'Your “Striped Breton top” is marked as sold. Thanks for swapping!', 'listing?id=' . $L['sold'], 300, true],
        ['report_update', 'Thanks for your report', 'A moderator looked at the message you reported and has dealt with it.', 'notifications', 60, true],
        ['account_approved', 'Welcome to the exchange', 'Your account is ready. Have a look around, or list something.', 'listing-form', 2000, true],
    ] as [$type, $title, $body, $url, $hours, $read]) {
        $ins('notifications', ['user_id' => $alex, 'type' => $type, 'title' => $title, 'body' => $body, 'target_url' => $url,
            'created_at' => $ago($hours), 'read_at' => $read ? $ago($hours - 1) : null]);
    }
    $ins('charity_donations', ['listing_id' => $L['sold'], 'seller_id' => $alex, 'charity_name' => 'Local trans support group (example)',
        'amount_pence' => 250, 'donated_at' => $ago(300)]);
    $ins('meetup_rsvps', ['meetup_id' => $winterSwap, 'event_date' => $nextSat->format('Y-m-d'), 'user_id' => $alex]);
}
