<?php

namespace ImapPolyfill\Tests\Unit;

use IMAP\Connection;
use ImapPolyfill\Connection\ConnectionBackend;
use ImapPolyfill\Connection\Pop3\Pop3Backend;
use ImapPolyfill\Connection\Pop3\Pop3Protocol;
use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\TestCase;

/**
 * imap_close() on a connection whose server is gone, which no fixture can
 * produce.
 */
class ImapCloseTest extends TestCase
{
    use SpeaksToAFakeServer;

    private function assertCloses(ConnectionBackend $backend, int $flags): void
    {
        $connection = Connection::forSession($backend, 'INBOX', '{localhost', 'alice');
        imap_errors();

        $this->assertTrue(imap_close($connection, $flags));
        $this->assertFalse(imap_is_open($connection));
        $this->assertFalse(imap_errors());
    }

    public function test_an_expunge_nobody_answers_does_not_keep_an_imap_connection_open(): void
    {
        $this->assertCloses($this->protocolServing([]), CL_EXPUNGE);
    }

    public function test_a_quit_nobody_answers_does_not_keep_a_pop3_connection_open(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$client, $server] = $pair;
        stream_socket_shutdown($server, STREAM_SHUT_WR);

        $this->assertCloses(new Pop3Backend(new Pop3Protocol($client), 'localhost', '{localhost/pop3}INBOX', false), 0);
    }
}
