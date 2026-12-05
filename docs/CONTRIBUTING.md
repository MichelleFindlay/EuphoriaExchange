# Contributing to Euphoria Exchange

Thanks for helping. Euphoria Exchange is a community marketplace for a group of people who need to feel safe using it, so changes are judged first on whether they keep members' information private and the site easy to use, and only then on features.

**Found a security problem?** Don't open an issue or pull request. Follow [SECURITY.md](SECURITY.md) instead.

## Ways to help

- **Report a bug**: open an issue saying what you did, what you expected and what happened instead, with your browser and device. Screenshots help, but crop out other people's names, messages and photos.
- **Suggest a feature**: open an issue describing the problem it solves for members or admins before writing code, so we can agree on the approach first.
- **Fix something**: issues are a good place to start. Comment on one to say you're working on it.
- **Improve accessibility**: [ACCESSIBILITY.md](ACCESSIBILITY.md) lists known gaps.
- **Improve the wording**: the site's text should be plain, friendly and short. Clearer wording is always welcome.

## Setting up

You need PHP 8.1 or newer on the command line, with the `pdo_mysql`, `mbstring`, `gd`, `exif` and `zip` extensions, and a MySQL or MariaDB server. There's no build step, no Composer and no JavaScript bundler.

1. Fork the repository and clone your fork.
2. Create an **empty, separate** database and user for development. The smoke test deletes everything in it.
3. `cp tests/test-config.example.php tests/test-config.php` and fill in that database. Keep `'is_test_database' => true`.
4. Run the site locally:
   ```
   EUPHORIA_CONFIG=tests/test-config.php php -S 127.0.0.1:8080 -t UPLOAD tests/router.php
   ```
   Open <http://127.0.0.1:8080>. The tables are created on the first visit. To make yourself an admin, visit `/setup` and enter the `setup_key` from your test config.

`tests/test-config.php` and `config.php` are ignored by git. Never commit them.

## Making a change

1. Branch from `dev` (not `main`): `git switch dev && git switch -c short-description`.
2. Make your change, keeping it focused on one thing.
3. Run the tests (below) and check the change in a browser, including at phone width.
4. Update `README.md` if you changed something members or admins see, or how the site is installed or configured.
5. Open a pull request **into `dev`**. `main` only receives tested work from `dev`, and releases are made from it.

### Tests

```
php tests/regression.php
EUPHORIA_CONFIG=tests/test-config.php php tests/smoke.php
node --check js/app.js   # if you have Node.js; CI runs this too
```

- **`regression.php`** checks individual functions and needs no database. Add a check here when you fix a bug or add logic that can be tested on its own.
- **`smoke.php`** loads every page as a visitor, member, moderator and admin, and fails on any server error or PHP warning. New pages and new admin tabs are picked up automatically.

Both must pass before a pull request is merged.

## How the code is organised

The site is the `UPLOAD/` folder; everything in this table is inside it apart from `tests/` and `docs/`, which sit beside it with the README and aren't uploaded. Run the commands above from the top folder.

| Where | What |
| --- | --- |
| `UPLOAD/*.php` | One file per page or form handler. `listing.php` is served at `/listing`. These stay at the top of `UPLOAD/` because each file name is its web address. |
| `lib/core/` | The database, shared helpers, page layout, background jobs, updates, site health, Markdown, QR codes and photo metadata. |
| `lib/notify/` | Email, in-app notifications, push alerts and discreet mode. |
| `lib/members/` | Sign-in security (two-factor, passkeys), blocking and visibility, muting, moderation tools, trust ("good swaps") and the getting-started checklist. |
| `lib/listings/` | Categories, house rules and word lists, sizes, search, bundles, charity donations and offers. |
| `lib/community/` | Events and places, meet-up check-ins, wanted posts, conversations, scam warnings, announcements and stats. |
| `lib/demo/` | The demo and its example data. |
| `database/schema.sql` | Every table. |
| `css/style.css`, `js/app.js` | All styling and all browser code. |
| `js/service-worker.js`, `pwa/` | Push notifications and the installable app. |
| `tests/` | Regression and smoke tests, and the local development router. |
| `tools/` | Command-line scripts: release signing, and the daily notifications job (normally run by `cron.php`). |
| `docs/` | Accessibility, contributing, security and code of conduct. |

**Moving files:** a site updates using the updater from the version it already has. Since v1.3.0 the updater installs the `UPLOAD/` folder of a release (or the whole release, for older ones), and refuses one that's missing `admin.php`, `bootstrap.php`, `database/schema.sql` or `lib/core/updates_lib.php` there, so never move or delete those; `tests/regression.php` checks for them. Sites on v1.2.x or older expect the site at the top of the release, so they need one update by hand to reach v1.3.0 (see "Releasing" in the README). Before moving anything else the updater might look for, check the required-file list in the last few releases' `lib/core/updates_lib.php` (or `lib/updates_lib.php` before v1.2.5).

Everything in `lib/` is loaded by `bootstrap.php` and never served directly. To add a shared file, put it in the folder that fits and add it to the list in `bootstrap.php`.

Every page starts with `require __DIR__ . '/bootstrap.php';`, which sets security headers, starts the session and loads `lib/`. The rewrite rules in `.htaccess` (and `tests/router.php` locally) give each root file its clean address. You don't need to register new pages anywhere.

## Code guidelines

### Security and privacy (required)

- **Database**: always use prepared statements with `?` placeholders. Never put request data into SQL. If a column or table name must vary, choose it from a fixed list in the code.
- **Output**: escape everything shown in HTML with `e()`. Helpers that return HTML must escape what they include.
- **Forms**: every `POST` handler calls `verify_csrf()` before doing anything, and every form includes `<?= csrf_field() ?>`. Changes only happen on `POST`, never `GET`.
- **Access**: start pages with `require_login()`, `require_moderator()` or `require_admin()` as appropriate. When loading something by ID, check the current member is allowed it (for example `WHERE id = ? AND user_id = ?`), and respect blocks with `member_blocked_between()` and listing visibility with `listing_visible_to()`.
- **Redirects**: send members back with `safe_next()` for anything that came from the request.
- **No inline scripts or styles.** The Content-Security-Policy only allows files from the site itself, so `<script>` blocks, `onclick=` attributes and `style=` attributes won't work. Put code in `js/app.js` and styles in `css/style.css`.
- **No outside services.** Don't add fonts, scripts, analytics, embeds or images from other sites. They'd tell a third party who is visiting.
- **Personal data**: collect only what a feature needs. Anything new about a member must be included in *Download my data* (`download-data.php`) and removed when they delete their account. Never write private details to `error.log`.
- **Photos**: go through `store_photo()`, which strips hidden metadata such as location, and are only served through `photo.php`.

### PHP

- Every file starts with `declare(strict_types=1);`.
- Four-space indentation, and the style of the surrounding code.
- Plain PHP with no frameworks or Composer packages. The site has to run on ordinary shared hosting by uploading files.
- Read request values with `input()` (it trims, limits length and never returns arrays).
- Show members a friendly message for problems they can fix; let unexpected errors reach the error handler, which logs them.

### Database changes

The site upgrades its own database, so a schema change has three parts:

1. Change the `CREATE TABLE` in `database/schema.sql` (used for new sites).
2. Add an upgrade step to `install_schema()` in `lib/core/db.php` that checks first and only then changes the table (for example `SHOW COLUMNS ... LIKE 'new_column'`, then `ALTER TABLE`), so existing sites catch up and it's safe to run again.
3. Increase `SCHEMA_VERSION` in `lib/core/db.php`.

New tables get demo copies automatically. If your feature shows something in the demo, add example data to `lib/demo/demo_seed.php`.

### HTML, CSS and JavaScript

- Plain JavaScript with no libraries. Pages must still work without JavaScript where they reasonably can, because forms submit normally.
- Use real `<button>`s and `<a>` links, label every form field, and keep everything usable by keyboard. Run through the checks in [ACCESSIBILITY.md](ACCESSIBILITY.md).
- Check new styles in light, dark and high-contrast modes, with the larger text sizes, and at phone width.

### Writing for the site

- British English (colour, favourite, organise).
- Short, plain sentences in a warm tone. Say what happened and what to do next.
- Never assume a member's gender, and use the pronouns they've given.

## Commits and pull requests

- Write commit subjects in the imperative, under about 70 characters: "Add saved search alerts", not "added alerts" or "fixes".
- Explain *why* in the commit body or pull request when it isn't obvious.
- In the pull request, say what changed, how you tested it, and include before/after screenshots for visible changes (using made-up data).
- Keep unrelated changes, such as reformatting, out of the pull request.

## Licence

Euphoria Exchange is licensed under the [GNU General Public License v3.0](../LICENSE). By contributing, you agree that your contributions are licensed under the same terms.
