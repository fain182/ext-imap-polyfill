<?php

namespace ImapPolyfill\Connection\Imap;

use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Support\Diagnostics;

/**
 * A Transport over a PHP socket, with PHP's own warnings about the socket
 * kept to itself.
 */
final class SocketTransport implements Transport
{
    private const CHUNK = 65536;

    /** @param resource|null $stream null once closed */
    private function __construct(private $stream)
    {
    }

    /**
     * The read timeout is set before anything is read: the first read is the
     * server greeting, and that is exactly the one that blocks when a spec
     * points cleartext at a TLS-only port.
     *
     * @param bool $encrypted TLS from the first byte, as opposed to encrypt()
     */
    public static function dial(
        string $host,
        int $port,
        bool $encrypted,
        bool $validateCert,
        int $openTimeout,
        int $readTimeout,
    ): self {
        // Certificate validation has to be in the context from the start,
        // for a cleartext socket too: that one only meets a certificate at
        // the STARTTLS upgrade, by which time the context is fixed.
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $validateCert,
                'verify_peer_name' => $validateCert,
            ],
        ]);
        $address = ($encrypted ? 'ssl://' : 'tcp://').$host.':'.$port;

        $stream = Diagnostics::discard(static function () use ($address, &$errno, &$errstr, $openTimeout, $context) {
            return stream_socket_client($address, $errno, $errstr, $openTimeout, STREAM_CLIENT_CONNECT, $context);
        });

        if ($stream === false) {
            // c-client's tcp_open error, and the only way the default-port
            // choice stays observable (and parity-testable) from outside.
            throw new \RuntimeException("Can't connect to {$host},{$port}: {$errstr}");
        }

        stream_set_timeout($stream, $readTimeout);

        return new self($stream);
    }

    /**
     * Only CRLF ends a line, as in c-client's tcp_getline(): a bare LF is
     * data.
     */
    public function readLine(): string
    {
        $stream = $this->stream();
        $line = '';

        do {
            $chunk = Diagnostics::discard(static fn () => fgets($stream));

            if ($chunk === false) {
                throw $this->interrupted('server response');
            }

            $line .= $chunk;
        } while (!str_ends_with($line, "\r\n"));

        return substr($line, 0, -2);
    }

    /**
     * Read in chunks rather than asked for at once: PHP allocates what it is
     * asked to read before any of it arrives, and the length is whatever the
     * server announced.
     */
    public function readBytes(int $length): string
    {
        $stream = $this->stream();
        $data = '';

        while (($missing = $length - strlen($data)) > 0) {
            $chunk = Diagnostics::discard(static fn () => fread($stream, min($missing, self::CHUNK)));

            if ($chunk === false || $chunk === '') {
                throw $this->interrupted('server response');
            }

            $data .= $chunk;
        }

        return $data;
    }

    public function write(#[\SensitiveParameter] string $data): void
    {
        $stream = $this->stream();

        for ($sent = 0, $length = strlen($data); $sent < $length; $sent += $written) {
            $rest = $sent === 0 ? $data : substr($data, $sent);
            $written = Diagnostics::discard(static fn () => fwrite($stream, $rest));

            if ($written === false || $written === 0) {
                throw $this->interrupted('command');
            }
        }
    }

    /**
     * What was read off the socket and not yet handed out is dropped first.
     * Bytes that arrived in the clear behind the answer to STARTTLS would
     * otherwise be served after the handshake as if the encrypted server
     * had sent them; c-client never sees them, because OpenSSL reads the
     * descriptor itself (ssl_unix.c, BIO_new_socket) and the cleartext
     * buffer is left behind.
     */
    public function encrypt(): bool
    {
        $stream = $this->stream();
        $buffered = stream_get_meta_data($stream)['unread_bytes'];

        if ($buffered > 0) {
            fread($stream, $buffered);
        }

        return Diagnostics::discard(
            static fn () => stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)
        ) === true;
    }

    public function isOpen(): bool
    {
        return $this->stream !== null;
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    /** @return resource */
    private function stream()
    {
        return $this->stream ?? throw new ConnectionClosedException('[CLOSED] IMAP connection lost');
    }

    /**
     * The stream does not outlive a read or write that failed, a timeout
     * included, as in c-client's tcp_abort(): what the server sends after
     * one is the rest of an answer nobody is reading any more, and the next
     * command would take it for its own.
     */
    private function interrupted(string $during): \RuntimeException
    {
        $timedOut = stream_get_meta_data($this->stream())['timed_out'];
        $this->close();

        // The words are imap4r1.c's, the same whether the server hung up
        // or stopped answering: they reach imap_errors().
        $message = "[CLOSED] IMAP connection broken ({$during})";

        return $timedOut ? new \RuntimeException($message) : new ConnectionClosedException($message);
    }
}
