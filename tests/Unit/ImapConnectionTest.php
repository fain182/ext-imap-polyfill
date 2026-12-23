<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\Imap\Literal;
use ImapPolyfill\Connection\Imap\Response;
use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The command cycle, against replies neither fixture can be made to send.
 */
class ImapConnectionTest extends TestCase
{
    use SpeaksToAFakeServer;

    /** @return iterable<string, array{string}> */
    public static function humanText(): iterable
    {
        yield 'a response code' => ['[NONEXISTENT] Unknown mailbox'];
        yield 'an unmatched parenthesis' => ['Unknown mailbox :-('];
        yield 'an unmatched quote' => ['Disk 5" full'];
        yield 'braces' => ['Unknown {mailbox} here'];
        yield 'what would announce a literal' => ['Unknown mailbox {5}'];
        yield 'a run of spaces' => ['Unknown  mailbox'];
    }

    /**
     * The text is for a human, so nothing in it is syntax, and the command
     * after it finds the connection in step.
     */
    #[DataProvider('humanText')]
    public function test_a_rejected_command_reports_the_servers_text_untouched(string $text): void
    {
        $connection = $this->connectionServing([
            '* OK '.$text,
            'TAG1 NO '.$text,
            '* LSUB () "/" INBOX',
            'TAG2 OK done',
        ]);

        try {
            $connection->sendAndCollect('SELECT', ['Missing']);
            $this->fail('Expected the rejection to be raised.');
        } catch (CommandFailedException $e) {
            $this->assertSame('NO', $e->status());
            $this->assertSame($text, $e->getMessage());
        }

        $this->assertSame([[], '/', 'INBOX'], $connection->sendAndCollect('LSUB')[0]->values());
    }

    /**
     * A server may answer the announcement of a literal with the tagged
     * response instead of asking for the bytes.
     */
    public function test_a_command_rejected_at_its_literal_reports_the_servers_text_alone(): void
    {
        $connection = $this->connectionServing([
            'TAG1 NO [TRYCREATE] Mailbox does not exist',
        ]);

        try {
            $connection->sendAndCollect('APPEND', ['Missing', new Literal('body')]);
            $this->fail('Expected the rejection to be raised.');
        } catch (CommandFailedException $e) {
            $this->assertSame('NO', $e->status());
            $this->assertSame('[TRYCREATE] Mailbox does not exist', $e->getMessage());
        }

        $this->stream->assertNotWritten('body');
    }

    /** Raised at once, it would leave the completion to answer the next command. */
    public function test_what_the_callback_throws_waits_for_the_command_to_complete(): void
    {
        $connection = $this->connectionServing([
            '* SEARCH 1',
            '* SEARCH 2',
            'TAG1 OK done',
            '* SEARCH 3',
            'TAG2 OK done',
        ]);

        try {
            $connection->sendAndEach('SEARCH', ['ALL'], static fn (Response $response) => throw new \LogicException('stop'));
            $this->fail('Expected the exception to be raised.');
        } catch (\LogicException) {
        }

        $this->assertSame([3], $connection->sendAndCollect('SEARCH', ['ALL'])[0]->values());
    }

    public function test_a_greeting_that_turns_the_client_away_is_raised_in_the_servers_words(): void
    {
        $this->expectExceptionMessage('Too many connections (try later');

        new \ImapPolyfill\Connection\Imap\ImapConnection(
            new \ImapPolyfill\Tests\Support\FakeTransport(['* BYE Too many connections (try later']),
        );
    }
}
