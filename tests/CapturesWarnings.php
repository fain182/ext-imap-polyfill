<?php

namespace ImapPolyfill\Tests;

use ImapPolyfill\Support\Diagnostics;

/**
 * Collects the diagnostics a call emits, for the paths where ext-imap warns
 * instead of recording an error.
 *
 * The text is the assertion. The level is the same E_WARNING on both sides
 * for as long as a handler is installed, which collecting does.
 */
trait CapturesWarnings
{
    /**
     * @return array{0: mixed, 1: string[]} what the call returned, and what it said
     */
    protected function capturingWarnings(callable $call): array
    {
        return Diagnostics::collect($call);
    }

    /**
     * An imap_open() that fails answers false and raises the one warning
     * php_imap.c raises whatever the reason, naming the spec as given.
     */
    protected function assertOpenFails(string $spec, string $user, string $password, int $flags = 0, int $retries = 0): void
    {
        $this->assertSame(
            [false, ["imap_open(): Couldn't open stream {$spec}"]],
            $this->capturingWarnings(static fn () => imap_open($spec, $user, $password, $flags, $retries)),
        );
    }
}
