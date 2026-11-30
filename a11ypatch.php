<?php
/**
 * @package     Chaotic.A11yPatch
 * @subpackage  plg_system_a11ypatch
 * @copyright   Copyright (C) 2026 Chaotic Fish Design Studio. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 *
 * Two jobs, one client-side pass:
 *
 *  1. Lets an admin set an aria-label/title/aria-hidden value on any CSS
 *     selector, site-wide, without waiting on a template/vendor-code fix.
 *     Deliberately always overrides the target attribute, even if one is
 *     already present - see README.md for why that's the chosen behavior
 *     here, not an oversight.
 *  2. (1.1.0) Optionally makes every target="_blank" link safe and
 *     properly announced: adds rel="noopener", a screen-reader "opens in
 *     new tab" hint, and optionally a visible arrow icon.
 *
 * Deliberately client-side JS rather than server-side HTML rewriting -
 * see README.md for why.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;

class PlgSystemA11ypatch extends CMSPlugin
{
    public function onBeforeCompileHead()
    {
        $app = Factory::getApplication();

        // Site-facing pages only - nothing to patch in the admin backend.
        if (!$app->isClient('site')) {
            return;
        }

        $patches = $this->collectPatches();
        $newTab  = $this->collectNewTabConfig();

        // Nothing configured at all: add nothing to the page.
        if (empty($patches) && $newTab === null) {
            return;
        }

        // JSON_HEX_TAG (plus the other HEX flags) converts < > & ' " to
        // \uXXXX escapes - this isn't just JS-string safety (which plain
        // json_encode already provides), it specifically prevents an
        // admin-entered value containing literally "</script>" from
        // closing the surrounding <script> tag early in the HTML parser,
        // which plain json_encode does not guard against on its own.
        $json = json_encode(
            ['patches' => $patches, 'newTab' => $newTab],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        $js = <<<JS
(function () {
    var cfg = {$json};
    var patches = cfg.patches || [];
    var nt = cfg.newTab || null;
    if (!patches.length && !nt) { return; }

    // --- Attribute patches (unchanged behavior since 1.0.x) ---
    function applyAttributePatches() {
        patches.forEach(function (p) {
            var els;
            try {
                els = document.querySelectorAll(p.selector);
            } catch (e) {
                // An admin-entered selector that isn't valid CSS - skip
                // it quietly rather than let one bad row break the page.
                return;
            }
            for (var i = 0; i < els.length; i++) {
                els[i].setAttribute(p.attribute, p.value);
            }
        });
    }

    // --- New-tab links (1.1.0) ---
    //
    // Every step below is idempotent by inspecting the link itself (rel
    // tokens, text/aria-label already containing the hint, an icon span
    // already present) rather than by remembering which links were done.
    // That matters because the attribute patches above deliberately
    // overwrite attributes on every pass: if a patch row resets a link's
    // aria-label, this pass simply notices the hint is gone and appends
    // it again, instead of skipping the link as "already handled".
    var NEW_TAB_RE = /new\\s+(tab|window)/i;
    var SKIP_ANCESTORS = 'script,style,textarea,code,pre';

    function hasClassUp(el, cls) {
        // Walks ancestors with classList instead of building a selector,
        // so a odd class name can never throw.
        for (var n = el; n && n.nodeType === 1; n = n.parentNode) {
            if (n.classList && n.classList.contains(cls)) { return true; }
        }
        return false;
    }

    function addNoopener(a) {
        var tokens = (a.getAttribute('rel') || '').split(/\\s+/).filter(Boolean);
        var has = tokens.some(function (t) { return t.toLowerCase() === 'noopener'; });
        if (!has) {
            tokens.push('noopener');
            a.setAttribute('rel', tokens.join(' '));
        }
    }

    function imageAlts(a) {
        var imgs = a.querySelectorAll('img[alt]');
        var out = [];
        for (var i = 0; i < imgs.length; i++) {
            var alt = (imgs[i].getAttribute('alt') || '').trim();
            if (alt) { out.push(alt); }
        }
        return out.join(' ');
    }

    function alreadyMentionsNewTab(a) {
        var text = [
            a.textContent || '',
            a.getAttribute('aria-label') || '',
            a.getAttribute('title') || '',
            imageAlts(a)
        ].join(' ').toLowerCase();
        return NEW_TAB_RE.test(text) || text.indexOf(nt.hintLower) !== -1;
    }

    function processNewTabLink(a) {
        if (a.closest(SKIP_ANCESTORS) || hasClassUp(a, nt.excludeClass)) { return; }

        addNoopener(a);

        // aria-labelledby wins over everything else in the accessible
        // name, so a hint added anywhere on the link would never be
        // announced. Leave those links to whoever wrote the labelling.
        if (a.hasAttribute('aria-labelledby')) { return; }

        var hasText = (a.textContent || '').replace(/\\s+/g, '') !== '';
        var hasIcon = !!a.querySelector('.a11ypatch-nt-icon');

        if (!alreadyMentionsNewTab(a)) {
            var label = (a.getAttribute('aria-label') || '').trim();
            if (label) {
                // A span inside a link that has an aria-label is ignored
                // by screen readers, so the label itself carries the hint.
                a.setAttribute('aria-label', label + ' ' + nt.hint);
            } else if (!hasText) {
                // Image-only (or icon-only) link: no text for a hidden
                // span to sit beside. Build the label from what already
                // names the link - the image alt text, else the title.
                // With neither there is no real name to build on, and a
                // link named just "(opens in new tab)" would hide the
                // problem rather than fix it, so leave it for a patch row.
                var base = imageAlts(a) || (a.getAttribute('title') || '').trim();
                if (base) {
                    a.setAttribute('aria-label', base + ' ' + nt.hint);
                }
            } else {
                var span = document.createElement('span');
                span.className = nt.hiddenClass + ' a11ypatch-nt-hint';
                span.textContent = ' ' + nt.hint;
                a.appendChild(span);
            }
        }

        if (nt.icon && hasText && !hasIcon) {
            var icon = document.createElement('span');
            icon.className = 'a11ypatch-nt-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '\\u2197';
            a.appendChild(icon);
        }
    }

    function applyNewTab() {
        var links = document.querySelectorAll('a[target="_blank"]');
        for (var i = 0; i < links.length; i++) {
            processNewTabLink(links[i]);
        }
    }

    // One pass does both jobs, patches first, so a patched aria-label on
    // a new-tab link gets the hint appended to the patched value.
    function applyAll() {
        applyAttributePatches();
        if (nt) { applyNewTab(); }
    }

    // This script is injected into <head> via addScriptDeclaration(),
    // which runs synchronously, immediately, before <body> has even
    // started parsing - document.body is null at that point. Both the
    // initial pass (querySelectorAll would just find nothing yet) and,
    // critically, observer.observe(document.body, ...) need a real <body>
    // to exist first - passing null throws immediately and would crash
    // this entire script before it ever applies a single patch. Deferring
    // to DOMContentLoaded (or running immediately if the DOM is already
    // ready by the time this evaluates) avoids that - the same gating
    // pattern already used in mod_a11ytoolbar's own JS for the same reason.
    function init() {
        applyAll();

        // Debounced re-apply so content injected later (AJAX-loaded
        // views, for instance) still gets patched. Deliberately observes
        // ONLY childList/subtree (new nodes) and never `attributes` -
        // our own setAttribute() calls are themselves attribute
        // mutations, so observing attribute changes here would
        // re-trigger this same callback forever. Adding a hint span is a
        // childList mutation and does trigger one more pass, but that
        // pass finds every link already done and changes nothing, so it
        // settles after a single extra run.
        var debounceTimer = null;
        var observer = new MutationObserver(function () {
            if (debounceTimer) {
                clearTimeout(debounceTimer);
            }
            debounceTimer = setTimeout(applyAll, 150);
        });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
JS;

        $doc = $app->getDocument();
        $doc->addScriptDeclaration($js);

        if ($newTab !== null) {
            // Fallback so the hint is invisible on templates that have no
            // .visually-hidden / .sr-only class of their own. The span
            // carries both the configured class and this plugin's own.
            $doc->addStyleDeclaration(
                '.a11ypatch-nt-hint{border:0;clip:rect(0,0,0,0);clip-path:inset(50%);height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;white-space:nowrap;width:1px}'
                . '.a11ypatch-nt-icon{margin-inline-start:.2em}'
            );
        }
    }

    /**
     * Reads the attribute-patch rows from the plugin params and returns a
     * clean list. Anything malformed is dropped, never passed through.
     */
    private function collectPatches(): array
    {
        $rows = $this->params->get('patches', []);

        // Subform param data normally comes back as a native array/object,
        // but depending on Joomla version and how the Registry stores
        // nested subform data, it can come back as a JSON-encoded string
        // instead. If not handled, a non-empty JSON string passes the
        // empty() check below, then foreach() on a string silently does
        // nothing in PHP (a warning, not a fatal error) - meaning every
        // row would get dropped with no visible symptom at all. Decode it
        // first if that's what we got, rather than assume one shape.
        if (is_string($rows)) {
            $decoded = json_decode($rows, true);
            $rows = is_array($decoded) ? $decoded : [];
        }

        if (empty($rows)) {
            return [];
        }

        $allowedAttributes = ['aria-label', 'title', 'aria-hidden'];
        $patches = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            // Confirmed against real Joomla 6 output: the subform field
            // nests each row's actual values under a key matching the
            // <fields name="..."> group name used in this plugin's own
            // forms/patch.xml (name="patch") - so the real data lives at
            // $row['patch']['selector'], not $row['selector'] directly.
            // Unwrap it if present, but fall back to the row itself so
            // this doesn't quietly break again if a future Joomla version
            // (or a differently-shaped subform) ever returns it flatter.
            if (isset($row['patch'])) {
                $row = (array) $row['patch'];
            }

            $selector  = isset($row['selector']) ? trim((string) $row['selector']) : '';
            $attribute = isset($row['attribute']) ? (string) $row['attribute'] : '';
            $value     = isset($row['value']) ? (string) $row['value'] : '';

            // Defense in depth: the admin form already restricts attribute
            // to a fixed list of options, but a config imported from
            // elsewhere or a future field-type change shouldn't be
            // trusted blindly here.
            if ($selector === '' || !in_array($attribute, $allowedAttributes, true)) {
                continue;
            }

            $patches[] = [
                'selector'  => $selector,
                'attribute' => $attribute,
                'value'     => $value,
            ];
        }

        return $patches;
    }

    /**
     * Reads the "New-tab links" settings. Returns null when the feature is
     * switched off, otherwise a sanitized config array for the script.
     */
    private function collectNewTabConfig(): ?array
    {
        if (!(int) $this->params->get('newtab_enable', 1)) {
            return null;
        }

        // Hint text: plain text only (the script writes it with
        // textContent, never as HTML), trimmed - the single space between
        // the link text and the hint is added by the script, because
        // admin text fields are unreliable about leading spaces.
        $hint = trim(strip_tags((string) $this->params->get('newtab_hint', '(opens in new tab)')));
        $hint = trim(preg_replace('/\s+/', ' ', $hint));
        if ($hint === '') {
            $hint = '(opens in new tab)';
        }
        if (function_exists('mb_substr')) {
            $hint = mb_substr($hint, 0, 100);
        } else {
            $hint = substr($hint, 0, 100);
        }

        return [
            'hint'         => $hint,
            'hintLower'    => function_exists('mb_strtolower') ? mb_strtolower($hint) : strtolower($hint),
            'icon'         => (bool) (int) $this->params->get('newtab_icon', 0),
            'excludeClass' => $this->cleanClassName((string) $this->params->get('newtab_exclude_class', 'no-newtab-hint'), 'no-newtab-hint'),
            'hiddenClass'  => $this->cleanClassName((string) $this->params->get('newtab_hidden_class', 'visually-hidden'), 'visually-hidden', true),
        ];
    }

    /**
     * Class names go into JS and into a class attribute, so keep only
     * characters that are valid in a plain class token. When $multiple is
     * true, several space-separated classes are allowed (e.g.
     * "visually-hidden sr-only"); otherwise only the first is used.
     */
    private function cleanClassName(string $value, string $default, bool $multiple = false): string
    {
        $tokens = [];
        foreach (preg_split('/\s+/', trim($value)) as $token) {
            $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token);
            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        if (empty($tokens)) {
            return $default;
        }

        return $multiple ? implode(' ', $tokens) : $tokens[0];
    }
}
