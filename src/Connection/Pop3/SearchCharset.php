<?php

namespace ImapPolyfill\Connection\Pop3;

use ImapPolyfill\Mime\MimeText;

/**
 * The charset a local search reads its terms in. POP3 has no SEARCH, so
 * what a server would check, c-client checks itself (mail_search_default):
 * the name must be in its utf8_csvalid table, and the terms are converted
 * from it to UTF-8 before anything is compared (utf8_searchpgm).
 */
final class SearchCharset
{
    private const KNOWN = MimeText::KNOWN_CHARSETS;

    /** The names utf8_text_cs() reads as CT_ASCII or CT_UTF8, which it does not convert. */
    private const IDENTITY = ['US-ASCII', 'UTF-8', 'IBM367', 'ANSI_X3.4-1968'];

    private function __construct(private readonly string $name)
    {
    }

    /**
     * utf8_charset()'s lookup, case-insensitive: an empty name is a name,
     * and not one in the table. The refusal is utf8_badcharset()'s.
     *
     * @throws \RuntimeException naming every charset the table holds
     */
    public static function named(string $name): self
    {
        if (strlen($name) < 128) {
            foreach (self::KNOWN as $known) {
                if (strcasecmp($known, $name) === 0) {
                    return new self($name);
                }
            }
        }

        throw new \RuntimeException('[BADCHARSET ('.implode(' ', self::KNOWN).')] Unknown charset: '.$name);
    }

    public function toUtf8(string $term): string
    {
        return self::convert($this->name, $term);
    }

    /**
     * mail_search_string() on a body part: utf8_text() from the charset its
     * CHARSET parameter names. A name outside the table, or none, leaves
     * the bytes as they are, which is where its retry with no charset ends
     * up for any text that is not ISO-2022.
     */
    public static function textToUtf8(?string $charset, string $text): string
    {
        foreach (self::KNOWN as $known) {
            if ($charset !== null && strcasecmp($known, $charset) === 0) {
                return self::convert($known, $text);
            }
        }

        return $text;
    }

    /**
     * utf8_text_cs(): US-ASCII and UTF-8 are taken as they are, 8-bit bytes
     * included, where iconv would drop what is not ASCII.
     */
    private static function convert(string $name, string $bytes): string
    {
        return in_array(strtoupper($name), self::IDENTITY, true) ? $bytes : MimeText::toUtf8From($name, $bytes);
    }
}
