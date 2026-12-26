<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Connection\Imap\SocketTransport;
use ImapPolyfill\Tests\Support\StartTlsServer;
use PHPUnit\Framework\TestCase;

/**
 * The socket itself, against a listener in this process playing the server.
 */
class SocketTransportTest extends TestCase
{
    /** @var resource */
    private $server;

    private SocketTransport $transport;

    protected function setUp(): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('Exercises the polyfill\'s own wire layer, which real ext-imap does not use.');
        }

        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);

        $this->transport = SocketTransport::dial('127.0.0.1', $port, false, false, 5, 1);

        $server = stream_socket_accept($listener, 5);
        $this->assertIsResource($server);
        $this->server = $server;
    }

    /**
     * What arrives after a timeout is the rest of an answer nobody is
     * reading: left on the wire, it would be the next command's answer.
     */
    public function test_a_read_that_timed_out_closes_the_stream(): void
    {
        fwrite($this->server, '* 1 FETCH (BODY[TEXT] {40}');

        try {
            $this->transport->readLine();
            $this->fail('The line never ended.');
        } catch (\RuntimeException $e) {
            $this->assertSame('[CLOSED] IMAP connection broken (server response)', $e->getMessage());
        }

        fwrite($this->server, "\r\n* SEARCH 666\r\n");

        $this->assertFalse($this->transport->isOpen());
        $this->expectException(ConnectionClosedException::class);
        $this->transport->readLine();
    }

    public function test_cleartext_behind_the_starttls_answer_is_not_read_after_the_handshake(): void
    {
        $server = new StartTlsServer("TAG1 OK Begin TLS\r\nTAG2 OK injected\r\n", "TAG2 NO from the server\r\n");
        $transport = SocketTransport::dial('127.0.0.1', $server->port, false, false, 5, 5);

        $this->assertSame('TAG1 OK Begin TLS', $transport->readLine());
        $this->assertTrue($transport->encrypt());
        $this->assertSame('TAG2 NO from the server', $transport->readLine());
    }
}
