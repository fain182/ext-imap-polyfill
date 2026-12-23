<?php

namespace ImapPolyfill\Tests\Unit;

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\Imap\ImapEngineConnection;
use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\TestCase;

/**
 * What ImapEngineConnection relies on its parent for. The parent's protected
 * methods are not an API ImapEngine promises to keep, and the two ways they
 * can move leave no trace at a fixture: a renamed method turns its override
 * into one nothing calls, and a rejection raised somewhere new reaches the
 * caller in ImapEngine's words rather than the server's.
 */
class ImapEngineConnectionTest extends TestCase
{
    use SpeaksToAFakeServer;

    /**
     * The names are written out rather than trusted from the class: an
     * override whose parent method was renamed is still a method, and only
     * stops being one the parent has.
     */
    public function test_the_parent_still_declares_every_method_overridden(): void
    {
        $parent = new \ReflectionClass(ImapConnection::class);
        $overridden = [];

        foreach ((new \ReflectionClass(ImapEngineConnection::class))->getMethods() as $method) {
            if ($method->class === ImapEngineConnection::class && $parent->hasMethod($method->name)) {
                $overridden[] = $method->name;
            }
        }

        sort($overridden);

        $this->assertSame(['assertNextResponse', 'getSocketOptions', 'nextReply', 'send', 'startTls'], $overridden);
    }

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
