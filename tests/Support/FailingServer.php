<?php

namespace ImapPolyfill\Tests\Support;

/**
 * An IMAP or POP3 server in a process of its own, on loopback, for the
 * failures neither fixture can be made to have: it breaks off the first
 * message it is asked for, or hangs up, refuses or announces new mail when
 * told to.
 */
final class FailingServer
{
    /** @var resource|null null once stopped */
    private $process;

    /** @var array<int, resource> its standard input and output */
    private array $pipes;

    public readonly int $port;

    /**
     * @param 'imap'|'pop3'  $protocol
     * @param 'close'|'stall' $afterCut what happens once the first message has been cut
     * @param string $cutAfter the text the first message is cut right after
     * @param list<string> $messages
     */
    public function __construct(private readonly string $protocol, string $afterCut, string $cutAfter, array $messages)
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/../fixtures/failing-server.php', $protocol, $afterCut, $cutAfter, ...$messages],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new \RuntimeException('The failing server did not start');
        }

        $this->process = $process;
        $this->pipes = $pipes;
        $this->port = (int) $this->readLine();
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function mailboxSpec(): string
    {
        return "{127.0.0.1:{$this->port}/{$this->protocol}/novalidate-cert}INBOX";
    }

    /** Returns once the connection is closed at the server's end. */
    public function hangUp(): void
    {
        $this->order('hang up');
    }

    /** The connection is closed on the first IMAP command that asks for more of a message than its uid. */
    public function hangUpOnMessage(): void
    {
        $this->order('hang up on a message');
    }

    /** Returns once what was kept back of the message is on the wire. */
    public function sendTheRest(): void
    {
        $this->order('send the rest');
    }

    /** Every command from now on is refused. */
    public function refuseEverything(): void
    {
        $this->order('refuse');
    }

    /** One more message arrives, announced along with the answer to the next IMAP command. */
    public function deliver(): void
    {
        $this->order('deliver');
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            array_map(fclose(...), $this->pipes);
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }

    private function order(string $order): void
    {
        fwrite($this->pipes[0], $order."\n");
        $this->readLine();
    }

    private function readLine(): string
    {
        $line = fgets($this->pipes[1]);

        return $line !== false ? $line : throw new \RuntimeException('The failing server died');
    }
}
