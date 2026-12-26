<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\TestCase;

/**
 * Neither fixture splits a SEARCH answer, so the server here is a script.
 */
class ImapSearchSplitAnswerTest extends TestCase
{
    use SpeaksToAFakeServer;

    public function test_an_answer_in_several_responses_is_read_whole(): void
    {
        $connection = \IMAP\Connection::forSession($this->protocolServing([
            '* 3 EXISTS',
            '* 0 RECENT',
            'TAG1 OK [READ-WRITE] SELECT completed',
            '* SEARCH 1 2',
            '* SEARCH',
            '* SEARCH 3',
            'TAG2 OK SEARCH completed',
        ]), 'INBOX', '{fake.example.com:143/imap', 'user');

        $this->assertSame([1, 2, 3], imap_search($connection, 'UNSEEN'));
    }
}
