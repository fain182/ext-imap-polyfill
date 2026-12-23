<?php

namespace ImapPolyfill\Connection\Imap;

/**
 * The structured half of a response: atoms, numbers, strings and
 * parenthesized lists, as plain PHP values. NIL is null, a number an int, a
 * list an array, and everything else a string. A quoted "NIL" or "12" stays
 * the string it is.
 */
final class Data
{
    private int $segment = 0;

    private int $position = 0;

    /** @param non-empty-list<string> $segments */
    private function __construct(private readonly array $segments)
    {
    }

    /**
     * @param non-empty-list<string> $segments text and literals in turn: the
     *                                         text before each literal ends with the "{n}" announcing it
     *
     * @return list<mixed>
     */
    public static function parse(array $segments): array
    {
        $data = new self($segments);
        $values = [];

        while (($next = $data->peek()) !== '') {
            if ($next === ')') {
                throw new \RuntimeException('Unmatched parenthesis in server response');
            }

            $values[] = $data->value($next);
        }

        return $values;
    }

    /** The first character of the next value, or '' at the end of the response. */
    private function peek(): string
    {
        $text = $this->segments[$this->segment];
        $this->position += strspn($text, ' ', $this->position);

        return $text[$this->position] ?? '';
    }

    private function value(string $next): mixed
    {
        if ($next === '(') {
            return $this->list();
        }

        if ($next === '"') {
            return $this->quotedString();
        }

        // "~" marks a literal that may hold NUL (RFC 3516).
        return isset($this->segments[$this->segment + 1]) && $this->match('/\G~?\{\d+\}$/D') !== null
            ? $this->literal()
            : $this->atom();
    }

    /** @return list<mixed> */
    private function list(): array
    {
        $this->position++;
        $values = [];

        while (($next = $this->peek()) !== ')') {
            if ($next === '') {
                throw new \RuntimeException('Unterminated list in server response');
            }

            $values[] = $this->value($next);
        }

        $this->position++;

        return $values;
    }

    private function quotedString(): string
    {
        $quoted = $this->match('/\G"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"/s')
            ?? throw new \RuntimeException('Unterminated string in server response');

        return preg_replace('/\\\\(.)/s', '$1', substr($quoted, 1, -1))
            ?? throw new \RuntimeException('Unreadable string in server response');
    }

    private function literal(): string
    {
        $literal = $this->segments[$this->segment + 1];
        $this->segment += 2;
        $this->position = 0;

        return $literal;
    }

    /**
     * A FETCH item's section belongs to its name, spaces and parentheses
     * included: "BODY[HEADER.FIELDS (REFERENCES)]".
     */
    private function atom(): int|string|null
    {
        $atom = $this->match('/\GBODY\[[^\]]*+\](?:<\d+>)?/i')
            ?? $this->match('/\G[^ ()]++/')
            ?? throw new \RuntimeException('Unreadable server response');

        if (strcasecmp($atom, 'NIL') === 0) {
            return null;
        }

        // Digits an int does not give back as they were are not a number.
        return ctype_digit($atom) && (string) (int) $atom === $atom ? (int) $atom : $atom;
    }

    private function match(string $pattern): ?string
    {
        if (preg_match($pattern, $this->segments[$this->segment], $match, 0, $this->position) !== 1) {
            return null;
        }

        $this->position += strlen($match[0]);

        return $match[0];
    }
}
