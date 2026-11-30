<?php
/**
 * @package     Chaotic.A11yPatch
 * @subpackage  plg_system_a11ypatch
 * @copyright   Copyright (C) 2026 Chaotic Fish Design Studio. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 *
 * Lets an admin set an aria-label/title/aria-hidden value on any CSS
 * selector, site-wide, without waiting on a template/vendor-code fix.
 * Deliberately client-side JS rather than server-side HTML rewriting -
 * see README.md for why. Deliberately always overrides the target
 * attribute, even if one is already present - see README.md for why
 * that's the chosen behavior here, not an oversight.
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
            return;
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

        if (empty($patches)) {
            return;
        }

        // JSON_HEX_TAG (plus the other HEX flags) converts < > & ' " to
        // \uXXXX escapes - this isn't just JS-string safety (which plain
        // json_encode already provides), it specifically prevents an
        // admin-entered value containing literally "</script>" from
        // closing the surrounding <script> tag early in the HTML parser,
        // which plain json_encode does not guard against on its own.
        $json = json_encode(
            $patches,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        $js = <<<JS
(function () {
    var patches = {$json};
    if (!patches.length) { return; }

    function applyPatches() {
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

    // This script is injected into <head> via addScriptDeclaration(),
    // which runs synchronously, immediately, before <body> has even
    // started parsing - document.body is null at that point. Both the
    // initial applyPatches() call (querySelectorAll would just find
    // nothing yet) and, critically, observer.observe(document.body, ...)
    // need a real <body> to exist first - passing null throws
    // immediately and would crash this entire script before it ever
    // applies a single patch. Deferring to DOMContentLoaded (or running
    // immediately if the DOM is already ready by the time this
    // evaluates) avoids that - the same gating pattern already used in
    // mod_a11ytoolbar's own JS for the same reason.
    function init() {
        applyPatches();

        // Debounced re-apply so content injected later (AJAX-loaded
        // views, for instance) still gets patched. Deliberately observes
        // ONLY childList/subtree (new nodes) and never `attributes` -
        // our own setAttribute() calls above are themselves attribute
        // mutations, so observing attribute changes here would
        // re-trigger this same callback forever. Watching for new nodes
        // only avoids that self-triggering loop by construction, not by
        // a runtime guard.
        var debounceTimer = null;
        var observer = new MutationObserver(function () {
            if (debounceTimer) {
                clearTimeout(debounceTimer);
            }
            debounceTimer = setTimeout(applyPatches, 150);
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
    }
}
