<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Connection\Pop3\Pop3Protocol;
use ImapPolyfill\Tests\CapturesWarnings;
use ImapPolyfill\Tests\Support\StartTlsServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The POP3 client's own line handling: what it writes for a login, and what
 * it will read back. It is handed one end of a socket pair, and these play
 * the server on the other.
 */
class Pop3ProtocolTest extends TestCase
{
    use CapturesWarnings;

    /** @var resource */
    private $server;

    private Pop3Protocol $protocol;

    protected function setUp(): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('Exercises the polyfill\'s own POP3 client, which real ext-imap does not use.');
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);

        [$client, $this->server] = $pair;

        $this->protocol = new Pop3Protocol($client);
    }

    private function serverSaw(): string
    {
        stream_set_blocking($this->server, false);

        return (string) stream_get_contents($this->server);
    }

    public function test_a_login_is_two_commands(): void
    {
        fwrite($this->server, "+OK user accepted\r\n+OK logged in\r\n");

        $this->protocol->login('alice', 's3cret');

        $this->assertSame("USER alice\r\nPASS s3cret\r\n", $this->serverSaw());
    }

    /**
     * The two arguments this client formats into a line that did not come
     * from it. USER goes out when it is the password that is refused: it
     * carried nothing.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function credentials(): iterable
    {
        yield 'in the password' => ['alice', "s3cret\r\nDELE 1", "USER alice\r\n"];
        yield 'in the user name' => ["alice\r\nDELE 1", 's3cret', ''];
    }

    #[DataProvider('credentials')]
    public function test_a_line_break_is_refused_before_anything_is_sent(string $user, string $password, string $expected): void
    {
        fwrite($this->server, "+OK user accepted\r\n");

        try {
            $this->protocol->login($user, $password);
            $this->fail('Expected the line break to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Command argument contains a line break', $e->getMessage());
        }

        $this->assertSame($expected, $this->serverSaw());
    }

    /** A server that never ends a line would otherwise be read forever. */
    public function test_a_status_line_that_never_ends_is_refused(): void
    {
        fwrite($this->server, str_repeat('+OK padding ', 800));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('POP3 status line too long');

        $this->protocol->login('alice', 's3cret');
    }

    public function test_a_connection_that_stops_mid_line_is_not_a_long_line(): void
    {
        fwrite($this->server, '+OK no newline here');
        // Half-closed: the client's own USER still has somewhere to go.
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('POP3 connection closed unexpectedly');

        $this->protocol->login('alice', 's3cret');
    }

    public function test_a_refused_message_in_a_pipeline_leaves_the_rest_in_step(): void
    {
        fwrite($this->server, "+OK\r\nSubject: a\r\n\r\n.\r\n-ERR no such message\r\n+OK\r\nSubject: c\r\n\r\n.\r\n");

        $this->assertSame(
            [1 => "Subject: a\r\n\r\n", 3 => "Subject: c\r\n\r\n"],
            $this->protocol->topEach([1, 2, 3], 0),
        );
        $this->assertSame("TOP 1 0\r\nTOP 2 0\r\nTOP 3 0\r\n", $this->serverSaw());
    }

    /** A window is answered in full before the next is written, and both windows' answers come back. */
    public function test_a_pipeline_longer_than_a_window_answers_every_message(): void
    {
        fwrite($this->server, str_repeat("+OK\r\nSubject: x\r\n\r\n.\r\n", 65));

        $answers = $this->protocol->topEach(range(1, 65), 0);

        $this->assertSame(range(1, 65), array_keys($answers));
        $this->assertSame(implode('', array_map(static fn (int $n): string => "TOP {$n} 0\r\n", range(1, 65))), $this->serverSaw());
    }

    /**
     * netmsg_slurp() returns the lines it had, and tcp_abort() has closed
     * the socket by then: the rest of the message, arriving late, must not
     * be read as the answer to the next command.
     */
    public function test_a_read_that_timed_out_closes_the_stream(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$client, $server] = $pair;
        stream_set_timeout($client, 0, 200000);
        $protocol = new Pop3Protocol($client);

        fwrite($server, "+OK message follows\r\nfirst line\r\n");

        $this->assertSame("first line\r\n", $protocol->retr(1));

        $this->expectExceptionMessage('POP3 connection broken in command');
        $protocol->retr(2);
    }

    public function test_a_message_cut_short_inside_a_line_ends_at_the_line_before(): void
    {
        fwrite($this->server, "+OK message follows\r\nfirst line\r\nsecond li");
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);

        $this->assertSame("first line\r\n", $this->protocol->retr(1));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unfinishedStatusLines(): iterable
    {
        yield 'cut short by a timeout' => ['+OK', 'POP3 connection closed unexpectedly'];
        yield 'longer than any status line' => ['+OK '.str_repeat('x', 9000)."\r\n", 'POP3 status line too long'];
    }

    #[DataProvider('unfinishedStatusLines')]
    public function test_a_status_line_left_unfinished_closes_the_stream(string $answer, string $complaint): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$client, $server] = $pair;
        stream_set_timeout($client, 0, 200000);
        $protocol = new Pop3Protocol($client);
        fwrite($server, $answer);

        try {
            $protocol->noop();
            $this->fail('The line never ended.');
        } catch (\RuntimeException $e) {
            $this->assertSame($complaint, $e->getMessage());
        }

        $this->expectExceptionMessage('POP3 connection broken in command');
        $protocol->noop();
    }

    public function test_cleartext_behind_the_stls_answer_is_not_read_after_the_handshake(): void
    {
        $server = new StartTlsServer(
            "+OK ready\r\n+OK\r\nSTLS\r\n.\r\n+OK Begin TLS\r\n+OK injected user\r\n+OK injected pass\r\n",
            "-ERR from the server\r\n",
            "CAPA\r\nSTLS\r\n",
        );
        $protocol = Pop3Protocol::dial('127.0.0.1', $server->port, 'starttls', false, false, 5.0);

        $this->expectException(CommandFailedException::class);
        $this->expectExceptionMessage('from the server');
        $protocol->login('alice', 's3cret');
    }

    /**
     * @return iterable<string, array{string, \Closure(Pop3Protocol): mixed}>
     */
    public static function resetReads(): iterable
    {
        yield 'a status line' => ['', static fn (Pop3Protocol $protocol) => $protocol->noop()];
        yield 'message data' => ["+OK\r\nfirst line\r\n", static fn (Pop3Protocol $protocol) => $protocol->retr(1)];
    }

    /**
     * Over TLS PHP warns about a reset that it keeps quiet about in the clear.
     *
     * @param \Closure(Pop3Protocol): mixed $read
     */
    #[DataProvider('resetReads')]
    public function test_a_tls_connection_reset_during_a_read_raises_no_warning(string $answer, \Closure $read): void
    {
        $server = new StartTlsServer("+OK ready\r\n+OK\r\nSTLS\r\n.\r\n+OK Begin TLS\r\n", $answer, "CAPA\r\nSTLS\r\n", true);
        $protocol = Pop3Protocol::dial('127.0.0.1', $server->port, 'starttls', false, false, 5.0);

        [, $warnings] = $this->capturingWarnings(static function () use ($protocol, $read): void {
            try {
                $read($protocol);
            } catch (ConnectionClosedException) {
            }
        });

        $this->assertSame([], $warnings);
    }
}
