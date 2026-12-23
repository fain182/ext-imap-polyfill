<?php

namespace ImapPolyfill\Tests\Support;

use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Connection\Imap\Transport;
use PHPUnit\Framework\Assert;

/**
 * A server that is a queue of replies, and hangs up once it has sent them.
 */
final class FakeTransport implements Transport
{
    private string $replies;

    /** @var array<int, string> */
    private array $written = [];

    private bool $open = true;

    /** @param string[] $lines */
    public function __construct(array $lines)
    {
        $this->replies = implode('', array_map(static fn (string $line): string => rtrim($line, "\r\n")."\r\n", $lines));
    }

    public function readLine(): string
    {
        $end = strpos($this->replies, "\r\n");

        if ($end === false) {
            throw new ConnectionClosedException('The fake server has nothing more to say');
        }

        $line = substr($this->replies, 0, $end);
        $this->replies = substr($this->replies, $end + 2);

        return $line;
    }

    public function readBytes(int $length): string
    {
        if (strlen($this->replies) < $length) {
            throw new ConnectionClosedException('The fake server has nothing more to say');
        }

        $bytes = substr($this->replies, 0, $length);
        $this->replies = substr($this->replies, $length);

        return $bytes;
    }

    public function write(string $data): void
    {
        $this->written[] = $data;
    }

    public function encrypt(): bool
    {
        return true;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function close(): void
    {
        $this->open = false;
    }

    /** Each write answers for one assertion, so a command sent twice can be told from one sent once. */
    public function assertWritten(string $string): void
    {
        foreach ($this->written as $index => $written) {
            if (str_contains($written, $string)) {
                unset($this->written[$index]);
                Assert::assertStringContainsString($string, $written);

                return;
            }
        }

        Assert::fail("Failed asserting that '{$string}' was written to the server.");
    }

    public function assertNotWritten(string $string): void
    {
        Assert::assertStringNotContainsString($string, implode('', $this->written));
    }
}
