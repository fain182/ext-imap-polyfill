<?php

namespace ImapPolyfill\Message;

/**
 * One message's entry in c-client's sort cache (CH_SORTCACHE): every key
 * imap_sort() can order by, worked out once and kept for as long as the
 * message is, which is what makes a second sort of the same folder cost
 * nothing. The envelope keys are absent until a sort needed them, as
 * imap_sort() fetches envelopes only for a criterion that reads one.
 */
final class SortKeys
{
    private function __construct(
        private readonly int $arrival,
        private readonly int $size,
        private readonly ?EnvelopeSortKeys $envelope,
    ) {
    }

    public static function fast(string $internalDate, int $size): self
    {
        return new self(SortKey::arrival($internalDate), $size, null);
    }

    /** Of a message the server did not hand over, which is sorted all the same. */
    public static function unread(): self
    {
        return self::fast(InternalDate::UNREAD, 0);
    }

    public static function withEnvelope(Envelope $envelope, string $internalDate, int $size): self
    {
        $arrival = SortKey::arrival($internalDate);

        return new self($arrival, $size, EnvelopeSortKeys::of($envelope, $arrival));
    }

    public function serves(SortCriterion $criterion): bool
    {
        return !$criterion->needsEnvelope() || $this->envelope !== null;
    }

    public function key(SortCriterion $criterion): int|string
    {
        return match ($criterion) {
            SortCriterion::Arrival => $this->arrival,
            SortCriterion::Size => $this->size,
            SortCriterion::Date => $this->envelope()->date,
            SortCriterion::From => $this->envelope()->from,
            SortCriterion::To => $this->envelope()->to,
            SortCriterion::Cc => $this->envelope()->cc,
            SortCriterion::Subject => $this->envelope()->subject,
        };
    }

    /** An envelope that was asked for and never came sorts as an empty one. */
    private function envelope(): EnvelopeSortKeys
    {
        return $this->envelope ?? EnvelopeSortKeys::of(Envelope::empty(), $this->arrival);
    }
}
