<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Protocol;
use ImapPolyfill\Connection\UidMode;
use ImapPolyfill\Message\MessageSummary;
use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\TestCase;

/**
 * What goes over the wire after a FETCH that failed or answered in part.
 */
class ProtocolFailedFetchTest extends TestCase
{
    use SpeaksToAFakeServer;

    public function test_after_a_refused_set_the_missing_messages_are_asked_for_one_by_one(): void
    {
        $protocol = $this->selected([
            '* 1 FETCH (FLAGS () RFC822.SIZE 10)',
            'TAG2 NO some messages could not be read',
            'TAG3 NO locked',
            '* 3 FETCH (FLAGS (\Seen) RFC822.SIZE 30)',
            'TAG4 OK FETCH completed',
        ]);

        $this->assertSame(
            [
                1 => ['flags' => [], 'size' => 10],
                2 => ['flags' => [], 'size' => 0],
                3 => ['flags' => ['\Seen'], 'size' => 30],
            ],
            $protocol->flagsAndSizes([1, 2, 3]),
        );
        $this->stream->assertWritten('TAG3 FETCH 2 (FLAGS RFC822.SIZE)');
        $this->stream->assertWritten('TAG4 FETCH 3 (FLAGS RFC822.SIZE)');
        $this->assertSame(['some messages could not be read', 'locked'], imap_errors());
    }

    public function test_a_message_answered_in_part_keeps_what_arrived(): void
    {
        $protocol = $this->selected([
            '* 1 FETCH (UID 7 ENVELOPE (NIL "one" NIL NIL NIL NIL NIL NIL NIL NIL))',
            '* 2 FETCH (UID 8 RFC822.SIZE 20)',
            'TAG2 OK FETCH completed',
        ]);

        $summaries = [];
        $protocol->eachSummary([1, 2, 3], UidMode::Msgno, static function (int $msgno, MessageSummary $summary) use (&$summaries): void {
            $summaries[$msgno] = [$summary->uid, $summary->envelope?->subject, $summary->envelope !== null, $summary->size];
        });

        $this->assertSame([1 => [7, 'one', true, 0], 2 => [8, null, false, 20], 3 => [0, null, false, 0]], $summaries);
        $this->assertFalse(imap_errors());
    }

    public function test_new_mail_announced_while_the_uids_are_read_is_asked_for_in_turn(): void
    {
        $protocol = $this->selected([
            '* 1 FETCH (UID 7)',
            '* 2 FETCH (UID 8)',
            '* 3 FETCH (UID 9)',
            '* 4 EXISTS',
            'TAG2 OK FETCH completed',
            '* 4 FETCH (UID 10)',
            'TAG3 OK FETCH completed',
        ]);

        $this->assertSame([7, 8, 9, 10], $protocol->uidTable()->uids());
        $this->stream->assertWritten('TAG3 FETCH 4:4 (UID)');
    }

    public function test_a_flag_change_volunteered_before_a_message_is_asked_for_is_not_its_answer(): void
    {
        $protocol = $this->selected([
            'TAG2 NO locked',
            '* 1 FETCH (FLAGS () RFC822.SIZE 10)',
            '* 3 FETCH (FLAGS (\Seen))',
            'TAG3 OK FETCH completed',
            'TAG4 NO locked',
            '* 3 FETCH (FLAGS (\Seen) RFC822.SIZE 30)',
            'TAG5 OK FETCH completed',
        ]);

        $this->assertSame(['flags' => ['\Seen'], 'size' => 30], $protocol->flagsAndSizes([1, 2, 3])[3]);
    }

    public function test_what_arrived_of_a_message_before_a_refusal_is_kept(): void
    {
        $protocol = $this->selected([
            '* 1 FETCH (FLAGS (\Seen))',
            'TAG2 NO no size to be had',
        ]);

        $this->assertSame([1 => ['flags' => ['\Seen'], 'size' => 0]], $protocol->flagsAndSizes([1]));
    }

    public function test_the_uids_that_arrived_before_a_refusal_are_known(): void
    {
        $protocol = $this->selected(['* 1 FETCH (UID 7)', '* 2 FETCH (UID 8)', 'TAG2 NO locked']);

        $this->assertSame([7, 8, 0], $protocol->uidTable()->uids());
        $this->assertSame(['locked'], imap_errors());
    }

    public function test_the_uids_that_arrived_before_a_loss_are_known(): void
    {
        $protocol = $this->selected(['* 1 FETCH (UID 7)', '* 2 FETCH (UID 8)']);

        $this->assertSame([1 => 7, 2 => 8, 3 => 0], $protocol->uids([1, 2, 3]));
    }

    public function test_a_uid_that_arrived_before_a_refusal_is_held(): void
    {
        $protocol = $this->selected(['* 1 FETCH (UID 7)', '* 2 FETCH (UID 8)', 'TAG2 NO locked']);

        $this->assertTrue($protocol->holdsUid(8));
    }

    public function test_a_uid_a_listing_brought_is_not_asked_for_again(): void
    {
        $protocol = $this->selected([
            '* 1 FETCH (UID 7 ENVELOPE (NIL "one" NIL NIL NIL NIL NIL NIL NIL NIL))',
            'TAG2 OK FETCH completed',
            'TAG3 NO uids are not to be had',
        ]);
        $protocol->eachSummary([1], UidMode::Msgno, static function (): void {
        });

        $this->assertTrue($protocol->holdsUid(7));
        $this->assertSame([1 => 7], $protocol->uids([1]));
        $this->stream->assertWritten('TAG2 FETCH 1 (UID ENVELOPE BODY.PEEK[HEADER.FIELDS (REFERENCES)] INTERNALDATE RFC822.SIZE FLAGS)');
    }

    /**
     * @param list<string> $replies
     */
    private function selected(array $replies): Protocol
    {
        $protocol = $this->protocolServing([
            '* 3 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
            ...$replies,
        ]);
        $protocol->selectOrExamineFolder('INBOX', false);
        imap_errors();

        return $protocol;
    }
}
