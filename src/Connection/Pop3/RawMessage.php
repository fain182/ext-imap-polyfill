<?php

namespace ImapPolyfill\Connection\Pop3;

use ImapPolyfill\Address\Address;
use ImapPolyfill\Message\Envelope;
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
    private readonly string $headerBlock;

    private readonly string $body;

    /** @var array<string, string>|null lazily parsed, memoized on first access */
    private ?array $fields = null;

    private ?Envelope $envelope = null;

    public function __construct(private readonly string $raw)
    {
        // The header ends at the first empty CRLF line, which may be the
        // very first one. A bare LF ends no line here.
        $lastField = strpos($raw, "\r\n\r\n");
        $headerSize = match (true) {
            str_starts_with($raw, "\r\n") => 2,
            $lastField === false => strlen($raw),
            default => $lastField + 4,
        };

        $this->headerBlock = substr($raw, 0, $headerSize);
        $this->body = substr($raw, $headerSize);
    }

    public function getRaw(): string
    {
        return $this->raw;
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
        return $this->fields ??= RawHeaderFields::parse($this->headerBlock)->toArray();
    }

    /**
     * Built once, as c-client keeps the ENVELOPE in the message cache: what
     * a malformed address list logs is logged the first time only.
     */
    public function getEnvelope(): Envelope
    {
        return $this->envelope ?? $this->parseEnvelope();
    }

    public function hasEnvelope(): bool
    {
        return $this->envelope !== null;
    }

    /** Parses the envelope even where there is one, and logs again what is malformed in it. */
    public function parseEnvelope(): Envelope
    {
        return $this->envelope = Envelope::fromHeader($this->headerBlock, Address::MISSING_HOST);
    }
}
