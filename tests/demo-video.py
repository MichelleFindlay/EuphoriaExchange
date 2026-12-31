#!/usr/bin/env python3
"""
Demo video: records a launch video of the site's demo, ready to post or to edit in Canva.

It starts the demo, plays through every main feature as Alex, the example member, on a phone
and on a desktop, then puts the two side by side in a laptop and a phone on a clean background,
with a short headline for each feature (the "showcase"). Searches are typed a letter at a time,
taps and clicks show, scrolls ease in and out, and page loads are cut out.

    python3 tests/demo-video.py https://your-site/
    python3 tests/demo-video.py http://127.0.0.1:8080/      (a local copy, see the README)

The demo has to be switched on (admin → Settings → Features & limits). Like the demo itself,
this changes nothing on the site. The demo notice, announcements and the floating buttons are
hidden in the recording only.

It makes, in tests/demo-video-results/:
    showcase-landscape.mp4            1920 x 1080, laptop and phone, with headlines
    showcase-portrait.mp4             1080 x 1920 for Reels, TikTok, Shorts and Stories
    showcase-*-no-text.mp4            the same without words, to add your own text in Canva
    showcase-*-4k.mp4                 with --4k, the same in 4K (3840 x 2160 and 2160 x 3840)
    phone/ and desktop/               the plain screen recordings: full.mp4, scenes/NN-*.mp4
                                      (one per feature) and stills/NN-*.jpg
    captions.txt                      each scene's headline and when it shows

Scenes (choose some with --scenes browse,search,chat):
    browse search listing profile chat offer safety wanted events books catname cat catseasons
    newlisting mylistings sizes timeswaps impact access theme
A scene whose page is switched off on the site (Booknook, time-swaps, the impact page...) is left out.

Options:
    --scenes LIST     which scenes, in order (default: all)
    --pace N          slow everything down (above 1) or speed it up (below 1); default 1
    --cta TEXT        a last line on the closing card, such as the site's address
    --logo FILE       the logo for the opening and closing cards (PNG, SVG, JPG or WebP; a
                      transparent PNG or an SVG looks best), in place of the site's own
    --logo-dark FILE  the one for when the video is dark (default: the same as --logo); the
                      cards swap logos when "Light or dark" switches the look
    --no-logo         no logo on the cards, just the name
    --name TEXT       the name on the cards (default: the site's name); --name "" for none,
                      if your logo already says it
    --dark            record in dark mode (the last scene then switches to light)
    --keep-notices    keep the demo notice, announcements and floating buttons
    --no-showcase     only make the plain phone and desktop recordings
    --fps N           frames per second (default 30)
    --4k              also make the showcase in 4K (3840 x 2160 and 2160 x 3840, as
                      showcase-*-4k.mp4), with the desktop recorded at 3840 x 2160; slower
    --show            show the browser while recording
    --out DIR         where to put the videos (default tests/demo-video-results)

There's no sound: add music in Canva (or CapCut, or the app you post with).

Needs: pip install playwright && playwright install chromium, and ffmpeg.
"""
from __future__ import annotations

import argparse
import asyncio
import base64
import bisect
import contextlib
import json
import math
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import urlparse

try:
    from playwright.async_api import async_playwright
except ModuleNotFoundError:
    sys.exit('This needs Playwright. If pip refuses to install it for the system Python, use a virtual environment:\n'
             '    python3 -m venv ~/.venvs/playwright\n'
             '    ~/.venvs/playwright/bin/pip install playwright\n'
             '    ~/.venvs/playwright/bin/python -m playwright install chromium\n'
             'then run this with ~/.venvs/playwright/bin/python tests/demo-video.py ...')

PHONE_UA = ('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) '
            'Version/18.0 Mobile/15E148 Safari/604.1')

DEVICES = {
    # 390 x 844 at 3x, the shape of a recent iPhone.
    'phone': {'size': (1170, 2532), 'touch': True, 'context': {
        'viewport': {'width': 390, 'height': 844}, 'device_scale_factor': 3,
        'is_mobile': True, 'has_touch': True, 'user_agent': PHONE_UA}},
    # 1600 x 900 at 1.2x = 1920 x 1080.
    'desktop': {'size': (1920, 1080), 'touch': False, 'context': {
        'viewport': {'width': 1600, 'height': 900}, 'device_scale_factor': 1.2}},
}

# name: (headline, line under it)
SCENES = {
    'browse': ('Swap, sell and share.', 'In person, in your community.'),
    'search': ('Find it in your size.', 'Search, filters and Fits me.'),
    'listing': ('Every detail, up front.', 'Photos, sizes, condition and area.'),
    'profile': ('Good swaps, not star ratings.', 'Profiles with badges people earn.'),
    'chat': ('Talk privately. Meet safely.', 'Plan meet-ups without sharing your number.'),
    'offer': ('Make an offer.', 'Offers and counter-offers, right in the chat.'),
    'safety': ('Scams, flagged.', 'Warnings before anyone gets caught out.'),
    'wanted': ('Ask, and the community answers.', 'Wanted posts and help requests.'),
    'events': ('Swap shops near you.', 'Events, safe meeting places and drop-offs.'),
    'books': ('A library on every shelf.', 'Lend and borrow books in the Booknook.'),
    'catname': ('Name your cat.', 'Pick its look and give it a name.'),
    'cat': ('Meet the Booknook cat.', 'Stroke it, scratch its ears, mind the tail.'),
    'catseasons': ('Dressed for every season.', 'Pride, Trans Awareness Week, Halloween, December and more.'),
    'newlisting': ('List it in a minute.', 'Photos, sizes and details, saved as you go.'),
    'mylistings': ("See how it's doing.", 'Private insights and tips for every listing.'),
    'sizes': ('Your sizes, just once.', 'The sizing wizard makes Fits me work for you.'),
    'timeswaps': ('Trade skills, not just things.', 'Time-swaps for lifts, help and know-how.'),
    'impact': ('See the good it does.', 'Community totals and charity giving.'),
    'access': ('Made for everyone.', 'Larger text, easier fonts, calmer motion.'),
    'theme': ('Light or dark.', 'And high contrast too.'),  # with --dark: dark, then light
}
TAGLINE = 'Swap, sell and share. In person.'

# Runs in every page: hides the demo's notices (unless kept), and draws a pointer the video can
# see (the real one isn't recorded): an arrow on desktop, a fingertip on phones that shows
# while tapping. Both leave a ring where they click. It remembers where it was across pages.
PAGE_JS = r"""
([touch, clean]) => {
  const arrow = encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="26" height="34" viewBox="0 0 26 34"><path d="M2 2v25l6.5-6.2 4.3 10 4.2-1.8-4.2-9.8H22z" fill="#111" stroke="#fff" stroke-width="2" stroke-linejoin="round"/></svg>');
  const css = `
    html{scrollbar-width:none} ::-webkit-scrollbar{display:none}
    html.ee-clean .demo-banner, html.ee-clean .announcement, html.ee-clean .charity-impact, html.ee-clean .checklist,
    html.ee-clean:not(.ee-tools) #quick-exit, html.ee-clean:not(.ee-tools) #a11y-toggle{display:none!important}
    #ee-pointer{position:fixed;left:0;top:0;pointer-events:none;z-index:2147483647;opacity:0;transition:opacity .25s ease,transform .12s ease}
    #ee-pointer.arrow{width:26px;height:34px;margin:-2px 0 0 -2px;background:url("data:image/svg+xml,${arrow}") no-repeat;
      filter:drop-shadow(0 2px 3px rgba(0,0,0,.3));transform-origin:2px 2px}
    #ee-pointer.finger{width:46px;height:46px;margin:-23px 0 0 -23px;border-radius:50%;background:rgba(120,120,128,.38);
      box-shadow:0 0 0 1.5px rgba(255,255,255,.7)}
    #ee-pointer.on{opacity:1}
    #ee-pointer.down{transform:scale(.86)}
    .ee-ring{position:fixed;width:56px;height:56px;margin:-28px 0 0 -28px;border-radius:50%;pointer-events:none;
      z-index:2147483646;border:2.5px solid rgba(120,120,128,.65)}
    html.ee-fade, html.ee-fade *{transition:background-color .7s ease,color .7s ease,border-color .7s ease,fill .7s ease!important}
  `;
  const add = () => {
    if (document.getElementById('ee-pointer')) return;
    if (clean) document.documentElement.classList.add('ee-clean');
    const style = document.createElement('style');
    style.textContent = css;
    document.head.appendChild(style);
    const dot = document.createElement('div');
    dot.id = 'ee-pointer';
    dot.className = touch ? 'finger' : 'arrow';
    document.body.appendChild(dot);
    const at = JSON.parse(sessionStorage.getItem('ee-pointer') || 'null');
    const place = (x, y) => { dot.style.left = x + 'px'; dot.style.top = y + 'px'; };
    if (at) { place(at[0], at[1]); if (!touch) dot.classList.add('on'); }
    let x = 0, y = 0;
    addEventListener('mousemove', (e) => {
      x = e.clientX; y = e.clientY;
      place(x, y);
      if (!touch) dot.classList.add('on');
      sessionStorage.setItem('ee-pointer', JSON.stringify([x, y]));
    }, true);
    addEventListener('mousedown', () => {
      dot.classList.add('down', 'on');
      const ring = document.createElement('div');
      ring.className = 'ee-ring';
      ring.style.left = x + 'px'; ring.style.top = y + 'px';
      document.body.appendChild(ring);
      ring.animate([{transform: 'scale(.4)', opacity: 1}, {transform: 'scale(1.5)', opacity: 0}], {duration: 520, easing: 'ease-out'})
        .onfinish = () => ring.remove();
    }, true);
    addEventListener('mouseup', () => {
      dot.classList.remove('down');
      if (touch) setTimeout(() => dot.classList.remove('on'), 280);
    }, true);
  };
  if (document.readyState === 'loading') addEventListener('DOMContentLoaded', add); else add();
}
"""

# The cat's outfits in the order shown, and the bandanas' stripes (as BOOKSHELF_CAT_FLAGS in
# UPLOAD/lib/listings/book_lib.php: top to bottom, a stripe given twice is twice as wide).
CAT_OUTFITS = ['trans', 'rainbow', 'nonbinary', 'bi', 'lesbian', 'pan', 'ace', 'agender', 'intersex',
               'witch', 'santa', 'ribbon']
CAT_FLAGS = {
    'rainbow': ['#e40303', '#ff8c00', '#ffed00', '#008026', '#004dff', '#750787'],
    'trans': ['#5bcefa', '#f5a9b8', '#ffffff', '#f5a9b8', '#5bcefa'],
    'bi': ['#d60270', '#d60270', '#9b4f96', '#0038a8', '#0038a8'],
    'nonbinary': ['#fcf434', '#ffffff', '#9c59d1', '#2c2c2c'],
    'lesbian': ['#d52d00', '#ff9a56', '#ffffff', '#d362a4', '#a30262'],
    'pan': ['#ff218c', '#ffd800', '#21b1ff'],
    'ace': ['#000000', '#a3a3a3', '#ffffff', '#800080'],
    'agender': ['#000000', '#b9b9b9', '#ffffff', '#b8f483', '#ffffff', '#b9b9b9', '#000000'],
    'intersex': ['#ffd800'],
}
CAT_OUTFIT_JS = r"""
(cat, [outfit, stripes]) => {
  if (!cat.dataset.eeClasses) cat.dataset.eeClasses = cat.getAttribute('class');
  const base = cat.dataset.eeClasses.split(/\s+/).filter((c) => !/^(season-|flag-)/.test(c));
  if (!outfit) { cat.setAttribute('class', cat.dataset.eeClasses); return; }
  const look = stripes ? ['season-flag', 'flag-' + outfit] : ['season-' + outfit];
  cat.setAttribute('class', base.concat(look).join(' '));
  if (!stripes) return;
  const band = cat.querySelector('.cat-season-flag path[fill^="url("]');
  const id = band ? band.getAttribute('fill').replace(/^url\(#|\)$/g, '') : 'cat-flag';
  let grad = cat.querySelector('#' + CSS.escape(id));
  if (!grad) {
    const ns = 'http://www.w3.org/2000/svg';
    let defs = cat.querySelector('defs');
    if (!defs) { defs = document.createElementNS(ns, 'defs'); cat.prepend(defs); }
    grad = document.createElementNS(ns, 'linearGradient');
    grad.id = id;
    ['x1', 'y1', 'x2'].forEach((a) => grad.setAttribute(a, '0'));
    grad.setAttribute('y2', '1');
    defs.appendChild(grad);
  }
  grad.textContent = '';
  stripes.forEach((colour, k) => {
    for (const at of [k / stripes.length, (k + 1) / stripes.length]) {
      const stop = document.createElementNS('http://www.w3.org/2000/svg', 'stop');
      stop.setAttribute('offset', at); stop.setAttribute('stop-color', colour);
      grad.appendChild(stop);
    }
  });
}
"""

# Scrolls the window (or the element) by dy over ms, easing in and out.
SCROLL_JS = r"""
([dy, ms, sel]) => new Promise((done) => {
  const el = sel ? document.querySelector(sel) : null;
  const box = el || document.scrollingElement;
  const start = box.scrollTop, max = box.scrollHeight - box.clientHeight;
  const end = Math.max(0, Math.min(max, start + dy)), t0 = performance.now();
  const ease = (t) => t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
  const step = (now) => {
    const t = Math.min(1, (now - t0) / ms);
    box.scrollTop = start + (end - start) * ease(t);
    if (t < 1) requestAnimationFrame(step); else done();
  };
  requestAnimationFrame(step);
})
"""


class Recorder:
    """Collects screencast frames from Chromium, and which stretches of time each scene keeps."""

    def __init__(self, page, cdp, frames: Path, size: tuple[int, int], pace: float, touch: bool):
        self.page, self.cdp, self.frames_dir = page, cdp, frames
        self.size, self.pace, self.touch = size, pace, touch
        self.frames: list[tuple[float, Path]] = []
        self.scenes: list[dict] = []
        self.current: dict | None = None
        self.keeping_since: float | None = None
        self.mouse = (0.0, 0.0)
        self.skipped: list[str] = []
        self.stopped = False

    async def start(self):
        self.cdp.on('Page.screencastFrame', self._frame)
        w, h = self.size
        await self.cdp.send('Page.startScreencast', {'format': 'jpeg', 'quality': 88, 'maxWidth': w, 'maxHeight': h,
                                                      'everyNthFrame': 2 if self.touch else 1})

    async def stop(self):
        self.stopped = True
        with contextlib.suppress(Exception):
            await self.cdp.send('Page.stopScreencast')

    def _frame(self, params):
        if self.stopped:
            return
        path = self.frames_dir / f'{len(self.frames):06d}.jpg'
        path.write_bytes(base64.b64decode(params['data']))
        self.frames.append((time.monotonic(), path))
        asyncio.ensure_future(self._ack(params['sessionId']))

    async def _ack(self, session_id):
        with contextlib.suppress(Exception):  # the browser may already be closing
            await self.cdp.send('Page.screencastFrameAck', {'sessionId': session_id})

    # Keeping and cutting.
    def keep(self):
        if self.current is not None and self.keeping_since is None:
            self.keeping_since = time.monotonic()

    def cut(self):
        if self.current is not None and self.keeping_since is not None:
            self.current['keep'].append((self.keeping_since, time.monotonic()))
            self.keeping_since = None

    async def scene(self, name: str, body, prep=None):
        """Records one scene: prep (if given) runs first, off camera (going to its page, scrolling to
        the top), then body on camera. If anything is missing, the scene is left out."""
        self.current = {'name': name, 'keep': [], 'focus': None}
        try:
            if prep:
                await prep()
            await self.settle()
            self.keep()
            await body()
            self.cut()
            if self.current['keep']:
                self.scenes.append(self.current)
        except Exception as e:  # a missing page or element shouldn't spoil the whole video
            self.keeping_since = None
            reason = str(e).splitlines()[0][:160]
            self.skipped.append(f'{name}: {reason}')
            print(f'  left out the {name} scene: {reason}')
        finally:
            self.current = None

    def mark(self, name: str):
        """Notes how far into the scene (in kept seconds) something happens."""
        if self.current is not None:
            kept = sum(end - start for start, end in self.current['keep'])
            if self.keeping_since is not None:
                kept += time.monotonic() - self.keeping_since
            self.current[name] = kept

    async def focus(self, locator, zoom: float):
        """Asks the showcase to zoom in on something small (the cat) for this scene."""
        box = await locator.bounding_box()
        view = self.page.viewport_size
        if box and self.current is not None:
            self.current['focus'] = {'x': (box['x'] + box['width'] / 2) / view['width'],
                                     'y': (box['y'] + box['height'] / 2) / view['height'], 'zoom': zoom}

    async def drag(self, points: list[tuple[float, float]], seconds: float):
        """Presses, moves through the points (page coordinates) and lets go: a stroke or a rub."""
        await self.page.mouse.move(*points[0])
        await self.page.mouse.down()
        segs = len(points) - 1
        async for u in self.clock(seconds):
            t = u * segs
            k = min(segs - 1, int(t))
            f = t - k
            (x0, y0), (x1, y1) = points[k], points[k + 1]
            await self.page.mouse.move(x0 + (x1 - x0) * f, y0 + (y1 - y0) * f)
        await self.page.mouse.up()
        self.mouse = points[-1]

    # Actions.
    async def wait(self, seconds: float):
        await asyncio.sleep(seconds * self.pace)

    async def settle(self):
        """Waits for a page to finish loading and drawing, while nothing is being kept."""
        with contextlib.suppress(Exception):
            await self.page.wait_for_load_state('load', timeout=20000)
        with contextlib.suppress(Exception):
            await self.page.evaluate('document.fonts.ready.then(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))))')
        await asyncio.sleep(0.6)  # let images appear and the screencast catch up (not paced)

    async def go(self, action):
        """Something that loads another page: the load itself is cut out of the video."""
        self.cut()
        await action()
        await self.settle()
        self.keep()

    async def height(self) -> float:
        return await self.page.evaluate('innerHeight')

    async def scroll(self, screens: float, seconds: float = 1.6, within: str | None = None):
        """Scrolls by a share of the screen's height."""
        await self.page.evaluate(SCROLL_JS, [screens * await self.height(), seconds * self.pace * 1000, within])

    async def scroll_to(self, locator, block: str = 'center', seconds: float = 1.2):
        """Scrolls so the element is in view (in whatever box scrolls it), smoothly."""
        dy = await locator.evaluate('''(el, block) => {
            const r = el.getBoundingClientRect(), h = innerHeight;
            return block === 'start' ? r.top - h * 0.16 : r.top + r.height / 2 - h / 2;
        }''', block)
        if abs(dy) < 4:
            return
        scroller = await locator.evaluate('''(el) => {
            for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
                const s = getComputedStyle(p).overflowY;
                if ((s === 'auto' || s === 'scroll') && p.scrollHeight > p.clientHeight + 2) {
                    if (!p.id) p.id = 'ee-scroller-' + Math.random().toString(36).slice(2);
                    return '#' + p.id;
                }
            }
            return null;
        }''')
        await self.page.evaluate(SCROLL_JS, [dy, seconds * self.pace * 1000, scroller])

    async def move_to(self, locator, seconds: float = 0.7):
        box = await locator.bounding_box()
        h = await self.height()
        if box and (box['y'] < 0 or box['y'] + box['height'] > h):
            await self.scroll_to(locator, 'center', 0.8)
            box = await locator.bounding_box()
        if not box:
            raise RuntimeError('nothing to point at')
        x, y = box['x'] + min(box['width'] / 2, 60), box['y'] + box['height'] / 2
        if self.touch:  # fingers don't glide; the tap just appears
            await self.page.mouse.move(x, y)
            self.mouse = (x, y)
            return
        x0, y0 = self.mouse
        async for t in self.clock(seconds):
            e = t * t * (3 - 2 * t)
            await self.page.mouse.move(x0 + (x - x0) * e, y0 + (y - y0) * e - math.sin(t * math.pi) * 18)
        self.mouse = (x, y)

    async def clock(self, seconds: float):
        """Yields 0..1 over the time given (paced), going by the clock, so slow steps don't add up."""
        total, start = max(0.05, seconds * self.pace), time.monotonic()
        while True:
            t = min(1.0, (time.monotonic() - start) / total)
            yield t
            if t >= 1:
                return
            await asyncio.sleep(1 / 60)

    async def tap(self, locator, loads: bool = False):
        await self.move_to(locator)
        await self.wait(0.15)
        await self.page.mouse.down()
        await asyncio.sleep(0.12 * self.pace)
        if loads:
            await asyncio.sleep(0.25 * self.pace)  # so the tap is seen before the cut
            await self.go(self.page.mouse.up)
        else:
            await self.page.mouse.up()

    async def type(self, text: str):
        await self.page.keyboard.type(text, delay=int(115 * self.pace))


async def first_visible(locator):
    for i in range(await locator.count()):
        item = locator.nth(i)
        if await item.is_visible():
            return item
    raise RuntimeError(f"couldn't find {locator}")


async def play(rec: Recorder, base: str, dark: bool, wanted: list[str]):
    page = rec.page
    on = set(wanted)

    def visit(path: str):
        """Goes to a page off camera; a page that's switched off (it sends you elsewhere) skips the scene."""
        async def prep():
            await page.goto(base + path)
            want = path.split('?')[0]
            got = urlparse(page.url).path.rstrip('/').rsplit('/', 1)[-1].removesuffix('.php')
            if want and got != want:
                raise RuntimeError(f'"{want}" sent the browser to {page.url} (is it switched off?)')
            await page.evaluate('scrollTo(0, 0)')
        return prep

    async def maybe(step):
        """A nice-to-have step: if it isn't there, the scene carries on without it."""
        with contextlib.suppress(Exception):
            await step()

    async def open_thread(about: str):
        link = await first_visible(page.locator('a[href^="messages?listing="]', has_text=about))
        await rec.tap(link, loads=True)

    async def show_grid():
        await rec.scroll_to(await first_visible(page.locator('a.card')), 'start', 1.8)

    async def look_around(hold: float = 1.0, screens: float = 0.5):
        await rec.wait(hold)
        await rec.scroll(screens, 1.8)
        await rec.wait(0.8)

    async def binder_card():
        return await first_visible(page.locator('a.card', has_text='Half-length binder'))

    # Browse: the grid of listings.
    async def browse():
        await rec.wait(0.8)
        await show_grid()
        await rec.wait(0.6)
        await rec.scroll(0.35, 1.4)
        await rec.wait(0.4)

    # Search: typed into the box (behind the "Search" button on Browse).
    async def search():
        box = page.locator('#q')
        if not await box.is_visible():
            await rec.tap(await first_visible(page.locator('details.browse-search-toggle > summary')))
            await rec.wait(0.3)
        await rec.tap(box)
        await rec.wait(0.2)
        await rec.type('binder')
        await rec.wait(0.5)
        await rec.go(lambda: page.keyboard.press('Enter'))
        await rec.wait(0.3)
        await rec.scroll_to(await binder_card(), 'center', 1.0)
        await rec.wait(0.7)

    async def to_results():
        await page.goto(base + '?q=binder')

    async def listing():
        await rec.tap(await binder_card(), loads=True)
        await rec.wait(1.0)
        await rec.scroll(0.55, 1.8)
        await rec.wait(0.8)

    async def to_listing():
        await page.goto(base + '?q=binder')
        await page.locator('a.card', has_text='Half-length binder').first.click()

    async def profile():
        await rec.tap(await first_visible(page.locator('a[href^="member?id="]', has_text='Sam')), loads=True)
        await look_around(1.0, 0.45)

    async def chat():
        await rec.wait(0.5)
        await open_thread('binder')
        await rec.wait(1.0)
        box = await page.evaluate('''() => {
            const t = document.getElementById('message-thread');
            for (let p = t; p && p !== document.body; p = p.parentElement) {
                const s = getComputedStyle(p).overflowY;
                if ((s === 'auto' || s === 'scroll') && p.scrollHeight > p.clientHeight + 2) { p.id = p.id || 'ee-thread-box'; return '#' + p.id; }
            }
            return null;
        }''')
        await rec.scroll(-0.3, 1.6, box)
        await rec.wait(0.9)

    async def offer():
        await rec.wait(0.3)
        await open_thread('Black ankle boots')
        await rec.wait(2.4)

    async def safety():
        await rec.wait(0.3)
        await open_thread('jeans')
        await rec.wait(0.4)
        await rec.scroll_to(await first_visible(page.locator('.message-warning')), 'center', 0.9)
        await rec.wait(2.0)

    # The Booknook: down to the bookcase, then slowly down past every shelf.
    async def books():
        await rec.wait(0.7)
        case = await first_visible(page.locator('.bookcase'))
        await rec.scroll_to(case, 'start', 1.3)
        await rec.wait(0.5)
        dy = await case.evaluate('(el) => el.getBoundingClientRect().bottom - innerHeight * 0.92')
        if dy > 0:
            await page.evaluate(SCROLL_JS, [dy, min(6.0, max(2.2, dy / 450)) * rec.pace * 1000, None])
        await rec.wait(1.0)

    # The cat sleeps in the room left on the last shelf, and isn't drawn when there's too little
    # room: find a shelf (all books, or one genre) where it shows, off camera.
    async def find_cat():
        cat = page.locator('svg.shelf-cat[data-cat]')
        await page.goto(base + 'bookshelf')
        genres = await page.eval_on_selector_all('#shelf-genre option', 'els => els.map(o => o.value).filter(Boolean)')
        tries = [''] + [f'?genre={g}' for g in genres]
        for query in tries:
            await page.goto(base + 'bookshelf' + query)
            for i in range(await cat.count()):
                if await cat.nth(i).is_visible():
                    await page.evaluate('scrollTo(0, 0)')
                    return
        raise RuntimeError('the cat is switched off, or no shelf has room for it')

    # Account → Profile → Your cat: try a couple of looks, then type its name (nothing is saved).
    async def catname():
        picker = await first_visible(page.locator('fieldset.cat-skin-picker'))
        await rec.scroll_to(picker, 'start', 1.2)
        await rec.wait(0.5)
        options = page.locator('label.cat-skin-option')
        chosen = page.locator('label.cat-skin-option', has=page.locator('input:checked'))
        if await options.count() > 2:
            await rec.tap(options.nth(1))
            await rec.wait(0.5)
            await rec.tap(options.nth(2))
            await rec.wait(0.5)
            if await chosen.count():
                await maybe(lambda: rec.tap(chosen.first))
        name = page.locator('#cat_name')
        current = (await name.input_value()) or 'Marmalade'
        await rec.tap(name)
        await page.keyboard.press('Control+A')
        await page.keyboard.press('Backspace')
        await rec.wait(0.3)
        await rec.type(current)
        await rec.wait(1.0)

    # The Booknook cat: lick (point at its mouth), stroke its back, rub an ear, tap its tail, and
    # tap its face to wake it (it shows its name and chomps).
    async def cat():
        cat = await first_visible(page.locator('svg.shelf-cat[data-cat]'))
        await rec.scroll_to(cat, 'center', 1.4)
        box = await cat.bounding_box()
        await rec.focus(cat, max(1.0, min(2.2, 0.55 * page.viewport_size['width'] / box['width'])))
        at = lambda fx, fy: (box['x'] + box['width'] * fx, box['y'] + box['height'] * fy)
        await rec.wait(0.6)
        # Point at its mouth and it licks the pointer: hold there, wiggling a little, so it keeps licking.
        mouth = cat.locator('[data-cat-mouth]')
        await rec.move_to(mouth, 0.6)
        mb = await mouth.bounding_box()
        mx, my = mb['x'] + mb['width'] / 2, mb['y'] + mb['height'] / 2
        async for t in rec.clock(1.7):
            await page.mouse.move(mx + math.sin(t * 24) * mb['width'] * 0.15, my)
        rec.mouse = (mx, my)
        await rec.wait(0.3)
        await rec.move_to(cat, 0.3)
        await rec.drag([at(0.5, 0.62), at(0.88, 0.58), at(0.5, 0.62), at(0.88, 0.58)], 1.3)  # stroking: it purrs
        await rec.wait(0.4)
        # Click behind an ear and scratch: it leans into it, eyes shut, purring ("purr ♥").
        ear = cat.locator('[data-cat-ear="left"]')
        if await ear.count():
            await rec.move_to(ear, 0.4)
            eb = await ear.bounding_box()
            cx, cy = eb['x'] + eb['width'] / 2, eb['y'] + eb['height'] / 2
            r = max(3, eb['width'] * 0.25)
            await rec.drag([(cx + r * math.cos(a / 3), cy + r * math.sin(a / 3)) for a in range(0, 60)], 2.0)
            await rec.wait(0.8)
        tail = cat.locator('[data-cat-tail]')
        if await tail.count():
            await rec.tap(tail)  # it swishes
            await rec.wait(1.1)
        await rec.tap(cat.locator('[data-cat-face]'))  # it wakes up, says its name and chomps
        await rec.wait(2.0)

    # The cat's outfits for the year, one after another (on the site it wears the one for today's
    # date). Done in this browser only, the way the site draws them: a class on the cat shows its
    # outfit, and the bandanas' stripes are a gradient the site adds for today's flag only, so the
    # same stripes (BOOKSHELF_CAT_FLAGS in book_lib.php) are added here.
    async def catseasons():
        cat = await first_visible(page.locator('svg.shelf-cat[data-cat]'))
        await rec.scroll_to(cat, 'center', 0.6)
        box = await cat.bounding_box()
        await rec.focus(cat, max(1.0, min(2.2, 0.55 * page.viewport_size['width'] / box['width'])))
        await rec.wait(0.5)
        for outfit in CAT_OUTFITS:
            await cat.evaluate(CAT_OUTFIT_JS, [outfit, CAT_FLAGS.get(outfit)])
            await rec.wait(0.65)
        await cat.evaluate(CAT_OUTFIT_JS, ['', None])
        await rec.wait(0.3)

    async def newlisting():
        await rec.wait(1.0)
        await rec.scroll(0.55, 2.0)
        await rec.wait(0.9)

    # Account → Sizes: start the wizard, pick a size or two, go on a step.
    async def sizes():
        await rec.wait(0.6)
        start = page.get_by_role('button', name='Start sizing wizard')
        if await start.count():
            await rec.tap(await first_visible(start))
            await rec.wait(0.7)

        async def pick():
            await rec.tap(await first_visible(page.locator('[data-size-item]')))
            await rec.wait(0.6)
            choices = page.locator('dialog[open] label, .size-dialog[open] label')
            for n in (2, 3):
                if await choices.count() > n:
                    await rec.tap(choices.nth(n))
                    await rec.wait(0.3)
            await rec.tap(await first_visible(page.locator('.size-dialog-done')))
            await rec.wait(0.6)
        await maybe(pick)
        await maybe(lambda: rec.tap(page.get_by_role('button', name='Next').first))
        await rec.wait(1.2)

    async def access():
        await page.evaluate("document.documentElement.classList.add('ee-tools')")
        await rec.wait(0.6)
        await rec.tap(await first_visible(page.locator('#a11y-toggle')))
        await rec.wait(0.9)
        option = page.locator('#a11y-panel label', has=page.locator('input[name="a11y-readable"]'))
        if await option.count():
            await rec.tap(await first_visible(option))
            await rec.wait(1.2)
            await rec.tap(await first_visible(option))  # and back, so later scenes look as usual
        await rec.wait(0.8)

    async def theme():
        await rec.wait(0.4)
        await maybe(show_grid)
        await rec.wait(0.5)
        rec.mark('flip')  # the showcase (and its logo) switches look here too
        await page.evaluate('''(to) => {
            const root = document.documentElement;
            root.classList.add('ee-fade');
            root.setAttribute('data-theme', to);
        }''', 'light' if dark else 'dark')
        await rec.wait(2.2)

    def after(name: str) -> bool:
        return bool(rec.scenes) and rec.scenes[-1]['name'] == name

    plan = {
        'browse': (browse, lambda: visit('')),
        'search': (search, lambda: visit('')),
        'listing': (listing, lambda: None if after('search') else to_results),
        'profile': (profile, lambda: None if after('listing') else to_listing),
        'chat': (chat, lambda: visit('messages')),
        'offer': (offer, lambda: visit('messages')),
        'safety': (safety, lambda: visit('messages')),
        'wanted': (look_around, lambda: visit('wanted')),
        'events': (look_around, lambda: visit('meetups')),
        'books': (books, lambda: visit('bookshelf')),
        'catname': (catname, lambda: visit('account')),
        'cat': (cat, lambda: find_cat),
        'catseasons': (catseasons, lambda: None if after('cat') else find_cat),
        'newlisting': (newlisting, lambda: visit('listing-form')),
        'mylistings': (look_around, lambda: visit('my-listings')),
        'sizes': (sizes, lambda: visit('account?section=sizes')),
        'timeswaps': (look_around, lambda: visit('time-swaps')),
        'impact': (look_around, lambda: visit('impact')),
        'access': (access, lambda: visit('')),
        'theme': (theme, lambda: visit('')),
    }
    for name in wanted:
        body, prep = plan[name]
        await rec.scene(name, body, prep())
        with contextlib.suppress(Exception):
            await page.evaluate("document.documentElement.classList.remove('ee-tools')")


def frames_for(rec: Recorder, scene: dict, fps: int) -> list[Path]:
    """The frame showing at each tick of a steady frame rate, across the scene's kept stretches."""
    times = [t for t, _ in rec.frames]
    shown = []
    for start, end in scene['keep']:
        for i in range(max(1, round((end - start) * fps))):
            shown.append(rec.frames[max(0, bisect.bisect_right(times, start + i / fps) - 1)][1])
    return shown


def encode_frames(frames: list[Path], target: Path, fps: int, work: Path):
    """An MP4 from a list of JPEG frames (repeats allowed)."""
    seq = work / 'sequence'
    shutil.rmtree(seq, ignore_errors=True)
    seq.mkdir(parents=True)
    for i, frame in enumerate(frames):
        try:
            os.link(frame, seq / f'{i:06d}.jpg')
        except OSError:
            shutil.copy(frame, seq / f'{i:06d}.jpg')
    ffmpeg(['-framerate', str(fps), '-i', str(seq / '%06d.jpg')], target)
    shutil.rmtree(seq)


def ffmpeg(inputs: list[str], target: Path, stdin=None, also: list[tuple[Path, int, int]] = ()):
    """Encodes to target, and to each (path, width, height) in also, scaled down, in the same pass."""
    def output(path: Path, size: str = 'trunc(iw/2)*2:trunc(ih/2)*2', big: bool = False):
        return (['-map', '0:v', '-vf', f'scale={size}:flags=lanczos:in_range=pc:out_range=tv,format=yuv420p',
                 '-c:v', 'libx264', '-preset', 'medium' if big else 'slow', '-crf', '18' if big else '17',
                 '-profile:v', 'high', '-color_range', 'tv', '-colorspace', 'bt709', '-color_primaries', 'bt709',
                 '-color_trc', 'bt709', '-movflags', '+faststart', str(path)])
    cmd = ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y'] + inputs + output(target, big=bool(also))
    for path, w, h in also:
        cmd += output(path, f'{w}:{h}')
    if stdin is None:
        subprocess.run(cmd, check=True)
        return None
    return subprocess.Popen(cmd, stdin=subprocess.PIPE)


def render_plain(rec: Recorder, out: Path, fps: int) -> dict[str, dict]:
    """The plain screen recording: one MP4 per scene, one for everything, and stills."""
    (out / 'scenes').mkdir(parents=True, exist_ok=True)
    (out / 'stills').mkdir(exist_ok=True)
    everything, by_scene = [], {}
    for n, scene in enumerate(rec.scenes, 1):
        frames = frames_for(rec, scene, fps)
        by_scene[scene['name']] = {'frames': frames, 'focus': scene.get('focus'), 'flip': scene.get('flip')}
        label = f"{n:02d}-{scene['name']}"
        encode_frames(frames, out / 'scenes' / f'{label}.mp4', fps, out)
        shutil.copy(frames[-1], out / 'stills' / f'{label}.jpg')
        everything += frames
    encode_frames(everything, out / 'full.mp4', fps, out)
    return by_scene


async def site_brand(page, context, root: Path) -> dict:
    """The real site's name and logos, light and dark (read before the demo starts, so it's the
    install's own, not the demo's). With only one logo, it's used for both."""
    brand = await page.evaluate('''() => {
        const logos = {};
        for (const img of document.querySelectorAll('.site-header .brand-logo, .brand .brand-logo')) {
            if (!img.classList.contains('brand-logo-by-look')) { logos.light = logos.light || img.src; logos.dark = logos.dark || img.src; continue; }
            if (img.classList.contains('logo-light')) logos.light = img.src;
            if (img.classList.contains('logo-dark')) logos.dark = img.src;
        }
        const link = document.querySelector('.site-header .brand, a.brand');
        return {name: ((document.querySelector('.brand-name') || {}).textContent || '').trim(), logos,
                logoOnly: !!(link && link.classList.contains('brand-logo-only'))};
    }''')
    found = {}
    for look, src in brand.pop('logos').items():
        full = src.replace('&size=small', '')  # the header asks for a small copy
        with contextlib.suppress(Exception):
            got = await context.request.get(full)
            if got.ok:
                kind = got.headers.get('content-type', '')
                ext = next((e for t, e in (('svg', '.svg'), ('png', '.png'), ('webp', '.webp'), ('gif', '.gif'), ('jpeg', '.jpg'))
                            if t in kind), Path(urlparse(full).path).suffix or '.png')
                path = root / f'logo-{look}{ext}'
                path.write_bytes(await got.body())
                found[look] = {'file': path, 'url': full}
    found.setdefault('light', found.get('dark'))
    found.setdefault('dark', found.get('light'))
    brand['logos'] = {k: v for k, v in found.items() if v}
    return brand


async def use_site_logos(context, brand: dict):
    """Puts the install's own logos in the demo's header, in the recording only (the demo has its
    own settings, so it shows the default icon; the site itself isn't changed). Light and dark are
    both put in, so the site's stylesheet swaps them when the look switches, as it does on the site."""
    logos = brand.get('logos') or {}
    if not logos:
        return
    def data_url(path: Path) -> str:
        kind = {'.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.gif': 'image/gif',
                '.jpg': 'image/jpeg'}.get(path.suffix, 'image/png')
        return f'data:{kind};base64,' + base64.b64encode(path.read_bytes()).decode()
    light, dark = logos['light']['file'], logos['dark']['file']
    imgs = ([data_url(light)] if light == dark else [data_url(light), data_url(dark)])
    await context.add_init_script('''(([imgs, logoOnly]) => {
      const swap = () => {
        const link = document.querySelector('.site-header .brand, a.brand');
        if (!link || link.dataset.eeLogo) return;
        link.dataset.eeLogo = '1';
        link.querySelectorAll('.brand-mark, .brand-logo').forEach((el) => el.remove());
        const looks = [['logo-light', 'logo-hc-light'], ['logo-dark', 'logo-hc-dark']];
        imgs.slice().reverse().forEach((src, n) => {
          const img = document.createElement('img');
          img.src = src; img.alt = ''; img.setAttribute('aria-hidden', 'true');
          img.className = 'brand-logo' + (imgs.length > 1 ? ' brand-logo-by-look ' + looks[imgs.length - 1 - n].join(' ') : '');
          link.insertBefore(img, link.firstChild);
        });
        if (logoOnly) { link.classList.add('brand-logo-only'); const n = link.querySelector('.brand-name'); if (n) n.classList.add('sr-only'); }
      };
      if (document.readyState === 'loading') addEventListener('DOMContentLoaded', swap); else swap();
    })(''' + json.dumps([imgs, brand.get('logoOnly', False)]) + ')')


async def record(device: str, args, base: str, root: Path, pw) -> tuple[Recorder | None, dict]:
    spec = DEVICES[device]
    if args.four_k and device == 'desktop':  # 1600 x 900 at 2.4x = 3840 x 2160
        spec = dict(spec, size=(3840, 2160), context=dict(spec['context'], device_scale_factor=2.4))
    out = root / device
    shutil.rmtree(out, ignore_errors=True)
    frames = root / 'frames' / device
    shutil.rmtree(frames, ignore_errors=True)
    frames.mkdir(parents=True)
    print(f'Recording on a {device} ({spec["size"][0]} x {spec["size"][1]}):')

    # Chromium's screencast ignores the page's pixel ratio unless the whole browser is told it.
    # Software drawing: with a graphics card, frames can arrive with parts of the page from a
    # moment earlier (bands of repeated content while scrolling).
    scale = spec['context']['device_scale_factor']
    browser = await pw.chromium.launch(headless=not args.show, args=[
        f'--force-device-scale-factor={scale}', '--disable-gpu', '--disable-gpu-compositing'])
    try:
        # bypass_csp: the site's Content-Security-Policy would otherwise block the style that
        # hides the notices and draws the pointer.
        context = await browser.new_context(**spec['context'], color_scheme='dark' if args.dark else 'light',
                                            reduced_motion='no-preference', bypass_csp=True)
        await context.add_init_script(f'({PAGE_JS})([{json.dumps(spec["touch"])}, {json.dumps(not args.keep_notices)}])')
        page = await context.new_page()

        # Into the demo, before recording starts.
        if args.dark:
            await context.add_cookies([{'name': 'theme', 'value': 'dark', 'url': base}])
        try:
            await page.goto(base + 'demo')
        except Exception as e:
            print(f"  Couldn't open {base}: {str(e).splitlines()[0]}\n"
                  '  Is the site running? For a local copy, in another terminal:\n'
                  '    EUPHORIA_CONFIG=tests/test-config.php php -S 127.0.0.1:8080 -t UPLOAD tests/router.php')
            return None, {}
        if 'reach its database' in await page.content():
            print("  The site can't reach its database. Is MySQL/MariaDB running (sudo systemctl start mariadb)?")
            return None, {}
        brand = await site_brand(page, context, root)
        await use_site_logos(context, brand)
        button = page.locator('form[action="demo"] button[value="start"]')
        if await button.count() == 0:
            print('  The demo is switched off. Turn it on in admin → Settings → Features & limits.')
            return None, {}
        await button.first.click()
        await page.wait_for_load_state('load')
        if not await page.locator('.demo-banner').count():
            await page.goto(base + 'demo?go=1')
        if not await page.locator('.demo-banner').count():
            print("  Couldn't start the demo.")
            return None, {}
        await page.goto(base)  # past the "Welcome to the demo" message

        view = spec['context']['viewport']
        await page.mouse.move(view['width'] * 0.62, view['height'] * 0.55)  # the pointer starts mid-screen
        cdp = await context.new_cdp_session(page)
        rec = Recorder(page, cdp, frames, spec['size'], args.pace, spec['touch'])
        rec.mouse = (view['width'] * 0.62, view['height'] * 0.55)
        await rec.start()
        await play(rec, base, args.dark, args.scenes)
        await rec.stop()
    finally:
        await browser.close()
    print(f'  {len(rec.scenes)} scenes recorded')
    return rec, brand


# The showcase: the two recordings in a laptop and a phone, drawn as a web page and captured a
# frame at a time (so nothing is dropped however slow the computer is).
SHOWCASE_HTML = r"""<!DOCTYPE html><html><head><meta charset="utf-8"><style>
:root{--w:%(W)dpx;--h:%(H)dpx}
*{box-sizing:border-box;margin:0}
html,body{width:var(--w);height:var(--h);overflow:hidden;background:#f5f5f7}
body{font-family:"Inter","SF Pro Display",-apple-system,system-ui,"Segoe UI","Noto Sans",Roboto,"Helvetica Neue",Arial,sans-serif;
  color:#1d1d1f;-webkit-font-smoothing:antialiased}
.glow{position:absolute;border-radius:50%%;filter:blur(110px);opacity:.42}
.g1{background:#5bcefa;width:%(G)dpx;height:%(G)dpx;left:%(g1x)dpx;top:%(g1y)dpx}
.g2{background:#f5a9b8;width:%(G)dpx;height:%(G)dpx;left:%(g2x)dpx;top:%(g2y)dpx}
#stage{position:absolute;inset:0;transform-origin:50%% 62%%}
.laptop{position:absolute;left:%(lx)dpx;top:%(ly)dpx;width:%(lw)dpx}
.lid{background:#0b0b0d;border-radius:%(lr)dpx %(lr)dpx 6px 6px;padding:%(lb)dpx;box-shadow:0 0 0 2px #2b2b30 inset,0 40px 90px rgba(0,0,0,.22)}
.base{height:%(bh)dpx;margin:0 -%(bx)dpx;border-radius:0 0 %(bh)dpx %(bh)dpx;background:linear-gradient(#e3e3e8,#b9b9c0 70%%,#9d9da5);
  position:relative;box-shadow:0 18px 40px rgba(0,0,0,.18)}
.base:before{content:"";position:absolute;left:50%%;top:0;width:18%%;height:40%%;transform:translateX(-50%%);
  background:#a8a8b0;border-radius:0 0 10px 10px}
.phone{position:absolute;left:%(px)dpx;top:%(py)dpx;width:%(pw)dpx;background:#0b0b0d;border-radius:%(pr)dpx;padding:%(pb)dpx;
  box-shadow:0 0 0 2px #3a3a40 inset,0 0 0 1px #8d8d95,0 40px 80px rgba(0,0,0,.28)}
.phone .island{position:absolute;left:50%%;top:%(it)dpx;width:28%%;height:%(ih)dpx;transform:translateX(-50%%);background:#000;
  border-radius:99px;z-index:3}
.screen{position:relative;overflow:hidden;background:#fff}
.laptop .screen{aspect-ratio:16/9;border-radius:4px}
.phone .screen{aspect-ratio:1170/2532;border-radius:%(sr)dpx}
.screen img{position:absolute;inset:0;width:100%%;height:100%%;object-fit:cover;object-position:top}
#title{position:absolute;left:0;right:0;top:%(ty)dpx;text-align:center;padding:0 60px}
#title h1{font-size:%(t1)dpx;font-weight:700;letter-spacing:-.025em;line-height:1.05}
#title p{font-size:%(t2)dpx;color:#6e6e73;margin-top:%(tg)dpx;font-weight:500;letter-spacing:-.01em}
#card{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:0 80px}
#card .logos{display:grid;justify-items:center;margin-bottom:%(tg)dpx;max-width:70%%}
#card .logos img{grid-area:1/1;height:%(cl)dpx;width:auto;max-width:100%%;object-fit:contain}
#card h1{font-size:%(c1)dpx;font-weight:800;letter-spacing:-.035em;line-height:1}
#card p{font-size:%(c2)dpx;color:#6e6e73;margin-top:%(tg)dpx;font-weight:500}
#card .cta{color:#1d1d1f;font-weight:600}
body.clean #title, body.clean #card h1, body.clean #card p{visibility:hidden}
/* Dark mode (--dark): black, like Apple's dark product pages, with a space-grey laptop. */
body.dark #card .cta{color:#f5f5f7}
body.dark .lid{box-shadow:0 0 0 2px #3a3a40 inset,0 0 0 1px #2a2a2e,0 40px 90px rgba(0,0,0,.6)}
body.dark .base{background:linear-gradient(#5b5b62,#3d3d43 70%%,#2c2c31)}
body.dark .base:before{background:#2a2a2f}
body.dark .phone{box-shadow:0 0 0 2px #3a3a40 inset,0 0 0 1px #55555c,0 40px 80px rgba(0,0,0,.6)}
body.dark .screen{background:#1a1a1e}

</style></head><body>
<div class="glow g1"></div><div class="glow g2"></div>
<div id="stage">
  <div class="laptop" id="laptop"><div class="lid"><div class="screen"><img id="dA"><img id="dB"></div></div><div class="base"></div></div>
  <div class="phone" id="phone"><div class="island"></div><div class="screen"><img id="pA"><img id="pB"></div></div>
</div>
<div id="title"><h1></h1><p></p></div>
<div id="card">%(logo)s%(name)s<p>%(tagline)s</p>%(cta)s</div>
<script>
const T = %(timeline)s, fps = T.fps;
const $ = (id) => document.getElementById(id);
const clamp = (x) => x < 0 ? 0 : x > 1 ? 1 : x;
const out = (x) => 1 - Math.pow(1 - clamp(x), 3);
const inout = (x) => { x = clamp(x); return x < .5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2; };
const pending = [];
const show = (img, src, opacity) => {
  if (src && img.getAttribute('src') !== src) { img.src = src; pending.push(img.decode().catch(() => {})); }
  img.style.opacity = src ? opacity : 0;
};
let lastTitle = -1;
window.render = (t, clean) => {
  document.body.classList.toggle('clean', !!clean);
  // How dark the showcase is: as recorded, switching with the site in the "Light or dark" scene
  // (and staying switched for the closing card straight after it).
  let flipped = 0;
  T.segs.forEach((x, n) => {
    if (x.kind !== 'scene' || x.flip == null) return;
    const at = x.start + x.flip, next = T.segs[n + 1];
    const until = next && next.kind === 'outro' ? T.total : x.start + x.dur;
    if (t >= at && t < until) flipped = inout((t - at) / .7);
  });
  const d = T.dark ? 1 - flipped : flipped;
  const mix = (a, b) => 'rgb(' + a.map((v, k) => Math.round(v + (b[k] - v) * d)).join(',') + ')';
  document.body.style.background = mix([245, 245, 247], [0, 0, 0]);
  document.body.style.color = mix([29, 29, 31], [245, 245, 247]);
  document.querySelectorAll('#title p, #card p:not(.cta)').forEach((el) => { el.style.color = mix([110, 110, 115], [161, 161, 166]); });
  document.querySelectorAll('.glow').forEach((el) => { el.style.opacity = .42 - .2 * d; });
  document.body.classList.toggle('dark', d > .5);
  if ($('logoL')) { $('logoL').style.opacity = 1 - d; $('logoD').style.opacity = d; }
  pending.length = 0;
  const segs = T.segs;
  let i = segs.findIndex((s) => t >= s.start && t < s.start + s.dur);
  if (i < 0) i = segs.length - 1;
  const s = segs[i], lt = t - s.start;
  let card = 0, rise = 0, devices = 1;
  const firstScene = segs.findIndex((x) => x.kind === 'scene');
  if (s.kind === 'intro') { card = out(lt / .7) * (1 - inout((lt - (s.dur - .5)) / .5)); devices = 0; rise = 1; }
  else if (s.kind === 'outro') { devices = 1 - inout(lt / .7); rise = -inout(lt / .7) * .25; card = out((lt - .45) / .7); }
  else if (i === firstScene) { const r = out(lt / 1.0); rise = 1 - r; devices = r; }
  // The screens: this scene's frame, with the last scene's last frame fading out over it at first.
  const sc = s.kind === 'scene' ? s : (s.kind === 'outro' ? segs[i - 1] : segs[firstScene]);
  const at = s.kind === 'scene' ? lt : (s.kind === 'outro' ? 1e9 : 0);
  const pick = (list) => list[Math.min(list.length - 1, Math.floor(at * fps))];
  const prev = s.kind === 'scene' && i > firstScene ? segs[i - 1] : null;
  const fade = prev ? 1 - inout(lt / .35) : 0;
  show($('dA'), pick(sc.desk), 1); show($('pA'), pick(sc.phone), 1);
  show($('dB'), prev && fade > 0 ? prev.desk[prev.desk.length - 1] : '', fade);
  show($('pB'), prev && fade > 0 ? prev.phone[prev.phone.length - 1] : '', fade);
  // Zooming in on something small (the cat), as a camera would.
  const zoom = (img, f, amount) => {
    if (!f) { img.style.transform = ''; return; }
    // Scale up and slide the point towards the middle, never showing past the screen's edges.
    const k = 1 + (f.zoom - 1) * amount;
    const at = (v) => Math.min(0, Math.max(1 - k, (v + (.5 - v) * amount) - v * k)) * 100;
    img.style.transformOrigin = '0 0';
    img.style.transform = `translate(${at(f.x)}%%, ${at(f.y)}%%) scale(${k})`;
  };
  const z = s.kind === 'outro' ? 1 : inout((at - .5) / 1.0);
  zoom($('dA'), sc.deskFocus, z); zoom($('pA'), sc.phoneFocus, z);
  zoom($('dB'), prev && prev.deskFocus, 1); zoom($('pB'), prev && prev.phoneFocus, 1);
  // Devices rise in at the start, drift gently, and the view pushes in slowly all the way through.
  const push = 1 + .045 * inout(t / T.total);
  $('stage').style.transform = `translateY(${rise * T.H * .55}px) scale(${push})`;
  $('stage').style.opacity = devices;
  $('phone').style.translate = `0 ${Math.sin(t * .9) * T.H * .004}px`;
  $('laptop').style.translate = `0 ${Math.sin(t * .7 + 1) * T.H * .002}px`;
  // The headline.
  const title = $('title');
  if (s.kind === 'scene') {
    if (lastTitle !== i) { title.querySelector('h1').textContent = s.title; title.querySelector('p').textContent = s.sub; lastTitle = i; }
    const a = out((lt - .12) / .5), b = inout((lt - (s.dur - .32)) / .32);
    title.style.opacity = a * (1 - b);
    title.style.transform = `translateY(${(1 - a) * T.H * .025}px)`;
  } else title.style.opacity = 0;
  const c = $('card');
  c.style.opacity = card;
  c.style.transform = `scale(${.96 + .04 * card})`;
  return Promise.all(pending);
};
</script></body></html>"""

LAYOUTS = {
    'landscape': dict(W=1920, H=1080, lw=1150, lx=345, ly=262, lb=16, lr=24, bh=24, bx=96, pw=290, px=1285, py=372,
                      pb=11, pr=48, sr=38, it=20, ih=24, ty=64, t1=76, t2=32, tg=16, G=760, g1x=-140, g1y=320,
                      g2x=1260, g2y=-120, cl=150, c1=110, c2=40),
    'portrait': dict(W=1080, H=1920, lw=920, lx=80, ly=560, lb=13, lr=20, bh=20, bx=70, pw=410, px=600, py=930,
                     pb=14, pr=62, sr=49, it=26, ih=32, ty=170, t1=82, t2=38, tg=18, G=820, g1x=-300, g1y=900,
                     g2x=480, g2y=160, cl=200, c1=104, c2=44),
}


async def showcase(pw, phone: dict, desktop: dict, brand: dict, args, root: Path) -> float:
    """Draws the showcase videos (with and without words) for each layout."""
    fps = args.fps
    names = [n for n in args.scenes if n in phone and n in desktop]
    missing = [n for n in args.scenes if (n in phone) != (n in desktop)]
    if missing:
        print(f'  (left out of the showcase, recorded on only one device: {", ".join(missing)})')
    if not names:
        print('  Nothing to put in the showcase.')
        return 0
    url = lambda p: p.resolve().as_uri()
    if args.name is not None:
        brand = dict(brand, name=args.name)
    segs, t = [{'kind': 'intro', 'start': 0, 'dur': 2.6 * args.pace}], 2.6 * args.pace
    for name in names:
        dur = max(len(phone[name]['frames']), len(desktop[name]['frames'])) / fps
        title, sub = SCENES[name]
        segs.append({'kind': 'scene', 'name': name, 'start': t, 'dur': dur, 'title': title, 'sub': sub,
                     'desk': [url(p) for p in desktop[name]['frames']], 'phone': [url(p) for p in phone[name]['frames']],
                     'deskFocus': desktop[name]['focus'], 'phoneFocus': phone[name]['focus'],
                     'flip': desktop[name]['flip'] if desktop[name]['flip'] is not None else phone[name]['flip']})
        t += dur
    segs.append({'kind': 'outro', 'start': t, 'dur': 3.4 * args.pace})
    total = t + 3.4 * args.pace

    esc = lambda s: s.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')
    # The logo as it is: the one given with --logo, or the one uploaded to the site (Settings → General).
    # The logos as they are: given with --logo / --logo-dark, or the ones uploaded to the site
    # (Settings → General). The one for the look showing: they cross-fade when the look switches.
    site = brand.get('logos', {})
    light = args.logo or args.logo_dark or str(site.get('light', {}).get('file') or '')
    darkf = args.logo_dark or args.logo or str(site.get('dark', {}).get('file') or '')
    logo = '' if args.no_logo or not (light or darkf) else (
        f'<div class="logos"><img id="logoL" src="{url(Path(light or darkf))}" alt="">'
        f'<img id="logoD" src="{url(Path(darkf or light))}" alt=""></div>')
    if args.no_logo:
        print('Logo on the cards: none (--no-logo)')
    elif args.logo or args.logo_dark:
        print(f'Logo on the cards: {light} (light), {darkf} (dark)')
    elif site:
        print(f"Logo on the cards, the site's own: {site['light']['url']} (light), {site['dark']['url']} (dark)")
    else:
        print('Logo on the cards: none, as the site has no logo uploaded (Settings → General); or use --logo FILE')
    cta = f'<p class="cta">{esc(args.cta)}</p>' if args.cta else ''

    lines = [f'Scenes in the showcase videos ({total:.1f}s):', '']
    for s in segs:
        label = {'intro': f'Opening: {brand["name"]}. {TAGLINE}', 'outro': f'Closing: {brand["name"]}. {TAGLINE} {args.cta}'.strip()}
        text = label.get(s['kind']) or f"{s['name']:10} {s['title']} {s['sub']}"
        lines.append(f"{s['start']:5.1f}s - {s['start'] + s['dur']:5.1f}s  {text}")
    (root / 'captions.txt').write_text('\n'.join(lines) + '\n')

    scale = 2 if args.four_k else 1  # 4K: the same page drawn at twice the pixels
    browser = await pw.chromium.launch(args=[f'--force-device-scale-factor={scale}', '--allow-file-access-from-files'])
    try:
        for layout, L in LAYOUTS.items():
            print(f'Drawing the {layout} showcase ({L["W"] * scale} x {L["H"] * scale}, {total:.0f}s)...')
            html = SHOWCASE_HTML % dict(L, logo=logo, name=f"<h1>{esc(brand['name'])}</h1>" if brand['name'] else '', tagline=esc(TAGLINE), cta=cta,
                                        timeline=json.dumps({'fps': fps, 'segs': segs, 'total': total, 'H': L['H'], 'dark': args.dark}))
            page_file = root / f'showcase-{layout}.html'
            page_file.write_text(html)
            page = await browser.new_page(viewport={'width': L['W'], 'height': L['H']}, device_scale_factor=scale)
            await page.goto(page_file.as_uri())
            await page.evaluate('document.fonts.ready')
            cdp = await page.context.new_cdp_session(page)
            pipe_in = ['-f', 'image2pipe', '-framerate', str(fps), '-c:v', 'mjpeg', '-i', '-']
            def encoder(name):  # with --4k: the 4K file, and the 1080p one from the same frames
                if args.four_k:
                    return ffmpeg(pipe_in, root / f'{name}-4k.mp4', stdin=True, also=[(root / f'{name}.mp4', L['W'], L['H'])])
                return ffmpeg(pipe_in, root / f'{name}.mp4', stdin=True)
            words = encoder(f'showcase-{layout}')
            plain = encoder(f'showcase-{layout}-no-text')
            frames = int(round(total * fps))
            for n in range(frames):
                for proc, clean in ((words, False), (plain, True)):
                    await page.evaluate('([t, c]) => window.render(t, c)', [n / fps, clean])
                    shot = await cdp.send('Page.captureScreenshot', {'format': 'jpeg', 'quality': 93})
                    proc.stdin.write(base64.b64decode(shot['data']))
                if n % (fps * 5) == 0:
                    print(f'  {n / fps:4.0f}s of {total:.0f}s', end='\r', flush=True)
            for proc in (words, plain):
                proc.stdin.close()
                proc.wait()
            await page.close()
            page_file.unlink()
            print(f'  done: {root / f"showcase-{layout}.mp4"}        ')
    finally:
        await browser.close()
    return total


async def run(args, base: str, root: Path) -> int:
    root.mkdir(parents=True, exist_ok=True)
    for old in root.glob('showcase-*'):
        old.unlink()
    async with async_playwright() as pw:
        recs, brand = {}, {}
        for device in DEVICES:
            rec, got = await record(device, args, base, root, pw)
            if rec is None:
                return 1
            recs[device], brand = rec, brand or got
        plain = {}
        for device, rec in recs.items():
            print(f'Saving the {device} recording...')
            plain[device] = render_plain(rec, root / device, args.fps)
        if not args.no_showcase:
            await showcase(pw, plain['phone'], plain['desktop'], brand, args, root)
    shutil.rmtree(root / 'frames', ignore_errors=True)
    for f in root.glob('logo-*'):
        f.unlink()
    skipped = [s for r in recs.values() for s in r.skipped]
    print(f'\nDone: {root}')
    print('Upload the MP4s to Canva (Uploads → Upload files). The -no-text versions are for adding your own words.')
    if skipped:
        print('Left out: ' + '; '.join(sorted(set(skipped))))
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description='Record a launch video of the demo.')
    ap.add_argument('base', help='the site address, e.g. https://your-site/ or http://127.0.0.1:8080/')
    ap.add_argument('--scenes', default=','.join(SCENES))
    ap.add_argument('--pace', type=float, default=1.0)
    ap.add_argument('--cta', default='')
    ap.add_argument('--logo', default='')
    ap.add_argument('--logo-dark', default='')
    ap.add_argument('--no-logo', action='store_true')
    ap.add_argument('--name', default=None)
    ap.add_argument('--fps', type=int, default=30)
    ap.add_argument('--4k', dest='four_k', action='store_true')
    ap.add_argument('--dark', action='store_true')
    ap.add_argument('--keep-notices', '--keep-banner', dest='keep_notices', action='store_true')
    ap.add_argument('--no-showcase', action='store_true')
    ap.add_argument('--show', action='store_true')
    ap.add_argument('--out', default=str(Path(__file__).resolve().parent / 'demo-video-results'))
    args = ap.parse_args()
    sys.stdout.reconfigure(line_buffering=True)  # show progress as it happens, even through a pipe
    for option in ('logo', 'logo_dark'):
        if getattr(args, option):
            setattr(args, option, str(Path(getattr(args, option)).expanduser().resolve()))
            if not Path(getattr(args, option)).is_file():
                print(f"Can't find the logo file {getattr(args, option)}")
                return 1
    if not shutil.which('ffmpeg'):
        print('This needs ffmpeg (https://ffmpeg.org/download.html).')
        return 1
    args.scenes = [s.strip() for s in args.scenes.split(',') if s.strip()]
    unknown = [s for s in args.scenes if s not in SCENES]
    if unknown:
        print(f'Unknown scene: {", ".join(unknown)} (choose from {", ".join(SCENES)})')
        return 1
    base = args.base if args.base.endswith('/') else args.base + '/'
    root = Path(args.out)
    for old in ('portrait', 'landscape'):  # from the earlier version of this script
        shutil.rmtree(root / old, ignore_errors=True)
    return asyncio.run(run(args, base, root))


if __name__ == '__main__':
    sys.exit(main())
