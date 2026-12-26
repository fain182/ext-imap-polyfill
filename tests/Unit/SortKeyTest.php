<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Message\Envelope;
use ImapPolyfill\Message\SortKey;
use PHPUnit\Framework\TestCase;

/**
 * Unit-level for the reason BaseSubjectTest gives: the local sort only runs
 * where the server has no SORT, and over POP3 every internal date is the
 * epoch, so no live fixture can tell a Date: fallback apart.
 */
class SortKeyTest extends TestCase
{
    /**
     * mail_sort_loadcache() falls back to the internal date for a message
     * whose Date: is missing or will not parse.
     */
    public function test_a_message_without_a_usable_date_sorts_by_its_internal_date(): void
    {
        $internalDate = '17-Jul-2026 09:30:00 +0000';

        foreach ([
            "Subject: x\r\n\r\n",
            "Date: not a date\r\nSubject: x\r\n\r\n",
            "Date: Mon, 30 Jun 3609 15:33:50 +0600\r\nSubject: x\r\n\r\n",
            "Date: Fri, 12 Oct 2018 25:00:00 +0000\r\nSubject: x\r\n\r\n",
        ] as $header) {
            $key = SortKey::date(Envelope::fromHeader($header, 'localhost'), SortKey::arrival($internalDate));

            $this->assertSame(strtotime($internalDate), $key);
        }
    }

    /**
     * An IMAP server may leave the header's own whitespace in its ENVELOPE.
     */
    public function test_blanks_in_front_of_the_date_are_skipped(): void
    {
        $envelope = Envelope::fromImap(["\t Tue, 3 Feb 2015 10:20:30 +0100"], '');

        $this->assertSame(1422955230, SortKey::date($envelope, 1));
    }
}
