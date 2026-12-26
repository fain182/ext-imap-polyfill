<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Imap\ImapConnection;
use ImapPolyfill\Connection\Protocol;
use ImapPolyfill\Connection\UidMode;
use ImapPolyfill\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

/**
 * How a list of messages is written into a command: the fixtures hold a
 * handful of messages, so only the wire shows what a large folder is sent.
 */
class ProtocolMessageSetTest extends TestCase
{
    public function test_consecutive_messages_are_asked_for_as_a_range(): void
    {
        $transport = new FakeTransport(['* OK ready', '* 1 FETCH (UID 11)', '* 20000 FETCH (UID 30010)', 'TAG1 OK done']);
        $protocol = new Protocol(new ImapConnection($transport), 'example.com');

        $this->assertSame([1 => 11, 20000 => 30010], $protocol->fetch(['UID'], range(1, 20000), null, UidMode::Msgno));

        $transport->assertWritten("TAG1 FETCH 1:20000 (UID)\r\n");
    }

    public function test_scattered_messages_keep_their_gaps(): void
    {
        $transport = new FakeTransport(['* OK ready', 'TAG1 OK done']);
        $protocol = new Protocol(new ImapConnection($transport), 'example.com');

        $protocol->fetch(['UID'], [1, 2, 3, 7, 9, 10], null, UidMode::Uid);

        $transport->assertWritten("TAG1 UID FETCH 1:3,7,9:10 (UID)\r\n");
    }

    public function test_a_set_too_long_for_one_command_goes_out_in_several(): void
    {
        // 400 four-digit numbers with nothing consecutive: 1999 bytes, and
        // 200 of them are the most that fit c-client's MAXCOMMAND.
        $transport = new FakeTransport(['* OK ready', '* 1001 FETCH (UID 11)', 'TAG1 OK done', '* 1799 FETCH (UID 30010)', 'TAG2 OK done']);
        $protocol = new Protocol(new ImapConnection($transport), 'example.com');

        $this->assertSame([1001 => 11, 1799 => 30010], $protocol->fetch(['UID'], range(1001, 1799, 2), null, UidMode::Msgno));

        $transport->assertWritten(",1397,1399 (UID)\r\n");
        $transport->assertWritten("TAG2 FETCH 1401,1403,");
    }
}
