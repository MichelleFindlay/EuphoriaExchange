#!/usr/bin/env python3
"""
Layout scan: opens every page it can reach in a real browser (Chromium, through Playwright) at
desktop and phone sizes, and reports what looks broken.

For each page and screen size it checks:
  - the page loads (no 404 or 500), with no JavaScript errors and no broken images or files
  - nothing makes the page scroll sideways, and which elements stick out past the screen
  - (phones) buttons and links big enough to tap (24 by 24 px, WCAG 2.5.8; links inside
    sentences don't count), text no smaller than 12 px, and form boxes at 16 px or more
    (smaller ones make iPhones zoom in when tapped)
  - (phones) the site name or logo doesn't run into the header icons, and the tab bar along
    the bottom doesn't cover the end of the page
and saves a screenshot of each.

It only follows ordinary links (GET); it never submits forms, so it changes nothing,
apart from starting the demo (if it's switched on) and signing in (if you ask it to).

Use it against a test copy of the site, for example the one the smoke test uses:

    EUPHORIA_CONFIG=tests/test-config.php php -S 127.0.0.1:8080 -t UPLOAD tests/router.php
    python3 tests/layout-scan.py http://127.0.0.1:8080/

Options:
    --demo            also look around as the demo member (needs the demo switched on)
    --login           also sign in, with the EE_LOGIN and EE_PASSWORD environment variables
                      (an admin account sees the admin pages too; two-factor sign-in isn't
                      supported, so use an account without it)
    --local-files     use this copy's css/, js/ and images/ instead of the site's, to try
                      changes on a live site before uploading them
    --extra-sizes     also check a small phone (320 px) and a tablet (820 px)
    --max-pages N     stop after N pages for each visitor (default 200)
    --out DIR         where to put the report and screenshots (default tests/layout-scan-results)

Needs: pip install playwright && playwright install chromium
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys
import time
from pathlib import Path
from urllib.parse import parse_qsl, urlencode, urljoin, urlparse, urlunparse

from playwright.sync_api import sync_playwright

SIZES = {
    'desktop': {'viewport': {'width': 1366, 'height': 900}, 'is_mobile': False, 'has_touch': False},
    'phone': {'viewport': {'width': 360, 'height': 780}, 'is_mobile': True, 'has_touch': True, 'device_scale_factor': 2},
}
EXTRA_SIZES = {
    'small-phone': {'viewport': {'width': 320, 'height': 640}, 'is_mobile': True, 'has_touch': True, 'device_scale_factor': 2},
    'tablet': {'viewport': {'width': 820, 'height': 1180}, 'is_mobile': True, 'has_touch': True, 'device_scale_factor': 2},
}
PHONE_UA = ('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) '
            'Chrome/126.0 Mobile Safari/537.36')

# Addresses that do something, download a file or answer with data rather than a page.
SKIP = re.compile(
    r'^/(logout|download-data|database-backup|wallet-pass|meetup-calendar|meetup-plan-calendar|cron|photo|'
    r'profile-photo|setup|verify|magic-link|reset-password|login-verify|discord-verify|leaving|announcement-dismiss|'
    r'preference|session-ping|unread-count|messages-poll|typing|search-suggest|place-search|gif-search|gif-preview|'
    r'push-subscription|recently-viewed|listing-autosave|passkey|demo|.*-action)(\.php)?$'
)
SKIP_QUERY = {'action', 'format', 'view', 'token', 'csrf', 'export', 'download'}
# Query values that pick a different page (the rest are treated as "another one of the same").
DISTINCT_VALUES = {'tab', 'section', 'type', 'kind', 'status', 'filter', 'mode', 'show'}
PER_PATTERN = 2  # pages checked for each address pattern (two listings, two profiles...)
PER_PATH = 8     # and for each page, however its filters are combined

SEEDS = ['', 'help', 'rules', 'terms', 'privacy', 'accessibility', 'easy-read', 'wanted', 'meetups',
         'login', 'register', 'forgot-password', 'demo']
MEMBER_SEEDS = ['my-listings', 'saved', 'messages', 'notifications', 'listing-form', 'wanted-form', 'bundle-form',
                'account', 'account?section=sizes', 'account?section=away', 'account?section=muted',
                'account?section=notifications', 'account?section=password', 'account?section=security',
                'account?section=privacy', 'two-factor-setup', 'quick-replies']
ADMIN_SEEDS = ['admin']

PAGE_CHECKS = r"""
(isPhone) => {
  const vw = document.documentElement.clientWidth;
  const out = {overflowX: 0, offenders: [], smallTargets: [], smallText: [], zoomInputs: [], header: null, coveredEnd: null, brokenImages: []};
  const describe = (el) => {
    let s = el.tagName.toLowerCase();
    if (el.id) s += '#' + el.id;
    const cls = [...el.classList].slice(0, 3);
    if (cls.length) s += '.' + cls.join('.');
    const text = (el.getAttribute('aria-label') || el.innerText || el.value || el.alt || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    return text ? s + ' "' + text + '"' : s;
  };
  const visible = (el) => {
    const st = getComputedStyle(el);
    if (st.display === 'none' || st.visibility === 'hidden' || parseFloat(st.opacity) === 0) return false;
    const r = el.getBoundingClientRect();
    return r.width > 1 && r.height > 1;
  };
  // Inside a closed <details> (a dropdown that isn't open): Chrome still reports it as visible.
  const closedAway = (el) => { const d = el.closest('details:not([open])'); return d && !el.closest('summary') && d !== el; };
  const clipped = (el) => {
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      const st = getComputedStyle(p);
      if (st.overflowX !== 'visible' || st.position === 'fixed' && p.getBoundingClientRect().right <= vw + 1) return true;
      if (st.display === 'none' || st.visibility === 'hidden') return true;
    }
    return false;
  };
  // Sideways scrolling, and the outermost elements that cause it.
  out.overflowX = Math.max(0, document.documentElement.scrollWidth - vw);
  const all = [...document.body.querySelectorAll('*')];
  const sticking = new Set();
  for (const el of all) {
    if (!visible(el) || closedAway(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.right <= 0) continue; // parked off-screen on purpose, like skip links until they're focused
    if ((r.right > vw + 1 || r.left < -1) && !clipped(el)) sticking.add(el);
  }
  for (const el of sticking) {
    if (el.parentElement && sticking.has(el.parentElement)) continue;
    const r = el.getBoundingClientRect();
    out.offenders.push(describe(el) + ' (' + Math.round(r.left) + '..' + Math.round(r.right) + ' of ' + vw + ')');
  }
  if (isPhone) {
    // Tap targets.
    for (const el of document.querySelectorAll('a[href], button, select, textarea, summary, [role=button], input:not([type=hidden])')) {
      if (!visible(el) || closedAway(el) || el.closest('.sr-only')) continue;
      const r = el.getBoundingClientRect();
      if (r.right <= 0) continue;
      if (r.width >= 24 && r.height >= 24) continue;
      const type = (el.getAttribute('type') || '').toLowerCase();
      if ((type === 'checkbox' || type === 'radio') && el.closest('label')) {
        const lr = el.closest('label').getBoundingClientRect();
        if (lr.height >= 24) continue;
      }
      if (el.tagName === 'A' && getComputedStyle(el).display === 'inline') {
        const block = el.parentElement;
        if (block && (block.innerText || '').trim().length > (el.innerText || '').trim().length + 10) continue; // a link in a sentence
      }
      out.smallTargets.push(describe(el) + ' ' + Math.round(r.width) + 'x' + Math.round(r.height));
    }
    // Small text.
    const seen = new Set();
    for (const el of all) {
      if (!visible(el) || closedAway(el) || el.closest('.sr-only, svg')) continue;
      const own = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim().length > 1);
      if (!own) continue;
      const size = parseFloat(getComputedStyle(el).fontSize);
      if (size < 12) {
        const key = describe(el).replace(/ ".*/, '') + ' ' + size + 'px';
        if (!seen.has(key)) { seen.add(key); out.smallText.push(describe(el) + ' ' + size + 'px'); }
      }
    }
    // Form boxes that make iPhones zoom in when tapped.
    for (const el of document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not([type=file]):not([type=range]):not([type=color]), select, textarea')) {
      if (!visible(el)) continue;
      const size = parseFloat(getComputedStyle(el).fontSize);
      if (size < 16) out.zoomInputs.push(describe(el) + ' ' + size + 'px');
    }
    // The header: the site name or logo against the icons.
    const brand = document.querySelector('.site-header .brand');
    const tools = document.querySelector('.site-header .main-nav-tools') || document.querySelector('.site-header .main-nav');
    if (brand && tools && visible(tools)) {
      const b = brand.getBoundingClientRect(), t = tools.getBoundingClientRect();
      const name = brand.querySelector('.brand-name');
      const nameCut = name && visible(name) && name.scrollWidth > name.clientWidth + 1;
      if (b.right > t.left + 1 && b.bottom > t.top && b.top < t.bottom) out.header = 'the site name/logo runs into the header icons';
      else if (nameCut) out.header = 'the site name is cut short ("…")';
    }
    // The tab bar along the bottom covering the end of the page.
    const bar = document.querySelector('.main-nav-primary');
    if (bar && visible(bar) && getComputedStyle(bar).position === 'fixed') {
      window.scrollTo(0, document.documentElement.scrollHeight);
      const footer = document.querySelector('.site-footer');
      const last = footer ? [...footer.querySelectorAll('*')].filter(visible).pop() : null;
      if (last) {
        const lr = last.getBoundingClientRect(), br = bar.getBoundingClientRect();
        if (lr.bottom > br.top + 2) out.coveredEnd = describe(last) + ' is under the bottom tab bar by ' + Math.round(lr.bottom - br.top) + 'px';
      }
      window.scrollTo(0, 0);
    }
  }
  for (const img of document.images) {
    if (img.complete && img.naturalWidth === 0 && visible(img)) out.brokenImages.push(img.currentSrc || img.src);
  }
  return out;
}
"""


def normalise(base: str, href: str, page: str | None = None) -> str | None:
    """The address to visit for a link (found on page, or the base), or None to leave it alone."""
    url = urljoin(page or base, href)
    u, b = urlparse(url), urlparse(base)
    if u.scheme not in ('http', 'https') or u.netloc != b.netloc:
        return None
    path = u.path[len(b.path.rstrip('/')):] if u.path.startswith(b.path.rstrip('/')) else u.path
    if SKIP.match(path or '/'):
        return None
    q = [(k, v) for k, v in parse_qsl(u.query, keep_blank_values=True)]
    if any(k in SKIP_QUERY for k, _ in q):
        return None
    if re.search(r'\.(css|js|png|jpe?g|gif|webp|svg|ico|ics|pdf|zip|json|xml|txt|tsv|webmanifest)$', path, re.I):
        return None
    return urlunparse((u.scheme, u.netloc, u.path, '', urlencode(sorted(q)), ''))


def pattern(url: str) -> str:
    u = urlparse(url)
    keys = sorted(f'{k}={v}' if k in DISTINCT_VALUES else k for k, v in parse_qsl(u.query, keep_blank_values=True))
    return u.path + '?' + '&'.join(keys)


def slug(url: str) -> str:
    u = urlparse(url)
    s = (u.path.strip('/') or 'home') + ('_' + u.query if u.query else '')
    return re.sub(r'[^A-Za-z0-9_.-]+', '-', s)[:120]


def scan_as(browser, who: str, base: str, seeds: list[str], sizes: dict, out: Path, max_pages: int,
            setup=None, local_files: Path | None = None) -> list[dict]:
    """Crawls as one visitor (sharing sign-in between sizes) and checks every page at every size."""
    state = None
    if setup:
        ctx = browser.new_context(**SIZES['desktop'])
        page = ctx.new_page()
        if not setup(page):
            ctx.close()
            print(f'  [{who}] skipped: could not get started')
            return []
        state = ctx.storage_state()
        ctx.close()

    contexts = {}
    for name, opts in sizes.items():
        kwargs = dict(opts)
        if opts.get('is_mobile'):
            kwargs['user_agent'] = PHONE_UA
        if state:
            kwargs['storage_state'] = state
        ctx = browser.new_context(**kwargs)
        if local_files:
            use_local_files(ctx, base, local_files)
        contexts[name] = ctx

    queue = [u for u in (normalise(base, s) for s in seeds) if u]
    seen_urls, per_pattern, per_path, results = set(), {}, {}, []
    while queue and len(results) < max_pages:
        url = queue.pop(0)
        if url in seen_urls:
            continue
        seen_urls.add(url)
        pat = pattern(url)
        path = urlparse(url).path
        if per_pattern.get(pat, 0) >= PER_PATTERN or per_path.get(path, 0) >= PER_PATH:
            continue
        per_pattern[pat] = per_pattern.get(pat, 0) + 1
        per_path[path] = per_path.get(path, 0) + 1

        entry = {'who': who, 'url': url, 'sizes': {}}
        for name, ctx in contexts.items():
            page = ctx.new_page()
            errors, failed = [], []
            page.on('pageerror', lambda ex, errors=errors: errors.append(str(ex).splitlines()[0][:200]))
            page.on('console', lambda m, errors=errors: errors.append(m.text[:200]) if m.type == 'error' else None)
            page.on('response', lambda r, failed=failed: failed.append(f'{r.status} {r.url}') if r.status >= 400 and r.url != url else None)
            try:
                resp = page.goto(url, wait_until='load', timeout=30000)
                page.wait_for_timeout(400)
                status = resp.status if resp else 0
                final = page.url
                if final.rstrip('/') != url.rstrip('/') and urlparse(final).path != urlparse(url).path:
                    entry['sizes'][name] = {'status': status, 'redirected_to': final}
                    page.close()
                    continue
                checks = page.evaluate(PAGE_CHECKS, name != 'desktop')
                shot = out / 'screenshots' / who / name / (slug(url) + '.png')
                shot.parent.mkdir(parents=True, exist_ok=True)
                page.screenshot(path=str(shot), full_page=True)
                checks.update({'status': status, 'errors': sorted(set(errors)), 'failed': sorted(set(failed)), 'screenshot': str(shot)})
                entry['sizes'][name] = checks
                if name == 'desktop':
                    for href in page.eval_on_selector_all('a[href]', 'els => els.map(a => a.getAttribute("href"))'):
                        n = normalise(base, href, url)
                        if n and n not in seen_urls:
                            queue.append(n)
            except Exception as ex:  # a page that won't load is a finding too
                entry['sizes'][name] = {'status': 0, 'errors': [f'could not load: {ex}'.splitlines()[0][:200]]}
            page.close()
        results.append(entry)
        print(f'  [{who}] {len(results):3d} {url}')
    for ctx in contexts.values():
        ctx.close()
    return results


def use_local_files(ctx, base: str, folder: Path) -> None:
    """Serves the site's css/, js/ and images/ from this copy instead of the server, to try changes on a live site."""
    types = {'.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.png': 'image/png'}

    def handle(route):
        rel = urlparse(route.request.url).path[len(urlparse(base).path):]
        local = (folder / rel).resolve()
        # The service worker stays the server's: it needs a header only the server sends.
        if folder.resolve() in local.parents and local.is_file() and local.suffix in types and local.name != 'service-worker.js':
            route.fulfill(status=200, body=local.read_bytes(), headers={'Content-Type': types[local.suffix], 'Cache-Control': 'no-store'})
        else:
            route.continue_()
    ctx.route(re.compile('^' + re.escape(base) + r'(css|js|images)/'), handle)


def problems_of(entry: dict) -> list[str]:
    found = []
    for size, c in entry['sizes'].items():
        if 'redirected_to' in c:
            continue
        p = []
        if c.get('status', 200) >= 400 or c.get('status') == 0:
            p.append(f"HTTP {c.get('status')}")
        p += [f'JS error: {e}' for e in c.get('errors', [])]
        p += [f'failed to load: {f}' for f in c.get('failed', [])]
        p += [f'broken image: {i}' for i in c.get('brokenImages', [])]
        if c.get('overflowX', 0) > 1:
            p.append(f"scrolls sideways by {c['overflowX']}px")
        p += [f'sticks out: {o}' for o in c.get('offenders', [])[:8]]
        if c.get('header'):
            p.append(c['header'])
        if c.get('coveredEnd'):
            p.append(c['coveredEnd'])
        p += [f'small tap target: {t}' for t in c.get('smallTargets', [])[:8]]
        p += [f'text under 12px: {t}' for t in c.get('smallText', [])[:5]]
        p += [f'form box under 16px (iPhone zooms in): {t}' for t in c.get('zoomInputs', [])[:5]]
        found += [f'{size}: {x}' for x in p]
    return found


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('base')
    ap.add_argument('--demo', action='store_true')
    ap.add_argument('--login', action='store_true')
    ap.add_argument('--extra-sizes', action='store_true')
    ap.add_argument('--max-pages', type=int, default=200)
    ap.add_argument('--local-files', action='store_true',
                    help="use this copy's css/, js/ and images/ in place of the site's, to try changes before uploading them")
    ap.add_argument('--out', default=str(Path(__file__).resolve().parent / 'layout-scan-results'))
    args = ap.parse_args()
    base = args.base if args.base.endswith('/') else args.base + '/'
    out = Path(args.out)
    out.mkdir(parents=True, exist_ok=True)
    sizes = dict(SIZES, **(EXTRA_SIZES if args.extra_sizes else {}))
    local = Path(__file__).resolve().parent.parent / 'UPLOAD' if args.local_files else None

    def start_demo(page) -> bool:
        page.goto(base + 'demo')
        button = page.locator('form[action="demo"] button[value="start"]')
        if button.count() == 0:
            return False
        button.first.click()
        page.wait_for_load_state('load')
        if 'go' not in page.url and not page.locator('.demo-banner').count():
            page.goto(base + 'demo?go=1')
        return page.locator('.demo-banner').count() > 0

    def sign_in(page) -> bool:
        login, password = os.environ.get('EE_LOGIN', ''), os.environ.get('EE_PASSWORD', '')
        if not login or not password:
            print('  --login needs EE_LOGIN and EE_PASSWORD set')
            return False
        page.goto(base + 'login')
        page.fill('#login', login)
        page.fill('#password', password)
        page.locator('#password').press('Enter')
        page.wait_for_load_state('load')
        return 'login' not in urlparse(page.url).path

    results = []
    started = time.time()
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        print('Visitor (not signed in):')
        results += scan_as(browser, 'visitor', base, SEEDS, sizes, out, args.max_pages, local_files=local)
        if args.demo:
            print('Demo member:')
            results += scan_as(browser, 'demo', base, SEEDS + MEMBER_SEEDS, sizes, out, args.max_pages, start_demo, local)
        if args.login:
            print('Signed in:')
            results += scan_as(browser, 'member', base, ADMIN_SEEDS + MEMBER_SEEDS + SEEDS, sizes, out, args.max_pages, sign_in, local)
        browser.close()

    (out / 'report.json').write_text(json.dumps(results, indent=1))
    lines = [f'# Layout scan of {base}', '', f'{len(results)} pages checked at {", ".join(sizes)} in {round(time.time() - started)}s.', '']
    bad = 0
    for entry in results:
        found = problems_of(entry)
        if found:
            bad += 1
            lines.append(f"## [{entry['who']}] {entry['url']}")
            lines += [f'- {f}' for f in found]
            lines.append('')
    if not bad:
        lines.append('No problems found.')
    (out / 'report.md').write_text('\n'.join(lines))
    print(f'\n{bad} of {len(results)} pages have something to look at. Report: {out / "report.md"}')
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main())
