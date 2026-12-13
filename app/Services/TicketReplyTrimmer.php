<?php

namespace App\Services;

use App\Services\Mail\RawMessageParser;

/**
 * The part of an emailed ticket reply the sender actually wrote (#627).
 *
 * A mail program puts the earlier conversation under the new text. Stored as
 * it arrives, every message in the thread repeats the ones before it. This
 * cuts the reply where the quote starts:
 *
 * 1. at the "reply above this line" marker the ticket emails carry, which
 *    does not depend on the mail program or its language;
 * 2. failing that, at the usual starts of a quote: the quote containers of an
 *    HTML mail (read before the tags are removed), the "Original Message"
 *    separator, the From / Sent block Outlook writes, and a block of lines
 *    starting with ">" that runs to the end, with the "On ... wrote:" line
 *    above it.
 *
 * Signatures and footers are not a quote and stay. A cut that would leave
 * nothing (a reply written under or inside the quote) is not made. The caller
 * keeps the full text, so nothing is lost when a cut is wrong.
 */
class TicketReplyTrimmer
{
    /** Where the quote of an HTML mail starts, by mail program. */
    private const HTML_QUOTE_STARTS = [
        '#<blockquote\b#i',
        '#<div[^>]+class\s*=\s*["\'][^"\']*\b(?:gmail_quote|gmail_extra|yahoo_quoted|moz-cite-prefix)\b#i',
        '#<div[^>]+id\s*=\s*["\'](?:divRplyFwdMsg|appendonsend|mail-editor-reference-message-container)["\']#i',
        '#<hr[^>]+id\s*=\s*["\']stopSpelling["\']#i',
    ];

    private const ORIGINAL_MESSAGE = '/^\s*-{2,}\s*(?:Original Message|Forwarded message|Ursprüngliche Nachricht|Orijinal (?:Mesaj|İleti)|Wiadomość oryginalna|Message d\'origine|Mensaje original|Messaggio originale|原始邮件)\s*-{2,}\s*$/iu';

    private const HEADER_FROM = '/^\s*\*?(?:From|Von|Kimden|Od|De|Da|发件人)\*?\s*[:：]/iu';

    private const HEADER_SENT = '/^\s*\*?(?:Sent|Date|Gesendet|Datum|Gönderildi|Gönderme Tarihi|Tarih|Wysłano|Data|Envoyé|Enviado|Fecha|Inviato|发送时间|日期)\*?\s*[:：]/iu';

    public function __construct(private RawMessageParser $parser) {}

    /**
     * @param  string  $text  the reply as plain text
     * @param  string  $html  the HTML part the text was read from, when the mail had no plain part
     */
    public function trim(string $text, string $html = ''): string
    {
        $full = trim($text);

        if ($html !== '' && ($cut = $this->cutHtml($html)) !== null) {
            $text = $cut;
        }

        $lines = preg_split('/\R/u', trim($text)) ?: [];
        $lines = $this->cutAtMarker($lines);
        $lines = $this->cutAtQuote($lines);
        $lines = $this->dropAttribution($lines);

        $kept = trim(implode("\n", $lines));

        return $kept !== '' ? $kept : $full;
    }

    /** The HTML before its quote container, as text; null when it has none. */
    private function cutHtml(string $html): ?string
    {
        $at = null;
        foreach (self::HTML_QUOTE_STARTS as $pattern) {
            if (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE) && ($at === null || $m[0][1] < $at)) {
                $at = $m[0][1];
            }
        }

        return $at === null ? null : $this->parser->htmlToText(substr($html, 0, $at));
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function cutAtMarker(array $lines): array
    {
        $markers = $this->markers();

        foreach ($lines as $i => $line) {
            $plain = mb_strtolower($line);
            foreach ($markers as $marker) {
                if (str_contains($plain, $marker)) {
                    return array_slice($lines, 0, $i);
                }
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function cutAtQuote(array $lines): array
    {
        $count = count($lines);

        foreach ($lines as $i => $line) {
            if (preg_match(self::ORIGINAL_MESSAGE, $line)) {
                return array_slice($lines, 0, $i);
            }

            // Outlook: From: ... with Sent: within the next lines.
            if (preg_match(self::HEADER_FROM, $line)) {
                for ($j = $i + 1; $j < min($count, $i + 5); $j++) {
                    if (preg_match(self::HEADER_SENT, $lines[$j])) {
                        return array_slice($lines, 0, $i);
                    }
                }
            }
        }

        // A block of ">" lines that runs to the end of the mail.
        $start = $count;
        $quoted = false;
        for ($i = $count - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }
            if (! str_starts_with($line, '>')) {
                break;
            }
            $start = $i;
            $quoted = true;
        }

        return $quoted ? array_slice($lines, 0, $start) : $lines;
    }

    /**
     * The line a mail program writes above the quote ("On 12 Dec 2026 at
     * 10:04, Support <help@example.com> wrote:"), in whatever language: the
     * last line, ending in a colon and carrying a date, a time or an address,
     * and the line above it when the date stayed there. Rules and blank lines
     * left at the end go with it.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function dropAttribution(array $lines): array
    {
        $lines = $this->dropTrailingRules($lines);
        $dated = '/\d{4}|\d{1,2}[:.]\d{2}/';

        $last = $lines === [] ? '' : trim((string) end($lines));
        if (! preg_match('/[:：]$/u', $last) || ! preg_match('/\d{4}|\d{1,2}[:.]\d{2}|@/', $last) || mb_strlen($last) > 300) {
            return $lines;
        }
        array_pop($lines);

        // Wrapped over two lines: the date stayed on the line above.
        $above = $lines === [] ? '' : trim((string) end($lines));
        if (! preg_match($dated, $last) && $above !== '' && preg_match($dated, $above) && ! preg_match('/[.!?]$/u', $above)) {
            array_pop($lines);
        }

        return $this->dropTrailingRules($lines);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function dropTrailingRules(array $lines): array
    {
        while ($lines !== [] && preg_match('/^[\s>_\-=*]*$/u', (string) end($lines))) {
            array_pop($lines);
        }

        return array_values($lines);
    }

    /**
     * The marker in every shipped language: the reply may come back in any of
     * them, whatever the language of this request.
     *
     * @return list<string>
     */
    private function markers(): array
    {
        static $markers = null;

        if ($markers === null) {
            $markers = [];
            foreach (glob(lang_path('*'), GLOB_ONLYDIR) ?: [] as $dir) {
                $line = trans('email.ticket_reply.reply_above', [], basename($dir));
                if (is_string($line) && $line !== 'email.ticket_reply.reply_above') {
                    $markers[] = mb_strtolower(trim($line));
                }
            }
            $markers = array_values(array_unique(array_filter($markers)));
        }

        return $markers;
    }
}
