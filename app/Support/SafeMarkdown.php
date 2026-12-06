<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Markdown written by staff and read by customers, turned into HTML that is
 * safe to print unescaped.
 *
 * Str::markdown() on its own does NOT make raw HTML safe: measured, the
 * GitHub-flavoured default escapes a bare <script> but passes
 * `<img src=x onerror=alert(1)>` straight through and turns
 * `[x](javascript:alert(1))` into a live javascript: link. html_input=escape
 * makes every tag text, so only what Markdown itself produces reaches the page,
 * and allow_unsafe_links=false drops javascript:, vbscript:, file: and data:
 * links. The stored text stays as typed; this runs when it is shown.
 */
final class SafeMarkdown
{
    /**
     * @param  bool  $keepLineBreaks  A single line break becomes <br>, so text
     *                                written before Markdown keeps its lines.
     */
    public static function toHtml(?string $markdown, bool $keepLineBreaks = false): string
    {
        $options = [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ];

        if ($keepLineBreaks) {
            $options['renderer'] = ['soft_break' => "<br>\n"];
        }

        return Str::markdown((string) $markdown, $options);
    }

    /** The same text without markup, for excerpts, feeds and meta tags. */
    public static function toText(?string $markdown): string
    {
        $text = html_entity_decode(strip_tags(self::toHtml($markdown)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
