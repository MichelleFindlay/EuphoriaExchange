# Accessibility

Euphoria Exchange should be usable by everyone in the community it serves, including people who use screen readers, keyboards, switch devices, magnification, or who find dense or moving pages hard going. This file describes what the site does today, where it falls short, and how to check changes.

The target is [WCAG 2.2](https://www.w3.org/TR/WCAG22/) level AA. The site has **not** been formally audited against it, so treat the lists below as the current state, not a compliance claim.

## What members can adjust

An **Accessibility** button sits under the *Exit site* button on every page (on phones it moves into the footer). It opens a panel with:

| Option | What it does |
| --- | --- |
| Text size: Default, Large, Extra large | Scales all text to 112.5% or 128%. Layouts use relative units, so nothing is clipped. |
| High contrast | Stronger colours and 2px borders, in light and dark versions. Hints and secondary text use the full text colour. |
| Easier-to-read font | A plainer typeface with more letter spacing. |
| Underline all links | Underlines every text link so links don't rely on colour alone. |
| More line spacing | 1.9 line height and more space between paragraphs and list items. |
| Reduce motion | Turns off animations, transitions and hover movement. |
| Larger buttons | Buttons, links in menus, size buttons, help icons and tick boxes become at least 44px (WCAG 2.5.5), for tremor or limited dexterity. |
| Hide photos until I tap them | Listing and message photos show as a plain "Photo hidden · tap to show" box; the first tap shows them. Hidden photos that load lazily aren't downloaded, which also saves mobile data. |
| Always show help text | The notes behind each **?** help icon are shown as ordinary text under their headings. |
| Read aloud buttons | Adds *Read this listing aloud*, *Read this page aloud* (Help, Easy Read and policies) and *Read aloud* on messages from the other person, using the device's own voice (`speechSynthesis`), so nothing is sent anywhere. Only shown where the browser can speak. |

Choices are saved in a cookie (`a11y`, one year) and applied by the server when the page is built, so pages never flash in the default style first. *Reset to default* clears them. The same settings are on the **Accessibility page** (`accessibility.php`, linked in every footer) as an ordinary form, so they can be changed **without JavaScript** too; it also explains what's on every page and how to report a problem. While the panel is open, Tab and Shift+Tab stay inside it, and Esc closes it and returns focus to the button. The device's own **reduce motion** and **dark mode** settings are followed even if nobody opens the panel. The appearance switch in the footer cycles light, dark and high contrast.

## Built into every page

- **Skip link**: *Skip to main content* is the first thing a keyboard user reaches.
- **Landmarks and language**: pages have a labelled main navigation, a `<main>` region and `lang="en-GB"`.
- **Visible focus**: links, buttons, form controls, filter menus and favourite hearts get a 3px focus outline.
- **Keyboard support**: everything can be reached and used without a mouse. Esc closes the accessibility panel (and returns focus to its button) and the filter and category menus.
- **Quick exit**: pressing Esc twice leaves the site the same way the *Exit site* button does. Without JavaScript the button is still an ordinary link.
- **Status messages**: confirmation and error banners use `role="status"`, so screen readers announce them. New messages and meet-up plan changes in a conversation are announced through live regions.
- **Photos**: listers can describe each photo ("Navy jumper laid flat, small bobbling on the cuffs") on the listing form. The description is the photo's text alternative and its caption in the photo viewer. Photos without one fall back to the item and the photo's position ("Photo 1 of 3: Navy wool coat"). Decorative icons are hidden from screen readers.
- **Form errors**: each error shown under a field (`field_error()` in `lib/core/layout.php`) has its own id and starts with a hidden "Error:". The server (`add_error_summary()`) lists every error in a summary at the top of the page (`role="alert"`) with links to them, and marks the field before each error `aria-invalid` with `aria-describedby` pointing at the error (a group of choices, the fieldset, is described instead), so this works without JavaScript. `app.js` then makes the summary links move to the fields, links any errors the server couldn't place (such as one shown before its field), and moves focus to the summary when the page loads.
- **Help**: a **?** next to section headings explains each section on hover, keyboard focus or tap (a toggletip: the note is the button's `aria-describedby`; Esc or clicking elsewhere closes it, and it works without JavaScript through hover and focus). The Help page has a contents list and headings with anchors, and there's an **Easy Read guide** (`easy-read.php`: short sentences, one idea per line, with pictures) linked from Help, the house rules and the Accessibility page. Both can be edited in admin → *Pages*.
- **Browse page shortcuts**: *Skip to filters* and *Skip to listings* links appear when tabbed to, so keyboard and screen reader users don't have to go through every filter.
- **Photos in messages** have an optional "Describe this photo" box for each photo (their text alternative), like listing photos; without one they fall back to "Photo 1 of 2 from Sam".
- **Forms**: every field has a visible label. Choice groups (listing type, charity donation, the size buttons on Account → *Sizes* (tick boxes styled as buttons, grouped by sizing system), text size) are grouped with fieldsets and legends. The live charity amount preview and the photo count note update politely for screen readers.
- **Time limits** (WCAG 2.2.1): PHP ends a session after a while without a page load (`session.gc_maxlifetime`). While someone is busy on a page (typing, clicking) `app.js` quietly keeps it going (`session-ping.php`); if they've been idle, a notice two minutes before offers *Stay signed in*, and if it does end, it says so with *Log in again*. What's typed in a message, listing or wanted post is kept on the device as a draft until it's sent, so being signed out doesn't lose it. Sign-in links and codes still expire, and can be requested again.
- **Safe areas on phones**: the header starts below the iPhone status bar and Dynamic Island, the footer clears the home indicator, and content keeps clear of the notch in landscape.

## Known gaps

These are known problems, roughly in order of impact. Fixes are welcome.

1. **New listing photos can only be described with JavaScript.** The "Describe this photo" boxes for newly picked photos are added by `app.js`. Without JavaScript, listers can describe photos by editing the listing after it's saved. Photo descriptions are optional, so many photos will still use the generated fallback.
2. **Some errors are only linked to their field with JavaScript**: the server can't tell which field an error belongs to when the error is shown before it (another field's label comes first), so those are left to `app.js`. They still appear in the summary.
3. **Automated checks don't run JavaScript.** `tests/smoke.php` checks every page it loads (as a visitor, member, moderator and admin) for duplicate ids, labels and ARIA references (`aria-describedby`, `aria-labelledby`, `aria-controls`) that point to real elements, exactly one main heading, alt text on images, a label on every form field and a name on every button and link. `tests/regression.php` checks the contrast of every theme colour pairing in light, dark and both high-contrast themes (4.5:1 for text, 3:1 for focus outlines), and that text never uses the too-light `--blue` (use `--blue-text`). Focus order and anything added by JavaScript still need the manual checks below.
4. **Read aloud depends on the device's voices.** Some browsers (and some Linux set-ups) have no voices installed, in which case the buttons don't appear.
5. **Windows high contrast (forced colours) still needs testing on Windows.** `css/style.css` has a `forced-colors` section that gives buttons, tags and panels real borders and uses the system highlight for focus and current or selected items, but nobody has checked it with Windows contrast themes yet.

## Checking a change

Before merging anything that changes pages, forms or styles:

- **Keyboard only.** Unplug the mouse. Tab through the page: can you reach and use everything, in a sensible order, and always see where focus is? Can you close anything you open with Esc?
- **Screen reader.** Try the changed page with at least one: NVDA (Windows, free), VoiceOver (macOS and iOS, built in) or TalkBack (Android, built in). Check headings, labels, error messages and anything that updates without a page load.
- **All panel options together.** Switch on Extra large text, high contrast, the readable font and more line spacing at once, in light and dark, at 320px wide. Nothing should overlap, be cut off or need sideways scrolling.
- **Zoom to 200%** in the browser and check the same things.
- **Contrast.** New colours need at least 4.5:1 for text (3:1 for large text and for borders and icons that carry meaning), in both themes and in high contrast. The regression test checks the theme colours; add new colour tokens to it.
- **Windows contrast themes.** On Windows, turn on a contrast theme (Settings → Accessibility → Contrast themes) and check buttons, tags, the favourite heart and focus outlines are still visible.
- **Motion.** With *Reduce motion* on (or the device setting), nothing should animate.
- **Run the smoke test** (`tests/smoke.php`): its accessibility checks fail the run on a missing heading, alt text, label or button name.
- **Automated scan** (catches some problems, not all): [axe DevTools](https://www.deque.com/axe/devtools/) or Lighthouse's accessibility audit in Chrome DevTools.

When adding to the panel, add the option to `A11Y_OPTIONS` in `lib/core/layout.php` (the server only accepts listed values from the cookie) and its label and hint to `A11Y_CHECKBOXES` in the same file (the panel, the Accessibility page and `app.js` all read these), and style it under `html.a11y-<option>` in `css/style.css`. If it needs a script, listen for the `a11y-change` event so it updates as soon as the option changes.

## Reporting a problem

- **Members of a running site**: contact that site's admins using the contact email on its *Terms* or *Privacy* page.
- **Problems in the software itself**: open an issue on the project's GitHub repository. Say which page, what you were trying to do, and what you use (browser, device, and any assistive technology such as a screen reader, magnifier or voice control).
