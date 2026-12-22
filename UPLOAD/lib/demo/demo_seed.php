<?php
declare(strict_types=1);

/*
 * Example data for the demo (written to the demo_ tables only; see demo_lib.php).
 * The members and their stories are made up (the Booknook's books are real ones by trans and nonbinary authors, with real ISBNs,
 * so "Look up this ISBN" and the genres have something true to show). Emails use the reserved example.invalid domain, and the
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
        ['size_clothing' => 'UK 14, M', 'size_shoes' => 'UK 8, EU 42', 'size_gear' => 'M', 'cat_skin' => 'ginger', 'cat_name' => 'Marmalade', 'profile_photo' => 'demo-avatar-alex.svg']);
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
        'description' => 'Busy, well-lit and the staff know us. Good for quick hand-overs during opening hours.',
        'dropoff' => 1, 'dropoff_notes' => 'Leave it with the staff at the counter, with the name it\'s for.',
        'dropoff_days' => 63, 'dropoff_opens' => '08:30:00', 'dropoff_closes' => '17:00:00']);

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
    $L['heels'] = $listing($riley, 'shoes', 'boots-heels', 'Silver party heels', 'swap', null, 'good', 'UK 9', 'Worn to one party. Would swap for flats in the same size.', 110, ['heel_height' => '8 cm'], ['swap_for' => 'Flats, UK 9']);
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
    /* ---------- The Booknook: real books by trans and nonbinary authors (ISBNs checked against Open Library) ---------- */
    // [key, owner, genre, title, author, ISBN, format, edition, kind, pence, lendable (loan days), condition, description, hours ago]
    $B = [];
    $bookIsbns = []; // key => [ISBN, title]: their covers are added with the photos below
    foreach ([
        ['thirtynames', $sam, 'general-fiction', 'The Thirty Names of Night', 'Zeyn Joukhadar', '9781982121525', 'Paperback', 'Atria Books, 2021', 'sell', 200, 28, 'good', 'Birds, ghosts and a trans boy in New York. Gorgeous writing.', 4],
        ['outlaw', $jordan, 'classics', 'Gender Outlaw', 'Kate Bornstein', '9781101973240', 'Paperback', 'Vintage, 2016', 'lend', null, 21, 'good', 'The updated edition. Some underlining from a reading group.', 30],
        ['uncommonstars', $alex, 'sci-fi-fantasy-horror', 'Light from Uncommon Stars', 'Ryka Aoki', '9781250789082', 'Paperback', 'Tor, 2022', 'sell', 250, 28, 'good', 'Violins, demons, aliens and doughnuts. A joy.', 55],
        ['freshwater', $alex, 'general-fiction', 'Freshwater', 'Akwaeke Emezi', '9780802128997', 'Paperback', 'Grove Press, 2018', 'free', null, 0, 'fair', 'Well loved, the cover is creased. Free to anyone.', 12],
        ['vivek', $riley, 'general-fiction', 'The Death of Vivek Oji', 'Akwaeke Emezi', '9780525541622', 'Paperback', 'Riverhead Books, 2021', 'sell', 300, 21, 'like_new', 'Read on holiday, otherwise spotless.', 20],
        ['safegirl', $riley, 'general-fiction', 'A Safe Girl to Love', 'Casey Plett', '9781627290050', 'Paperback', 'Topside Press, 2014', 'swap', null, 0, 'good', 'Short stories. Would swap for any other trans fiction.', 140],
        ['fiercefemmes', $jordan, 'general-fiction', 'Fierce Femmes and Notorious Liars', 'Kai Cheng Thom', '9780994047137', 'Paperback', 'Metonymy Press, 2016', 'free', null, 0, 'good', 'Passing it on, it deserves another reader.', 62],
        ['paul', $sam, 'general-fiction', 'Paul Takes the Form of a Mortal Girl', 'Andrea Lawlor', '9781529007671', 'Paperback', 'Picador, 2020', 'sell', 300, 0, 'like_new', 'Barely opened.', 9],
        ['magicliars', $sam, 'crime-thriller', 'Magic for Liars', 'Sarah Gailey', '9781250174611', 'Hardback', 'Tor, 2019', 'sell', 200, 0, 'good', 'A detective story at a school for magic. No spoilers inside.', 150],
        ['birds', $kit, 'sci-fi-fantasy-horror', 'All the Birds in the Sky', 'Charlie Jane Anders', '9780765379948', 'Paperback', 'Tor, 2017', 'lend', null, 28, 'good', 'Lending this one out, it\'s a reread for me every winter.', 300],
        ['unkindness', $kit, 'sci-fi-fantasy-horror', 'An Unkindness of Ghosts', 'Rivers Solomon', '9781617759246', 'Hardback', 'Akashic Books, 2020', 'sell', 400, 28, 'good', 'Hardback, spine uncracked.', 25],
        ['coven', $kit, 'sci-fi-fantasy-horror', 'Her Majesty\'s Royal Coven', 'Juno Dawson', '9780008478520', 'Hardback', 'HarperCollins, 2022', 'sell', 300, 0, 'good', 'Witches, politics and a trans witch at the heart of it.', 70],
        ['autonomous', $sam, 'sci-fi-fantasy-horror', 'Autonomous', 'Annalee Newitz', '9780765392077', 'Hardback', 'Tor, 2017', 'swap', null, 0, 'good', 'Swap for any sci-fi.', 90],
        ['upright', $alex, 'sci-fi-fantasy-horror', 'Upright Women Wanted', 'Sarah Gailey', '9781250213587', 'Hardback', 'Tor.com, 2020', 'sell', 350, 42, 'good', 'A queer Western novella. Short and brilliant.', 160],
        ['foolofdeath', $kit, 'romance', 'You Made a Fool of Death with Your Beauty', 'Akwaeke Emezi', '9781982188719', 'Paperback', 'Atria Books, 2023', 'sell', 250, 28, 'good', 'A romance that made me cry in a good way.', 44],
        ['fox', $jordan, 'historical-fiction', 'Confessions of the Fox', 'Jordy Rosenberg', '9780399592287', 'Paperback', 'One World, 2019', 'sell', 300, 42, 'good', 'Eighteenth-century London, footnotes and all. A bookmark is included.', 110],
        ['genderqueer', $sam, 'graphic-novels', 'Gender Queer', 'Maia Kobabe', '9781549304002', 'Paperback', 'Oni Press, 2019', 'lend', null, 14, 'like_new', 'A graphic memoir that meant a lot to me. Lending only.', 75],
        ['queer', $riley, 'graphic-novels', 'Queer: A Graphic History', 'Meg-John Barker and Julia Scheele', '9781785780714', 'Paperback', 'Icon, 2016', 'lend', null, 21, 'good', 'Queer theory as a comic. Really clear.', 130],
        ['beyondbinary', $alex, 'childrens-nonfiction', 'Beyond the Gender Binary', 'Alok Vaid-Menon', '9780593094655', 'Paperback', 'Penguin Workshop, 2020', 'sell', 300, 0, 'like_new', 'Small and mighty. Read once.', 66],
        ['butterflies', $kit, 'poetry-plays', 'Lord of the Butterflies', 'Andrea Gibson', '9781943735426', 'Paperback', 'Button Poetry, 2018', 'sell', 300, 0, 'like_new', 'Poems I keep coming back to.', 100],
        ['stonebutch', $alex, 'memoirs', 'Stone Butch Blues', 'Leslie Feinberg', '9781555838539', 'Paperback', 'Alyson Books, 2007', 'lend', null, 28, 'good', 'An essential read. Lending, not selling.', 220],
        ['jacques', $riley, 'memoirs', 'Trans: A Memoir', 'Juliet Jacques', '9781784781675', 'Paperback', 'Verso, 2016', 'sell', 300, 0, 'good', 'Some pencil notes in the margins.', 230],
        ['understand', $alex, 'self-help', 'How to Understand Your Gender', 'Alex Iantaffi and Meg-John Barker', '9781785927461', 'Paperback', 'Jessica Kingsley, 2018', 'lend', null, 42, 'good', 'Gentle and practical. Take your time with it.', 48],
        ['realness', $riley, 'biography-memoir', 'Redefining Realness', 'Janet Mock', '9781476709130', 'Paperback', 'Atria, 2014', 'sell', 400, 21, 'like_new', 'Janet Mock\'s memoir. Beautiful.', 18],
        ['sissy', $jordan, 'biography-memoir', 'Sissy', 'Jacob Tobia', '9780735218840', 'Paperback', 'G. P. Putnam\'s Sons, 2020', 'sell', 500, 0, 'like_new', 'Funny and honest. Highlighted in a few places.', 85],
        ['feelslike', $sam, 'biography-memoir', 'What It Feels Like for a Girl', 'Paris Lees', '9780141993089', 'Paperback', 'Penguin, 2022', 'sell', 300, 28, 'good', 'Growing up in 90s Nottingham. Brilliant voice.', 36],
        ['stryker', $jordan, 'history-politics', 'Transgender History', 'Susan Stryker', '9781580052245', 'Paperback', 'Seal Press, 2008', 'sell', 350, 28, 'good', 'Read twice, held up well.', 52],
        ['heyam', $jordan, 'history-politics', 'Before We Were Trans', 'Kit Heyam', '9781529377743', 'Paperback', 'John Murray, 2022', 'lend', null, 42, 'good', 'Gender across history. Happy to lend.', 260],
        ['whipping', $alex, 'history-politics', 'Whipping Girl', 'Julia Serano', '9781580056229', 'Paperback', 'Seal Press, 2016', 'sell', 500, 0, 'like_new', 'The second edition. A few sticky tabs inside.', 120],
        ['amateur', $sam, 'sport-hobbies', 'Amateur', 'Thomas Page McBee', '9781501168741', 'Hardback', 'Scribner, 2018', 'sell', 400, 0, 'like_new', 'The first trans man to box at Madison Square Garden. Barely read.', 28],
        ['tranny', $jordan, 'art-music-film', 'Tranny', 'Laura Jane Grace', '9780316264372', 'Paperback', 'Little, Brown, 2017', 'free', null, 0, 'fair', 'Punk memoir from Against Me!\'s singer. A few coffee stains.', 200],
        ['cemetery', $riley, 'young-adult', 'Cemetery Boys', 'Aiden Thomas', '9781250250469', 'Hardback', 'Swoon Reads, 2020', 'sell', 400, 14, 'like_new', 'A trans boy, a ghost and a love story. Read once.', 6],
        ['pet', $kit, 'young-adult', 'Pet', 'Akwaeke Emezi', '9780593175446', 'Paperback', 'Knopf, 2021', 'sell', 250, 0, 'good', 'My niece loved it.', 95],
        ['hellfollowed', $riley, 'young-adult', 'Hell Followed with Us', 'Andrew Joseph White', '9781682633243', 'Hardback', 'Peachtree Teen, 2022', 'lend', null, 21, 'good', 'YA horror. Not for the squeamish!', 170],
        ['melissa', $sam, 'middle-grade', 'Melissa', 'Alex Gino', '9781338843415', 'Paperback', 'Scholastic, 2022', 'free', null, 0, 'fair', 'Well read, all pages intact. Free to a young reader.', 170],
        ['toobright', $alex, 'middle-grade', 'Too Bright to See', 'Kyle Lukoff', '9780593111154', 'Hardback', 'Dial Books, 2021', 'sell', 400, 28, 'like_new', 'A gentle ghost story. Hardback.', 210],
        ['aidan', $kit, 'baby-picture', 'When Aidan Became a Brother', 'Kyle Lukoff', '9781620148372', 'Hardback', 'Lee & Low Books, 2019', 'sell', 300, 0, 'good', 'A lovely picture book. Our little one has grown out of it.', 95],
        ['callmemax', $sam, 'early-readers', 'Call Me Max', 'Kyle Lukoff', '9781478868972', 'Paperback', 'Reycraft Books, 2019', 'free', null, 0, 'good', 'Great first chapter book.', 80],
        ['thisbookisgay', $jordan, 'childrens-nonfiction', 'This Book Is Gay', 'Juno Dawson', '9781492617822', 'Paperback', 'Sourcebooks Fire, 2015', 'sell', 300, 0, 'good', 'Honest and funny guide for teens.', 140],
        ['transmission', $alex, 'childrens-nonfiction', 'Trans Mission', 'Alex Bertie', '9780316529037', 'Hardback', 'Little, Brown Books for Young Readers, 2019', 'free', null, 0, 'good', 'Passing it on to a teen who needs it.', 190],
    ] as [$key, $owner, $genre, $title, $author, $isbn, $format, $edition, $kind, $pence, $loanDays, $condition, $description, $hours]) {
        $bookIsbns[$key] = [$isbn, $title];
        $B[$key] = $listing($owner, 'books', $genre, $title, $kind, $pence, $condition, '', $description, $hours,
            ['author' => $author, 'isbn' => $isbn, 'format' => $format, 'language' => 'English', 'edition' => $edition],
            ['lendable' => $kind === 'lend' || $loanDays > 0 ? 1 : 0, 'loan_max_days' => $loanDays > 0 ? $loanDays : null]);
    }
    // Magic for Liars sold two days ago: it stays on the shelf, marked Sold, for a week.
    $pdo->prepare("UPDATE listings SET status = 'done', updated_at = ? WHERE id = ?")->execute([$ago(48), $B['magicliars']]);
    // Loans: Alex has Gender Queer out (due in 9 days); Riley has All the Birds in the Sky, due back the day after
    // tomorrow, with Alex on its waitlist; Alex once borrowed Transgender History and brought it back on time.
    $day = static fn (int $days): string => gmdate('Y-m-d', time() + $days * 86400);
    $loan = function (string $key, int $owner, int $borrower, string $status, int $days, float $askedHoursAgo, array $extra = []) use ($ins, $ago, $B): int {
        return $ins('book_loans', array_merge(['listing_id' => $B[$key], 'owner_id' => $owner, 'borrower_id' => $borrower, 'status' => $status,
            'days' => $days, 'created_at' => $ago($askedHoursAgo)], $extra));
    };
    $loan('genderqueer', $sam, $alex, 'on_loan', 14, 130, ['decided_by' => $sam, 'decided_at' => $ago(120), 'due_on' => $day(9),
        'note' => 'I\'ve wanted to read this for ages!']);
    $loan('birds', $kit, $riley, 'on_loan', 28, 640, ['decided_by' => $kit, 'decided_at' => $ago(630), 'due_on' => $day(2)]);
    $ins('book_waitlist', ['listing_id' => $B['birds'], 'user_id' => $alex, 'created_at' => $ago(100)]);
    $loan('stryker', $jordan, $alex, 'returned', 21, 900, ['decided_by' => $jordan, 'decided_at' => $ago(890), 'due_on' => gmdate('Y-m-d', time() - 20 * 86400),
        'returned_at' => $ago(500)]);
    // Requests waiting for an answer: Jordan would like Alex's Stone Butch Blues, and Alex has asked Riley for Queer: A Graphic History.
    $loan('stonebutch', $alex, $jordan, 'requested', 21, 5, ['note' => 'Could collect at the swap shop on Saturday.']);
    $loan('queer', $riley, $alex, 'requested', 14, 22, ['note' => 'Would love to borrow this, thank you!']);
    $L += $B;

    /* ---------- An organisation with its own lending library (organisation_lib.php) ---------- */
    // A reading circle run by Sam and Alex, both owners (so visitors, who are Alex, see "+ Add a book" ask
    // whose book it is, the circle's requests in Borrowing and lending, and its activity page). Its books belong to its own account, made
    // as organisation_account_id() makes one.
    $circle = $ins('organisations', ['name' => 'Rainbow Reading Circle', 'kind' => 'group', 'area' => 'Stroud',
        'description' => "A friendly book group for trans and queer readers. We meet on the last Thursday of the month, and lend our shared shelf of books to anyone in the community.\n\nBorrow as many as you like, and bring them back to any meeting.",
        'status' => 'approved', 'requested_by' => $sam, 'reviewed_at' => $ago(24 * 90), 'created_at' => $ago(24 * 95), 'updated_at' => $ago(24 * 20)]);
    $circleAccount = $ins('users', ['username' => '~org' . $circle, 'email' => 'organisation-' . $circle . '@example.invalid', 'password_hash' => '!',
        'display_name' => 'Rainbow Reading Circle', 'area' => 'Stroud', 'approval' => 'approved', 'email_verified_at' => $ago(24 * 90),
        'is_system' => 2, 'show_last_seen' => 0, 'email_notify_new_message' => 0, 'email_notify_account_approved' => 0,
        'email_notify_listing_submitted' => 0, 'email_notify_listing_approved' => 0, 'email_notify_search_digest' => 0,
        'email_notify_listing_availability' => 0, 'email_notify_wanted' => 0, 'discord_dm' => 0, 'created_at' => $ago(24 * 90)]);
    $pdo->prepare('UPDATE organisations SET account_id = ? WHERE id = ?')->execute([$circleAccount, $circle]);
    $ins('organisation_members', ['organisation_id' => $circle, 'user_id' => $sam, 'role' => 'owner', 'created_at' => $ago(24 * 95), 'accepted_at' => $ago(24 * 95)]);
    $ins('organisation_members', ['organisation_id' => $circle, 'user_id' => $alex, 'role' => 'owner', 'invited_by' => $sam,
        'created_at' => $ago(24 * 60), 'accepted_at' => $ago(24 * 59)]);
    $C = [];
    foreach ([
        ['detransition', 'memoirs', 'Detransition, Baby', 'Torrey Peters', '9780593133378', 'Hardback', 'One World, 2021', 'lend', null, 28, 'good', 'Our book of the month last spring. Funny, sharp and tender.', 400],
        ['transissue', 'history-politics', 'The Transgender Issue', 'Shon Faye', '9780241423141', 'Hardback', 'Allen Lane, 2021', 'lend', null, 21, 'like_new', 'Clear-eyed and hopeful. One of our most borrowed.', 380],
        ['felix', 'young-adult', 'Felix Ever After', 'Kacen Callender', '9780571368013', 'Paperback', 'Faber & Faber, 2021', 'lend', null, 21, 'good', 'Great for younger readers in the group.', 300],
        ['littlefish', 'general-fiction', 'Little Fish', 'Casey Plett', '9781551527208', 'Paperback', 'Arsenal Pulp Press, 2018', 'sell', 300, 28, 'good', 'We have two copies, so this one can be bought or borrowed.', 250],
        ['nevada', 'memoirs', 'Nevada', 'Imogen Binnie', '9780374606619', 'Paperback', 'MCD x FSG Originals, 2022', 'lend', null, 28, 'like_new', 'A cult classic, back in print.', 200],
        ['stonefruit', 'graphic-novels', 'Stone Fruit', 'Lee Lai', '9781683964261', 'Hardback', 'Fantagraphics, 2021', 'lend', null, 21, 'like_new', 'A beautiful graphic novel. Please keep it out of the rain!', 120],
        ['translikeme', 'biography-memoir', 'Trans Like Me', 'CN Lester', '9780349008608', 'Paperback', 'Virago, 2017', 'free', null, 0, 'fair', 'A spare copy, free to a good home.', 60],
    ] as [$key, $genre, $title, $author, $isbn, $format, $edition, $kind, $pence, $loanDays, $condition, $description, $hours]) {
        $bookIsbns[$key] = [$isbn, $title];
        $C[$key] = $listing($circleAccount, 'books', $genre, $title, $kind, $pence, $condition, '', $description, $hours,
            ['author' => $author, 'isbn' => $isbn, 'format' => $format, 'language' => 'English', 'edition' => $edition],
            ['lendable' => $kind === 'lend' || $loanDays > 0 ? 1 : 0, 'loan_max_days' => $loanDays > 0 ? $loanDays : null]);
    }
    // Kit has Detransition, Baby out (Sam said yes), and Riley's request for Stone Fruit is waiting for Sam or Alex.
    $ins('book_loans', ['listing_id' => $C['detransition'], 'owner_id' => $circleAccount, 'borrower_id' => $kit, 'status' => 'on_loan', 'days' => 28,
        'decided_by' => $sam, 'decided_at' => $ago(24 * 15), 'due_on' => $day(12), 'created_at' => $ago(24 * 16), 'note' => 'For the next meeting!']);
    $ins('book_loans', ['listing_id' => $C['stonefruit'], 'owner_id' => $circleAccount, 'borrower_id' => $riley, 'status' => 'requested', 'days' => 21,
        'created_at' => $ago(10), 'note' => 'Could I pick it up at Thursday\'s meeting?']);
    $L += $C;
    // Its activity page (organisation-log.php), as the real actions write it.
    foreach ([
        [$sam, 'asked', '', 24 * 95, false], [null, 'approved', '', 24 * 90, true], [$sam, 'invited', 'Alex (manager)', 24 * 60, false],
        [$alex, 'joined', '', 24 * 59, false], [$sam, 'role_changed', 'Alex is now an owner', 24 * 30, false],
        [$sam, 'listing_added', 'Detransition, Baby (#' . $C['detransition'] . ')', 400, false],
        [$alex, 'listing_added', 'Stone Fruit (#' . $C['stonefruit'] . ')', 120, false],
        [$sam, 'listing_changed', 'Detransition, Baby (#' . $C['detransition'] . '): lent until ' . book_due_label($day(12)), 24 * 15, false],
    ] as [$actor, $action, $detail, $hours, $byTeam]) {
        $ins('organisation_log', ['organisation_id' => $circle, 'actor_id' => $actor, 'by_team' => $byTeam ? 1 : 0, 'action' => $action,
            'detail' => $detail, 'created_at' => $ago($hours)]);
    }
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
    // Garment measurements (laid flat, in mm) on a couple of listings.
    $pdo->prepare('UPDATE listings SET meas_waist = ?, meas_inside_leg = ?, meas_length = ? WHERE id = ?')->execute([380, 760, 1010, $L['jeans']]);
    $pdo->prepare('UPDATE listings SET meas_chest = ?, meas_length = ? WHERE id = ?')->execute([440, 300, $L['binder']]);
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

    // The books' real covers (Open Library, by ISBN), as a member's "Look up this ISBN" adds them.
    $covers = demo_book_covers(array_column($bookIsbns, 0));
    foreach ($bookIsbns as $key => [$isbn, $title]) {
        $cover = $covers[$isbn] ?? null;
        if ($cover !== null) {
            $setPhoto->execute([$cover, $L[$key]]);
            $addPhoto->execute([$L[$key], $cover, 'Cover of ' . $title]);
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
        ['book_loan', 'Someone would like to borrow a book', 'Jordan asked to borrow “Stone Butch Blues” for 3 weeks. Say yes or no on its page.', 'listing?id=' . $L['stonebutch'] . '#book-requests', 5, false],
        ['account_approved', 'Welcome to the exchange', 'Your account is ready. Have a look around, or list something.', 'listing-form', 2000, true],
    ] as [$type, $title, $body, $url, $hours, $read]) {
        $ins('notifications', ['user_id' => $alex, 'type' => $type, 'title' => $title, 'body' => $body, 'target_url' => $url,
            'created_at' => $ago($hours), 'read_at' => $read ? $ago($hours - 1) : null]);
    }
    $ins('charity_donations', ['listing_id' => $L['sold'], 'seller_id' => $alex, 'charity_name' => 'Local trans support group (example)',
        'amount_pence' => 250, 'donated_at' => $ago(300)]);
    $ins('meetup_rsvps', ['meetup_id' => $winterSwap, 'event_date' => $nextSat->format('Y-m-d'), 'user_id' => $alex]);

    /* ---------- Two years of history, so the impact page (impact.php) has something to show ---------- */
    // Quieter members who joined over the last two years: they've no listings up now, only past ones.
    $quiet = [];
    foreach ([
        ['robin_demo', 'Robin', 'they/them', 'Stroud', 690], ['mo_demo', 'Mo', 'he/him', 'Gloucester', 650],
        ['ash_demo', 'Ash', 'they/she', 'Cheltenham', 610], ['priya_demo', 'Priya', 'she/her', 'Gloucester', 560],
        ['lou_demo', 'Lou', 'she/they', 'Tewkesbury', 520], ['dani_demo', 'Dani', 'they/them', 'Cirencester', 480],
        ['eli_demo', 'Eli', 'he/they', 'Stroud', 455], ['jess_demo', 'Jess', 'she/her', 'Cheltenham', 410],
        ['noor_demo', 'Noor', 'they/them', 'Gloucester', 380], ['finn_demo', 'Finn', 'he/him', 'Stonehouse', 330],
        ['bea_demo', 'Bea', 'she/her', 'Cheltenham', 300], ['tash_demo', 'Tash', 'she/they', 'Gloucester', 260],
        ['ray_demo', 'Ray', 'they/them', 'Tewkesbury', 220], ['cass_demo', 'Cass', 'she/her', 'Stroud', 190],
        ['jamie_demo', 'Jamie', 'he/they', 'Cheltenham', 140], ['ola_demo', 'Ola', 'she/her', 'Gloucester', 110],
        ['wren_demo', 'Wren', 'they/them', 'Cirencester', 75], ['theo_demo', 'Theo', 'he/him', 'Gloucester', 45],
        ['nia_demo', 'Nia', 'she/her', 'Stroud', 21], ['sol_demo', 'Sol', 'they/he', 'Cheltenham', 6],
    ] as [$username, $name, $pronouns, $area, $days]) {
        $quiet[] = $member($username, $name, $pronouns, $area, '', $days, ['profile_area_visible' => 0, 'last_seen_at' => $ago(24 * min($days, 9))]);
    }
    $everyone = array_merge([$alex, $sam, $jordan, $riley, $kit], $quiet);
    // Items that found a new home: [category, subcategory, title, kind, pence, condition, size].
    $gone = [
        ['clothing', 'tops', 'Black band T-shirt', 'free', null, 'good', 'M'], ['clothing', 'dresses', 'Floral midi dress', 'sell', 700, 'good', 'UK 14'],
        ['clothing', 'trousers', 'Wide-leg trousers', 'swap', null, 'like_new', 'UK 12'], ['clothing', 'outerwear', 'Denim jacket', 'sell', 1200, 'good', 'L'],
        ['shoes', 'womens-large', 'Black court shoes', 'free', null, 'good', 'UK 9'], ['clothing', 'formalwear', 'Grey suit trousers', 'sell', 900, 'good', '34R'],
        ['accessories', 'bags', 'Canvas tote bag', 'free', null, 'good', ''], ['clothing', 'tops', 'Cropped cardigan', 'swap', null, 'good', 'S'],
        ['beauty', 'wigs', 'Short black bob wig', 'sell', 1500, 'like_new', ''], ['clothing', 'nightwear', 'Satin pyjama set', 'free', null, 'like_new', 'L'],
        ['shoes', 'mens-small', 'White trainers', 'sell', 1000, 'good', 'UK 6'], ['accessories', 'jewellery', 'Hoop earrings', 'free', null, 'good', ''],
        ['clothing', 'dresses', 'Little black dress', 'swap', null, 'good', 'UK 16'], ['clothing', 'outerwear', 'Raincoat', 'free', null, 'fair', 'XL'],
        ['accessories', 'glasses', 'Tortoiseshell frames', 'sell', 400, 'good', ''], ['clothing', 'trousers', 'Black skinny jeans', 'free', null, 'good', 'UK 10'],
    ];
    $places = [[$monthly, 'First Saturday Swap Shop', 'Community centre, Stroud'], [$winterSwap, 'Winter Clothes Swap', 'Community hall, Gloucester city centre'],
        [$cafe, 'Friendly café meeting point', 'Café near the bus station, Cheltenham']];
    $codeLetters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $doneSells = [];
    for ($i = 0; $i < 48; $i++) {
        [$cat, $sub, $title, $kind, $pence, $condition, $size] = $gone[$i % count($gone)];
        $daysAgo = 4 + (int) round(fmod($i * 14.7 + ($i % 5) * 3, 716)); // spread over two years
        $owner = $everyone[($i * 7 + 3) % count($everyone)];
        $taker = $everyone[($i * 11 + 8) % count($everyone)];
        if ($taker === $owner) {
            $taker = $everyone[($i * 11 + 9) % count($everyone)];
        }
        $gonePrice = $kind === 'sell' ? (int) $pence : null;
        $id = $listing($owner, $cat, $sub, $title, $kind, $gonePrice, $condition, $size, 'Found a new home.', $daysAgo * 24 + 72, [],
            ['status' => 'done', 'sold_to' => $taker, 'updated_at' => $ago($daysAgo * 24), 'washed' => 0]);
        if ($kind === 'sell') {
            $doneSells[] = [$id, $owner, $daysAgo];
        }
        if ($i % 4 === 3) {
            continue; // handed over without a plan on the site
        }
        $dropoff = $i % 3 === 1;
        [$placeId, $placeName, $placeWhere] = $dropoff ? $places[2] : $places[$i % 3];
        $ins('meetup_proposals', ['listing_id' => $id, 'proposer_id' => $owner, 'recipient_id' => $taker, 'meetup_id' => $placeId,
            'meetup_name' => $placeName, 'starts_at' => $ago($daysAgo * 24 + 4), 'location' => $placeWhere, 'status' => 'completed',
            'proposer_completed_at' => $ago($daysAgo * 24 + 3), 'recipient_completed_at' => $ago($daysAgo * 24 + 1),
            'handover' => $dropoff ? 'dropoff' : 'meet', 'dropoff_code' => $dropoff ? substr(str_shuffle($codeLetters), 0, 6) : null,
            'collected_by' => $dropoff ? $taker : null, 'created_at' => $ago($daysAgo * 24 + 48), 'updated_at' => $ago($daysAgo * 24 + 1)]);
    }
    // Some sellers gave part of the price to charity.
    foreach (array_slice($doneSells, 0, 9) as $n => [$id, $owner, $daysAgo]) {
        $ins('charity_donations', ['listing_id' => $id, 'seller_id' => $owner, 'charity_name' => 'Local trans support group (example)',
            'amount_pence' => [250, 400, 500, 300, 600, 200, 350, 450, 500][$n], 'donated_at' => $ago($daysAgo * 24 - 20)]);
    }
    // Time shared through Alex's voice practice listing (time-swap hours), both ways.
    foreach ([[$alex, $kit, 60, 12], [$kit, $alex, 45, 19], [$alex, $kit, 60, 33], [$alex, $jordan, 90, 40], [$jordan, $alex, 120, 47],
              [$alex, $kit, 60, 61], [$alex, $riley, 45, 75], [$alex, $jordan, 60, 96], [$kit, $alex, 60, 120], [$alex, $riley, 60, 150],
              [$alex, $kit, 75, 190], [$alex, $jordan, 60, 240], [$riley, $alex, 90, 300], [$alex, $kit, 60, 380]] as [$giver, $receiver, $minutes, $daysAgo]) {
        $ins('time_swap_hours', ['listing_id' => $L['voice'], 'giver_id' => $giver, 'receiver_id' => $receiver, 'minutes' => $minutes,
            'session_on' => gmdate('Y-m-d', time() - $daysAgo * 86400), 'logged_by' => $giver, 'created_at' => $ago($daysAgo * 24 - 2)]);
    }
    // Wanted posts that were answered.
    foreach ([[$riley, 'gear', 'binders', 'Binder, size M', 'M', 30], [$sam, 'clothing', 'outerwear', 'Warm coat for winter', 'L', 85],
              [$kit, 'shoes', 'mens-small', 'Smart shoes for an interview', 'UK 6', 140], [$jordan, 'skills', 'cv', 'Someone to look over my CV', '', 200],
              [$alex, 'beauty', 'wigs', 'Wig for a fancy-dress party', '', 260], [$riley, 'skills', 'alterations', 'Can someone take in a dress?', '', 330],
              [$sam, 'clothing', 'formalwear', 'Suit for a wedding', '40R', 420]] as [$who, $cat, $sub, $title, $size, $daysAgo]) {
        $ins('wanted_posts', ['user_id' => $who, 'category' => $cat, 'subcategory' => $sub, 'title' => $title, 'description' => 'Found, thank you!',
            'size' => $size, 'status' => 'found', 'created_at' => $ago($daysAgo * 24 + 120), 'updated_at' => $ago($daysAgo * 24)]);
    }
    // Books that went out on loan and came back.
    foreach ([['outlaw', $jordan, $riley, 60], ['birds', $kit, $sam, 120], ['thirtynames', $sam, $jordan, 170], ['uncommonstars', $alex, $kit, 230],
              ['outlaw', $jordan, $alex, 290], ['upright', $alex, $riley, 340], ['birds', $kit, $jordan, 450]] as [$key, $owner, $borrower, $daysAgo]) {
        $loan($key, $owner, $borrower, 'returned', 21, $daysAgo * 24 + 30, ['decided_by' => $owner, 'decided_at' => $ago($daysAgo * 24),
            'due_on' => gmdate('Y-m-d', time() - ($daysAgo - 21) * 86400), 'returned_at' => $ago(($daysAgo - 18) * 24)]);
    }
}
