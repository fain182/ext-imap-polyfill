<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\TestCase;

/**
 * The uid table is fetched with "1:*", which a folder holding no messages
 * has no answer for and some servers refuse outright.
 */
class ProtocolUidTableTest extends TestCase
{
    use SpeaksToAFakeServer;

    public function test_an_empty_folder_is_not_asked_for_its_uids(): void
    {
        $protocol = $this->protocolServing([
            '* 0 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
        ]);
        $protocol->selectOrExamineFolder('INBOX', false);

        $this->assertSame([], $protocol->uidTable()->uids());
        $this->stream->assertNotWritten('FETCH');
    }

    public function test_an_expunge_and_an_append_edit_the_table_rather_than_replace_it(): void
    {
        $protocol = $this->protocolServing([
            '* 2 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
            '* 1 FETCH (UID 10)',
            '* 2 FETCH (UID 11)',
            'TAG2 OK FETCH completed',
            '* 1 EXPUNGE',
            '* 2 EXISTS',
            'TAG3 OK NOOP completed',
            '* 2 FETCH (UID 12)',
            'TAG4 OK FETCH completed',
        ]);
        $protocol->selectOrExamineFolder('INBOX', false);
        $this->assertSame([10, 11], $protocol->uidTable()->uids());

        $protocol->noop();

        $table = $protocol->uidTable();
        $this->assertSame([11, 12], $table->uids());
        $this->assertSame(12, $table->uidOf(2));
        $this->assertSame(1, $table->msgnoOf(11));
        $this->stream->assertWritten('TAG4 FETCH 2:2 (UID)');
    }

    public function test_a_uid_already_read_is_known_without_reading_that_of_a_later_message(): void
    {
        $protocol = $this->protocolServing([
            '* 1 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
            '* 1 FETCH (UID 10)',
            'TAG2 OK FETCH completed',
            '* 2 EXISTS',
            'TAG3 OK NOOP completed',
        ]);
        $protocol->selectOrExamineFolder('INBOX', false);
        $protocol->uidTable();
        $protocol->noop();

        $this->assertTrue($protocol->holdsUid(10));
        $this->stream->assertNotWritten('TAG4');
    }

    public function test_a_uid_not_yet_read_is_asked_for_alone_and_once(): void
    {
        $protocol = $this->protocolServing([
            '* 3 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
            '* 2 FETCH (UID 11)',
            'TAG2 OK FETCH completed',
        ]);
        $protocol->selectOrExamineFolder('INBOX', false);

        $this->assertTrue($protocol->holdsUid(11));
        $this->assertTrue($protocol->holdsUid(11));
        $this->stream->assertWritten('TAG2 UID FETCH 11 (UID)');
        $this->stream->assertNotWritten('TAG3');
    }

    public function test_an_unknown_uid_is_not_asked_for_once_every_uid_is_read(): void
    {
        $protocol = $this->protocolServing([
            '* 1 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
            '* 1 FETCH (UID 10)',
            'TAG2 OK FETCH completed',
        ]);
        $protocol->selectOrExamineFolder('INBOX', false);
        $protocol->uidTable();

        $this->assertFalse($protocol->holdsUid(99));
        $this->stream->assertNotWritten('TAG3');
    }
}
