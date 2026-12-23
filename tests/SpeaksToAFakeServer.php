<?php

namespace ImapPolyfill\Tests;

use ImapPolyfill\Connection\Imap\ImapConnection;
use ImapPolyfill\Connection\Protocol;
use ImapPolyfill\Tests\Support\FakeTransport;

/**
 * A connection whose server is a queue of replies, for the wire behaviour no
 * fixture can produce: a command a server refuses, an announcement it never
 * makes, a byte that would end the command carrying it.
 */
trait SpeaksToAFakeServer
{
    private FakeTransport $stream;

    protected function setUp(): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('Exercises the polyfill\'s own wire layer, which real ext-imap does not use.');
        }
    }

    /**
     * @param string[] $responses replies the fake server sends after its greeting
     */
    private function connectionServing(array $responses): ImapConnection
    {
        $this->stream = new FakeTransport(['* OK IMAP4rev1 ready', ...$responses]);

        return new ImapConnection($this->stream);
    }

    /**
     * @param string[] $responses replies the fake server sends after its greeting
     */
    private function protocolServing(array $responses): Protocol
    {
        return new Protocol($this->connectionServing($responses), 'fake.example.com');
    }
}
