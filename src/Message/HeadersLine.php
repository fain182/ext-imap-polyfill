<?php

namespace ImapPolyfill\Message;

/**
 * Builds one imap_headers() summary line, matching php_imap.c's
 * PHP_FUNCTION(imap_headers): a fixed-column "elm/pine style" overview —
 * flag chars, msgno, date, from, subject, size — mirroring c-client's
 * mail_date()/mail_fetchfrom()/mail_fetchsubject() column widths.
 */
final class HeadersLine
{
    private const FROM_WIDTH = 20;
    private const SUBJECT_WIDTH = 25;

    /**
     * @param string[] $flags
     * @param string[] $registeredUserFlags
     */
    public static function build(
        Envelope $envelope,
        array $flags,
        string $internalDate,
        int $size,
        int $msgno,
        array $registeredUserFlags = [],
    ): string {
        // mail_fetchsubject() writes a blank where there is no subject.
        $subject = $envelope->subject ?? ' ';
        $from = $envelope->from()?->fetchFrom(self::FROM_WIDTH) ?? str_repeat(' ', self::FROM_WIDTH);

        return self::flagChars($flags)
            .self::msgnoField($msgno)
            .self::dateField($internalDate)
            .' '.$from
            .' '.self::userFlagsField($flags, $registeredUserFlags)
            .substr($subject, 0, self::SUBJECT_WIDTH)
            .sprintf(' (%d chars)', $size);
    }

    /**
     * The "{Keyword1 Keyword2} " segment between from and subject. Like
     * c-client's user_flags bitmask rendering: only keywords the session
     * has registered appear, in registration order — a keyword the server
     * reports but the session never registered is dropped.
     *
     * @param string[] $flags
     * @param string[] $registeredUserFlags
     */
    private static function userFlagsField(array $flags, array $registeredUserFlags): string
    {
        $custom = array_values(array_intersect($registeredUserFlags, $flags));

        return $custom === [] ? '' : '{'.implode(' ', $custom).'} ';
    }

    /**
     * The date is written at a fixed offset, over whatever the number left
     * there: from 10000 on the parenthesis goes, then the last digits.
     */
    private static function msgnoField(int $msgno): string
    {
        return substr(sprintf('%4d)', $msgno), 0, 5);
    }

    /** The day and month of the internal date, c-client's padding included. */
    private static function dateField(string $internalDate): string
    {
        return substr(InternalDate::padDay($internalDate), 0, 11);
    }

    /**
     * @param string[] $flags
     */
    private static function flagChars(array $flags): string
    {
        $recent = in_array('\\Recent', $flags, true);
        $seen = in_array('\\Seen', $flags, true);

        return ($recent ? ($seen ? 'R' : 'N') : ' ')
            .(($recent || $seen) ? ' ' : 'U')
            .(in_array('\\Flagged', $flags, true) ? 'F' : ' ')
            .(in_array('\\Answered', $flags, true) ? 'A' : ' ')
            .(in_array('\\Deleted', $flags, true) ? 'D' : ' ')
            .(in_array('\\Draft', $flags, true) ? 'X' : ' ');
    }
}
