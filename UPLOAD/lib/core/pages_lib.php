<?php
declare(strict_types=1);

/*
 * Terms and conditions, privacy policy and help pages, editable in admin → Pages.
 *
 * Text uses a few simple conventions:
 *   ## Heading         a heading (### for a smaller one); headings get anchors (help#sizes)
 *   *words*            italics
 *   ![description](images/help/picture.svg)   a picture, on its own line (pictures kept on the site only)
 *   - item             a bullet point
 *   blank line         a new paragraph
 *   https://… / emails become links automatically
 *   {site_name} and {contact_email} are filled in from settings.
 */

const POLICY_PAGES = [
    'terms'   => 'Terms and conditions',
    'privacy' => 'Privacy policy',
    'help'    => 'Help',
    'easy-read' => 'Easy Read guide',
];

/** "Content Control" -> "content-control": the anchor for a heading, so help icons can link to it. */
function policy_anchor(string $heading): string
{
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($heading)), '-');
}

function policy_text(string $page): string
{
    $saved = setting($page . '_text') ?? '';
    return $saved !== '' ? $saved : default_policy_text($page);
}

function policy_updated(string $page): ?string
{
    return setting($page . '_updated');
}

function contact_email(): string
{
    return setting('contact_email') ?? '';
}

/**
 * A picture line, "![what it shows](images/help/picture.svg)", as HTML, or null if the line isn't
 * one. Only files that exist in the site's images folder are shown (a screenshot on the Help page).
 */
function policy_picture_html(string $line): ?string
{
    if (!preg_match('~^!\[([^\]]*)\]\((images/[a-z0-9_\-/]+\.(?:svg|png|jpe?g|webp|gif))\)$~i', trim($line), $m)
        || str_contains($m[2], '..') || !is_file(dirname(__DIR__, 2) . '/' . $m[2])) {
        return null;
    }
    return '<figure class="policy-figure"><img src="' . e($m[2]) . '" alt="' . e(trim($m[1])) . '" loading="lazy"></figure>';
}

/** Turns the simple text format into safe HTML. */
function render_policy(string $text): string
{
    $contact = contact_email();
    $text = strtr($text, [
        '{site_name}'     => site_name(),
        '{contact_email}' => $contact !== '' ? $contact : '[contact email not set yet]',
    ]);

    $html = '';
    $para = [];
    $list = [];
    $flush = function () use (&$html, &$para, &$list): void {
        if ($para) {
            $html .= '<p>' . implode('<br>', array_map('policy_inline', $para)) . "</p>\n";
            $para = [];
        }
        if ($list) {
            $html .= "<ul>\n" . implode('', array_map(fn ($li) => '<li>' . policy_inline($li) . "</li>\n", $list)) . "</ul>\n";
            $list = [];
        }
    };

    foreach (preg_split('/\R/', $text) as $line) {
        $t = trim($line);
        if ($t === '') {
            $flush();
        } elseif (($picture = policy_picture_html($t)) !== null) {
            $flush();
            $html .= $picture . "\n";
        } elseif (preg_match('/^(#{2,3})\s+(.+)$/', $t, $m)) {
            $flush();
            $tag = strlen($m[1]) === 2 ? 'h2' : 'h3';
            $anchor = policy_anchor($m[2]);
            $html .= "<{$tag}" . ($anchor !== '' ? ' id="' . e($anchor) . '"' : '') . '>' . policy_inline($m[2]) . "</{$tag}>\n";
        } elseif (preg_match('/^[-*]\s+(.+)$/', $t, $m)) {
            if ($para) {
                $flush();
            }
            $list[] = $m[1];
        } else {
            if ($list) {
                $flush();
            }
            $para[] = $t;
        }
    }
    $flush();
    return $html;
}

/** Escapes a line and links web and email addresses. */
function policy_inline(string $s): string
{
    $s = e($s);
    // *words* in italics, e.g. the name of a button.
    $s = (string) preg_replace('/(?<![\w*])\*([^*\s][^*]*?)\*(?![\w*])/u', '<em>$1</em>', $s);
    $s = preg_replace('~\bhttps?://[^\s<]+[^\s<.,;:!?)\]]~i', '<a href="$0" rel="noopener noreferrer" target="_blank">$0</a>', $s);
    return (string) preg_replace('~(?<![\w/@.])([\w.+-]+@[\w-]+(?:\.[\w-]+)+)~', '<a href="mailto:$1">$1</a>', (string) $s);
}

function default_policy_text(string $page): string
{
    if ($page === 'help') {
        return default_help_text();
    }
    if ($page === 'easy-read') {
        return default_easy_read_text();
    }
    if ($page === 'privacy') {
        return <<<'TXT'
## Who we are

{site_name} is a community space for buying, selling, swapping and sharing items and skills in person. If you have any questions about this policy or your data, contact us at {contact_email}.

## What we collect

- Your account details: username, display name, email address, password (stored only as a secure hash), and, if you give them, your pronouns, general area, profile text and profile photo.
- Your following relationships and, while you have it enabled, the time you last used the site while signed in.
- Anything you post: listings, descriptions, photos, prices, donation pledges and seller-confirmed donation amounts.
- The sizes you save privately to filter listings, and the specific swap-event dates you RSVP to.
- Messages you send to other members through the site, including any photos you add to them (only you, the member you're talking to and, if a message is reported, admins and moderators can see these), reactions you add, and the away message you show while taking a break. A message you delete is hidden from the other member but kept, so moderators can still see it if the conversation is reported; it goes when your account does.
- Organisation profiles you ask for or help run: the profile and its picture, your role, whether you're shown on it, and the note you send the team when asking for one (only the team sees that note). Messages about an organisation's listings can be read by everyone who runs it, and they can see which of them wrote each reply. An organisation's owners (and the site's admins) can see its activity: who changed its profile, who runs it and its listings, and when. It names members as they were called at the time, and is deleted with the organisation; if you delete your account, entries about you leaving don't name you.
- Books you lend or borrow: your requests and their notes, the owner's answer, and when a book was lent, due back and returned. A book's owner (and, for an organisation's book, the people running it) sees how many books you've borrowed here and whether they came back on time. Looking up a book by its ISBN sends only the ISBN to Open Library (openlibrary.org), from the site.
- Wanted posts you make, and whether you said a meet-up went well. Only a count of good swaps is shown on profiles, never who said so.
- Whether you've turned on discreet mode for emails and alerts.
- If you enable browser or mobile push notifications: a device subscription endpoint and encryption keys used to deliver notifications to that device.
- Listings you save, search filters you save, and any private meet-up proposals you send or receive.
- Drop-offs you arrange (where and by when an item is left, and its collection code), and, if you choose to note them, the hours shared in a time-swap. Only the members involved see these (and, for a drop-off at an organisation, the people running it).
- How many times each of your listings was viewed each day, kept for 90 days, so you can see your listing's insights. This is a count, not who looked.
- Reports and blocks you submit, including the reason and any details you provide.
- Admins' moderation actions, including the action, target label and any note they record.
- If you turn on two-factor sign-in: your authenticator app's secret key, the public part of any passkeys you add (never your fingerprint, face or PIN, which stay on your device), and scrambled copies of your recovery codes.
- If we review new members, your answer to the joining question.
- If you verify with Discord: your Discord user ID and username, whether you have the role we check for in our Discord server, and when it was last checked. We never keep your Discord login. If the site checks roles daily, it asks Discord about your roles in our server once a day.
- If you ask us to tell you when the site opens: your email address, or your Discord user ID and username, and when you asked. You don't need an account, and we only use it for that.
- The devices you're signed in on: a rough description of each browser (such as "Firefox on Android"), when it signed in and when it was last used, so you can see and sign them out from your Account page. We don't keep the full browser details or your IP address for this, and a device is removed once its sign-in ends.
- Technical information: your IP address when you log in (used only to stop password-guessing, and deleted after a short time), a scrambled one-way code made from your network address when you join and each time you sign in (we can't turn it back into your address; admins only see whether it matches a suspended account), and basic server logs kept by our web host.

We don't ask for or want details about your health, medical history or transition. Please don't include them in listings or messages.

## Why we use it

- To run your account and show your listings to other members.
- To show member profiles and let members follow one another.
- To show your recent activity on your profile when you enable that option.
- To let members message each other to arrange meet-ups.
- To help organisers plan event attendance and to show the community's seller-confirmed donation impact.
- To send email notifications about messages, account approval and listing status when you and the site administrator have enabled them.
- To send weekly emails or push notifications about saved-search matches and changes to your favourites when those channels are enabled.
- To send browser or mobile push notifications about messages, account approval, listing status and availability when you subscribe a device.
- To remind listers to confirm that their listings are still available, when they and the site administrator have enabled those reminders.
- To keep the community safe: admins review new members; admins and assigned moderators review listings and reports and enforce the house rules.
- To keep the site secure.

Our lawful basis under UK GDPR is our legitimate interest in running a safe community exchange, and providing the service you signed up for.

## Who can see it

- Signed-in members can see your profile, profile photo, display name, pronouns, profile text, follower and following lists, and listings.
- Your manually entered general area appears on your profile only if you switch on that option. We don't collect GPS coordinates; listing meeting areas are shown with their listings.
- Signed-in members can see your last-seen time only while you have that option enabled.
- An approved organisation's profile can be seen by anyone who can browse the site. Signed-in members can see the people its owners chose to show as running it; anyone else who runs it isn't listed. Owners choose this when they invite someone (the invitation says which), and you're told when an owner later shows or hides you. Until it's approved, only the people running it and the site team can see it.
- Your saved sizes and measurements are private to you. They're used for the “Fits me” filter, for size alerts, and to tag listings “Your size” on your own screen; nobody else sees them.
- Your saved searches are private. They only help suggest swaps to other members if you switch on *Let my saved searches suggest swaps* (Account → Privacy), and even then nobody is shown what you searched for.
- Only site admins can see who RSVPed to an event or how many people are going; attendee lists aren't shown on public event pages.
- Seller-confirmed donation amounts are self-reported and contribute to the public impact totals shown by charity.
- Your email address is never shown to other members.
- Push notifications are delivered through your browser's push service. Notification contents are encrypted so the push service cannot read them; it can process delivery metadata and your device subscription.
- Site admins can access account details, including email addresses, and review listings and messages where needed to keep the community safe.
- Site admins can download database backups to protect the service; these contain private account, authentication, message and email-service data and should be stored securely.
- Assigned moderators can review pending listings and reports, including content submitted with a report, but cannot access member email addresses, member-management tools, or email/site settings.
- Site admins and assigned moderators can review reports; members cannot see who reported them.
- Site admins can review a history of moderation actions; it is retained if a target account or listing is later deleted.
- We don't sell your data or use it for advertising. We share only with service providers needed to operate the site, such as hosting, email and browser push services you enable, or when the law requires us to.

## Cookies

We use only the cookies the site needs to work:

- a session cookie that keeps you logged in, deleted when you close your browser
- a "theme" cookie that remembers whether you chose light or dark mode
- an "a11y" cookie that remembers any accessibility options you choose, such as text size or high contrast

We don't use tracking or advertising cookies.

## How long we keep it

We keep your account and listings until you delete them. You can delete your account at any time from Account → Privacy & Data, which also deletes its listings, photos and messages. Login security records are deleted automatically after a short time. If you joined our launch list, you're removed from it about a month after we tell you we're open (or a week after signing up, if you never confirmed your email address), or straight away if you use the link we sent you to leave it.

Reports are kept for community-safety review; deleting an account removes its identity from the report record where possible. Moderation history is retained for accountability but target references are no longer linked to deleted accounts or listings. Favourites, saved searches, blocks, follows, profile photos, push subscriptions and meet-up proposals are deleted with your account. You can also remove a push subscription for an individual device from your Account page.

## Your rights

You can download a copy of your data or delete your account at any time from Account → Privacy & Data, and correct it on your Account pages. You can also ask us to see, correct or delete the information we hold about you, or object to how we use it, by emailing {contact_email}. If you're unhappy with how we've handled your data, you can complain to the Information Commissioner's Office: https://ico.org.uk

## Changes

We may update this policy. The date at the bottom shows when it last changed.
TXT;
    }

    return <<<'TXT'
## About {site_name}

{site_name} helps members buy, sell, swap and give away items, and share skills and time, in person. We are a community space, not a shop. We don't take part in any sale or swap, handle payments or check items.

## Joining

- You must be 18 or over to join.
- Give accurate details and keep your password private. You're responsible for anything done with your account.
- One account per person, please.

## House rules

All members must follow the house rules, including:

- No hormones or prescription medication of any kind.
- No needles or sharps.
- Binders and gaffs must be washed and described honestly, and underwear and cosmetics must be new or sealed.
- Be honest about items, sizes and condition, and be kind and respectful to everyone.

The full house rules and safety tips are on the House rules page.

## Listings and swaps

- You must own anything you list, and it must be legal to sell or give away.
- Agreements are between the members involved. Check items before handing over money or swaps.
- Meet somewhere public and follow our safety tips. You take part in meet-ups at your own risk.
- If you pledge part of a sale to charity, you are responsible for making that donation.

## Messages

Use messages to arrange swaps and meet-ups. Harassment, hate speech, spam or pressuring anyone will lead to removal from the site. Deleting a message you sent hides it from the other member, but moderators can still see it if the conversation is reported.

## Moderation

Admins and assigned moderators may review listings and reports. Admins may edit, hide or remove listings, and suspend or remove accounts that break these terms or the house rules, or that put members at risk. We may report illegal activity to the authorities.

## Our responsibility

We provide the site as it is and do our best to keep it running and safe, but we can't guarantee it will always be available or error-free. We aren't responsible for items, payments, meet-ups or anything agreed between members, as far as the law allows. Nothing in these terms affects your legal rights.

## Leaving

You can stop using the site at any time, and delete your account from Account → Privacy & Data. If you need help, contact us at {contact_email}.

## Changes to these terms

We may update these terms. The date at the bottom shows when they last changed. Continuing to use the site means you accept the updated terms.

These terms are governed by the law of England and Wales.
TXT;
}

/** Renders a full policy page. */
function show_policy_page(string $page): void
{
    $title = POLICY_PAGES[$page];
    $updated = policy_updated($page);
    render_header($title);
    ?>
    <section class="prose policy">
        <h1><?= e($title) ?></h1>
        <?php if ($page === 'help'): ?>
            <p class="lede">Prefer short, simple sentences? Read the <a href="easy-read">Easy Read guide</a>.</p>
        <?php elseif ($page === 'easy-read'): ?>
            <p class="lede">This guide uses short sentences and pictures. For more detail, read the <a href="help">Help page</a>.</p>
        <?php endif; ?>
        <?php if ($page === 'help' && preg_match_all('/^##\s+(.+)$/m', policy_text($page), $headings)): ?>
            <nav class="help-contents" aria-labelledby="help-contents-title">
                <h2 id="help-contents-title">Contents</h2>
                <ul>
                    <?php foreach ($headings[1] as $heading): ?>
                        <li><a href="#<?= e(policy_anchor($heading)) ?>"><?= e(trim($heading)) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </nav>
        <?php endif; ?>
        <?= render_policy(policy_text($page)) ?>
        <?php if ($updated): ?>
            <p class="meta">Last updated <?= e((new DateTimeImmutable($updated))->format('j F Y')) ?>.</p>
        <?php endif; ?>
        <?php if (is_admin()): ?>
            <p><a class="button small ghost" href="admin?tab=pages#<?= e($page) ?>">Edit this page</a></p>
        <?php endif; ?>
    </section>
    <?php
    render_footer();
}

/**
 * The Help page's default wording. Admins can change it in admin → Pages. Help icons around the
 * site link to its headings (help#sizes and so on), so keep those headings if you edit it.
 */
function default_help_text(): string
{
    return <<<'TXT'
## Getting started

{site_name} is for buying, selling, swapping and giving away things in person, and for swapping skills as time-swaps. Everything happens through the site: you don't need to share your phone number or address with anyone.

- Join, then add your sizes and turn on alerts (the "Getting started" panel on Browse walks you through it).
- Read the house rules and safety tips before you meet anyone.
- Not sure about something? Look for the small ? next to a heading: it explains that section.

![A help icon next to the “My sizes” heading, showing a short note with a More help link](images/help/help-help-icon.svg)

## Listing an item

Choose *+ New Listing*. Pick a category, give it a clear title and description, and say whether it's for sale, to swap, free or a time-swap.

- Add up to 6 photos. The first is the cover. Hidden details such as where a photo was taken are removed before it's saved.
- Add a short description to each photo if you can, for members who use screen readers.
- *Tidy up* under a photo lets you brighten it, straighten it or crop it before it's uploaded. It all happens on your device: the photo isn't sent anywhere until you save the listing.
- For clothing, *Measurements* (optional) lets you add pit to pit, waist, inside leg and length, measured with the garment laid flat, in cm or inches. Sizes vary a lot between brands, so this helps people work out if it'll fit.
- Some things must be new or unopened (underwear, makeup, skincare). Binders and gaffs must be washed first.
- Tick the events or places you'll bring it to, so people can meet you there.
- Clearing out? On My Listings, *Make a bundle* groups 2 to 20 of your listings into one deal ("All 5 for £20"). Each item stays listed on its own too.
- Sold something and have another? *List a similar item* (on the sold listing, or in My Listings) starts a new listing with the same category, size, details and wording, ready for new photos. *List another like this* (*Copy* in My Listings) does the same for any of your listings.
- Once it has a title, a new listing saves itself as a draft about once a minute while you write, so you can carry on from another device. Photos are added when you save. *View drafts* beside the heading lists your drafts.
- If you pick the same photo twice, or one that's already on the listing, we'll point it out, and only one copy is kept.
- If you lower the price, the listing shows “was” and the old price for 30 days.
- At a swap event? On your profile, *QR code* shows a code that people can scan with their phone camera to open your profile and follow you. *Share my profile* copies the link.
- Want your QR code to hand? Under *QR code* on your own profile, *Add to Apple Wallet* or *Add to Google Wallet* keeps it as a card in your phone's wallet (when the site has these switched on). The card shows the site's name, your display name, when you joined and the QR code.
- Holding something for someone? *Reserve* (in your conversation, or *Reserve…* on your listing) asks who it's for and until when. The person you're messaging is picked already, or choose someone else who asked about it, or type any member's username. It ends at 11:59pm on the day you've agreed to meet (or 3 days from now if you haven't agreed one yet), and you can change the date and time. They're told it's held for them and see it under *Held for you* on Favourites. When it ends the item is available to everyone again and you'll both get a notification, so nothing's held forever for someone who doesn't turn up.

### Where to meet

Organised events and places are the safest way to meet. If you're also happy to meet somewhere else, tick the box and say roughly where, as a town or neighbourhood, never your address.

You choose how much of that area is shown on your listing:

- Just the town or city (recommended): "Kingsholm, Gloucester" shows as "Gloucester", and a village as "near Stroud".
- Exactly as you've written it.

![The area box with “Kingsholm, Gloucester” typed in and “Just the town or city” chosen, so the listing shows “Meet around: Gloucester”](images/help/help-area-privacy.svg)

What you type is kept private either way. If we can't tell which town a name is in (some names belong to several places), add your town after a comma, like "Clifton, Bristol".

### Lifts to appointments

Lifts are a favour between members, so they must be completely free.

- **No money can change hands.** No fare, no petrol or parking money, no tips and nothing else in return. Taking any kind of payment could make it a taxi or private hire journey, which needs a licence and hire-and-reward insurance.
- **Drivers: check your insurance first.** Ask your insurer whether your policy covers giving free lifts to people you've arranged to meet through a website. If you're not sure you're covered, please don't offer lifts. If you're not properly covered and there's an accident, you could be left to pay.
- **Passengers:** please don't offer the driver money or anything else. Tell a friend about the journey, and you can always say no.

When listing a lift you'll be asked to confirm you understand this, and there's no "what would you like in return" box.

### Insights on your listing

On your own listing (only you see this), *Insights* shows how many people looked at it this week, how many saved it, how many messaged you and, for items for sale, how many made an offer. If it could do better, you'll see up to three tips, such as adding more photos. Views are counted once a day per person, and nobody else sees these numbers.

## Browsing and searching

Browse by category (the menu along the top: pick a section, then a category and what kind of thing), search by keyword, and use the filters for type, condition, price, area and more.

- *Fits me* (at the start of the filters, and under the header search) shows only listings in the sizes you've saved on Account → Sizes, or close to the measurements you've saved there. It stays on, on that device, until you tap it again. Listings in your sizes have a small *Your size* tag wherever you see them.
- More listings appear as you scroll down, until you've seen them all. Going back from a listing returns you to the same place.
- The heart saves a listing to your favourites.

### Swap matches

*Swap matches* in the account menu shows members where you both have something the other wants: your swap listings that fit their wanted posts, and their swap listings that fit yours. It uses your saved searches too. Other members' saved searches only count if they've switched on *Let my saved searches suggest swaps* (Account → Privacy & Data), and nobody is ever shown what someone else searched for. From a match, *Message* them about a swap. When you have something to swap, we check about once a week and tell you about new matches; you can turn that off on Account → Notifications.

### Saved searches and alerts

Choose *Save search* on Browse to keep a set of filters. Each saved search can tell you as soon as something new matches (a notification, and a push alert if push is on). All of them go in your weekly email if you've turned that on.

On Account → Sizes, *Tell me when something in my sizes is listed* sets up an alert for a category in one step. It uses your sizes at the time, so changing them changes what you hear about.

![Choosing “All Accessories” and pressing “Tell me”, then a notification saying a new listing matches “Accessories · In my sizes”](images/help/help-size-alert.svg)

## Wanted posts

If the site has wanted posts switched on, you can post what you're looking for, such as an item in your size or a lift to an appointment. Others can offer one of their listings, and you'll be told when something new matching your post is listed.

Looking for clothing? You can add roughly the measurements you want (from something that fits you well, laid flat), and listings close to them match too, whatever size they say.

### Help requests

Need a skill rather than a thing, such as "can someone take in these trousers?" or "help me with my makeup for an event"? On Wanted, *Ask for help* starts a wanted post in a skills category. Members who offer time-swaps in that category get a notification (at most one a day, and they can switch it off on Account → Notifications), and your post shows you the members who offer it, so you can message them.

## Booknook

The **Booknook** (in the main links, the footer, and on the Books category) shows members' books as spines on shelves, grouped by genre, by who's offering them, or by when they were added. Point at a book, or tab to it, to see its cover, author and status; on a phone, tap once to see it and again to open it. *Grid* and *List* show the same books another way, and you can search by title, author or ISBN and filter by what's available to buy or borrow, genre, condition and price.

Each book has a badge: **For sale**, **To borrow**, **Buy or borrow**, **On loan** (with the date it's due back) or **Sold** (sold books stay on the shelf for a week).

**Listing a book.** List it in the Books category. Type its ISBN and press *Look up this ISBN* to fill in the title and author, and add its cover, from Open Library: only the ISBN is sent, from the site, not from your device. Choose *To borrow* to lend it, or *For sale* and tick *It can be borrowed too, until someone buys it*, and choose how long people can borrow it for. *Put away for now* on its page takes it off the shelf without deleting it.

**Borrowing a book.** On its page, choose how long you'd like it for, add a note if you like, and press *Request to borrow*. Its owner says yes or no (they can see how many books you've borrowed here before, and whether they came back on time), and you'll get a notification either way. If it's yes, message them to arrange collecting it. You'll get a reminder two days before it's due back, and another if it's late. If a book is out on loan, press *Tell me when it's back* to join its waitlist. Books on loan can't be bought until they're back. Nothing is paid through the site and there are no deposits: arrange collecting and giving back in your messages, and meet somewhere public.

**Lending a book.** Requests show on the book's page and in *Borrowing and lending* (in the account menu). Press *Lend it* to say yes: anyone else who asked is told it's been lent, and put on its waitlist. When you have it back, press *Mark as returned*, and anyone waiting is told. *Give them another week* moves the due date on. If you sell a book that's out on loan (to the borrower, say), the loan ends.

## Organisations

A community group, charity, collective or small business can have a shared profile, run by several members together. Open *Organisations* (in the footer, or the account menu) and press *Ask for an organisation profile*. Tell the team how you're connected to it: only they see that. Nobody else can see the profile until the team has approved it, and you'll get a notification when they have.

Once it's approved, invite the people who run it with you by their username. An **owner** can edit the profile and choose who runs it; a **manager** can edit the profile. Nobody joins until they accept. The owners (and the site's admins) choose who is shown on the organisation's profile, and the organisation on theirs: they choose when inviting someone, the invitation says which, and they can change it any time. A new name for an approved profile is checked by the team first; everything else changes straight away, including its picture (a logo or photo) and its cover image (a wide banner across the top of its profile), both added with *Edit profile*. Owners can see everything done to the profile, who runs it and its listings (and who did it) under *Activity* on its page.

Once it's approved, **Add listing** on its page lists an item for the organisation: the listing shows the organisation as the lister, and everyone who runs it can edit it, reserve it or mark it sold. Messages about its listings go to its shared inbox (**Messages** on its page), where any of you can read and reply as the organisation; the member you're talking to sees the organisation's name, not yours, while the people running it can see who wrote each reply. Organisations don't take offer or meet-up cards: buyers ask about the price and arrange meeting up in their messages.

An organisation with a front desk can be a **drop-off point**: under *Drop-offs* on its page, tick *Members can leave items with us* and give the address and when people can come. Members can then leave items there for each other (see *Drop-offs*, below). The *Drop-offs* list on its page shows what's waiting. When someone collects, type the code they show you and press *Collected*.

*Impact* (in its *Manage* menu) shows how many items went through the organisation, as a page to print or a spreadsheet, for funding reports.

## Messages and meet-ups

Message a lister from their listing. Conversations are private between the two of you.

- Quick replies fill in the message box so you can check them before sending. *+ Add your own* saves up to 6 of your own, such as “Still available, I can meet at the swap shop on Saturday”. They come first and only you see them.
- *Make an offer* at the top of a conversation (on items for sale) sends your price. It shows in the chat as a card that the seller can accept, decline or answer with another price. Offers last 48 hours, and the card shows how long is left. You'll get a reminder 12 hours before one runs out.
- *Snooze* hides a conversation until later today, tomorrow morning, Saturday or Monday, then brings it back as unread (or sooner if a new message arrives). Snoozed ones are under Messages → *Snoozed*.
- The *Buying*, *Selling* and *Unread* buttons above your conversations show just those: chats about other people's items, about yours, or with something new. They stay when you open a conversation, and *Search* at the end of the row finds any message.
- Around the time of an agreed meet-up, *On my way*, *Running 10 minutes late* and *I'm here, by the door* appear above the message box. One tap sends them, so you don't have to type while you're out.
- *Add photos* sends up to 3 photos with a message, such as a label or a mark. Only the other person can see them.
- Archive a conversation to tidy your inbox. A new message brings it back.
- The pin beside a conversation in your list keeps it at the top of your inbox, and the envelope next to it marks it read or unread without opening it. *Mark unread* leaves it to come back to, and *Mute* stops notifications for it: messages still arrive and show in the list, but don't add to the unread number at the top of the page.
- *Mark all read* (when anything is unread) clears everything at once. *Select* lets you tick several conversations, then mark them read or archive them together.
- A reply you've started but not sent shows as “Draft: …” in your list (on this device), so you can find it again.
- After you press send, you have 5 seconds to *Undo* before the message goes.
- To send a photo, you can also paste it into the message box or drag it onto it.
- A link to another listing on the site shows as a card with its photo, title and price.
- *More → Add a private note* keeps a note on the conversation, such as “said they'd bring a bag”. Only you can see it.
- *Reply* under the other person's message quotes it in yours, and *React* adds an emoji to it.
- The star beside any message keeps it handy, such as an address or an agreed time. *Starred* at the top of the conversation shows just those. Only you can see your stars.
- The pin beside the message box shares one of the site's events or places as a card, with when it's on, where it is and a map link.
- You can delete a message you sent for a few minutes afterwards. The other person then sees “Message deleted”. **Deleting doesn't remove it from our records:** if the conversation is reported, moderators can still see what was sent, so deleting can't be used to hide harassment.
- “Seen” under your latest message only shows if both of you have switched it on (Account → Privacy & Data). It's off unless you choose it.
- A gentle warning appears under messages that look like common scams (deposits, gift cards, moving to another app).

### Meet-up plans

Use the sparkly *Meet up* button at the top of a conversation (next to *Reserve* for sellers) to propose a date, time and public place, or one of the site's events. Your suggestion shows in the chat as a card, and the other person taps *Accept* or *Decline* on it right there. Both of you confirm when the exchange is done.

Once a plan is agreed, *Add to calendar* saves it to your phone or computer's calendar. We remind you both the evening before (if it was arranged before then) and again a couple of hours before.

![A conversation with an accepted meet-up plan at the Winter Clothes Swap, with buttons to confirm the exchange is complete or cancel the plan](images/help/help-meetup-plans.svg)

About an hour after a meet-up, we'll privately ask how it went. Your answer is never shown to the other person. If something went wrong, *Report a problem* goes straight to the site team.

### Drop-offs

Can't meet, or would rather not? If the site has drop-off points (some of its places, or organisations), the lister can choose *Can't meet? Leave it at a drop-off point* under the meet-up plans. Pick a place and the date you'll leave it by. Each drop-off point shows its opening days and hours (and any days it's closed, such as over the holidays), and you can only choose a day it's open. The other person accepts or declines the card, as with a meet-up.

Once it's agreed, the lister leaves the item and presses *I've left it*. The other person gets a notification and a short code, such as K7Q M4T, to show when they collect it, then presses *I've collected it* (or the organisation marks it collected). Only the two of you, and the people running an organisation drop-off point, see the code. There are no reminders or check-ins for drop-offs, because nobody has to be anywhere at a set time.

### Time-swap hours

For time-swaps (skills, lifts and favours), *Time shared* in your conversation can note how long each session took: who helped whom, how long and when. It's optional and private. Only the two of you see the notes, and *Time-swap hours* in the account menu shows your own total, such as "gave 6h · received 4h". There's no money involved and nobody is ranked. Either of you can remove a note.

## Your account

Open the menu under your profile picture. Each part of your account has its own page.

![The account menu open under the profile picture, listing Profile, Sizes, Content Control, Notifications, Password and Security](images/help/help-account-menu.svg)

### Profile

Your display name, pronouns, general area, a short bio and a profile photo. Your email address is here too: it's never shown to other members. *View profile* shows what other members see.

### Sizes

Each kind of size has a picture tile (*Dresses & skirts*, *Tops & hoodies*, *Trousers & jeans*, *Shoes*, *Bras* and so on) showing what you've chosen in it. Tap a tile and a pop-up asks for just that item's sizes: press every UK size that fits you (press again to take one off), then *Done*. For a size that isn't listed (a brand's own size, or *Adjustable*), use the last tile, *Anything else*, and type it in. The line at the top of each section lists everything you've chosen. For bras, press your band and your cup (each band chosen goes with each cup chosen). You only need UK sizes: pressing one ticks its US size, letter size and (for bras) breast-form cup for you, marked *auto*, and listings in those sizes match too. They're the usual size-chart equivalents (brands vary, so it's a guide). Auto sizes come off when the UK size does; you can still press extra sizes yourself. For a guided way through, press *Start sizing wizard*: it goes one section at a time (skip any that don't apply), and finally *Check and save* shows everything you've chosen with a *Change* button for each. Your sizes are private: they're only used for *Fits me* and size alerts.

![Size buttons grouped by sizing system, with M and UK 14 pressed](images/help/help-size-buttons.svg)

### Measuring for your sizes

Press *How to measure* at the top of the Sizes page and choose what you're measuring for, or open any tile: each has *How to measure*, with a chart. In short (use a soft tape, level and snug but not tight):

- **Dresses and skirts**: your bust (fullest part), waist (narrowest part) and hips (fullest part). UK 12 is usually about 36in bust, 29in waist and 39in hips, and each size up or down is about 2 inches more or less. If you're across two sizes, go by the biggest, or choose both.
- **Tops and hoodies**: your bust or chest at the fullest part. S is usually 32 to 34in, M 36 to 38in, L 40 to 42in.
- **Jackets and suits**: your chest under your arms, in inches; an odd number goes up to the next even size.
- **Trousers and jeans**: your waist where your trousers sit, with a finger's room, rounded up to the inch.
- **Shirts**: around the base of your neck, with a finger's room, rounded up to the half inch.
- **Shoes**: stand on paper with your heel against a wall, mark your longest toe and measure in centimetres, late in the day. Type it into the calculator and it finds your UK size.
- **Bras**: breathe out and measure under your bust: round to the nearest even number for your band. Then measure loosely around the fullest part: each inch over your band is a cup (1 A, 2 B, 3 C, 4 D, 5 DD, 6 E…). The calculator does this for you, in inches or cm. Fit varies, so a fitting can help.
- **Binders**: go by the brand's own chart, measuring your chest at the fullest part. Never size down to bind tighter: it can hurt your ribs and breathing.

The measurements you type into a calculator are only used on your screen to work out a size. They're never sent or saved.

### My measurements

At the bottom of Sizes, *My measurements* can keep the measurements of a garment that fits you well, laid flat: pit to pit, waist and inside leg, in cm or inches. *Fits me* and the *Your size* tag then also include listings whose measurements are close to yours (within about an inch, a little more for inside leg). They're private: nobody else sees them.

### Content Control

Mute words and categories you'd rather not see: they're left out of browsing, search and your alerts. Blocked members are listed here too. Nobody is told what you've muted or blocked.

### Notifications

Choose which emails, push alerts and Discord messages you get. If your account is linked with our Discord server, *Discord notifications* (next to the email choices) sends the ones you pick as direct messages from our bot, separately from push. Ones about a listing show its title, price and a small photo, unless you use discreet mode. Push works per device: turn it on for each phone or computer you use. On Android, use Chrome, Firefox or Samsung Internet (phones without Google Play services need Firefox). On iPhone, add the site to your Home Screen first.

Archived a conversation, or removed a favourite, by mistake? The message that says it's done has an *Undo* button for a little while. Ending a break has one too.

Small labels such as *Your size*, “was £12” and a listing's status explain themselves: point at one, or tap it (on a card, the first tap explains and the next opens the listing).

*Quiet hours* stops push alerts and Discord messages between times you choose, such as 10pm to 7am. Notifications still arrive on the site, and when your quiet hours end you get one alert saying how many came in. Emails aren't affected.

*Discreet mode* makes emails and alerts plain and neutral, for if someone else might see your inbox or lock screen.

### Password

Change your password. Every other device you're signed in on is signed out.

### Security

- Two-factor sign-in adds a code from an authenticator app, or a passkey, after your password.
- *Signed-in devices* shows where you're signed in. Sign out any you don't recognise, or *Sign out everywhere else*.

## Accessibility

*Accessibility* (the button on the right, or at the bottom of the page on phones, and the link in the footer) lets you choose bigger text, high contrast, an easier-to-read font, underlined links, more line spacing, less movement, bigger buttons, hiding photos until you tap them, always showing help text, and buttons that read listings and messages aloud. Your choices are kept on that device.

If you're busy typing and the site would sign you out, it keeps you signed in; if you've been away for a while, it asks first. What you type in a message or listing is kept on your device until it's sent.

## Taking a break

On *Away Mode* (in the menu under your profile picture) or My Listings, *Pause all my listings* hides them from everyone and stops new conversations. Conversations you've already started carry on. You can add an away message ("Back on the 20th") for people you're already talking to, and tick *Also reply automatically* so anyone who messages you gets it back as an "Automatic reply" (once per conversation).

## Staying safe

- Meet somewhere public, ideally at an organised event, and tell a friend where you're going.
- Never pay a deposit, use gift cards, or move the conversation to another app.
- Brand-new accounts can't share contact details, links or photos for their first few days.
- Use *Report* on any listing, message or member that worries you, and *Block* to stop someone contacting you.
- Links to other websites open a warning page first (apart from a few the site team trusts), so you always know when you're leaving. Nobody should need you to go elsewhere to buy, swap, pay or chat.
- The red *Exit site* button (or pressing Esc twice) leaves the site straight away.

## Discord verification

If the site uses Discord verification, you can *Verify with Discord* while you're waiting for approval. If you're in our Discord server with the right role, you're approved straight away. We keep only your Discord username and ID, never your Discord login.

## Your data

*Download my data* (Account → *Privacy & Data*) gives you a copy of everything we hold about you. *Delete your account* removes your account, listings, photos and messages for good. See the privacy policy for more.

## Our impact

*Our impact* (in the footer) shows what the community has done together: items rehomed, given free and donated to charity, swaps, drop-offs and time shared. It only shows totals, never anyone's own figures, and very small numbers show as "fewer than 5". You can print it or download it as a spreadsheet.

## Still stuck?

Contact the site team at {contact_email}.
TXT;
}

/** The Easy Read guide's default wording: short sentences, one idea per line, with pictures. */
function default_easy_read_text(): string
{
    return <<<'TXT'
## What this website is for

{site_name} helps people swap, sell and give away things.

You meet the other person to hand things over.

You can also swap skills, like help with a CV.

## Joining

You need to make an account.

You choose a name for other people to see.

You do not have to show your real name.

You must agree to the house rules.

## Finding things

Choose *Browse* at the top of the page.

Choose a type of thing, like clothes or shoes.

You can tell us your sizes.

Then *Fits me* shows things in your size.

![Size buttons with M and UK 14 pressed](images/help/help-size-buttons.svg)

## Listing something

Choose *+ New Listing*.

Say what the thing is.

Add photos if you can.

Say if it is for sale, to swap, or free.

We only show your town, not your street.

![Choosing to show just the town on a listing](images/help/help-area-privacy.svg)

## Things you cannot list

- Medicines or hormones.
- Needles or sharp things.
- Used underwear or used makeup.

Binders and gaffs must be washed first.

## Talking to people

Send a message from the listing.

Only you and the other person can see your messages.

Do not share your phone number or address.

## Meeting up safely

Meet in a busy public place.

The safest places are the events on this website.

Tell a friend where you are going.

Never pay money before you meet.

![A meet-up plan at a swap event](images/help/help-meetup-plans.svg)

## If something goes wrong

Press *Report* to tell the site team.

Press *Block* to stop someone messaging you.

The red *Exit site* button leaves the website fast.

You can also press the Esc key two times.

## Your account

Press your picture at the top of the page.

This opens your account pages.

![The account menu open under the profile picture](images/help/help-account-menu.svg)

You can change your name, sizes, and password there.

## Making the website easier to use

Choose *Accessibility* at the bottom of the page.

You can make the words bigger.

You can make buttons bigger.

You can turn on buttons that read things out loud.

## Getting help

Look for the small ? next to a heading.

It tells you about that part of the page.

You can email the site team at {contact_email}.
TXT;
}
