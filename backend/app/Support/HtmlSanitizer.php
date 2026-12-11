<?php

namespace App\Support;

/**
 * Allowlist HTML sanitiser for journal rich-text content.
 *
 * Content is rendered with dangerouslySetInnerHTML in the SPA (including
 * the admin moderation preview), so anything stored must be inert:
 * only known formatting tags/attributes survive, event handlers and
 * javascript:/data: URLs are stripped, and active elements
 * (script/style/iframe/svg/...) are removed with their contents.
 *
 * Dependency-free (DOMDocument). If richer markup is ever needed,
 * prefer a maintained package (e.g. ezyang/htmlpurifier) over widening
 * this allowlist by hand.
 */
class HtmlSanitizer
{
    /** Tags kept as-is (attributes filtered separately). */
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'a',
        'ul', 'ol', 'li', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'span', 'div', 'input', 'hr', 'pre', 'code', 'img',
    ];

    /** Tags removed together with their contents. */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'button',
        'textarea', 'select', 'option', 'svg', 'math', 'link', 'meta',
        'title', 'head', 'noscript', 'template', 'video', 'audio', 'source',
    ];

    /** Allowed attributes per tag ('*' applies to every allowed tag). */
    private const ALLOWED_ATTRIBUTES = [
        '*' => ['style'],
        'a' => ['href', 'title'],
        'img' => ['src', 'alt'],
        'input' => ['type', 'checked', 'disabled'],
    ];

    /** CSS properties allowed inside style="" (checklist/highlight markup). */
    private const ALLOWED_STYLE_PROPERTIES = [
        'display', 'align-items', 'gap', 'margin', 'margin-top', 'margin-bottom',
        'margin-left', 'margin-right', 'width', 'height', 'accent-color',
        'cursor', 'background-color', 'color', 'font-weight', 'font-style',
        'text-align', 'text-decoration',
    ];

    public static function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        // Wrap in a container so fragments parse predictably; the XML
        // prolog keeps libxml from mangling UTF-8.
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="__sanitizer_root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__sanitizer_root');
        if (! $root) {
            return '';
        }

        self::cleanNode($root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    private static function cleanNode(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes ?? []) as $child) {
            if ($child instanceof \DOMComment) {
                $node->removeChild($child);
                continue;
            }

            if (! $child instanceof \DOMElement) {
                // Keep text only. Processing instructions / CDATA /
                // doctype nodes are dropped so stored content stays
                // allowlist-only for any future sink.
                if (! $child instanceof \DOMText) {
                    $node->removeChild($child);
                }
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);
                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                // Unwrap: keep the (cleaned) children, drop the tag itself.
                self::cleanNode($child);
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            self::cleanAttributes($child, $tag);
            self::cleanNode($child);
        }
    }

    private static function cleanAttributes(\DOMElement $element, string $tag): void
    {
        $allowed = array_merge(
            self::ALLOWED_ATTRIBUTES['*'],
            self::ALLOWED_ATTRIBUTES[$tag] ?? []
        );

        foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
            $name = strtolower($attribute->name);

            if (! in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->name);
                continue;
            }

            if ($name === 'href' || $name === 'src') {
                if (! self::isSafeUrl($attribute->value)) {
                    $element->removeAttribute($attribute->name);
                }
                continue;
            }

            if ($name === 'style') {
                $clean = self::cleanStyle($attribute->value);
                if ($clean === '') {
                    $element->removeAttribute('style');
                } else {
                    $element->setAttribute('style', $clean);
                }
                continue;
            }

        }

        if ($tag === 'input') {
            // Unconditional: an <input> with NO type defaults to a live
            // text field in browsers (credential-phishing markup in the
            // admin preview). Only inert checklist checkboxes survive.
            $element->setAttribute('type', 'checkbox');
            $element->setAttribute('disabled', 'disabled');
        }

        if ($tag === 'a' && $element->hasAttribute('href')) {
            $element->setAttribute('rel', 'noopener noreferrer nofollow');
        }
    }

    private static function isSafeUrl(string $url): bool
    {
        // Browsers ignore whitespace/control chars inside schemes
        // ("java\tscript:"), so strip them before checking.
        $normalised = strtolower(preg_replace('/[\x00-\x20\x7F]/', '', trim($url)));

        if ($normalised === '') {
            return false;
        }

        // Relative URLs and fragments are fine.
        if ($normalised[0] === '/' || $normalised[0] === '#') {
            // ...except protocol-relative //host, which inherits the
            // page scheme and can point anywhere; require explicit http(s).
            return ! str_starts_with($normalised, '//');
        }

        return str_starts_with($normalised, 'http://')
            || str_starts_with($normalised, 'https://')
            || str_starts_with($normalised, 'mailto:');
    }

    private static function cleanStyle(string $style): string
    {
        $kept = [];
        foreach (explode(';', $style) as $declaration) {
            if (! str_contains($declaration, ':')) {
                continue;
            }
            [$property, $value] = array_map('trim', explode(':', $declaration, 2));
            $property = strtolower($property);
            $valueLower = strtolower($value);

            if (! in_array($property, self::ALLOWED_STYLE_PROPERTIES, true)) {
                continue;
            }
            if (str_contains($valueLower, 'url(')
                || str_contains($valueLower, 'expression')
                || str_contains($valueLower, 'javascript:')
                || str_contains($value, '<') || str_contains($value, '>')) {
                continue;
            }
            $kept[] = $property.':'.$value;
        }

        return implode(';', $kept);
    }
}
