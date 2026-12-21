<?php
/*
 * Shared rich-text (SDLtextEditor) cleaning, for any API that stores editor HTML
 * (Outdoor Duty remarks, Broadcast Messages). No start-up of its own: only DOMDocument.
 * (Moved here from gatepass/gp_head.php; the gp* names are kept for the existing callers.)
 */

/*
 * Rich-text (SDLtextEditor) HTML cleaned for storing and mailing: simple formatting tags,
 * plus the formatting part of inline styles (bold, italic, underline, colour, size,
 * alignment) and <font size/color/face>. Everything else is removed: scripts, links,
 * event handlers, classes, url() / expression() styles.
 * Same rules as src/shared/utils/safeHtml.js (display side).
 */
const GP_HTML_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'p', 'div', 'span', 'br', 'ul', 'ol', 'li',
    'h1', 'h2', 'h3', 'pre', 'code', 'blockquote', 'font', 'sub', 'sup'];
const GP_STYLE_PROPS = ['font-weight', 'font-style', 'text-decoration', 'text-decoration-line', 'text-align',
    'color', 'background-color', 'font-size'];

function gpCleanStyle(string $style): string
{
    $keep = [];
    foreach (explode(';', $style) as $decl) {
        if (strpos($decl, ':') === false) continue;
        [$prop, $val] = array_map('trim', explode(':', $decl, 2));
        $prop = strtolower($prop);
        if (!in_array($prop, GP_STYLE_PROPS, true)) continue;
        // plain values only: words, numbers, units, #hex, rgb()/rgba()
        if (!preg_match('/^(#[0-9a-f]{3,8}|rgba?\([0-9.,\s%]+\)|[a-z0-9.\s%-]+)$/i', $val)) continue;
        $keep[] = $prop . ': ' . $val;
    }
    return implode('; ', $keep);
}

function gpCleanNode(DOMNode $node): void
{
    for ($child = $node->firstChild; $child !== null; $child = $next) {
        $next = $child->nextSibling;
        if ($child instanceof DOMComment) {
            $node->removeChild($child);
            continue;
        }
        if (!($child instanceof DOMElement)) continue;

        $tag = strtolower($child->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript'], true)) {
            $node->removeChild($child);
            continue;
        }
        gpCleanNode($child);

        if (!in_array($tag, GP_HTML_TAGS, true)) {
            while ($child->firstChild) {           // keep the text, drop the tag
                $node->insertBefore($child->firstChild, $child);
            }
            $node->removeChild($child);
            continue;
        }

        $style = gpCleanStyle((string)$child->getAttribute('style'));
        $font = [];
        if ($tag === 'font') {
            foreach (['size' => '/^[1-7]$/', 'color' => '/^(#[0-9a-f]{3,8}|[a-z]+)$/i', 'face' => '/^[a-z0-9 ,\'"-]+$/i'] as $a => $re) {
                $v = trim((string)$child->getAttribute($a));
                if ($v !== '' && preg_match($re, $v)) $font[$a] = $v;
            }
        }
        while ($child->attributes->length) {
            $child->removeAttribute($child->attributes->item(0)->name);
        }
        if ($style !== '') $child->setAttribute('style', $style);
        foreach ($font as $a => $v) $child->setAttribute($a, $v);
    }
}

function gpCleanHtml(string $html): string
{
    if (trim($html) === '') return '';
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="gp-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('gp-root');
    if (!$root) return '';
    gpCleanNode($root);
    $out = '';
    foreach ($root->childNodes as $n) {
        $out .= $doc->saveHTML($n);
    }
    $out = trim($out);
    return gpHtmlText($out) === '' ? '' : $out;   // formatting with no text = empty
}

/* The visible text of stored rich-text HTML. */
function gpHtmlText(string $html): string
{
    $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/li)\b[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(str_replace("\xC2\xA0", ' ', $text));
}
