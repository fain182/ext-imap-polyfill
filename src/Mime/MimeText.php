<?php

namespace ImapPolyfill\Mime;

use ImapPolyfill\Support\Diagnostics;
use ImapPolyfill\Support\ErrorStack;

final class MimeText
{
    /** utf8_csvalid's names, in its order, which is the order its refusal lists them in. */
    public const KNOWN_CHARSETS = [
        'US-ASCII', 'UTF-8', 'UTF-7', 'ISO-8859-1', 'ISO-8859-2', 'ISO-8859-3', 'ISO-8859-4', 'ISO-8859-5',
        'ISO-8859-6', 'ISO-8859-7', 'ISO-8859-8', 'ISO-8859-9', 'ISO-8859-10', 'ISO-8859-11', 'ISO-8859-13',
        'ISO-8859-14', 'ISO-8859-15', 'ISO-8859-16', 'KOI8-R', 'KOI8-U', 'KOI8-RU', 'TIS-620', 'VISCII', 'GBK',
        'GB2312', 'CN-GB', 'ISO-2022-CN', 'CN-GB-12345', 'BIG5', 'CN-BIG5', 'BIG-5', 'ISO-2022-JP', 'EUC-JP',
        'SHIFT_JIS', 'SHIFT-JIS', 'ISO-2022-JP-1', 'ISO-2022-JP-2', 'ISO-2022-KR', 'EUC-KR', 'KSC5601',
        'KSC_5601', 'KS_C_5601-1987', 'KS_C_5601-1989', 'KS_C_5601-1992', 'KS_C_5601-1997', 'WINDOWS-874',
        'CP874', 'WINDOWS-936', 'CP936', 'WINDOWS-949', 'CP949', 'X-WINDOWS-949', 'WINDOWS-1250', 'CP1250',
        'WINDOWS-1251', 'CP1251', 'WINDOWS-1252', 'CP1252', 'WINDOWS-1253', 'CP1253', 'WINDOWS-1254', 'CP1254',
        'WINDOWS-1255', 'CP1255', 'WINDOWS-1256', 'CP1256', 'WINDOWS-1257', 'CP1257', 'WINDOWS-1258', 'CP1258',
        'IBM367', 'IBM437', 'IBM737', 'IBM775', 'IBM850', 'IBM852', 'IBM855', 'IBM857', 'IBM860', 'IBM861',
        'IBM862', 'IBM863', 'IBM864', 'IBM865', 'IBM866', 'IBM869', 'IBM874', 'ANSI_X3.4-1968',
        'UNICODE-1-1-UTF-7', 'UCS-2', 'UCS-4', 'UTF-16',
    ];

    /**
     * The charset a c-client name is really converted from, as mbstring
     * calls it and as iconv does (null where iconv has no such set, and the
     * name itself is the best it can do).
     *
     * Mail labelled GB2312 is GBK, EUC-KR is Windows-949, and the Japanese
     * labels carry the NEC and Microsoft rows; c-client's tables cover
     * those, where the strict set of the same name drops the character.
     * The Korean names are here for a second reason: iconv has never heard
     * of "KS_C_5601-1987", which is what Outlook writes.
     *
     * UTF-16 is big-endian to utf8_text_utf16(), which gives a byte order
     * mark no meaning; a converter asked for "UTF-16" would follow the mark,
     * or without one the order of the machine or of its own default.
     *
     * @var array<string, array{string, string|null}>
     */
    private const SUPERSETS = [
        'GB2312' => ['CP936', 'CP936'],
        'GBK' => ['CP936', 'CP936'],
        'CN-GB' => ['CP936', 'CP936'],
        'BIG5' => ['BIG-5', null],
        'CN-BIG5' => ['BIG-5', null],
        'BIG-5' => ['BIG-5', null],
        'EUC-KR' => ['UHC', 'CP949'],
        'KSC5601' => ['UHC', 'CP949'],
        'KSC_5601' => ['UHC', 'CP949'],
        'KS_C_5601-1987' => ['UHC', 'CP949'],
        'KS_C_5601-1989' => ['UHC', 'CP949'],
        'KS_C_5601-1992' => ['UHC', 'CP949'],
        'KS_C_5601-1997' => ['UHC', 'CP949'],
        'WINDOWS-949' => ['UHC', 'CP949'],
        'X-WINDOWS-949' => ['UHC', 'CP949'],
        'SHIFT_JIS' => ['SJIS-win', 'CP932'],
        'SHIFT-JIS' => ['SJIS-win', 'CP932'],
        'EUC-JP' => ['eucJP-win', 'EUC-JP-MS'],
        'ISO-2022-JP' => ['CP50220', null],
        'ISO-2022-JP-1' => ['CP50220', 'ISO-2022-JP'],
        'UTF-16' => ['UTF-16BE', 'UTF-16BE'],
    ];

    private const BASE64_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    /** The bytes rfc822_base64()'s table marks WSP — note that \v is not one. */
    private const BASE64_WHITESPACE = "\0\t\n\f\r ";

    /**
     * One character of a mime2_token(): printable, and none of the characters
     * RFC 822 gives a meaning to — which is why a charset written "UTF-=8"
     * makes the whole word ordinary text.
     */
    private const MIME2_TOKEN = '[^\x00-\x20\x7F-\xFF()<>@,;:\\\\"\/\[\].=?]';

    /**
     * quoted-printable, decoded the way c-client's rfc822_qprint() does:
     * a "=" that starts neither a hex pair nor a line break is reported,
     * and the text is handed back all the same, quoted from that "="
     * onwards.
     */
    public static function fromQuotedPrintable(string $string): string
    {
        $result = '';
        $length = strlen($string);
        $lastNonSpace = 0;
        $reported = false;

        for ($index = 0; $index < $length;) {
            $char = $string[$index++];

            if ($char === '=') {
                // A "=" with nothing behind it is the soft line break of a
                // string that was cut, and disappears with what it quoted.
                if ($index >= $length) {
                    break;
                }

                $quoted = $string[$index++];

                if ($quoted === "\r" || $quoted === "\n") {
                    if ($quoted === "\r" && ($string[$index] ?? '') === "\n") {
                        $index++;
                    }

                    // A soft break takes the spaces before it with it, which
                    // is what makes the ones after it worth keeping.
                    $lastNonSpace = strlen($result);

                    continue;
                }

                // The second digit is eaten whether or not it turns out to be
                // one — but only once the first has proved itself, which is
                // why "=Doe" reports from the "o" and "=ZZb" from the first
                // "Z".
                if (ctype_xdigit($quoted) && $index < $length && ctype_xdigit($second = $string[$index++])) {
                    $result .= chr((int) hexdec($quoted.$second));
                } else {
                    if (!$reported) {
                        // Once per string, however many faults it holds.
                        $reported = true;
                        ErrorStack::push('Invalid quoted-printable sequence: ='.substr($string, $index - 1, 80));
                    }

                    // Neither refused nor decoded: the "=" and what followed
                    // it stand as the text they evidently are, and the decode
                    // carries on from there.
                    $result .= '='.$quoted;
                }

                $lastNonSpace = strlen($result);

                continue;
            }

            if ($char === ' ') {
                // Stashed, but it does not count as text: a space before the
                // end of a line was put there by a mail system, not by anyone.
                $result .= $char;

                continue;
            }

            if ($char === "\r" || $char === "\n") {
                $result = substr($result, 0, $lastNonSpace);
            }

            $result .= $char;
            $lastNonSpace = strlen($result);
        }

        return $result;
    }

    /**
     * Decodes RFC 2047 encoded-words in a header value to UTF-8.
     *
     * Deliberately hand-rolled instead of using mb_decode_mimeheader(): that
     * function has been observed to return NFD (decomposed) bytes on some
     * platforms even for an already-UTF-8 payload that never needed any
     * charset conversion, silently altering byte-for-byte equality. Skipping
     * any conversion engine when the source charset is already UTF-8/ASCII
     * avoids that class of platform-dependent surprise entirely.
     *
     * @param bool $canonical c-client's U8T_CANONICAL, which decides which
     *     subjects thread together: the words that were encoded go through
     *     canonicalize(), and the text around them only loses its ASCII case
     */
    public static function decode(string $text, bool $canonical = false): string
    {
        $failed = false;

        $decoded = preg_replace_callback(
            // What utf8_mime2text() will look at, and it is narrower than
            // RFC 2047 on both sides. The word has to *be* a whitespace
            // delimited token — one that merely starts inside another is
            // ordinary text, and so is one with anything but whitespace
            // behind its "?=" — which is mime2_text()'s closing test and the
            // "skip to the next space" loop that follows a non-word.
            // Charset and encoding are mime2_token()s: printable, and none of
            // the characters RFC 822 gives a meaning to, "=" included. The
            // encoding is one character wide ("ee == e + 1").
            '/(?:^|(?<=\s))=\?(?P<charset>'.self::MIME2_TOKEN.'*)'
                .'\?(?P<encoding>'.self::MIME2_TOKEN.')'
                .'\?(?P<data>[^\x00-\x20\x7F-\xFF?]*[^?]?)\?=(?=\s|$)'
                // The whitespace before a *continuation* word is folding and
                // goes with it — blanks, or a line break with the blanks
                // that make it a folded line. What makes it a continuation
                // is c-client's sniff, which is one character deep and takes
                // MINENCWORD bytes to be there behind the "=?": "a =?" at
                // the end of a header keeps its space, because nothing that
                // short could have been a word. The folded form counts from
                // the last blank rather than from the "=", which is why it
                // asks for one byte less.
                .'(?:[ \t]*(?:\r\n?|\n)[ \t]+(?==\?[\s\S]{7})|[ \t]*(?==\?[\s\S]{8}))?'
                .($canonical ? '|[a-z]+' : '').'/',
            static function (array $matches) use (&$failed, $text, $canonical): string {
                if ($failed) {
                    return '';
                }

                // Text between the words, or what looks like a word and is
                // too short to be one, or too long to be read as one:
                // MINENCWORD and MAXENCWORD, measured as c-client measures
                // them — from the word's start to the end of the text, and
                // from its start to the "?" that closes it.
                $remaining = strlen($text) - $matches[0][1];
                $wordLength = strlen(rtrim($matches[0][0])) - 2;

                if (!isset($matches['charset']) || $remaining <= 9 || $wordLength >= 75) {
                    return $canonical ? strtoupper($matches[0][0]) : $matches[0][0];
                }

                // RFC 2231 lets a charset carry the language it was written
                // in — "UTF-8*en". c-client ties the name off at the "*"
                // before it looks for a converter, and so must this, or the
                // converter is asked for a charset nobody has.
                $charset = strstr($matches['charset'][0], '*', true) ?: $matches['charset'][0];
                $encoding = $matches['encoding'][0];

                if (strcasecmp($encoding, 'B') === 0) {
                    // The warning rfc822_base64() may raise quotes the buffer
                    // it was handed, which here is the whole header text.
                    $bytes = self::fromBase64($matches['data'][0], substr($text, $matches['data'][1]));
                } elseif (strcasecmp($encoding, 'Q') === 0) {
                    $bytes = self::fromMime2QuotedPrintable($matches['data'][0]);
                } else {
                    // mime2_decode() knows B and Q; every other encoding is a
                    // syntax error, handled like any other one below.
                    $bytes = false;
                }

                if ($bytes === false) {
                    $failed = true;

                    return '';
                }

                $utf8 = strcasecmp($charset, 'UTF-8') === 0 || strcasecmp($charset, 'US-ASCII') === 0
                    ? $bytes
                    : self::toUtf8From($charset, $bytes);

                if ($canonical) {
                    return self::canonicalize($utf8) ?? $utf8;
                }

                // imap_utf8() decomposes what it decoded for compatibility.
                // Only U+00A0 becoming a space is done here, as trim() treats
                // the two differently; the rest would hand the caller other
                // characters than the sender wrote.
                return str_replace("\u{A0}", ' ', $utf8);
            },
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );

        // A word that will not decode voids the whole call: utf8_mime2text()
        // answers with src as it stands, throwing away the words it had
        // already converted before reaching the broken one.
        return $failed || $decoded === null ? $text : $decoded;
    }

    /**
     * The form c-client compares text in: title case, then decomposed for
     * compatibility, so that "Ｈｅｌｌｏ" is "HELLO" and "é" is "E" and an accent.
     *
     * The order is part of the answer: a character whose case shows only once
     * it is decomposed keeps it, and mathematical bold "𝐡" is "h", not "H".
     * The case mapping is one character to one, as "ß" is not "SS" to
     * c-client; mbstring's polyfill has no such mapping. Hangul syllables and
     * the enclosed letters above U+1F100 are not in c-client's table.
     *
     * Each character is decomposed on its own, as c-client does. Given a run
     * of combining marks, Normalizer would also sort them, in a time that
     * grows with the square of the run, and mail is untrusted.
     *
     * @return string|null null for bytes that are not UTF-8
     */
    public static function canonicalize(string $utf8): ?string
    {
        if (!mb_check_encoding($utf8, 'UTF-8')) {
            return null;
        }

        $upper = mb_convert_case($utf8, \defined('MB_CASE_UPPER_SIMPLE') ? \MB_CASE_UPPER_SIMPLE : \MB_CASE_UPPER, 'UTF-8');

        $decomposed = [];

        return preg_replace_callback(
            '/[^\x00-\x7F\x{AC00}-\x{D7A3}\x{1F100}-\x{1F2FF}]/u',
            static function (array $matches) use (&$decomposed): string {
                return $decomposed[$matches[0]] ??= (string) \Normalizer::normalize($matches[0], \Normalizer::FORM_KD);
            },
            $upper,
        ) ?? throw new \LogicException('Valid UTF-8 did not match: '.preg_last_error_msg());
    }

    /**
     * The charset conversion utf8_text() does, and its answer to a charset
     * it does not know: c-client looks the name up in its own table and,
     * finding nothing there, hands the bytes back as they are. The table is
     * narrower than iconv's: "ISO8859-1" and "latin1" are not in it, and
     * text labelled that way comes back undecoded.
     *
     * For a name in the table that iconv does not have, iconv reports "no
     * such charset" as a warning, one the real extension never raises.
     */
    public static function toUtf8From(string $charset, string $bytes): string
    {
        if (!in_array(strtoupper($charset), self::KNOWN_CHARSETS, true)) {
            return $bytes;
        }

        [$multibyte, $iconv] = self::SUPERSETS[strtoupper($charset)] ?? [null, $charset];

        // mbstring where the extension is there: its tables are its own, so
        // the answer does not depend on which libc iconv was built on, and
        // a character cut off at the end of a word becomes U+FFFD, as in
        // utf8_text_dbyte(), where iconv gives up on the whole word.
        if ($multibyte !== null && extension_loaded('mbstring')) {
            $substitute = mb_substitute_character();
            mb_substitute_character(0xFFFD);

            try {
                return mb_convert_encoding($bytes, 'UTF-8', $multibyte);
            } finally {
                mb_substitute_character($substitute);
            }
        }

        $converted = Diagnostics::discard(static fn () => iconv($iconv ?? $charset, 'UTF-8//IGNORE', $bytes));

        return $converted !== false ? $converted : $bytes;
    }

    /**
     * Structured counterpart to decode(): splits the header value into an
     * ordered list of {charset, text} segments instead of concatenating
     * them, matching imap_mime_header_decode(). Unlike decode(), consecutive
     * encoded-words are NOT joined into one — each stays a separate segment.
     *
     * @return \stdClass[]|false
     */
    public static function decodeSegments(string $text): array|false
    {
        $segments = [];
        $offset = 0;
        $length = strlen($text);

        // php_imap.c scans for the three separators in turn rather than
        // matching a shape, and where it looks for each of them is what
        // decides the parts. The encoding is whatever single byte follows
        // the second "?", and the text begins three past it whether or not
        // anything else stood in between — so "=?UTF-8?\B?Y?=" is a word
        // encoded with "\", whose text is "?Y".
        while ($offset < $length) {
            $start = strpos($text, '=?', $offset);

            if ($start !== false) {
                if ($start !== $offset) {
                    $segments[] = self::segment('default', substr($text, $offset, $start - $offset));
                }

                $encodingAt = strpos($text, '?', $start + 2);
                $endAt = $encodingAt !== false && $encodingAt + 3 <= $length
                    ? strpos($text, '?=', $encodingAt + 3)
                    : false;

                if ($endAt !== false) {
                    $bytes = self::decodeWord(
                        $encoding = $text[$encodingAt + 1] ?? '',
                        $data = substr($text, $encodingAt + 3, $endAt - ($encodingAt + 3)),
                    );

                    if ($bytes === false) {
                        return false;
                    }

                    $segments[] = self::segment(
                        substr($text, $start + 2, $encodingAt - ($start + 2)),
                        $bytes,
                    );

                    $offset = $endAt + 2;

                    // Whitespace between two encoded words is folding, not
                    // content (RFC 2047 6.2), and belongs to neither — but
                    // only between two of them: the spaces bordering
                    // ordinary text survive.
                    $skipped = strspn($text, " \t\r\n", $offset);

                    if (substr($text, $offset + $skipped, 2) === '=?') {
                        $offset += $skipped;
                    }

                    continue;
                }
            } else {
                // Nothing encoded is left; the rest is text, from here.
                $start = $offset;
            }

            // Either no separator at all or one of the three missing, which
            // leaves the remainder undecodable: it comes back as it stands.
            $segments[] = self::segment('default', substr($text, $start));
            $offset = $length;
        }

        // Empty in, empty out: the scan runs while there is text to read, so
        // no text is no parts — not one part holding nothing.
        return $segments;
    }

    /**
     * @return string|false
     */
    private static function decodeWord(string $encoding, string $data)
    {
        if (strcasecmp($encoding, 'B') === 0) {
            // php_imap.c hands rfc822_base64() the word's data alone, so that
            // is what a warning from it quotes; NIL from it fails the call.
            return self::fromBase64($data);
        }

        if (strcasecmp($encoding, 'Q') === 0) {
            // rfc822_qprint(), not the stricter reader inside an encoded word
            // that decode() uses: a "=" with no hex pair behind it is
            // reported and read past, not refused. The underscores become
            // spaces first, in php_imap.c and so in what the report quotes.
            return self::fromQuotedPrintable(str_replace('_', ' ', $data));
        }

        // Any other encoding leaves the data untouched, and still produces a
        // part carrying the charset it was labelled with.
        return $data;
    }

    /**
     *      * c-client's rfc822_base64(): the alphabet, plus the whitespace it skips,
     * and nothing else — any other byte refuses the whole string. A "=" is
     * padding only at the end of a quantum: one is enough in the fourth
     * position, in the third it has to be followed immediately by a second,
     * and anywhere else it is that same syntax error. A quantum left
     * incomplete with no padding at all is fine, and its spare bits are
     * dropped. Data *after* complete padding is not an error either: what was
     * read is kept and a warning goes on the stack.
     *
     * @param string|null $context the buffer the warning quotes from, whose
     *                             offsets are $data's — the whole header for
     *                             imap_utf8(), the word's data on its own for
     *                             imap_mime_header_decode()
     */
    public static function fromBase64(string $data, ?string $context = null): string|false
    {
        $context ??= $data;
        $bytes = '';
        $quantum = 0;
        $position = 0;
        $length = strlen($data);

        for ($index = 0; $index < $length; $index++) {
            $char = $data[$index];

            if (strpos(self::BASE64_WHITESPACE, $char) !== false) {
                continue;
            }

            if ($char === '=') {
                if ($position === 2 && ($data[$index + 1] ?? '') === '=') {
                    $position = 3;

                    continue;
                }

                if ($position !== 3) {
                    return false;
                }

                self::warnOnDataAfterPadding($data, $index + 1, $context);

                return $bytes;
            }

            $value = strpos(self::BASE64_ALPHABET, $char);

            if ($value === false) {
                return false;
            }

            switch ($position) {
                case 0:
                    $quantum = ($value << 2) & 0xFF;
                    break;
                case 1:
                    $bytes .= chr($quantum | ($value >> 4));
                    $quantum = ($value << 4) & 0xFF;
                    break;
                case 2:
                    $bytes .= chr($quantum | ($value >> 2));
                    $quantum = ($value << 6) & 0xFF;
                    break;
                default:
                    $bytes .= chr($quantum | $value);
                    break;
            }

            $position = $position === 3 ? 0 : $position + 1;
        }

        return $bytes;
    }

    private static function warnOnDataAfterPadding(string $data, int $offset, string $context): void
    {
        for ($index = $offset, $length = strlen($data); $index < $length; $index++) {
            $char = $data[$index];

            if ($char === '=' || strpos(self::BASE64_WHITESPACE, $char) !== false) {
                continue;
            }

            if (strpos(self::BASE64_ALPHABET, $char) === false) {
                continue;
            }

            $message = 'Possible data truncation in rfc822_base64(): '.substr($context, $index, 80);
            $break = strcspn($message, "\r\n");

            ErrorStack::push(substr($message, 0, $break));

            return;
        }
    }

    /**
     * The quoted-printable mime2_decode() reads inside an encoded word, which
     * is not rfc822_qprint(): there is no soft line break here, "_" is a
     * space, and a "=" without two hex digits behind it is a syntax error
     * that refuses the word rather than something to report and read past.
     */
    private static function fromMime2QuotedPrintable(string $data): string|false
    {
        $bytes = '';
        $length = strlen($data);

        for ($index = 0; $index < $length; $index++) {
            $char = $data[$index];

            if ($char === '_') {
                $bytes .= ' ';

                continue;
            }

            if ($char !== '=') {
                $bytes .= $char;

                continue;
            }

            $pair = substr($data, $index + 1, 2);

            if (strlen($pair) !== 2 || ctype_xdigit($pair) === false) {
                return false;
            }

            $bytes .= chr((int) hexdec($pair));
            $index += 2;
        }

        return $bytes;
    }

    private static function segment(string $charset, string $text): \stdClass
    {
        $segment = new \stdClass();
        $segment->charset = $charset;
        // php_imap.c fills the property from a C string, so there a NUL ends
        // it. Not matched: that empties every word in UTF-16.
        $segment->text = $text;

        return $segment;
    }
}
