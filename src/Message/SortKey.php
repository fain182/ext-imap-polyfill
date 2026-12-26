<?php

namespace ImapPolyfill\Message;

use ImapPolyfill\Address\AddressList;

/**
 * Turns a fetched message's fields into imap_sort() comparison keys. That
 * belongs here rather than in Session\Mailbox, the same way HeaderInfo,
 * Overview and HeadersLine own it for their respective functions;
 * mail_sort_loadcache() reads the keys out of mail_fetchenvelope(), so they
 * come from the same Envelope imap_headerinfo() reports.
 */
final class SortKey
{
    public static function arrival(string $internalDate): int
    {
        return strtotime($internalDate) ?: 0;
    }

    /**
     * mail_sort_loadcache() sorts a message whose Date: is missing or
     * refused by mail_parse_date() by its arrival, and so it does one whose
     * date comes to 0, which is how it marks a key not worked out yet. It
     * skips the blanks an IMAP server may leave in front of the date;
     * threading in c-client does not, and loses a date behind a tab.
     */
    public static function date(Envelope $envelope, int $arrival): int
    {
        return MailDate::parse(ltrim($envelope->date ?? '', " \t"))?->toTimestamp() ?: $arrival;
    }

    public static function mailbox(?AddressList $addresses): string
    {
        $address = $addresses?->first();

        return $address === null ? '' : strtolower((string) $address->mailbox);
    }

    /** compare_cstring() ignores ASCII case; what stands between "Z" and "a" sorts before the letters. */
    public static function subject(Envelope $envelope): string
    {
        return strtolower(BaseSubject::of($envelope->subject ?? '')->text);
    }

    /**
     * The RFC 5256 sort-key name a criterion becomes on the wire, for servers
     * that advertise the SORT capability.
     */
    public static function wireName(SortCriterion $criteria): string
    {
        return match ($criteria) {
            SortCriterion::Date => 'DATE',
            SortCriterion::Arrival => 'ARRIVAL',
            SortCriterion::Size => 'SIZE',
            SortCriterion::From => 'FROM',
            SortCriterion::To => 'TO',
            SortCriterion::Cc => 'CC',
            SortCriterion::Subject => 'SUBJECT',
        };
    }
}
