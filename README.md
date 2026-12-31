# Euphoria Exchange

A small PHP community marketplace for selling, swapping and giving away items in person, and for trading skills as time-swaps. It covers clothing, shoes, gender-affirming gear, hair and beauty, accessories, books and media, home and living, skills and services, and tech and hobbies.

It runs on ordinary shared hosting (PHP and MySQL), needs no Composer packages or outside services, and updates itself from signed GitHub releases.

**Contents:** [What it does](#what-it-does) · [Requirements](#requirements) · [Install on web hosting](#install-on-web-hosting) · [After installing](#after-installing) · [Run it locally](#run-it-locally) · [Tests](#tests) · [Releasing](#releasing) · [Files](#files) · [Credits](#credits)

## What it does

This is a short overview. **[docs/FEATURES.md](docs/FEATURES.md) describes every feature in detail.**

- **Listings**: for sale, to swap, free or a time-swap, with photos (resized and stripped of hidden location data), standard UK/US sizes, category details, garment measurements, an on-device photo tidy-up, drafts that save themselves, bundles, area privacy that shows only the town, and private insights with tips for each listing.
- **Browsing**: categories, keyword search with suggestions, filters with counts, *Fits me* (your private sizes and measurements), swap matches, saved searches with instant alerts, and price-drop alerts on favourites.
- **Booknook**: books shown as spines on shelves, lending with waitlists and due-date reminders, ISBN lookup, and a cat.
- **Messages**: private conversations so nobody shares contact details, with photos, GIFs, reactions, quick replies, offers, reservations, meet-up plans with reminders and check-ins, drop-offs for people who can't meet (with opening hours), private time-swap hours, and a full inbox (pin, snooze, archive, filters, search).
- **Community**: profiles with earned badges, "good swaps" without ratings, organisations run by several members, events and places, wanted posts and help requests, charity donations, and a public impact page of community totals.
- **Notifications**: in the site, by email, browser and phone push, and Discord DMs, with quiet hours and a discreet mode for members who aren't out to everyone.
- **Safety and privacy**: reports, blocks, muted words, scam warnings, limits on new accounts, a warning page before leaving the site, a quick-exit button, two-factor sign-in and passkeys, and *Download my data*.
- **Accessibility**: an accessibility panel (larger text, high contrast, easier font, reduced motion and more), working without JavaScript, an Easy Read guide and a Help page. See [docs/ACCESSIBILITY.md](docs/ACCESSIBILITY.md).
- **Running the site**: an admin overview and weekly summary email, listing and member review with keyboard shortcuts and note templates, a history page per member, a word-list tester, moderators with chosen permissions, house rules enforced on saving, announcements, stats, a site health check, backups, a look-only demo and one-click updates.

## Requirements

- PHP 8.1 or newer, with `pdo_mysql`, `mbstring`, GD (with JPEG, PNG and WebP), EXIF and OpenSSL. Zip and sodium are needed for updates, data downloads and wallet passes.
- MySQL 5.7+ or MariaDB 10.3+
- Apache or LiteSpeed with `mod_rewrite` (nginx works with extra setup, see below)
- HTTPS, for push notifications, passkeys and secure cookies

## Install on web hosting

The site is everything in the **`UPLOAD/`** folder. That's all that goes on your hosting. The rest of the repository (this README, `docs/`, `tests/`, the GitHub files) stays behind. File paths below are inside `UPLOAD/`.

1. **Make a database.** In your hosting control panel, create a MySQL/MariaDB database and a user with full access to it. Note the name, username, password and host (usually `localhost`).
2. **Add your settings.** In `UPLOAD/`, copy `config.example.php` to `config.php` and fill in the database details.
3. **Upload the site.** Upload everything *inside* `UPLOAD/` (not the folder itself), including `config.php` and the hidden `.htaccess` files, to your site's folder (often `public_html/`).
4. **Choose PHP 8.1 or newer** in your control panel. Make sure PHP can write to the site folder so it can create `uploads/` (permissions 755 or 775 if not).
5. **Visit the site.** The tables are created on the first visit. If your database user can't create tables, import `database/schema.sql` with phpMyAdmin first.
6. **Create your admin account.** Set `setup_key` in `config.php` to a long random string, visit `setup.php`, and enter the key and your details. Once an admin exists, `setup.php` stops working.
7. **Turn on HTTPS** (most hosts offer free Let's Encrypt certificates).

### If something doesn't work

- **Pages say "Not Found":** clean addresses (`listing?id=3`, `login`) need `mod_rewrite` and `AllowOverride`. Ask your host to enable them. On a few hosts you also need `RewriteBase /your-folder/` under `RewriteEngine On` in `.htaccess`.
- **nginx instead of Apache:** `.htaccess` files are ignored, so block `/database/`, `/docs/`, `/lib/`, `/tests/`, `/tools/`, `*.sql` and `*.log` files (including `error.log`), `config.php`, `bootstrap.php`, `.update-in-progress`, `.ee-update-*` and all direct requests to `/uploads/` yourself. Also add the header `Service-Worker-Allowed: /` to `js/service-worker.js`. (Photos are always served through `photo.php`, which checks who can see them.)
- **Behind Cloudflare or another proxy:** set `trusted_proxies` in `config.php` to the proxy's addresses. Otherwise every visitor seems to come from the proxy, and a few wrong passwords can block sign-in for everyone.

## After installing

1. **Set up the background tasks (cron).** Add one cron job, every minute or every 5 minutes:

   ```
   * * * * * php /path/to/site/cron.php > /dev/null 2>&1
   ```

   Hosts that can only fetch a web address can use `https://your-site/cron?key=SECRET`. *Admin → Settings → Maintenance → Background tasks* shows both lines with your path and secret filled in. Cron sends emails, push alerts and digests, retries failed ones and tidies up. Without it the site still works and sends everything straight away, but pages are slower.
2. **Set the site address and email** in *Admin → Email* (SMTP or PHP's `mail()`), then use *Send a test email*.
3. **Go through Admin → Settings**: who can join, members-only mode, listing review, moderators, categories and features. *Admin → Site health* checks what your server provides and says what to ask your host for.
4. **Opening on a set date?** *Admin → Settings → Joining & privacy → Launch countdown* shows visitors a countdown until then. People can pre-register, or just ask to be told by email or Discord when you open. It needs cron and email (and, for Discord, the application and bot).
5. **Check the Pages tab.** The terms, privacy policy and Help page are a starting template for a UK community site, not legal advice.

**Other settings in `config.php`:** time zone (default `Europe/London`), site name, currency, minimum age, upload limit, photos per listing (`max_photos`), login throttling, `trusted_proxies`, and `binders_gaffs_new_only`. `config.php` is ignored by git, so passwords never get committed.

**Keeping it out of search engines:** every page is sent with `noindex` headers and `robots.txt` blocks all crawlers, but crawlers only read `robots.txt` from the root of the domain. If the site is in a subfolder, add this to the domain's own `robots.txt` (with your folder name):

```
User-agent: *
Disallow: /EuphoriaExchange/
```

That only stops well-behaved crawlers. Turn on members-only mode for real protection.

**Backups:** download one from *Admin → Settings → Maintenance* (or use phpMyAdmin or `mysqldump`), and download the `uploads/` folder. The backup holds private data, so keep it safe.

**Security:** to report a vulnerability, or for the settings that matter most on a live site, see [docs/SECURITY.md](docs/SECURITY.md).

## Run it locally

Create a MySQL/MariaDB database and user, copy `UPLOAD/config.example.php` to `UPLOAD/config.php` and fill in the database details, then:

```sh
cd UPLOAD
php -S localhost:8000
```

Open http://localhost:8000 and create an account.

## Tests

Every push and pull request runs these on GitHub Actions (PHP 8.1 and 8.4, with a throwaway MariaDB database), so you can just push and check the Actions tab. To run them yourself, you need PHP 8.1+ with pdo_mysql, mbstring, gd, exif and zip. Run them from the top folder (the one with this README).

| Test | What it checks | How to run it |
| --- | --- | --- |
| Regression | Logic and rules, no database needed | `php tests/regression.php` |
| Smoke | Loads every page as a visitor, member, moderator and admin; fails on any server error or PHP warning | See below |
| Layout scan | Pages in a real browser at desktop and phone sizes | See below |

**Smoke test:**

1. Create an **empty, separate** database and user for testing. The smoke test deletes everything in it.
2. `cp tests/test-config.example.php tests/test-config.php` and fill in that test database (keep `'is_test_database' => true`).
3. `EUPHORIA_CONFIG=tests/test-config.php php tests/smoke.php`

To browse the site against the test database: `EUPHORIA_CONFIG=tests/test-config.php php -S 127.0.0.1:8080 -t UPLOAD tests/router.php`

**Layout scan:** with the site running as above, run `python3 tests/layout-scan.py http://127.0.0.1:8080/ --demo`. It reports pages that scroll sideways, buttons too small to tap, tiny text, boxes that make iPhones zoom in, JavaScript errors and broken images, with screenshots in `tests/layout-scan-results/`. It only follows links and never submits forms. Add `--login` (with `EE_LOGIN` and `EE_PASSWORD` set to an account without two-factor sign-in) for member and admin pages, and `--extra-sizes` for a 320px phone and a tablet. Needs `pip install playwright` and `playwright install chromium`.

**Demo video:** with the demo switched on, run `python3 tests/demo-video.py https://your-site/` (or the local address above) to record a launch video of the demo on a phone and a desktop: browsing, search, listings, profiles, chat and meet-ups, offers, scam warnings, Wanted, events, the Booknook and its cat (with its outfits for the year), new listings, insights, the sizing wizard, time-swaps, impact, accessibility and dark mode. It makes Apple-style showcase videos with the two side by side in a laptop and a phone (1920×1080 and 1080×1920, each also without words), plus the plain recordings, one MP4 per feature, in `tests/demo-video-results/`, ready to edit in Canva. The demo notice and announcements are hidden in the recording only. `--scenes cat,chat,theme` picks scenes, `--pace 1.3` slows it down and `--cta "your-site.org"` adds a line to the closing card. `--dark` records in dark mode, `--logo` swaps the logo on the cards, and `--4k` adds 4K versions (slow). Needs Playwright as above, and ffmpeg.

To contribute changes, see [docs/CONTRIBUTING.md](docs/CONTRIBUTING.md).

## Releasing

Sites update themselves from GitHub releases (*Admin → Updates*). Each release has `release-manifest.json` (the SHA-256 of every file) and `release-manifest.sig` (an Ed25519 signature). The updater checks every file and removes ones the new release no longer has. Once `APP_UPDATE_PUBLIC_KEY` is set in `lib/core/updates_lib.php`, sites only install releases signed with the matching key, so someone who takes over the GitHub account can't push code to them.

**One-time setup** (needs PHP with sodium):

1. `php tools/release-manifest.php keygen ~/.config/euphoria-release.key`. Keep the file private and backed up, and never commit it. Losing it means sites can't take signed updates until they're updated by hand.
2. Paste the printed public key into `APP_UPDATE_PUBLIC_KEY` and release that version as below. From then on, unsigned releases are refused.

**Each release** (run the `php tools/…` commands from inside `UPLOAD/`):

1. Set `APP_VERSION` in `UPLOAD/lib/core/updates_lib.php` and commit everything.
2. `php tools/release-manifest.php build v1.2.0 --key ~/.config/euphoria-release.key`
3. `git add release-manifest.json release-manifest.sig`, commit, tag `v1.2.0`, push the tag and publish the GitHub release.
4. Optionally check with `php tools/release-manifest.php verify`.

**Sites on v1.2.x or older** can't update themselves to v1.3.0 or later, because the site moved into `UPLOAD/`. Their updater refuses the release without changing anything. Update them once by hand (upload the contents of `UPLOAD/` over the site, keeping `config.php` and `uploads/`), and they'll update themselves after that.

## Files

All of these are inside `UPLOAD/`, apart from `tests/`:

```
*.php            pages (index, listing, messages, account, admin, …)
css/style.css    styling
js/app.js        forms, push setup, the photo gallery and the light/dark switch
js/service-worker.js  push notifications and offline pages
pwa/, icons/     installable mobile web app
config.example.php  example settings (copy to config.php)
config.php       your settings and database password (not in git)
bootstrap.php    shared start-up code
lib/             shared PHP libraries
database/        schema and upgrades, plus places.tsv and towns.tsv (UK place names)
tools/           release signing and building the place list (command line only)
release-manifest.json, release-manifest.sig    file hashes and signature for the updater
images/demo/     illustrations for the demo
images/help/     illustrated screenshots for the Help page
uploads/         listing and profile photos (created automatically)
tests/           regression, routing and smoke tests (beside UPLOAD/, not uploaded)
```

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

**Data**
- The emoji picker's list (`js/emoji-data.js`) is built from Unicode's emoji-test.txt (Emoji 12.0) and Unicode 16 character names, under the [Unicode License](https://www.unicode.org/license.txt).
- UK place names suggested in area boxes come from [GeoNames](https://www.geonames.org/), licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). They're filtered to cities, towns, villages and suburbs by `tools/build-places.php` and kept in `database/places.tsv`. The site credits them in an *i* note beside each area box (sign-up, profile, listing, wanted post and the Browse area filter), since the README isn't uploaded to the server.

**Made with help from AI assistants**
- Much of the code was written with [Claude](https://www.anthropic.com/claude) by Anthropic. Those commits are marked `Co-Authored-By: Claude`.
- The app icons (`icons/`), the demo listing illustrations and profile pictures (`images/demo/`) and the Help page's illustrated screenshots (`images/help/`) were made with Claude.
- Parts of the user interface and tooling were written with [GitHub Copilot](https://github.com/features/copilot). Those commits are marked `Co-authored-by: Copilot`.

**Design**
- The stripes under the header and above the footer show **pride flags** chosen by the site's admins (Settings → General → Pride flags: one for each, or a random one on each page from a ticked set). By default they're the **Transgender Pride Flag** (Monica Helms, 1999) and the **Non-binary Pride Flag** (Kye Rowan, 2014). The others offered: Rainbow and the original eight-stripe rainbow (Gilbert Baker, 1978), Philadelphia pride (2017), Progress Pride (Daniel Quasar, 2018), Intersex-inclusive Progress Pride (Valentino Vecchietti, 2021), Intersex (Morgan Carpenter, 2013), Genderqueer (Marilyn Roxie, 2011), Genderfluid (JJ Poole, 2012), Agender (Salem X, 2014), Lesbian (Emily Gwen, 2018), Bisexual (Michael Page, 1998), Pansexual (2010), Asexual and Demisexual (AVEN community, 2010), Aromantic (Cameron Whimsy, 2014), and community flags for bigender, demigirl, demiboy, androgyne, gay men, polysexual, omnisexual, graysexual, aroace, abrosexual and polyamory. Colours are the commonly published values, in `lib/core/flags_lib.php`; flags with a symbol are shown as stripes of their colours.
- The "easier-to-read font" accessibility option asks for [Atkinson Hyperlegible](https://www.brailleinstitute.org/freefont/) by the Braille Institute (SIL Open Font License) among other fonts, if it's installed on the visitor's device. No font files are included.

**Development**
- Tests run on [GitHub Actions](https://github.com/features/actions) with [actions/checkout](https://github.com/actions/checkout) (MIT), [shivammathur/setup-php](https://github.com/shivammathur/setup-php) (MIT) and the official [MariaDB Docker image](https://hub.docker.com/_/mariadb).
- Updates are fetched from GitHub releases through the [GitHub REST API](https://docs.github.com/en/rest).
