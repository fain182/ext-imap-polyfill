<?php

namespace ImapPolyfill\Connection\Imap;

/**
 * The bytes under an ImapConnection. Nothing here knows what a command or a
 * response is, only where a line ends.
 */
interface Transport
{
    /**
     * One line, without its CRLF.
     *
     * @throws \ImapPolyfill\Connection\ConnectionClosedException the server hung up
     */
    public function readLine(): string;

    /**
     * @throws \ImapPolyfill\Connection\ConnectionClosedException the server hung up
     */
    public function readBytes(int $length): string;

    /**
     * @throws \ImapPolyfill\Connection\ConnectionClosedException the server hung up
     */
    public function write(#[\SensitiveParameter] string $data): void;

    /**
     * Upgrades to TLS a connection opened in the clear. False when the
     * handshake failed, certificate included.
     */
    public function encrypt(): bool;

    public function isOpen(): bool;

    public function close(): void;
}
