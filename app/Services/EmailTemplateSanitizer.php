<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

class EmailTemplateSanitizer
{
    /** @var array<int, string> */
    private const ALLOWED_TAGS = ['p', 'br', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'a'];

    /** @var array<int, string> */
    private const DROP_SUBTREE_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math',
        'form', 'input', 'button', 'textarea', 'select', 'option',
        'link', 'meta', 'base', 'head', 'title', 'noscript', 'template',
    ];

    /**
     * Sanitize admin-authored email HTML using an explicit DOM allowlist.
     * Supports plain-text paragraphs cleanly when no block-level HTML tags are present.
     */
    public function sanitizeHtml(string $input): string
    {
        $normalized = trim(str_replace(["\r\n", "\r"], "\n", $input));
        if ($normalized === '') {
            return '';
        }

        // Convert plain text with blank-line paragraphs when no block HTML tags are supplied.
        if (! preg_match('/<(p|h2|h3|ul|ol|li|br)\b/i', $normalized)) {
            $paragraphs = array_values(array_filter(
                array_map('trim', preg_split("/\n{2,}/", $normalized) ?: []),
                fn (string $part) => $part !== ''
            ));
            $normalized = implode("\n", array_map(
                fn (string $p) => '<p>'.str_replace("\n", '<br>', $p).'</p>',
                $paragraphs
            ));
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $prevErrors = libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="UTF-8"><div id="km-sanitize-root">'.$normalized.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        $root = $dom->getElementById('km-sanitize-root');
        if (! $root) {
            return '';
        }

        $this->cleanChildren($root, $dom);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        $output = trim($output);
        $plain = html_entity_decode(strip_tags($output), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(str_replace("\xc2\xa0", ' ', $plain));
        if ($plain === '') {
            return '';
        }

        return $output;
    }

    /**
     * Allow only safe absolute http(s)/mailto links or relative site paths (no // or javascript:).
     */
    public function sanitizeUrl(?string $url, bool $allowRelative = true): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }

        if ($allowRelative && str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            if (preg_match('/[\x00-\x20]/', $url)) {
                return null;
            }

            return $url;
        }

        if (preg_match('/^(https?:|mailto:)/i', $url)) {
            if (preg_match('/^mailto:/i', $url)) {
                $addr = substr($url, 7);

                return filter_var($addr, FILTER_VALIDATE_EMAIL) ? 'mailto:'.$addr : null;
            }

            return filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
        }

        return null;
    }

    public function toPlainText(string $html): string
    {
        $text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/(p|h2|h3|ul|ol)>/i', "\n\n", $text) ?? $text;
        $text = preg_replace('/<li[^>]*>/i', '- ', $text) ?? $text;
        $text = preg_replace('/<\/li>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', '$2 ($1)', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function cleanChildren(DOMNode $parent, DOMDocument $dom): void
    {
        $children = iterator_to_array($parent->childNodes);

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $parent->removeChild($child);

                continue;
            }

            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            /** @var DOMElement $child */
            $tag = strtolower($child->nodeName);

            if (in_array($tag, self::DROP_SUBTREE_TAGS, true)) {
                $parent->removeChild($child);

                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                $this->cleanChildren($child, $dom);
                while ($child->firstChild) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);

                continue;
            }

            // Strip every attribute except safe href on <a>.
            $href = null;
            if ($tag === 'a' && $child->hasAttribute('href')) {
                $href = $this->sanitizeUrl($child->getAttribute('href'), false);
            }

            while ($child->attributes->length > 0) {
                $child->removeAttributeNode($child->attributes->item(0));
            }

            if ($tag === 'a' && $href !== null) {
                $child->setAttribute('href', $href);
                $child->setAttribute('target', '_blank');
                $child->setAttribute('rel', 'noopener noreferrer');
            }

            $this->cleanChildren($child, $dom);
        }
    }
}
