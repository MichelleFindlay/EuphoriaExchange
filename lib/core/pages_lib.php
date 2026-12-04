<?php
declare(strict_types=1);

/*
 * Terms and conditions and privacy policy pages, editable in admin → Pages.
 *
 * Text uses a few simple conventions:
 *   ## Heading         a heading (### for a smaller one)
 *   - item             a bullet point
 *   blank line         a new paragraph
 *   https://… / emails become links automatically
 *   {site_name} and {contact_email} are filled in from settings.
 */

const POLICY_PAGES = [
    'terms'   => 'Terms and conditions',
    'privacy' => 'Privacy policy',
];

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
        } elseif (preg_match('/^(#{2,3})\s+(.+)$/', $t, $m)) {
            $flush();
            $tag = strlen($m[1]) === 2 ? 'h2' : 'h3';
            $html .= "<{$tag}>" . policy_inline($m[2]) . "</{$tag}>\n";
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
    $s = preg_replace('~\bhttps?://[^\s<]+[^\s<.,;:!?)\]]~i', '<a href="$0" rel="noopener noreferrer" target="_blank">$0</a>', $s);
    return (string) preg_replace('~(?<![\w/@.])([\w.+-]+@[\w-]+(?:\.[\w-]+)+)~', '<a href="mailto:$1">$1</a>', (string) $s);
}

function default_policy_text(string $page): string
{
    if ($page === 'privacy') {
        return <<<'TXT'
## Who we are

{site_name} is a community space for buying, selling, swapping and sharing items and skills in person. If you have any questions about this policy or your data, contact us at {contact_email}.

## What we collect

- Your account details: username, display name, email address, password (stored only as a secure hash), and, if you give them, your pronouns, general area, profile text and profile photo.
- Your following relationships and, while you have it enabled, the time you last used the site while signed in.
- Anything you post: listings, descriptions, photos, prices, donation pledges and seller-confirmed donation amounts.
- The sizes you save privately to filter listings, and the specific swap-event dates you RSVP to.
- Messages you send to other members through the site.
- Wanted posts you make, and whether you said a meet-up went well. Only a count of good swaps is shown on profiles, never who said so.
- Whether you've turned on discreet mode for emails and alerts.
- If you enable browser or mobile push notifications: a device subscription endpoint and encryption keys used to deliver notifications to that device.
- Listings you save, search filters you save, and any private meet-up proposals you send or receive.
- Reports and blocks you submit, including the reason and any details you provide.
- Admins' moderation actions, including the action, target label and any note they record.
- If you turn on two-factor sign-in: your authenticator app's secret key, the public part of any passkeys you add (never your fingerprint, face or PIN, which stay on your device), and scrambled copies of your recovery codes.
- If we review new members, your answer to the joining question.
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
- Your saved sizes are private to you and are used only when you choose the “Might fit me” filter.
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

We keep your account and listings until you delete them. You can delete your account at any time from your Account page, which also deletes its listings, photos and messages. Login security records are deleted automatically after a short time.

Reports are kept for community-safety review; deleting an account removes its identity from the report record where possible. Moderation history is retained for accountability but target references are no longer linked to deleted accounts or listings. Favourites, saved searches, blocks, follows, profile photos, push subscriptions and meet-up proposals are deleted with your account. You can also remove a push subscription for an individual device from your Account page.

## Your rights

You can download a copy of your data, correct it or delete your account at any time from your Account page. You can also ask us to see, correct or delete the information we hold about you, or object to how we use it, by emailing {contact_email}. If you're unhappy with how we've handled your data, you can complain to the Information Commissioner's Office: https://ico.org.uk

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

Use messages to arrange swaps and meet-ups. Harassment, hate speech, spam or pressuring anyone will lead to removal from the site.

## Moderation

Admins and assigned moderators may review listings and reports. Admins may edit, hide or remove listings, and suspend or remove accounts that break these terms or the house rules, or that put members at risk. We may report illegal activity to the authorities.

## Our responsibility

We provide the site as it is and do our best to keep it running and safe, but we can't guarantee it will always be available or error-free. We aren't responsible for items, payments, meet-ups or anything agreed between members, as far as the law allows. Nothing in these terms affects your legal rights.

## Leaving

You can stop using the site at any time, and delete your account from your Account page. If you need help, contact us at {contact_email}.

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
