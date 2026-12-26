<?php

namespace ImapPolyfill\Connection\Pop3;

use ImapPolyfill\Address\AddressList;
use ImapPolyfill\Message\MailDate;
use ImapPolyfill\Message\SearchCriterion;
use ImapPolyfill\Message\SearchKey;
use ImapPolyfill\Message\SearchProgram;
use ImapPolyfill\Mime\MimeText;

/**
 * Client-side evaluator for a parsed search program — POP3 has no SEARCH
 * command, so c-client fetches every message and runs the program locally
 * (mail_search_msg in mail.c), and so does this.
 *
 * The vocabulary is closed before it gets here: SearchProgram has already
 * refused anything mail_criteria() would not build, so every key has an arm
 * and there is no default to fall through to.
 */
final class Pop3SearchEvaluator
{
    /** How many bytes of a text contains() holds in canonical form at a time. */
    private const CHUNK = 65536;

    /**
     * @param \Closure(): RawMessage $header the message's header, asked for
     *                                     only by the criteria that read it,
     *                                     as mail_search_msg() reads nothing
     *                                     for a flag; its body may be empty
     * @param string[]           $flags   the IMAP flag names set on this message
     * @param \Closure(bool): list<string> $bodyTexts MimeBody::searchableTexts()
     *                                               of the message, asked for
     *                                               only by BODY and TEXT, as
     *                                               c-client parses it only
     *                                               for those
     * @param SearchCharset|null $charset what the terms are written in; none
     *                                    named leaves them as they are
     * @param string $defaultHost the host of an address written without one
     */
    public static function matches(SearchProgram $program, \Closure $header, \Closure $bodyTexts, array $flags, ?SearchCharset $charset, string $defaultHost): bool
    {
        foreach ($program->criteria as $criterion) {
            if (!self::matchesCriterion($criterion, $header, $bodyTexts, $flags, $charset, $defaultHost)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What matches() is sure to read of a message with these flags, so the
     * backend can fetch it ahead for many messages at once. The criteria are
     * walked in matches()' own order: a flag criterion failing first decides
     * the message without reading anything, and the first criterion that
     * reads the message is the only read that is certain, as a later one is
     * reached only where it matched.
     *
     * @param string[] $flags
     */
    public static function reads(SearchProgram $program, array $flags): MessagePart
    {
        $unread = static fn () => throw new \LogicException('A flag criterion read the message');

        foreach ($program->criteria as $criterion) {
            $part = self::partReadFirstBy($criterion->key);

            if ($part !== MessagePart::None) {
                return $part;
            }

            if (!self::matchesCriterion($criterion, $unread, $unread, $flags, null, '')) {
                return MessagePart::None;
            }
        }

        return MessagePart::None;
    }

    /** TEXT reads the header first, and the body only where the header did not match. */
    private static function partReadFirstBy(SearchKey $key): MessagePart
    {
        return match ($key) {
            SearchKey::All, SearchKey::Answered, SearchKey::Unanswered,
            SearchKey::Deleted, SearchKey::Undeleted, SearchKey::Flagged,
            SearchKey::Unflagged, SearchKey::Seen, SearchKey::Unseen,
            SearchKey::Keyword, SearchKey::Unkeyword, SearchKey::Recent,
            SearchKey::New, SearchKey::Old => MessagePart::None,

            SearchKey::Bcc, SearchKey::Cc, SearchKey::From, SearchKey::Subject,
            SearchKey::To, SearchKey::Before, SearchKey::On,
            SearchKey::Since, SearchKey::Text => MessagePart::Header,

            SearchKey::Body => MessagePart::Whole,
        };
    }

    /**
     * @param \Closure(): RawMessage $header
     * @param \Closure(bool): list<string> $bodyTexts
     * @param string[] $flags
     */
    private static function matchesCriterion(SearchCriterion $criterion, \Closure $header, \Closure $bodyTexts, array $flags, ?SearchCharset $charset, string $defaultHost): bool
    {
        $argument = $criterion->argument ?? '';
        // utf8_searchpgm() converts the address, subject, body and text
        // terms. A keyword is a flag name and a date is a date, so those
        // are left as written.
        $term = $charset?->toUtf8($argument) ?? $argument;

        return match ($criterion->key) {
            SearchKey::All => true,

            SearchKey::Answered => in_array('\\Answered', $flags, true),
            SearchKey::Unanswered => !in_array('\\Answered', $flags, true),
            SearchKey::Deleted => in_array('\\Deleted', $flags, true),
            SearchKey::Undeleted => !in_array('\\Deleted', $flags, true),
            SearchKey::Flagged => in_array('\\Flagged', $flags, true),
            SearchKey::Unflagged => !in_array('\\Flagged', $flags, true),
            SearchKey::Seen => in_array('\\Seen', $flags, true),
            SearchKey::Unseen => !in_array('\\Seen', $flags, true),

            // No message has a keyword: Pop3Backend::store() takes none.
            SearchKey::Keyword => false,
            SearchKey::Unkeyword => true,

            // Every message a POP3 session finds is recent to it: the
            // protocol keeps no record of a previous one having seen it.
            // NEW is recent *and* unseen, which leaves the second half.
            SearchKey::Recent => true,
            SearchKey::New => !in_array('\\Seen', $flags, true),
            SearchKey::Old => false,

            SearchKey::Bcc => self::addressMatch($header()->getEnvelope($defaultHost)->bcc(), $term),
            SearchKey::Cc => self::addressMatch($header()->getEnvelope($defaultHost)->cc(), $term),
            SearchKey::From => self::addressMatch($header()->getEnvelope($defaultHost)->from(), $term),
            SearchKey::To => self::addressMatch($header()->getEnvelope($defaultHost)->to(), $term),
            SearchKey::Subject => self::headerMatch($header()->getEnvelope($defaultHost)->subject, $term),
            SearchKey::Body => self::containedInAny($bodyTexts(false), $term),
            // mail_search_text() reads the header through utf8_mime2text()
            // before it goes on to the body.
            SearchKey::Text => self::contains(MimeText::decode($header()->getHeaderBlock()), $term)
                || self::containedInAny($bodyTexts(true), $term),

            SearchKey::Before, SearchKey::On,
            SearchKey::Since => self::dateMatch($criterion->key, $header()->getHeaders()['date'] ?? null, $argument),
        };
    }

    /**
     * mail_search_addr(): the parsed list written back, not the header it
     * was read from, with a bare comma between the entries. As encoded words
     * are decoded only after whitespace, a name written as one is found in
     * the first entry and not in those behind a comma.
     */
    private static function addressMatch(?AddressList $addresses, string $needle): bool
    {
        return $addresses !== null && self::headerMatch(implode(',', $addresses->writeEach()), $needle);
    }

    /**
     * mail_search_addr() and mail_search_header_text() answer NIL for a
     * header the message does not have, whatever the needle, and both end in
     * mail_search_header(), which compares against the header as
     * utf8_mime2text() decodes it.
     */
    private static function headerMatch(?string $header, string $needle): bool
    {
        return $header !== null && self::contains(MimeText::decode($header), $needle);
    }

    /**
     * @param list<string> $haystacks
     */
    private static function containedInAny(array $haystacks, string $needle): bool
    {
        foreach ($haystacks as $haystack) {
            if (self::contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bytes that are not UTF-8 have no canonical form: where either side
     * holds some, only the ASCII letters lose their case.
     *
     * The canonical form can be eleven times as long as the text, so a body
     * is read a chunk at a time, keeping enough of the one before to find a
     * term that starts there.
     */
    private static function contains(string $haystack, string $needle): bool
    {
        $canonicalNeedle = MimeText::canonicalize($needle);

        if ($canonicalNeedle === null || !mb_check_encoding($haystack, 'UTF-8')) {
            return str_contains(strtoupper($haystack), strtoupper($needle));
        }

        $size = strlen($haystack);
        $overlap = strlen($canonicalNeedle) - 1;
        $window = '';
        $start = 0;

        do {
            $end = min($start + self::CHUNK, $size);
            // A chunk ends between two characters, not on a continuation byte.
            while ($end < $size && (ord($haystack[$end]) & 0xC0) === 0x80) {
                ++$end;
            }

            $window = ($overlap > 0 ? substr($window, -$overlap) : '')
                .MimeText::canonicalize(substr($haystack, $start, $end - $start));

            if (str_contains($window, $canonicalNeedle)) {
                return true;
            }

            $start = $end;
        } while ($start < $size);

        return false;
    }

    /**
     * BEFORE, ON and SINCE compare the internal date, and over POP3 that is
     * what pop3_fetchfast() makes of the Date: header: the day as written,
     * in the header's own zone, and January 1st where mail_parse_date()
     * leaves no day — no Date: at all included, which is then 1970.
     */
    private static function dateMatch(SearchKey $key, ?string $headerDate, string $criterion): bool
    {
        $date = $headerDate === null ? null : MailDate::writtenBy($headerDate);

        if ($date === null || $date->day === 0) {
            $date = new MailDate($date->year ?? MailDate::BASE_YEAR, 1, 1);
        }

        $wanted = MailDate::parse($criterion)
            ?? throw new \LogicException('SearchProgram let an unreadable date through: '.$criterion);

        return match ($key) {
            SearchKey::Since => $date->packed() >= $wanted->packed(),
            SearchKey::Before => $date->packed() < $wanted->packed(),
            SearchKey::On => $date->packed() === $wanted->packed(),
            default => throw new \LogicException('Not a date criterion: '.$key->value),
        };
    }
}
