<?php

namespace ImapPolyfill\Tests\Support;

/**
 * A server in a process of its own that says its cleartext part in a single
 * write, upgrades to TLS with a self-signed certificate, and then says the
 * rest. It answers before it is asked, so whatever it wrote behind the
 * answer to STARTTLS is already in the client's buffer when the handshake
 * begins, which is the position of someone on the path between the two.
 */
final class StartTlsServer
{
    /** @var resource */
    private $process;

    public readonly int $port;

    /**
     * @param string $commands what the client says before the handshake,
     *                         which the server has to take off the wire
     * @param bool $resets whether what the client says after the handshake
     *                     gets the connection reset
     */
    public function __construct(string $cleartext, string $encrypted, string $commands = '', bool $resets = false)
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/../fixtures/starttls-server.php', $cleartext, $encrypted, $commands, $resets ? 'reset' : ''],
            [1 => ['pipe', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new \RuntimeException('The STARTTLS server did not start');
        }

        $this->process = $process;
        $this->port = (int) fgets($pipes[1]);
    }

    public function __destruct()
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
