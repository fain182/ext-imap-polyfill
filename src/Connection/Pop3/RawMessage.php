<?php

namespace ImapPolyfill\Connection\Pop3;

use ImapPolyfill\Message\RawHeaderFields;

/**
 * A RETR'd message, split into header and body once at construction time.
 * Shared by every POP3-side consumer that needs the split or the parsed
 * header fields (Pop3Backend's own FETCH emulation, MimeBody,
 * Pop3SearchEvaluator) — each of those otherwise ends up parsing the same
 * message's headers independently.
 */
final class RawMessage
{
    private readonly string $header;

    private readonly string $headerBlock;

    private readonly string $body;

    /** @var array<string, string>|null lazily parsed, memoized on first access */
    private ?array $fields = null;

    public function __construct(private readonly string $raw)
    {
        $pos = preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;

        if ($pos === null) {
            $this->header = $raw;
            $this->headerBlock = $raw;
            $this->body = '';
        } else {
            $this->header = substr($raw, 0, $pos);
            $this->headerBlock = substr($raw, 0, $pos + strlen($m[0][0]));
            $this->body = substr($raw, $pos + strlen($m[0][0]));
        }
    }

    public function getRaw(): string
    {
        return $this->raw;
    }

    public function getRawHeader(): string
    {
        return $this->header;
    }

    /**
     * The header as c-client hands it out: through the empty line that ends
     * it, which netmsg_slurp() counts into the header's size, so that header
     * and body put end to end are the message again. A message with no
     * empty line is all header.
     */
    public function getHeaderBlock(): string
    {
        return $this->headerBlock;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, string> lowercase header name => value
     */
    public function getHeaders(): array
    {
        return $this->fields ??= RawHeaderFields::parse($this->header)->toArray();
    }
}
