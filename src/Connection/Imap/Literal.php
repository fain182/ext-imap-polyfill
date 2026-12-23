<?php

namespace ImapPolyfill\Connection\Imap;

/**
 * A command argument sent as an RFC 3501 literal: its byte count says where
 * it ends, so it may hold anything, line breaks included.
 */
final class Literal
{
    public function __construct(public readonly string $bytes)
    {
    }

    /**
     * An IMAP string: quoted where a quoted string can carry the value, a
     * literal otherwise.
     */
    public static function unlessQuotable(#[\SensitiveParameter] string $value): string|self
    {
        return preg_match('/[^\x20-\x7E]/', $value) === 1
            ? new self($value)
            : '"'.addcslashes($value, '"\\').'"';
    }
}
