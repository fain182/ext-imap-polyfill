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
     * called here instead of by PHP. One that answers false is asking for
     * PHP's own reporting, and gets it with no handler installed, so that it
     * is not asked a second time; that report, and the one made when nobody
     * is listening, is the E_USER_WARNING userland can raise. The levels a
     * handler was registered for cannot be read back, so one that excluded
     * E_WARNING is called all the same.
     */
    public static function warn(string $message): void
    {
        $handler = set_error_handler(null);
        restore_error_handler();

        if ($handler !== null) {
            [$file, $line] = self::callSite();

            if ($handler(E_WARNING, $message, $file, $line) !== false) {
                return;
            }
        }

        set_error_handler(null);

        try {
            trigger_error($message, E_USER_WARNING);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Where the caller called the imap_* function: the file and line PHP
     * hands a handler for a warning raised by an internal function.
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

        throw new \LogicException('A warning is raised on behalf of a caller outside this package.');
    }
}
