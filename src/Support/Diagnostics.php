<?php

namespace ImapPolyfill\Support;

/**
 * What reaches the caller's error handler: the warnings php_imap.c raises,
 * and none of what a PHP builtin says while the polyfill calls it.
 *
 * "@" only lowers error_reporting() for the call: a handler that does not
 * honour it — most of the ones a framework installs — still receives the
 * warning, which is one the real extension never raises, about a failure
 * the polyfill reports in its own words.
 */
final class Diagnostics
{
    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    public static function discard(callable $call): mixed
    {
        return self::collect($call)[0];
    }

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return array{0: T, 1: list<string>} what the call returned, and the messages it raised
     */
    public static function collect(callable $call): array
    {
        $messages = [];
        set_error_handler(static function (int $errno, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        });

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return [$result, $messages];
    }

    /**
     * Raises a warning of the extension's, as E_WARNING wherever a handler
     * is listening.
     *
     * trigger_error() only takes the E_USER_* levels, so the handler is
     * called here instead of by PHP, and uninstalled for as long as it runs,
     * as PHP does: what it raises itself is not handed back to it. One that
     * answers false is asking for PHP's own reporting, and gets it before
     * being installed again, so that it is not asked a second time; that
     * report, and the one made when nobody is listening, is the
     * E_USER_WARNING userland can raise. The levels a handler was registered
     * for cannot be read back, so one registered for other levels only is
     * called all the same.
     */
    public static function warn(string $message): void
    {
        $handler = set_error_handler(null);

        try {
            if ($handler !== null && $handler(E_WARNING, $message, ...self::callSite()) !== false) {
                return;
            }

            trigger_error($message, E_USER_WARNING);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Where the caller called the imap_* function: the file and line PHP
     * hands a handler for a warning raised by an internal function. With no
     * caller's code on the stack, as in a function PHP calls by name at
     * shutdown, PHP has neither and says so in these words.
     *
     * @return array{0: string, 1: int}
     */
    private static function callSite(): array
    {
        $package = dirname(__DIR__) . DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['file'], $frame['line']) && !str_starts_with($frame['file'], $package)) {
                return [$frame['file'], $frame['line']];
            }
        }

        return ['Unknown', 0];
    }
}
