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

Choices are saved in a cookie (`a11y`, one year) and applied by the server when the page is built, so pages never flash in the default style first. *Reset to default* clears them. While the panel is open, Tab and Shift+Tab stay inside it, and Esc closes it and returns focus to the button. The device's own **reduce motion** and **dark mode** settings are followed even if nobody opens the panel. The appearance switch in the footer cycles light, dark and high contrast.

## Built into every page

- **Skip link**: *Skip to main content* is the first thing a keyboard user reaches.
- **Landmarks and language**: pages have a labelled main navigation, a `<main>` region and `lang="en-GB"`.
- **Visible focus**: links, buttons, form controls, filter menus and favourite hearts get a 3px focus outline.
- **Keyboard support**: everything can be reached and used without a mouse. Esc closes the accessibility panel (and returns focus to its button) and the filter and category menus.
- **Quick exit**: pressing Esc twice leaves the site the same way the *Exit site* button does. Without JavaScript the button is still an ordinary link.
- **Status messages**: confirmation and error banners use `role="status"`, so screen readers announce them. New messages and meet-up plan changes in a conversation are announced through live regions.
- **Photos**: listers can describe each photo ("Navy jumper laid flat, small bobbling on the cuffs") on the listing form. The description is the photo's text alternative and its caption in the photo viewer. Photos without one fall back to the item and the photo's position ("Photo 1 of 3: Navy wool coat"). Decorative icons are hidden from screen readers.
- **Form errors**: each error shown under a field (`field_error()` in `lib/core/layout.php`) has its own id and starts with a hidden "Error:". `app.js` links it to its field with `aria-describedby`, marks the field `aria-invalid`, and lists every error in a summary at the top of the form (`role="alert"`) with links to the fields. Focus moves to the summary when the page loads. Errors in a group of choices are linked to the whole group (the fieldset).
- **Forms**: every field has a visible label. Choice groups (listing type, charity donation, *My sizes* on the Account page, text size) are grouped with fieldsets and legends. The live charity amount preview and the photo count note update politely for screen readers.
- **No time pressure**: nothing on the site expires while someone is filling it in, apart from sign-in links and codes, which are sent by email and can be requested again.

## Known gaps

These are known problems, roughly in order of impact. Fixes are welcome.

1. **Linking errors to their fields needs JavaScript.** Without it, each error still shows under its field and says "Error" to screen readers, but the field isn't marked invalid and there's no summary, so it's only heard when the reader reaches it.
2. **New photos can only be described with JavaScript.** The "Describe this photo" boxes for newly picked photos are added by `app.js`. Without JavaScript, listers can describe photos by editing the listing after it's saved. Photo descriptions are optional, so many photos will still use the generated fallback.
3. **The accessibility panel needs JavaScript to change settings.** Without JavaScript the button stays hidden. Saved settings still apply, because the server reads the cookie.
4. **Automated checks are basic.** `tests/smoke.php` now checks every page it loads (as a visitor, member, moderator and admin) for exactly one main heading, alt text on images, a label on every form field and a name on every button and link. It doesn't check colour contrast, focus order, duplicate ids or anything added by JavaScript, so the manual checks below still matter.
5. **Windows high contrast (forced colours) still needs testing on Windows.** `css/style.css` has a `forced-colors` section that gives buttons, tags and panels real borders and uses the system highlight for focus and current or selected items, but nobody has checked it with Windows contrast themes yet.

## Checking a change

Before merging anything that changes pages, forms or styles:

- **Keyboard only.** Unplug the mouse. Tab through the page: can you reach and use everything, in a sensible order, and always see where focus is? Can you close anything you open with Esc?
- **Screen reader.** Try the changed page with at least one: NVDA (Windows, free), VoiceOver (macOS and iOS, built in) or TalkBack (Android, built in). Check headings, labels, error messages and anything that updates without a page load.
- **All panel options together.** Switch on Extra large text, high contrast, the readable font and more line spacing at once, in light and dark, at 320px wide. Nothing should overlap, be cut off or need sideways scrolling.
- **Zoom to 200%** in the browser and check the same things.
- **Contrast.** New colours need at least 4.5:1 for text (3:1 for large text and for borders and icons that carry meaning), in both themes and in high contrast.
- **Windows contrast themes.** On Windows, turn on a contrast theme (Settings → Accessibility → Contrast themes) and check buttons, tags, the favourite heart and focus outlines are still visible.
- **Motion.** With *Reduce motion* on (or the device setting), nothing should animate.
- **Run the smoke test** (`tests/smoke.php`): its accessibility checks fail the run on a missing heading, alt text, label or button name.
- **Automated scan** (catches some problems, not all): [axe DevTools](https://www.deque.com/axe/devtools/) or Lighthouse's accessibility audit in Chrome DevTools.

When adding to the panel, add the option to `A11Y_OPTIONS` in `lib/core/layout.php` (the server only accepts listed values from the cookie), add its checkbox to the panel in the same file, and style it under `html.a11y-<option>` in `css/style.css`.

## Reporting a problem

- **Members of a running site**: contact that site's admins using the contact email on its *Terms* or *Privacy* page.
- **Problems in the software itself**: open an issue on the project's GitHub repository. Say which page, what you were trying to do, and what you use (browser, device, and any assistive technology such as a screen reader, magnifier or voice control).
