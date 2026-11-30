<?php

namespace App\Channels\Email;

use DOMDocument;
use DOMNode;
use DOMXPath;

/**
 * Turns a received email into short plain text for the assistant: no scripts, styles,
 * tracking images or hidden parts; quoted earlier replies removed when clear; the
 * original sender read from a manually forwarded email.
 */
class EmailText
{
    private const BLOCKS = ['p', 'div', 'br', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'blockquote', 'section', 'article', 'header', 'footer'];

    public static function fromHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $remove = '//script|//style|//head|//noscript|//template|//img|//svg|//*[@hidden]|//*[contains(translate(@style," ",""),"display:none")]'
            .'|//*[contains(translate(@style," ",""),"visibility:hidden")]|//*[contains(translate(@style," ",""),"font-size:0")]';
        foreach (iterator_to_array($xpath->query($remove) ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $text = self::walk($document->documentElement ?? $document);

        return self::tidy(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function walk(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return preg_replace('/\s+/u', ' ', $node->textContent) ?? '';
        }
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::walk($child);
        }
        $name = strtolower($node->nodeName);
        if ($name === 'br') {
            return "\n";
        }
        if ($name === 'a' && $node instanceof \DOMElement) {
            return $out; // link text only; tracking URLs are not useful to the assistant
        }

        return in_array($name, self::BLOCKS, true) ? "\n".$out."\n" : $out;
    }

    public static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        $text = preg_replace('/\n[ \t]+/', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /** Removes earlier messages quoted below a reply ("On ... wrote:", "El ... escribió:", "> " lines), only when text remains. */
    public static function withoutQuotedReplies(string $text): string
    {
        $patterns = ['/^\s*On .{3,200} wrote:\s*$/mi', '/^\s*El .{3,200} escribió:\s*$/mi', '/^-{2,}\s*Original Message\s*-{2,}\s*$/mi', '/^-{2,}\s*Mensaje original\s*-{2,}\s*$/mi'];
        $cut = strlen($text);
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $cut) {
                $cut = $m[0][1];
            }
        }
        $kept = substr($text, 0, $cut);
        $kept = preg_replace('/^>.*$\n?/m', '', $kept) ?? $kept;
        $kept = self::tidy($kept);

        return $kept !== '' ? $kept : self::tidy($text);
    }

    /**
     * A manually forwarded email ("---------- Forwarded message ---------" / "Mensaje reenviado"):
     * the original sender, subject, date and body.
     *
     * @return array{from: ?string, from_name: ?string, subject: ?string, date: ?string, body: string}|null
     */
    public static function forwardedBlock(string $text): ?array
    {
        if (! preg_match('/^-{3,}\s*(Forwarded message|Mensaje reenviado|Begin forwarded message:?)\s*-{0,}\s*$/mi', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $rest = substr($text, $m[0][1] + strlen($m[0][0]));
        $header = [];
        $lines = explode("\n", ltrim($rest, "\n"));
        $i = 0;
        for (; $i < count($lines) && $i < 12; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                if ($header !== []) {
                    break;
                }

                continue;
            }
            if (! preg_match('/^(From|De|Date|Fecha|Subject|Asunto|To|Para|Cc|Sent|Enviado)\s*:\s*(.*)$/iu', $line, $h)) {
                break;
            }
            $key = match (strtolower($h[1])) {
                'from', 'de' => 'from', 'date', 'fecha', 'sent', 'enviado' => 'date', 'subject', 'asunto' => 'subject', default => 'other',
            };
            $header[$key] ??= trim($h[2]);
        }
        if (! isset($header['from'])) {
            return null;
        }
        $name = preg_match('/^\s*"?([^"<]+?)"?\s*<[^>]+>/', $header['from'], $n) ? trim($n[1]) : null;

        return ['from' => InboundAddresses::bare($header['from']), 'from_name' => $name, 'subject' => $header['subject'] ?? null,
            'date' => $header['date'] ?? null, 'body' => self::tidy(implode("\n", array_slice($lines, $i)))];
    }

    /** @return array{text: string, truncated: bool, original_length: int} */
    public static function limit(string $text, int $max): array
    {
        $length = mb_strlen($text);

        return ['text' => $length > $max ? rtrim(mb_substr($text, 0, $max)) : $text, 'truncated' => $length > $max, 'original_length' => $length];
    }
}
