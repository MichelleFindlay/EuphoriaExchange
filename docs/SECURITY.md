# Security policy

Euphoria Exchange holds personal information about a community that can be put at risk if it leaks: names, pronouns, general areas, messages and photos. Security reports are taken seriously and handled privately.

## Supported versions

Only the **latest release** gets security fixes. Sites can install it from *Admin → Updates*, or turn on automatic updates there.

| Version | Supported |
| --- | --- |
| Latest release | ✅ |
| Older releases | ❌ (update to the latest) |
| `dev` branch | Fixes land here first, but it isn't a release |

## Reporting a vulnerability

**Please don't open a public issue, discussion or pull request for a security problem.**

Report it privately through GitHub instead: go to the repository's **Security** tab and choose **Report a vulnerability**. Only the maintainers can see the report.

Please include:

- what the problem is and what an attacker could do with it;
- the steps to reproduce it (the page, the request, and what kind of account was used: visitor, member, moderator or admin);
- the version or commit you tested;
- any proof-of-concept code, kept to the minimum needed to show the problem.

If you're unsure whether something counts, report it anyway.

## What happens next

This is a small, volunteer-run project, so these are aims rather than guarantees:

- **Within 7 days**: we'll confirm we've received your report.
- **Within 30 days**: we'll tell you whether we can reproduce it and what we plan to do.
- **Fix and release**: we'll fix confirmed problems in a new release, and let you know before it's published.
- **Credit**: with your permission, we'll credit you in the release notes and the GitHub security advisory.

Please give us a reasonable chance to release a fix before you share details publicly. We'll agree a disclosure date with you, normally within 90 days of your report.

## Scope

**In scope**: the code in this repository, including the self-updater, the setup page, the cron endpoint, the service worker, and the `.htaccess` rules it ships with.

**Out of scope**:

- problems that need an admin account, unless they let an admin do something the admin panel deliberately doesn't allow (for example, running code on the server);
- a site that's been set up against the instructions in the README, such as `debug` left on, no HTTPS, or nginx without the equivalent blocking rules;
- missing security headers or settings with no demonstrated way to exploit them;
- denial of service through high request volume, spam or social engineering;
- vulnerabilities in PHP, the web server, MySQL/MariaDB or the hosting provider themselves.

## Testing safely

When you're looking for problems:

- test on your own installation (see *Tests* in the README for setting one up), not on someone else's live site;
- don't access, change or keep other people's data. If you come across personal information by accident, stop, don't share it, and mention it in your report;
- don't do anything that degrades a service for its users.

We won't pursue or support legal action against anyone who reports a problem in good faith and follows this policy.

## For people running a site

Most of the protection depends on the site being set up as the README describes. In particular:

- **Use HTTPS.** Session cookies, passkeys and push notifications depend on it.
- **Keep `debug` off** in `config.php` on a live site. It shows error details on the page.
- **Upload the hidden `.htaccess` files.** They keep `config.php`, `lib/`, `database/`, `tests/`, `tools/`, `uploads/` and `error.log` away from the web. On nginx, add the equivalent rules yourself (listed in the README).
- **Use a long random `setup_key`**, and clear it once your admin account exists.
- **Keep the cron address secret.** If it leaks, make a new one in *Admin → Settings → Background tasks*.
- **Install updates promptly.** Security fixes only go into new releases.
- **Store database backups securely.** They contain password hashes, private messages and personal details.
- **Give admin and moderator roles only to people you trust.** Admins can see and change everything.
