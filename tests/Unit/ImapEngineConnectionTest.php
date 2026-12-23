<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\TestCase;

/**
 * A rejection reaches the caller in the server's words, wherever in
 * ImapEngine it was read.
 */
class ImapEngineConnectionTest extends TestCase
{
    use SpeaksToAFakeServer;

    public function test_a_rejected_command_reports_the_servers_text_alone(): void
    {
        $connection = $this->connectionServing([
            '* 0 EXISTS',
            'TAG1 NO [NONEXISTENT] Unknown mailbox',
        ]);

        try {
            $connection->sendAndCollect('SELECT', ['Missing']);
            $this->fail('Expected the rejection to be raised.');
        } catch (CommandFailedException $e) {
            $this->assertSame('NO', $e->status());
            $this->assertSame('[NONEXISTENT] Unknown mailbox', $e->getMessage());
        }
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
            $connection->sendAndCollect('APPEND', ['Missing', ['{4}', 'body']]);
            $this->fail('Expected the rejection to be raised.');
        } catch (CommandFailedException $e) {
            $this->assertSame('NO', $e->status());
            $this->assertSame('[TRYCREATE] Mailbox does not exist', $e->getMessage());
        }

        $this->stream->assertNotWritten('body');
    }
}
