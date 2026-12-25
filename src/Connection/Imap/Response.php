<?php

namespace ImapPolyfill\Connection\Imap;

/**
 * One line from the server: "* 3 EXISTS", "* OK [ALERT] ...", "TAG1 NO ...",
 * "+ go ahead".
 *
 * What follows the keyword is kept as it came, and read as structured data
 * only by values(). A status response carries text for a human, in which a
 * parenthesis or a brace means nothing, so it must never be parsed: text()
 * is all there is to it, as for c-client.
 */
final class Response
{
    private const STATUSES = ['OK', 'NO', 'BAD', 'BYE', 'PREAUTH'];

    /**
     * @param string $tag "*" for an untagged response, "+" for a continuation
     * @param int|null $number the message number or count before the keyword
     * @param string $keyword in capitals; empty for a continuation
     * @param non-empty-list<string> $segments what follows, in the form Data::parse() reads
     */
    private function __construct(
        public readonly string $tag,
        public readonly ?int $number,
        public readonly string $keyword,
        private readonly array $segments,
    ) {
    }

    /**
     * Reads one response off the wire, literals included.
     */
    public static function read(Transport $transport): self
    {
        $line = $transport->readLine();
        [$tag, $rest] = self::split($line);

        if ($tag === '+') {
            return new self($tag, null, '', [$rest]);
        }

        [$keyword, $data] = self::split($rest);
        $number = null;

        if ($tag === '*' && ctype_digit($keyword)) {
            $number = (int) $keyword;
            [$keyword, $data] = self::split($data);
        }

        $keyword = strtoupper($keyword);
        $segments = [$data];

        if (!in_array($keyword, self::STATUSES, true)) {
            while (preg_match('/\{(\d+)\}$/D', $data, $announced) === 1) {
                $segments[] = $transport->readBytes((int) $announced[1]);
                $segments[] = $data = $transport->readLine();
            }
        }

        return new self($tag, $number, $keyword, $segments);
    }

    public function isUntagged(): bool
    {
        return $this->tag === '*';
    }

    public function isContinuation(): bool
    {
        return $this->tag === '+';
    }

    public function isStatus(): bool
    {
        return in_array($this->keyword, self::STATUSES, true);
    }

    /** What follows the keyword, untouched: a status response's text. */
    public function text(): string
    {
        return implode('', $this->segments);
    }

    /**
     * What follows the keyword, as Data::parse() reads it.
     *
     * @return list<mixed>
     */
    public function values(): array
    {
        return Data::parse($this->segments);
    }

    /** @return array{0: string, 1: string} */
    private static function split(string $line): array
    {
        $length = strcspn($line, ' ');

        return [substr($line, 0, $length), substr($line, $length + 1)];
    }
}
