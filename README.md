# Euphoria Exchange

A small PHP community marketplace for selling, swapping and giving away items in person, and for trading skills as time-swaps. It covers clothing, shoes, gender-affirming gear, hair and beauty, accessories, books and media, home and living, skills and services, and tech and hobbies.

## Features

- **Registration and login.** Passwords are hashed with `password_hash`. Members must agree to the house rules and confirm they meet the minimum age. Failed logins are throttled per IP.
- **Listings** can be *for sale*, *to swap*, *free* or a *time-swap* (for skills). Each has optional photos (up to 6 by default, set by `max_photos` in `config.php`), size, condition and a general meeting area. Still JPEG/PNG/WebP photos are resized to a maximum 1600px edge and recompressed (JPEG/WebP quality 82; PNG compression level 9); the recompressed copy is always the one kept, because it has none of the original's hidden metadata (such as where the photo was taken). GIFs and animated PNG/WebP files keep their animation, but their metadata (EXIF, XMP, comments and text) is removed. The first photo is the cover. When editing, listers can remove photos, put them in any order with up and down arrows (which work by keyboard and without JavaScript), or turn a photo the right way up (left, right or upside down; previewed straight away and saved as a new file with the listing). Animated photos and GIFs can't be turned. The listing page shows a gallery.
- **Browse** by category and subcategory, search by keyword (including category-specific details such as brand or size; with the database's full-text index, every word of three or more letters must appear, and "boot" also finds "boots"), and filter by area, listing type, individual category details or your private **Might fit me** size profile.
- **Private messages** between the lister and an interested member, so people can arrange a meet-up without sharing contact details. Quick replies (such as "Yes, it's still available. When and where suits you?" or "Sorry, it's gone now") fill in the message box with one tap so it can be checked before sending; without JavaScript they send straight away. Sellers and buyers get different ones. Long conversations show the latest 50 messages, with *Show earlier messages* for the rest. Members can **archive** a conversation to tidy it out of their inbox (Messages → *Archived*); nothing is deleted, the other member isn't told, and a new message from either side brings it back. Admins can also archive conversations about sold or removed items automatically after a number of days (Settings). When messaging, buyers can tick other items from the same seller under *Also ask about…*, and those items are listed as links under the message, so a clear-out can be sorted in one conversation.
- **Bundles**: sellers group 2 to 20 of their live listings into one deal (*My Listings → Make a bundle*), with an optional price for the lot ("All 5 for £20"), "free to whoever takes them all", or no price ("ask the seller"). Each item stays listed on its own. Bundles show on the seller's profile and on each item's page, and the bundle page shows the items still available, what they'd cost separately, and a message form. Messages about a bundle go in the conversation for its first available item and are marked as being about the bundle. *Mark all as sold* marks every available item sold; removing a bundle keeps the items listed. A bundle is hidden once fewer than 2 of its items are available. Bundle text is checked against the same banned words as listings and, when listing review is on, waits in the *Review* tab. Members can report a bundle, and admins can remove any bundle from its page.
- **Photo descriptions**: each listing photo has an optional "Describe this photo" box (up to 250 characters) for members who use screen readers. The description becomes the photo's alt text and its caption in the photo viewer, is checked against the banned words, and is shown to moderators in the *Review* tab. Photos without one fall back to "Photo 2 of 4: Black boots".
- **Community safety**: members can report a listing, bundle, member or message for review by an admin or trusted moderator, and block another member to hide each other’s listings and stop messages. When a report is marked reviewed or dismissed, the person who made it is told privately that it was looked at (and whether action was needed), with no details about anyone else; admins can untick this for a report.
- **Formal warnings** (admin → *Members* → *Warn*): a step before suspension. The member gets a notification, a push alert and an email (discreet mode applies), and sees their warnings at the top of their Account page. Warnings are logged in *Activity*, listed against the member in *Members*, and shown next to the member in *Reports* and next to the lister in *Review*.
- **Returning-member hints** (admin → *Review* and *Members*): flags a member who signed up or last signed in from the same network as a suspended member, or who shares an unusual email domain with one (big providers such as Gmail are ignored). It's a hint for admins to look into; nothing is blocked. The site never stores IP addresses for this: only a keyed one-way hash (HMAC-SHA256 with a random key kept in the database) taken at sign-up and at each sign-in. Mention this in your privacy policy if you edit it.
- **Muted words and categories** (Account → *Muted words and categories*): members list words (up to 50) and tick categories or subcategories they never want to see. Matching listings are left out of browsing, search, member profiles, bundles, weekly saved-search digests and wanted-post alerts, and matching posts are left out of the wanted board. A word also hides longer words that start with it ("binder" hides "binders", but "bra" doesn't hide "zebra"), and capital letters don't matter. Opening a muted listing from a link asks first, with *Show it anyway*. Mutes are private and included in *Download my data*.
- **Take a break** (*My Listings* or Account → *Take a break*): one switch pauses all of a member's listings. They're hidden from everyone else (browsing, profiles, bundles, favourites, digests and wanted alerts), nobody can start a new conversation about them, and no "still available?" reminders are sent. Existing conversations carry on. Bringing them back restarts each live listing's 30-day availability timer.
- **Saved listings and searches**: members can save listings and filtered searches. The heart in the main menu opens saved items. When enabled in Account → Email notifications, a weekly digest lists new search matches and price or availability changes to saved listings, and is sent only when there is something new.
- **Notifications**: the bell in the header opens a dropdown of the latest notifications (messages, listing updates, check-ins, account news), with unread ones marked and *Mark all as read*. Choosing one opens it and marks it read. The list loads only when the bell is opened, and *See all notifications* (or the bell itself, without JavaScript) opens the full page.
- **Browser and mobile push notifications**: members can opt in separately for each browser or device to receive new-message, account/listing, weekly saved-item and availability alerts in addition to email. Push payloads are encrypted; private message text is never included. Members choose which kinds of alert they want (messages, check-ins, listing updates, wanted posts, the weekly update, announcements) for all their devices at once; account and safety notices always come through. VAPID keys are generated automatically and the private key stays in the site's database. Requires HTTPS, PHP OpenSSL and outbound HTTPS access with PHP URL streams enabled. On iPhone and iPad, add the site to the Home Screen and open it there; push requires iOS/iPadOS 16.4 or newer. Push subscriptions are removed from Account or automatically when a browser endpoint expires.
- **Meet-up check-ins**: about an hour after an agreed meet-up time, both members are asked privately "How did your meet-up go?" by an in-app notification and push alert, and at the top of the conversation: *Yes, it went OK* (which also confirms the exchange complete and then offers "This swap went well"), *It didn't happen*, or *Report a problem*, which opens a report with the meet-up's details filled in. Answers are never shown to the other member. Sent by cron, or every few minutes during normal browsing if cron isn't set up; meet-ups from before the feature existed aren't asked about.
- **Meet-up coordination** in message threads: propose a date, time and public place, or choose an upcoming official site event. Both members must confirm an exchange complete; either member can cancel a plan. The site encourages public, organised events and includes safety reminders.
- **Saved drafts**: the listing and wanted forms keep what's being typed in the browser's own storage, so a dropped connection or closed tab doesn't lose it. Coming back to the form brings it back, with a *Start again* button. Photos can't be kept. Drafts are tied to the member's account on that device, are cleared once the listing is published, on logging out and after 14 days, and never reach the server.
- **Listing freshness**: after 30 days, listers who have availability emails enabled are asked to confirm. Listings are hidden 7 days later if they don't confirm and can be restored with one click.
- **Announcements** (admin → *Announcements*): admins post a short notice, with an optional "More details" link (a page on the site or an https address), for everyone or signed-in members only, optionally until a set date. It shows at the top of every page until it ends, an admin ends it, or the visitor dismisses it (remembered in a cookie on that device, so nothing about who read what is stored). Admins can also send it as a push alert to members with push turned on. Members in discreet mode get a neutral alert.
- **Community stats** (admin → *Stats*): monthly totals for the last 12 months (new members, active members, new listings, items marked sold or gone, completed exchanges, event RSVPs, wanted posts found and confirmed donations), plus live listings by category, with a CSV download for reports to funders or partner groups. Figures are counted from records the site already keeps. Nothing extra is collected, and no figure identifies a member.
- **Site health** (admin → *Site health*): checks what the server provides and what each thing is for, with a tick, "worth a look" or cross, and what to ask the hosting company when something's missing. Covers PHP and its extensions (GD with JPEG/PNG/WebP, EXIF, sodium, zip, OpenSSL), the uploads folders and upload size limits, free disk space, HTTPS, push delivery, email, the site address, cron, the database version and search index, and (where PHP can tell) Apache modules.
- **Quick rejection reasons** in the *Review* tab: one-tap reasons for not approving a listing, bundle or member ("The photos don't clearly show the item", "This category is for new, unworn or sealed items only"…) that fill the reason box, ready to edit. Without JavaScript the box offers them as suggestions.
- **Event flyers**: *Print a flyer* on each event or place makes a printable page with the details and a QR code that opens the items people are bringing. Only the flyer is printed.
- **Getting started checklist**: new members see a small panel on the browse page and *My Listings*: add your sizes, turn on alerts, read the safety tips, list your first item. It goes once every step is done or they hide it. Members who joined before it existed don't see it.
- **Admin moderation history**: admins can review recent report, listing and member decisions, including moderator actions, with the recorded staff member, time and any moderation note.
- **My listings**: edit a listing, mark it as gone, relist it or remove it while keeping existing messages. *List another like this* (on the listing page, or *Copy* in My listings) starts a new listing with the same category, type, price, size, condition, details, description, meeting places and donation choice, but no title or photos; binders and gaffs must be confirmed as washed again.
- **Member profiles**: add a profile photo and short bio, optionally show your general area, control whether other members see your last-seen time, and follow members. Signed-in members can browse profiles, listings, followers and following.
- **Events and places**: admins add swap events and regular meeting places. Events can be one-off (dates optional, shown as "Date to be confirmed" until set) or repeating every week, every two weeks or monthly (for example "first Saturday" or "last Friday"), with optional times, optional start and end dates and a schedule note. The site works out the next date. Approved members can RSVP for a specific upcoming occurrence and download an `.ics` calendar file; only admins see attendee names and counts. When listing an item, members can tick which events or places they'll bring it to. Past events drop off browsing automatically. Admins can hide meetups from visitors in *Settings* while keeping them available to approved members.
- **Charity donations** (optional, switched on by an admin): whenever someone lists an item for sale, the form asks whether they'd like to donate part of the sale, with quick choices (No thanks, 10%, 25%, 50%, 100% or another percentage) and a live preview of the amount. After marking the listing sold, a seller can confirm the amount actually donated. The public homepage shows seller-confirmed totals by charity; these are self-reported, not independently verified. Admins manage the charity list, write a note for sellers and can switch new pledges off.
- **Account page** (*Account* in the menu, next to *Log out*): members can edit their display name, pronouns, general area, profile text and photo, save private clothing, footwear and gear sizes for the *Might fit me* filter, choose whether to show their area and last-seen time on their profile, change their email (with their password, and a new confirmation link when email is set up), change their password (they're emailed when it changes, and every other device they're signed in on is signed out; a password reset or an admin's 2FA reset signs out every device), sign out on every other device with *Sign out everywhere else* (which also cancels sign-in and reset links already emailed), and delete their account along with all their listings, photos and messages. The last remaining admin can't delete themselves.
- **Two-factor sign-in and passkeys** (Account page → *Two-factor sign-in*): members can add an **authenticator app** (QR code, a typed key, or an "open in app" link on phones) and/or **passkeys** (Face ID, Touch ID, Windows Hello, Android, security keys). Once either is set up, logging in asks for a 6-digit code or a passkey after the password. Passkeys can also be used to **sign in without a password**. Members get 10 single-use **recovery codes** when they turn it on. Codes can't be reused, wrong attempts are limited, and members are emailed about security changes when email is set up. Admins can **Reset 2FA** for a locked-out member from the *Members* tab. Passkeys need the site on HTTPS, and they're tied to the site's address: if the address changes (admin → Email → Site address), existing passkeys stop working and members need to add them again.
- **Demo** (switch on in admin → Settings; linked in the footer, the welcome banner and the login page): visitors look around the **real site** as an example member, Alex, with made-up members and listings in every category, favourites, messages with an offer and a meet-up plan, wanted posts and account pages. In demo mode every database query goes to separate `demo_` tables (created automatically and refreshed daily from `lib/demo/demo_seed.php`), so real members, listings and messages can never appear. It's look-only: form submissions are refused with a friendly note, and each demo page runs in a database transaction that's always rolled back, so nothing changes. *Exit demo* (or logging out) returns to the real site. Email and push are off in the demo. Example listings use built-in illustrations from `images/demo/`. How it works is in `lib/demo/demo_lib.php`.
- **Choosing categories** (admin *Settings*): untick a category or subcategory to hide it from browsing, the list-something form, the house rules page and the demo. Existing listings are kept and come back if the category or subcategory is ticked again.
- **Category-specific listing details**: optional fields appear for the selected category, such as clothing measurements, appliance testing, or service availability. They are saved with the listing and shown to viewers and admins reviewing it.
- **Discreet mode** (Account page): for members who aren't out to everyone who might see their inbox or lock screen. Their emails come from a neutral sender ("Account notifications") with a plain subject such as "You have a new update" and just the link they need: no site name, item details or names. Sign-in, verification and password-reset emails keep their working links. Push alerts just say "New update". It's applied when each email or alert is sent, so it covers every notification. Links still contain the site's web address, so for full discretion host the site at a neutral address.
- **Download my data** (Account page, confirmed with your password): a ZIP of everything held about the member (account and preferences, private size profile, listings with photos, wanted posts, messages, meet-up plans and event RSVPs, confirmed donations, saved searches and listings, follows, blocks, reports made, notifications) as readable JSON plus a README. Other members appear by display name only, and security secrets are never included. Without PHP's zip extension it downloads the JSON on its own.
- **Standard sizes**: size boxes are dropdowns of worldwide standard sizes instead of blank fields. Clothing: letter sizes; women's UK, US, EU/France, Italy, Australia/NZ and Japan; men's chest, EU suit, waist and collar. Footwear: UK, EU, US women's and men's, and Japan/Mondopoint cm, with half sizes. Gear: UK and EU bra sizes and breast-form cups. The list-something and wanted forms only offer the lists that fit the chosen category, and "Other…" allows non-standard sizes. Members pick any number of their sizes on the Account page for "Might fit me". Size filters match whole sizes, so "UK 1" doesn't match "UK 14". The catalogue is in `lib/listings/size_lib.php`.
- **Wanted posts** (off by default; switch on in admin → Settings, which adds *Wanted* to the menu): members post what they're looking for, items or help such as a lift, with optional size, area and "needed by" date. Others help by offering one of their listings, or by listing something new for it (offered automatically), and the poster messages them about that listing as usual, so blocks, reports and meet-up plans all still apply. New listings in the same category (and size, if given) are alerted to the poster, at most 3 at a time, by notification, push and email (with its own email preference). Matching runs from cron, or every few minutes during normal browsing if cron isn't set up. Posts close after their needed-by date or 60 days. Members can have 10 open at once. House rules apply, and admins can remove posts.
- **Trust without ratings**: after a meet-up, each person can tick "This swap went well". Profiles and listings then show "✓ 12 good swaps". Only meet-ups both people confirmed complete count, there's no negative feedback and no written reviews, and nobody can see who gave it.
- **Make an offer**: on items for sale, buyers make an offer from the conversation (up to the asking price). Whoever receives it can accept, decline or suggest another price, and either side can keep countering. Every step is posted into the conversation. Accepting reserves the item and declines other buyers' pending offers (they're told). Offers expire after 48 hours. The listing page has a *Make an offer* button.
- **Scam and safety warnings**: messages asking for gift cards, a deposit or payment up front, couriers or shipping fees, "PayPal friends and family" or similar unprotected payments, or moving to WhatsApp, Telegram and so on, plus a phone number, email or link in the very first message, show the recipient a gentle warning under that message. Nothing is blocked for established members. Brand-new accounts (first 3 days) can't share phone numbers, emails or links, and are limited to 5 new conversations and 40 messages a day. Admins and moderators aren't limited. The rules are in `lib/community/scam_lib.php`.
- **Quick exit**: a red *Exit site* button fixed to the right of every page (bottom-right on phones). It blanks the page and replaces it with a neutral site (BBC Weather by default, changeable in admin Settings) so *Back* doesn't return here. Pressing Esc twice does the same. Without JavaScript it's still a plain link off the site.
- **Accessibility**: an *Accessibility* button under the exit button opens options for larger text, high contrast (light and dark), an easier-to-read font, underlined links, more line spacing and reduced motion. Choices are remembered on the device and applied as the page loads. There's also a *Skip to main content* link for keyboard users, clear focus outlines, and the device's reduce-motion setting is respected. [docs/ACCESSIBILITY.md](docs/ACCESSIBILITY.md) covers what's supported, known gaps and how to test changes.
- **Terms and conditions and privacy policy**: public pages linked in every footer, which new members must agree to when they join. Admins edit both in the *Pages* tab using simple formatting (`## headings`, `- bullets`, blank lines between paragraphs), set the contact email they mention, and can reset either page to the default wording. The defaults are a starting template for a UK community site, not legal advice.
- **Email** (optional, admin *Email* tab): send email through any SMTP server (STARTTLS on port 587 or SSL/TLS on port 465, with username and password) or through PHP's built-in `mail()` on hosts that support it, with a *Send a test email* button that shows the server's reply if something's wrong. When email is switched on, members can request a one-time sign-in link from the login page; links expire after 15 minutes, and accounts with two-factor sign-in still require their second step. The *Forgot your password?* option sends a single-use reset link that expires after 30 minutes. Admins can separately switch notifications on or off for new messages, account approval, listing submission, listing approval, weekly listing digests and availability reminders; members choose which to receive on their *Account* page. A pending listing gets an immediate email saying it is waiting for review, followed by another when approved. Notifications are on by default and only send when email is switched on. The SMTP client is built in, so there's nothing extra to install. The SMTP password is stored in the database and is never shown again after saving.
- **Background tasks (cron)**: point **one** host cron job at `cron.php`, every minute (or every 5 minutes): `* * * * * php /path/to/EuphoriaExchange/cron.php > /dev/null 2>&1`. Hosts that can only fetch a web address can use `https://your-site/cron?key=SECRET` instead. Admin → Settings → *Background tasks* shows both lines with your path and secret filled in, plus when cron last ran, what's waiting, and failed messages with a *Try again* button. Each run:
  - sends queued **emails and push alerts**, retrying failures (after 2, 4, 8 and 16 minutes) before giving up
  - runs the **daily notifications** once a day from 08:00 site time: saved-search and saved-listing digests (at most weekly, only when there's something new), availability reminders and hiding stale listings
  - tidies up expired sign-in links, old login attempts and old outbox records

  While cron is running, notification emails and push alerts are queued and sent in the background, so pages stay fast. **If cron isn't set up, or stops for more than 10 minutes, they're sent immediately instead, so nothing is lost.** Sign-in emails (verification, magic links, password resets) are always sent immediately. `tools/send-search-digests.php` still works on its own from the command line (`php tools/send-search-digests.php`), but `cron.php` already runs it, so you only need the one cron job. Set the public site address in Admin → Email before enabling notifications.
- **Software updates** (*Admin → Updates*): check for the latest stable GitHub release and install it, or opt in to automatic updates (checked by cron at most every six hours). Automatic updates are off by default. Updates require outbound HTTPS, PHP's ZIP extension and a writable application directory; the updater preserves `config.php`, uploads and `error.log`, and the site's normal database migrations run after installation. Publish a stable GitHub release before using this feature.
- **Email verification**: when email is switched on, new members are sent a "confirm your email" link (valid for 48 hours) and, by default, can't take part until they click it. They can ask for a new link from their account page. Admins can resend the link or mark an email as confirmed from the *Members* tab. Members who joined before this existed count as confirmed.
- **Member approval** (optional, in admin Settings): new sign-ups wait for an admin before they can take part. The join form asks an optional question (you set the wording) that only admins see. Waiting members can log in but only see a "waiting for approval" page. They can't list, message or browse a members-only site. Admins approve or reject them (with a reason the member sees when they log in) in the *Review* tab. Existing members aren't affected.
- **Listing review** (optional, in admin Settings): new listings, and edits to live ones, wait in the *Review* tab until approved. Admins and moderators see each listing in full, with any flagged words, and approve or reject it with a reason. The lister gets a site message either way and can edit and resubmit. The Admin or Moderation menu link shows how many listings are waiting.
- **Moderators**: admins can designate approved members as moderators. Moderators can review pending listings and reports only; they cannot access member email addresses, member management, or email and site settings.
- **Members-only mode**: an admin setting that hides browsing and listings from anyone who isn't logged in. The house rules, login and join pages stay public.
- **Admin panel** (`admin.php`): manage events and places, charity donations, turn members-only mode on or off, search members, assign moderators, make or remove admins, suspend or unsuspend members (a suspended member can't log in and their listings are hidden), delete accounts, remove any listing, and review the *Activity* history of moderation decisions. Moderators see only listing review and reports.
- **Admin database backup** (*Settings*): download a complete SQL backup without saving it on the server. It includes private account data, password hashes, messages and settings; store the file securely and restore it into an empty database.
- **House rules are enforced when a listing is saved:**
  - Listings that mention hormones, prescription medication, needles or sharps are blocked. Admins can change the blocked words, and add **review words** that hold a listing or bundle in the *Review* tab before it goes live even when review is off (Admin → Settings → *Word lists*). The built-in list is `default_banned_terms()` in `lib/listings/house_rules.php`.
  - Underwear, makeup, skincare and hair care must be listed as *new, unworn or sealed*.
  - For binders and gaffs, the lister must confirm the item has been washed and write a condition description. Set `binders_gaffs_new_only` in `config.php` to accept only new ones.
  - Skills and services are always listed as time-swaps.
- Safety tips for meeting in person, plus CSRF protection, secure session cookies and a strict Content-Security-Policy.

## Speed

- Cards, thumbnails, avatars and the logo use a small copy of each photo (at most 640px), and the main photo on a listing page uses a 1024px copy (with the full size offered to large, sharp screens). Copies are kept in `uploads/thumbs` and `uploads/medium`. They're made when a listing is saved, and for older photos a few at a time by cron (or all at once with `php tools/make-photo-copies.php`); until a photo has them, the full size is sent. Pages never resize photos while loading, because doing a whole page at once can overload shared hosting. The photo viewer always shows the full size.
- Search uses a full-text index, so it stays quick as listings grow. If the database can't create it, search works as before (Admin → *Site health* says which).
- Photos and avatars can be kept by browsers for a day (they're stored under names that never change) and answer "not modified" when they haven't changed. Photo requests release the session straight away, so a page's photos load side by side instead of one at a time.
- `.htaccess` compresses text files and lets browsers keep the stylesheet and script for a year (their links change whenever the files do). Needs Apache's `mod_deflate`, `mod_expires` and `mod_headers`, which most hosts have.
- The database upgrade after an update runs in one request at a time and finishes even if that visitor leaves; anyone else gets a short "being upgraded" page meanwhile.
- Without cron, the wanted-match and meet-up check-in scans run after the page has been sent (on PHP-FPM or LiteSpeed), so nobody waits for them. Setting up cron is still best.

## Requirements

- PHP 8.1 or newer, with `pdo_mysql`, `mbstring`, GD, EXIF and OpenSSL extensions. GD must support JPEG, PNG and WebP for compression; EXIF is used to correct JPEG orientation. Push delivery also needs outbound HTTPS access to browser push services.
- MySQL 5.7+ or MariaDB 10.3+
- No Composer packages

## Running locally

Create a MySQL/MariaDB database and user, copy `config.example.php` to `config.php`, fill in the database details, then:

```sh
php -S localhost:8000
```

Then open http://localhost:8000 and create an account.

Run the database-free regression checks with `php tests/regression.php`.

## Uploading to web hosting

Everything lives in one folder (plus `lib/` for shared code, `database/` for the schema, and `css/`, `js/` and `uploads/` subfolders), so it works on ordinary shared hosting (Apache or LiteSpeed with PHP).

1. In your hosting control panel, create a MySQL/MariaDB database and a database user with full access to it. Note the database name, username, password and host (usually `localhost`).
2. Copy `config.example.php` to `config.php` and fill in those details.
3. Upload every file in this folder, including `config.php` and **the hidden `.htaccess` files**, to your site's folder (often `public_html/`, or a subfolder of it). You don't need to upload `README.md`, the `docs/`, `tests/` and `.github/` folders, `LICENSE` or `.gitignore`.
4. Make sure PHP can write to the site folder so it can create `uploads/` for photos. On most hosts it already can. If not, set the folder's permissions to 755 (or 775) in your control panel.
5. In your hosting control panel, choose PHP 8.1 or newer.
6. Visit the site. The tables are created automatically on the first visit from `database/schema.sql`. If your database user isn't allowed to create tables, import `database/schema.sql` with phpMyAdmin first.
7. Create your admin account: in `config.php`, set `setup_key` to a long random string, then visit `setup.php` on your site. Enter the key and your account details. If you've already registered, log in first and setup offers to make that account the admin. Once an admin exists, `setup.php` stops working. Admins can appoint moderators and make other members admins from the admin panel.
8. Turn on HTTPS (most hosts offer free Let's Encrypt certificates). Session cookies are marked `Secure` automatically when HTTPS is on.

**Pretty links:** pages have clean addresses such as `listing?id=3` and `login`, with no `.php`. This relies on the rewrite rules in `.htaccess`, so Apache needs `mod_rewrite` enabled (it almost always is on shared hosting, and LiteSpeed supports it too). Old `.php` links are permanently redirected to the clean ones. If pages show "Not Found" after uploading, ask your host to enable `mod_rewrite` and `AllowOverride` for your site. On a few hosts you also need to add `RewriteBase /your-folder/` under `RewriteEngine On`.

The `.htaccess` files stop direct access to `database/`, `docs/`, `lib/`, `tests/` and `tools/`, and block all direct requests to `uploads/`; photos are served through `photo.php`, which only shows a photo to people who can see its listing. If your host uses nginx rather than Apache, `.htaccess` files are ignored, so configure it to block `/database/`, `/docs/`, `/lib/`, `/tests/`, `/tools/`, `*.sql` and `*.log` files (including `error.log`, which holds server paths and error details), `config.php`, `bootstrap.php`, `.update-in-progress`, `.ee-update-*` and all direct requests to `/uploads/`, and add the header `Service-Worker-Allowed: /` to `js/service-worker.js`.

**Behind a reverse proxy or CDN** (such as Cloudflare): set `trusted_proxies` in `config.php` to the proxy's addresses, so sign-in limits count each visitor's real address. Otherwise every visitor appears to come from the proxy, and a few wrong passwords can block sign-in for everyone.

**Security:** to report a vulnerability, see [docs/SECURITY.md](docs/SECURITY.md), which also lists the settings that matter most on a live site.

**Keeping it out of search engines:** every page, photo and file is sent with `X-Robots-Tag: noindex, nofollow, …` headers and a `robots` meta tag, and `robots.txt` asks all robots not to crawl anything. Crawlers only read `robots.txt` from the **root of the domain** (for example `https://example.org/robots.txt`). If the site lives in a subfolder, add these lines to the domain's own `robots.txt` instead (change the folder name to match):

```
User-agent: *
Disallow: /EuphoriaExchange/
```

Well-behaved crawlers follow these rules, but they can't stop a scraper that ignores them. Turn on members-only mode for real protection.

**Backups:** export the database with phpMyAdmin (or `mysqldump`) and download the `uploads/` folder.

## Configuration

`config.php` holds your database details and is ignored by git, so passwords never get committed. Start from `config.example.php`. It also sets the timezone used for event times (default `Europe/London`), the setup key, the default for members-only mode, the site name, currency, minimum age, upload size limit, login throttling (`login_max_attempts` failures per IP address, or per /64 for IPv6, within `login_window_minutes`, and twice that per account, so rotating addresses doesn't allow unlimited guesses at one account; sign-in and reset email requests have their own limit), `trusted_proxies` (see above) and the binders/gaffs policy, which you can change. The categories are defined in `lib/listings/categories.php`.

## Files

```
index.php, register.php, login.php, logout.php, rules.php,
setup.php, admin.php, meetups.php, account.php, account-status.php, cron.php, login-verify.php, two-factor-setup.php, passkey.php, wanted.php, wanted-form.php, wanted-action.php, download-data.php, push-subscription.php, demo.php, terms.php, privacy.php, verify.php,
listing.php, listing-form.php, listing-action.php, member.php, member-action.php, profile-photo.php, photo.php,
my-listings.php, messages.php    pages
css/style.css    styling
js/app.js        forms, push setup, the photo gallery and the light/dark switch
js/service-worker.js  background push notifications
pwa/manifest.webmanifest and icons/    installable mobile web app assets
config.example.php  example settings (copy to config.php)
config.php       your settings and database password (not in git)
bootstrap.php    root entry point for shared initialization
lib/             shared PHP libraries and include-only code
database/        database schema and upgrade source
tests/           regression, routing and full smoke tests
tools/           release signing (command line only)
release-manifest.json, release-manifest.sig    file hashes and signature for the updater
images/demo/     illustrations for the read-only demo
uploads/         listing and profile photos (created automatically)
```


## Tests

Every push and pull request runs all of these on GitHub Actions (`.github/workflows/tests.yml`), on PHP 8.1 and 8.4 with a throwaway MariaDB database, so you can also just push and check the Actions tab. To run them yourself:

You need PHP 8.1+ (with pdo_mysql, mbstring, gd, exif and zip) on the command line.

- **Regression tests** (no database needed): `php tests/regression.php`
- **Smoke test** (loads every page as a visitor, member, moderator and admin, and fails on any server error or PHP warning):
  1. Create an **empty, separate** MySQL/MariaDB database and user for testing. The smoke test deletes everything in it.
  2. `cp tests/test-config.example.php tests/test-config.php` and fill in that test database (keep `'is_test_database' => true`).
  3. `EUPHORIA_CONFIG=tests/test-config.php php tests/smoke.php`

To try the site locally against the test database: `EUPHORIA_CONFIG=tests/test-config.php php -S 127.0.0.1:8080 -t . tests/router.php`

To contribute changes, see [docs/CONTRIBUTING.md](docs/CONTRIBUTING.md).

## Releasing

Sites update themselves from GitHub releases (admin → Updates). Each release carries `release-manifest.json` (the SHA-256 of every file, and the version) and `release-manifest.sig` (an Ed25519 signature). The updater checks every file against the manifest, and removes files an older release shipped that the new one doesn't. Once `APP_UPDATE_PUBLIC_KEY` is set in `lib/core/updates_lib.php`, sites only install releases signed with the matching key, so someone who takes over the GitHub account can't push code to them.

One-time setup (needs PHP with the sodium extension):

1. `php tools/release-manifest.php keygen ~/.config/euphoria-release.key`. Keep that file private and backed up, and never commit it. Losing it means sites can't take signed updates until they're updated by hand.
2. Paste the printed public key into `APP_UPDATE_PUBLIC_KEY` and release that version as below. From then on, unsigned releases are refused.

For each release:

1. Set `APP_VERSION` in `lib/core/updates_lib.php`, then commit everything.
2. `php tools/release-manifest.php build v1.2.0 --key ~/.config/euphoria-release.key`
3. `git add release-manifest.json release-manifest.sig`, commit, tag `v1.2.0` and push the tag, then publish the GitHub release.
4. Optionally check with `php tools/release-manifest.php verify`.

## Credits

Euphoria Exchange has no third-party code libraries: everything in this repository was written for the project. It does build on the work of others, credited here with thanks.

**Runs on**
- [PHP](https://www.php.net/) (PHP License), including the bundled extensions it uses: PDO, mbstring, GD, EXIF, Zip, OpenSSL and sodium. These are backed by [OpenSSL](https://www.openssl.org/) (Apache 2.0) and [libsodium](https://libsodium.org/) by Frank Denis (ISC licence).
- [MariaDB](https://mariadb.org/) (GPL v2) or [MySQL](https://www.mysql.com/) (GPL v2) for the database.

**Standards implemented from their published specifications** (no code copied from other implementations)
- Authenticator app codes: TOTP ([RFC 6238](https://www.rfc-editor.org/rfc/rfc6238)), HOTP ([RFC 4226](https://www.rfc-editor.org/rfc/rfc4226)) and Base32 ([RFC 4648](https://www.rfc-editor.org/rfc/rfc4648)).
- The setup QR code: QR Code (ISO/IEC 18004), byte mode with Reed-Solomon error correction.
- Passkeys: [Web Authentication](https://www.w3.org/TR/webauthn-2/) (W3C), with CBOR ([RFC 8949](https://www.rfc-editor.org/rfc/rfc8949)) and COSE keys ([RFC 9052](https://www.rfc-editor.org/rfc/rfc9052) and [RFC 9053](https://www.rfc-editor.org/rfc/rfc9053)).
- Push notifications: Web Push ([RFC 8030](https://www.rfc-editor.org/rfc/rfc8030)), message encryption ([RFC 8291](https://www.rfc-editor.org/rfc/rfc8291), [RFC 8188](https://www.rfc-editor.org/rfc/rfc8188)) and VAPID ([RFC 8292](https://www.rfc-editor.org/rfc/rfc8292)).
- Signed updates: Ed25519 signatures ([RFC 8032](https://www.rfc-editor.org/rfc/rfc8032)), via sodium.
- Calendar files for meet-ups: iCalendar ([RFC 5545](https://www.rfc-editor.org/rfc/rfc5545)).

**Made with help from AI assistants**
- Much of the code was written with [Claude](https://www.anthropic.com/claude) by Anthropic. Those commits are marked `Co-Authored-By: Claude`.
- The app icons (`icons/`) and the demo listing illustrations (`images/demo/`) were made with Claude.
- Parts of the user interface and tooling were written with [GitHub Copilot](https://github.com/features/copilot). Those commits are marked `Co-authored-by: Copilot`.

**Design**
- The stripes under the header and above the footer use the colours of the **Transgender Pride Flag**, designed by Monica Helms (1999), and the **Non-binary Pride Flag**, designed by Kye Rowan (2014).
- The "easier-to-read font" accessibility option asks for [Atkinson Hyperlegible](https://www.brailleinstitute.org/freefont/) by the Braille Institute (SIL Open Font License) among other fonts, if it's installed on the visitor's device. No font files are included.

**Development**
- Tests run on [GitHub Actions](https://github.com/features/actions) with [actions/checkout](https://github.com/actions/checkout) (MIT), [shivammathur/setup-php](https://github.com/shivammathur/setup-php) (MIT) and the official [MariaDB Docker image](https://hub.docker.com/_/mariadb).
- Updates are fetched from GitHub releases through the [GitHub REST API](https://docs.github.com/en/rest).
