<?php

namespace ImapPolyfill\Connection\Pop3;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Support\CommandArgument;
use ImapPolyfill\Support\Diagnostics;

/**
 * Minimal RFC1939 POP3 client over a raw socket: just the commands this
 * polyfill's ConnectionBackend needs (USER/PASS, CAPA, STAT, LIST, RETR, TOP,
 * DELE, RSET, NOOP, QUIT). No APOP/AUTH — Greenmail and the real ext-imap
 * parity target both accept plaintext USER/PASS.
 */
final class Pop3Protocol
{
    /** The ceiling on a line of the server's own talk; see readStatusLine(). */
    private const MAX_STATUS_LINE = 8192;

    /** How many commands pipelined() has outstanding at once. */
    private const PIPELINE_WINDOW = 64;

    private bool $upgraded = false;

    /**
     * @param resource|null $stream a socket already connected to the server,
     *                              whose greeting has not been read yet; null
     *                              once closed
     */
    public function __construct(private $stream)
    {
    }

    /**
     * Dials the server and reads it far enough to be spoken to: the greeting,
     * and the STLS upgrade where the spec allows one.
     */
    public static function dial(
        string $host,
        int $port,
        string $encryption,
        bool $notls,
        bool $validateCert,
        float $timeout = 30.0,
        ?float $readTimeout = null,
    ): self {
        // /ssl is TLS from the first byte; /tls starts in the clear and
        // upgrades with STLS below. Both must end up encrypted: c-client
        // refuses to continue when the upgrade fails, and connecting in
        // cleartext because the server can't do STLS would hand the caller
        // the opposite of what the flag asked for.
        $scheme = $encryption === 'ssl' ? 'ssl://' : 'tcp://';

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $validateCert,
                'verify_peer_name' => $validateCert,
            ],
        ]);

        $stream = Diagnostics::discard(static function () use ($scheme, $host, $port, &$errno, &$errstr, $timeout, $context) {
            return stream_socket_client("{$scheme}{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        });

        if ($stream === false) {
            // Same "host,port" shape as c-client's tcp_open error.
            throw new \RuntimeException("Can't connect to {$host},{$port}: {$errstr}");
        }

        stream_set_timeout($stream, (int) ($readTimeout ?? $timeout));

        $protocol = new self($stream);
        $protocol->readSingleLine();

        if ($encryption !== 'ssl') {
            $protocol->upgrade($encryption === 'starttls', $notls);
        }

        return $protocol;
    }

    /**
     * c-client upgrades whenever it can (pop3.c): STLS goes out on any
     * connection not already encrypted and not forbidden by /notls, and a
     * spec that asked for /tls and found no server to negotiate with fails
     * rather than continuing in the clear.
     */
    private function upgrade(bool $required, bool $forbidden): void
    {
        if ($forbidden) {
            return;
        }

        if (in_array('STLS', $this->capa() ?? [], true)) {
            $this->startTls();

            return;
        }

        if ($required) {
            throw new \RuntimeException('Unable to negotiate TLS with this server');
        }
    }

    /**
     * RFC 2595 STLS. Throws rather than carrying on unencrypted: an upgrade
     * that failed halfway is the one outcome the switch exists to prevent.
     *
     * The method is the IMAP side's, so a spec gets the same TLS versions
     * whichever protocol it names; ANY_CLIENT is that set plus SSLv2 and
     * SSLv3.
     *
     * What was read off the socket and not yet handed out is dropped first.
     * Bytes that arrived in the clear behind the answer to STLS would
     * otherwise be served after the handshake as if the encrypted server
     * had sent them; c-client never sees them, because OpenSSL reads the
     * descriptor itself (ssl_unix.c, BIO_new_socket) and the cleartext
     * buffer is left behind.
     */
    private function startTls(): void
    {
        $this->command('STLS');

        $stream = $this->stream();
        $buffered = stream_get_meta_data($stream)['unread_bytes'];

        if ($buffered > 0) {
            fread($stream, $buffered);
        }

        $crypto = Diagnostics::discard(static fn () => stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT));

        if ($crypto !== true) {
            throw new \RuntimeException('Unable to negotiate TLS with this server');
        }

        $this->upgraded = true;
    }

    /**
     * Whether this connection reached TLS through STLS rather than having
     * been encrypted from its first byte — what the reported Mailbox string
     * spells "/tls".
     */
    public function upgradedToTls(): bool
    {
        return $this->upgraded;
    }

    /**
     * RFC 2449 CAPA.
     *
     * A -ERR is a complete answer, not a failure: the command postdates POP3
     * by fifteen years. null tells it apart from an empty list, because
     * pop3_open() trusts LIST only from a server that answered CAPA at all.
     *
     * @return list<string>|null
     */
    public function capa(): ?array
    {
        $this->writeLine('CAPA');

        if (!str_starts_with($this->readStatusLine(), '+OK')) {
            return null;
        }

        $capabilities = [];

        while (true) {
            $line = $this->readStatusLine();

            if ($line === '.') {
                break;
            }

            $capabilities[] = strtoupper(explode(' ', $line)[0]);
        }

        return $capabilities;
    }

    public function login(string $user, #[\SensitiveParameter] string $password): void
    {
        $this->command('USER '.$user);
        $this->command('PASS '.$password);
    }

    public function stat(): int
    {
        $response = $this->command('STAT');
        $parts = explode(' ', $response);

        return (int) $parts[0];
    }

    /**
     * RFC 1939 LIST with no argument: the size the server gives each message.
     *
     * @return array<int, int> message number => size in octets
     */
    public function list(): array
    {
        $sizes = [];
        foreach ($this->multilineCommand('LIST') as $line) {
            $fields = explode(' ', $line);
            $sizes[(int) $fields[0]] = (int) ($fields[1] ?? 0);
        }

        return $sizes;
    }

    public function retr(int $msgno): string
    {
        return $this->joinLines($this->multilineCommand('RETR '.$msgno));
    }

    /**
     * TOP <msgno> <numLines> returns the full header plus the first
     * $numLines lines of the body (0 for headers only).
     */
    public function top(int $msgno, int $numLines): string
    {
        return $this->joinLines($this->multilineCommand('TOP '.$msgno.' '.$numLines));
    }

    /**
     * TOP n <numLines> for each message, pipelined (RFC 2449 PIPELINING:
     * only for a server that advertised it).
     *
     * @param list<int> $msgnos
     *
     * @return array<int, string> msgno => answer; one the server refused, or
     *                            the connection was lost before, is left out
     */
    public function topEach(array $msgnos, int $numLines): array
    {
        return $this->pipelined($msgnos, static fn (int $msgno): string => 'TOP '.$msgno.' '.$numLines);
    }

    /**
     * The commands go out a window at a time, and every answer of a window
     * is read before the next one is written: written all at once, a few
     * thousand commands would wait in the server's receive buffer while its
     * answers filled ours, and past a size neither side would be reading.
     * A -ERR is read like any other answer, so the stream stays in step.
     *
     * @param list<int>                $msgnos
     * @param \Closure(int): string    $command
     *
     * @return array<int, string>
     */
    private function pipelined(array $msgnos, \Closure $command): array
    {
        $answers = [];

        try {
            foreach (array_chunk($msgnos, self::PIPELINE_WINDOW) as $window) {
                foreach ($window as $msgno) {
                    $this->writeLine($command($msgno));
                }

                foreach ($window as $msgno) {
                    try {
                        $this->readSingleLine();
                    } catch (CommandFailedException) {
                        continue;
                    }

                    $answers[$msgno] = $this->joinLines($this->readMultilineData());
                }
            }
        } catch (ConnectionClosedException) {
            // Whoever reads a message left out finds the connection closed.
        }

        return $answers;
    }

    /**
     * Every wire line (including the last) is CRLF-terminated; joining with
     * a separator instead of a trailing terminator would silently drop the
     * message's real final CRLF, since that CRLF is indistinguishable from
     * the multiline response's own line terminator.
     *
     * @param string[] $lines
     */
    private function joinLines(array $lines): string
    {
        return $lines === [] ? '' : implode('', array_map(static fn (string $line): string => $line."\r\n", $lines));
    }

    public function dele(int $msgno): void
    {
        $this->command('DELE '.$msgno);
    }

    public function rset(): void
    {
        $this->command('RSET');
    }

    public function noop(): void
    {
        $this->command('NOOP');
    }

    public function quit(): void
    {
        try {
            $this->command('QUIT');
        } finally {
            $this->close();
        }
    }

    private function command(#[\SensitiveParameter] string $line): string
    {
        $this->writeLine($line);

        return $this->readSingleLine();
    }

    /**
     * @return string[]
     */
    private function multilineCommand(string $line): array
    {
        $this->writeLine($line);
        $this->readSingleLine();

        return $this->readMultilineData();
    }

    /**
     * The data of a multiline answer whose +OK has been read, up to its ".".
     *
     * @return string[]
     */
    private function readMultilineData(): array
    {
        $lines = [];
        while (($line = $this->readDataLine()) !== null) {
            if ($line === '.') {
                break;
            }

            // Byte-stuffing: a line starting with ".." on the wire represents
            // a literal line starting with "." in the message.
            $lines[] = str_starts_with($line, '..') ? substr($line, 1) : $line;
        }

        return $lines;
    }

    /**
     * One line of message data, without its CRLF. Only CRLF ends a line, as
     * in c-client's tcp_getline(): a bare LF is data, and netmsg_slurp()
     * keeps it inside the line it writes back, so the message's sizes and
     * offsets count it as one byte, not two. A line cut short is dropped, as
     * tcp_getline() drops it: the message then ends at the line before.
     */
    private function readDataLine(): ?string
    {
        $stream = $this->stream();
        $line = '';
        while (($chunk = Diagnostics::discard(static fn () => fgets($stream))) !== false) {
            $line .= $chunk;
            if (str_ends_with($line, "\r\n")) {
                return substr($line, 0, -2);
            }
        }

        $this->close();

        return null;
    }

    /** The only place this class writes a line, so the rule holds for the next command too. */
    private function writeLine(#[\SensitiveParameter] string $line): void
    {
        CommandArgument::assertOneCommand($line);

        $stream = $this->stream();
        Diagnostics::discard(static fn () => fwrite($stream, $line."\r\n"));
    }

    private function readSingleLine(): string
    {
        $line = $this->readStatusLine();

        if (str_starts_with($line, '+OK')) {
            return trim(substr($line, 3));
        }

        if (str_starts_with($line, '-ERR')) {
            throw new CommandFailedException('-ERR', trim(substr($line, 4)));
        }

        throw new \RuntimeException('Unexpected POP3 response: '.$line);
    }

    /**
     * One line of the server's own talk, with a ceiling on it: fgets()
     * without one reads until the server ends the line. RFC 1939 gives a
     * status line 512 octets. multilineCommand() reads message data without
     * a ceiling on purpose — a line of a message is as long as it is.
     */
    private function readStatusLine(): string
    {
        $stream = $this->stream();
        $line = Diagnostics::discard(static fn () => fgets($stream, self::MAX_STATUS_LINE + 1));

        if ($line === false) {
            $this->close();

            throw new ConnectionClosedException('POP3 connection closed unexpectedly');
        }

        if (!str_ends_with($line, "\n")) {
            $this->close();

            throw strlen($line) === self::MAX_STATUS_LINE
                ? new \RuntimeException('POP3 status line too long')
                : new ConnectionClosedException('POP3 connection closed unexpectedly');
        }

        return rtrim($line, "\r\n");
    }

    /**
     * The stream does not outlive a read that failed, a timeout included, as
     * in c-client's tcp_abort(): what the server sends after one is the rest
     * of an answer nobody is reading any more, and the next command would
     * take it for its own. netmsg_slurp() keeps the lines it had, which is
     * why a message cut short is still returned.
     *
     * The message reaches imap_errors(), where the extension has none:
     * pop3_fake() reports a lost connection through mm_notify(), which
     * php_imap.c keeps only for an [ALERT]. Logged on purpose, since nothing
     * else tells a caller its later answers are empty for that reason.
     *
     * @return resource
     */
    private function stream()
    {
        return $this->stream ?? throw new ConnectionClosedException('POP3 connection broken in command');
    }

    private function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
        }
    }
}
