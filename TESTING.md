# Testing checklist: New-tab links (1.1.0)

Install the plugin, make sure it's **Enabled**, and open its **New-tab
Links** tab. Leave the defaults (enabled, `(opens in new tab)`, icon off,
`no-newtab-hint`, `visually-hidden`). Create an article with the links
below (use "Editor - None" or CodeMirror so nothing gets rewritten), view
it on the front end, and check each with Inspect Element.

| # | Link | Expected |
| --- | --- | --- |
| 1 | `<a href="https://example.com" target="_blank">Plain link</a>` | `rel="noopener"`, and a hidden `<span class="visually-hidden a11ypatch-nt-hint"> (opens in new tab)</span>` inside the link. |
| 2 | Same, with `rel="nofollow"` | `rel="nofollow noopener"`. Nothing replaced or duplicated. |
| 3 | Same, with `aria-label="Open the report"` | `aria-label="Open the report (opens in new tab)"`. **No** span added. |
| 4 | `<a target="_blank" href="..."><img src="logo.png" alt="Company logo"></a>` | `aria-label="Company logo (opens in new tab)"` on the link. The image's `alt` is unchanged. No span, no icon. |
| 5 | Link that already says it: `Docs (opens in a new tab)` | No span, no label change. `rel="noopener"` still added. |
| 6 | Link already containing `<span class="visually-hidden"> (opens in new window)</span>` | Exactly one hint in total. Nothing added. |
| 7 | Link with `class="no-newtab-hint"` (and a second link inside `<div class="no-newtab-hint">`) | Completely untouched: no `rel`, no span. |
| 8 | A link inside `<code>` (and one inside `<pre>`) | Completely untouched. |
| 9 | `mailto:` and `tel:` links with `target="_blank"` | Handled like link 1. |
| 10 | Link with `aria-labelledby` | Only `rel="noopener"` added. |
| 11 | Image-only link with `alt=""` and no `title` | Only `rel="noopener"`; no label invented. |
| 12 | A link with `target="_self"` or no target | Untouched. |

Then:

- **Idempotent:** wait a few seconds with DevTools open on the Elements
  tab. Nothing should keep changing, and no link should end up with two
  hints.
- **Icon:** turn **Show Visible Icon** on. Text links get one `↗`
  (`aria-hidden="true"`); image-only and excluded links get none.
- **Other language / class:** change the hint text and set the hidden
  class to `sr-only`. Links now use the new text and class. Reload: still
  exactly one hint per link.
- **With a patch row:** add a Patches row setting `aria-label` on one of
  the new-tab links. Its label should be your patched value plus the hint.
- **Hidden with no template class:** the hint span should not be visible
  on the page, even on a template with neither `visually-hidden` nor
  `sr-only`.
- **Late content:** inject a link from the console (add an
  `<a target="_blank">` to the page). It should be handled within about
  a second.
- **Administrator side untouched:** log in to the administrator and open
  any page that contains an `<a target="_blank">` (a help link, or one
  you add through an article-edit form's source view). View source /
  Inspect: no `a11ypatch` script, no `a11ypatch-nt-hint` styles, no `rel`
  or labels changed. (The automated run also confirmed the plugin adds
  nothing when the client is the administrator.)
- **Feature off, no patch rows:** set **Enable New-tab Handling** to No
  and remove all patch rows. View source on the front end: nothing from
  this plugin should appear in the page head.
- **With the Accessibility Toolbar:** with both installed, run axe (or
  your scanner of choice) on a page that has new-tab links and the
  toolbar panel open. Neither should add a violation.
- **Read Aloud:** with the toolbar's Read Aloud on, start it on a
  paragraph containing a new-tab link. The hint should be spoken after
  the link text (expected, because Read Aloud reads page text; confirm on
  your install).
