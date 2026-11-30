# Accessibility Attribute Patch (plg_system_a11ypatch)

A small Joomla system plugin: lets an admin set `aria-label`, `title`, or
`aria-hidden` on any CSS selector, site-wide, without editing template or
vendor code - and, since 1.1.0, can make every link that opens in a new
tab safe and properly announced (see "New in 1.1.0: New-tab links"). Built as the companion to `mod_a11ytoolbar`'s Read Aloud
feature, after finding a real gap in a live site's own template (a
"back to top" button with no accessible name at all) that wasn't
something we could safely edit directly - it's vendor code inside the T4
system plugin, not a template override, so a direct edit would risk
being silently reverted on the next T4 update.

## Why this exists as its own plugin, not part of the toolbar module

Different job, different extension type. The toolbar module is a
visitor-facing widget tied to a module position; this needs to run on
every single page regardless of position or module assignment - exactly
what a Joomla system plugin is for. Keeping them separate also means
someone who only wants the visitor panel doesn't have to carry
admin-patching code they'll never use, and vice versa.

## Requirements

**Joomla 4, 5, or 6 - confirmed** (this plugin's own bug-hunting saga was
verified live on Joomla 6). Uses the namespaced `Joomla\CMS\Plugin\CMSPlugin`
base class and `Joomla\CMS\Factory`, the standard API surface across all
three.

**Joomla 3 - not confirmed, and there's a real reason to be cautious
either direction.** Rewriting this to extend the legacy `JPlugin` class
instead (for Joomla 3 compatibility) would trade one risk for another:
Joomla 6 has a confirmed, open core issue where plugins extending
`JPlugin` can fail outright due to a plugin-loading-order change, unless
a specific "Behaviour - Backward Compatibility" plugin is enabled. There
isn't a single version of this code that's safely correct across Joomla
3 through 6 at once. If Joomla 3 support is ever genuinely needed, that
means a real, separately-tested build - not a quick class-name swap on
this one. See `mod_a11ytoolbar`'s own README for the fuller version of
this same reasoning.

## Setting it up

1. Install the zip via System → Install → Extensions, same as any
   extension.
2. Go to System → Manage → Plugins, find **Accessibility Attribute
   Patch**, and make sure it's **Enabled**.
3. Open it, and add a row for each element you want to patch:
   - **CSS Selector** - an ID (`#back-to-top`), a class (`.social-icon`),
     or anything more specific. Matches every element on the page that
     fits, not just the first.
   - **Attribute** - `aria-label`, `title`, or `aria-hidden`.
   - **Value** - the text a visitor or screen reader should see/hear
     (or `true` for `aria-hidden`).
4. Save. Every configured row applies on every page, immediately.

## Finding what needs patching

This plugin fixes gaps once you've found them - it doesn't go looking for
them itself. Joomla ships its own official tool for that: **Jooa11y**
(`plg_system_jooa11y`, "The Joomla Accessibility Checker"). Check under
Extensions → Plugins for it; if it isn't already present, it's available
from the Joomla Extensions Directory. Enable it, browse your site, and it
visually highlights accessibility issues directly on the page - a
missing label on exactly the kind of icon-only control this plugin is
built to patch, among other things - with guidance on what's wrong.

Two things worth knowing before leaning on it:

- **Turn it off once you're done finding issues.** Joomla's own
  description of the plugin says plainly that it's meant for development
  and review, not for leaving enabled on a live site.
- **It's a floor, not a finish line.** Jooa11y's own official description
  is direct about this: it doesn't offer an exhaustive analysis and
  doesn't itself guarantee your site is accessible. Static checkers like
  this one are broadly estimated to catch somewhere around 30-40% of
  real-world accessibility issues - useful for exactly the kind of gap
  this plugin exists to close, but not a substitute for occasionally
  looking at the site with real assistive technology, or an actual human
  who uses one.

## Important behavior: this always overrides, on purpose

If the target element already has a value for the attribute you're
setting - even a real one, even one added correctly by a template
update after you configured this - this plugin overwrites it every time,
unconditionally. That's a deliberate choice, not an oversight: it means
this can also correct an existing-but-wrong or misspelled label, not
just fill a gap where nothing exists. The tradeoff is that if the
underlying template is ever fixed properly, this plugin won't
automatically "back off" and let the fix through - whoever configured
the row needs to remove it themselves once it's no longer needed.

## Fixed: the patch never applied at all (v1.0.1 → v1.0.2)

The very first version of this plugin had a real bug that made it not
work at all, in every configuration: it called
`observer.observe(document.body, ...)` immediately, at script-eval time.
This script runs via `addScriptDeclaration()`, placing it in `<head>` -
and `<head>` scripts execute synchronously, immediately, *before the
browser has even started parsing `<body>`*. At that point
`document.body` is `null`, and calling `.observe(null, ...)` throws
immediately, crashing the entire script before it ever applied a single
patch. The crash was silent from the outside - no visible error on the
page, no obvious symptom beyond "the configured patch just doesn't show
up," which is exactly what surfaced when testing the back-to-top button
fix this plugin was built for in the first place.

Fixed by deferring both the initial patch pass and the `MutationObserver`
setup until `DOMContentLoaded` (or running immediately if the DOM
happens to already be ready by the time the script evaluates) - the same
gating pattern already used, and already proven correct, in
`mod_a11ytoolbar`'s own JS for exactly this reason. Worth being direct
about why the original test suite didn't catch this: every test built
the full HTML (`<body>` included) *before* evaluating the script, which
doesn't match how a real `<head>` script actually executes - mid-parse,
before `<body>` exists. Confirmed the failure mode directly
(`observer.observe(null, ...)` throwing `TypeError`), confirmed the fix
resolves it under realistic timing (script evaluated while
`document.readyState` is still `'loading'`), and re-verified the
debounce/no-infinite-loop behavior still holds under the corrected test
methodology.

## Fixed: patches silently not applying at all (v1.0.2 → v1.0.3)

A second real bug, found while chasing a report that a correctly
configured row (`#back-to-top` / `aria-label` / `Back to top`) produced
no script tag anywhere in the rendered page at all - not even the
attempt. The suspected cause: Joomla's subform field data doesn't always
come back from `$params->get('patches')` as a native PHP array of
objects. Depending on Joomla version and how the Registry serializes
nested subform data, it can come back as a JSON-*encoded string*
instead. That matters more than it sounds like it should: a non-empty
JSON string passes an `empty()` check (PHP doesn't consider a non-empty
string "empty"), and then PHP's `foreach` on a plain string produces a
warning and silently iterates zero times - no fatal error, nothing
visible to a typical admin, just every row quietly dropped. Confirmed
this exact behavior directly (`foreach` over a JSON-encoded string:
`empty()` returns `false`, the loop runs, and completes with zero
iterations and only a PHP warning). The plugin now checks whether the
value is a string first and, if so, `json_decode()`s it before doing
anything else with it. Tested against three plausible real-world shapes
- a JSON-encoded string, a native array of objects, and a native array of
associative arrays - confirming all three now produce a correct patch.

Worth being direct about confidence here: this is a strong, tested
hypothesis that exactly reproduces the reported symptom, not a diagnosis
confirmed against the actual live parameter data on the site that
reported it - there's no way to inspect that directly. If a site
installs this version and still sees nothing patch, that would rule this
specific cause out and point somewhere else - worth reporting back
either way.

## Fixed: patches rejected due to an extra nesting level (v1.0.3 → v1.0.4)

The real, confirmed root cause of every prior symptom in this saga -
found via the diagnostic build's console output on a live site, not
guessed at. The actual data Joomla returned for a single configured row
looked like this:

```json
{"patches0": {"patch": {"selector": "#back-to-top", "attribute": "aria-label", "value": "Back to Top"}}}
```

The plugin's own `forms/patch.xml` declares its fields as
`<fields name="patch">` - and Joomla's subform field wraps each row's
actual values under a key matching that group name when it serializes
the saved data. The code was looking for `selector`/`attribute`/`value`
directly on each row; the real values live one level deeper, under
`row.patch.*`. Every row failed validation for exactly this reason and
was silently dropped - which is also why the two earlier fixes (the
`<head>`-timing crash, and the JSON-string decoding) were both real,
correctly-diagnosed bugs that individually would have blocked this same
row, but neither was *the* reason nothing worked once both were fixed -
this nesting issue was underneath both of them the entire time.

Fixed by unwrapping `row['patch']` first, when present, before reading
the three field values - with a fallback to the row itself if that key
isn't there, so a flatter shape (a different Joomla version, or a
subform without this particular grouping) doesn't quietly break again in
the other direction. Verified directly against the exact captured
real-world structure, plus all three previously-tested shapes (flat
array of objects, flat array of arrays, JSON-encoded string) to confirm
none of that earlier work was undone.

Worth naming honestly: this took three attempts and a live diagnostic
capture to find, not one careful read of the code. The first two fixes
were real, necessary, and independently confirmed - but this project's
own jsdom/PHP-stub testing, thorough as it was against assumptions I
constructed myself, was never going to catch a data-shape assumption
that was simply wrong in a way I hadn't considered. There's no
substitute for a real capture from the actual environment when a
hypothesis-and-fix cycle stalls out - which is exactly why the
diagnostic build exists as a tool in this project going forward, not
just a one-time troubleshooting aid.

## New in 1.1.0: New-tab links

An optional second job, on its own **New-tab Links** tab in the plugin
settings, so nobody has to hand-write "opens in new tab" on every page.
For every front-end `<a target="_blank">`:

1. **`rel`** - `noopener` is added. If `rel` already has values
   (`nofollow`, `noreferrer`, anything), they're kept as they are;
   `noopener` is only added if it isn't already there (any capitalization).
2. **Screen-reader hint** - the hint text goes in the right place for
   the kind of link:
   - **Link with text:** a hidden `<span>` is appended inside the link.
   - **Link with an `aria-label`:** the hint is appended to the
     `aria-label` instead, because a span inside a link that has an
     `aria-label` is ignored by screen readers.
   - **Image-only (or icon-only) link:** there's no text to put a span
     beside, so the `aria-label` is built from what already names the
     link - the image's `alt`, or failing that the link's `title` - plus
     the hint. The image's own `alt` is never changed.
3. **Visible arrow (optional)** - a small `↗`, marked `aria-hidden`,
   after the link text. Not added to image-only links.

Nothing is announced twice: a link is left alone if its text,
`aria-label`, `title` or image alt already says "new tab" or "new window"
(case-insensitive), or already contains the configured hint text.

### Settings

| Setting | Default | Notes |
| --- | --- | --- |
| Enable New-tab Handling | Yes | Off = links are left exactly as they are. |
| Hint Text | `(opens in new tab)` | Change it for another language. Don't type a leading space; one is added for you. |
| Show Visible Icon | No | The `↗` arrow. |
| Exclusion CSS Class | `no-newtab-hint` | A link with this class, or inside any element with it, is skipped entirely. Class name only, no dot. |
| Hidden-text CSS Class | `visually-hidden` | Use `sr-only` if that's what your template has. Several classes separated by spaces are allowed. |

The hint span always carries the plugin's own small fallback style as
well as the class above, so it stays hidden even on a template that has
neither `visually-hidden` nor `sr-only`.

### Rules it follows

- **Front end only.** Same as the attribute patches - nothing runs in
  the administrator.
- **Same pass as the patches, not a second one.** Attribute patches run
  first, then new-tab handling, in the same debounced pass. So if a patch
  row sets an `aria-label` on a new-tab link, the hint is appended to the
  *patched* value. It works with zero patch rows too.
- **Left alone entirely** (no `noopener`, no hint, no icon): links inside
  `<script>`, `<style>`, `<textarea>`, `<code>` or `<pre>`, and links that
  carry, or sit inside something that carries, the exclusion class. HTML
  comments and the contents of `<script>`/`<style>`/`<textarea>` never
  contain real links in the page's DOM, so there's nothing to skip there.
- **`mailto:` and `tel:` links** with `target="_blank"` are handled like
  any other.
- **Links with `aria-labelledby`** only get `noopener`. That attribute
  overrides every other source of the link's name, so a hint added
  anywhere on the link would never be announced.
- **Image-only links with no `alt` and no `title`** only get `noopener`.
  There's no real name to build on, and naming a link just "(opens in new
  tab)" would hide the missing-name problem rather than fix it. Use an
  attribute patch row to give it a proper `aria-label`; the hint is then
  appended to that.
- **Links added after the page loads** are handled too, by the same
  observer as the patches. Adding a hint span is itself a DOM change, so
  it triggers one extra pass, which finds every link already done and
  changes nothing - the observer settles after that single run.

### Limits

- One hint text for the whole site. A multilingual site would need a
  per-language setting, which this doesn't have.
- Like the patches, this runs in the browser, so scanners that read only
  the raw HTML won't see the hints.
- Modern browsers already treat `target="_blank"` as `noopener` by
  default; adding it explicitly still matters for older browsers and for
  scanners that check the attribute.
- The "already mentions a new tab" check looks for English "new tab" /
  "new window" plus your configured hint text. A hand-written hint in
  another language, different from the configured one, won't be
  recognized.
- A link whose own text legitimately contains the words "new tab" (a
  product name, say) is treated as already hinted.

### Changelog entry (1.1.0)

- **New:** New-tab Links tab (enable, hint text, visible icon, exclusion
  class, hidden-text class), as described above.
- **Changed:** the plugin now also runs when there are no patch rows, if
  New-tab handling is on. With both off, it still adds nothing to the
  page.
- Patching behavior (always override, observer, `<head>`-timing gating)
  is unchanged.
- New language strings for all new settings; `TESTING.md` added.

## How it works, technically

Entirely client-side JavaScript, injected via `onBeforeCompileHead()` and
`Document::addScriptDeclaration()` - the same direct-write approach used
throughout `mod_a11ytoolbar`, chosen there specifically because it proved
more reliable across templates than Joomla 4/5's newer WebAssetManager
API (see that module's README for the full story). Deliberately **not**
server-side HTML rewriting: rewriting raw rendered HTML on every request
is meaningfully more complex and fragile (real-world HTML is often
imperfectly formed, and PHP's HTML parsing has genuine quirks with it),
and adds processing overhead to every page load. The one honest tradeoff
of the JS approach: a handful of very basic automated accessibility
scanners crawl raw HTML without executing JavaScript, and those specific
tools wouldn't see the patched attributes. Narrow and mostly theoretical
for actual assistive-tech users, but real.

A `MutationObserver` re-applies all configured patches (debounced, 150ms)
whenever new content is added to the page - covers AJAX-loaded views that
weren't present on the initial page load. It deliberately watches only
for new nodes (`childList`/`subtree`), never attribute changes - the
patches themselves work by calling `setAttribute()`, which is itself an
attribute mutation, so watching for attribute changes here would
re-trigger the same callback forever. Verified directly with a jsdom
test: after a dynamic content change, patches reapply exactly once more,
then the count settles and does not keep climbing on its own.

Values are JSON-encoded with `JSON_HEX_TAG` (among other HEX flags)
before being embedded in the inline `<script>` tag - this isn't just
ordinary JS-string escaping (which plain `json_encode()` already
provides), it specifically prevents a value containing a literal
`</script>` from closing the surrounding script tag early in the raw
HTML output. Verified with a dedicated test using exactly that string as
an admin-entered value.

An invalid CSS selector (a typo, say) is caught with try/catch around
`querySelectorAll()` and skipped quietly, rather than throwing an
uncaught error that could block every other configured row from
applying. Verified with a test combining one broken selector and one
valid one in the same configuration.

## Testing notes

Verified via a PHP execution harness (stubbed Joomla classes, not just
static review) covering: normal operation, the attribute whitelist
rejecting anything outside `aria-label`/`title`/`aria-hidden`, empty
selectors being skipped, the plugin doing nothing at all when no rows are
configured, the plugin not running in the admin backend, and the
`</script>` injection case. The generated JavaScript was then separately
verified with `node -c` for syntax and with jsdom for actual runtime
behavior, including the MutationObserver loop-safety test described
above. Not yet verified on a live Joomla install - same caveat as
`mod_a11ytoolbar` carried before its first live test, and worth doing
the same way: install, configure the back-to-top row from the original
conversation this plugin came out of, and confirm it actually lands the
`aria-label` on the real page.

For the 1.1.0 New-tab links feature specifically, see `TESTING.md` for a
manual checklist, and for the automated run that produced these results:
every checklist case passed in real Chromium against the plugin's actual
generated script, a PHP harness covered the settings handling (defaults,
administrator client, feature off, hostile or empty class names and hint
text, a hint containing `</script>`), and a deliberate-breakage check
confirmed the duplicate-hint tests really do fail when that guard is
removed.
