<?php

namespace ImapPolyfill\Connection;

use ImapPolyfill\Message\SortCriterion;
use ImapPolyfill\Message\SortKeys;

/**
 * The selected folder's messages as c-client's stream cache holds them: one
 * entry per message number, each carrying its uid and its sort keys once
 * those are known.
 *
 * Nothing here is ever invalidated, only edited, by the same events that
 * edit c-client's cache (mail_exists(), mail_expunged()): a selection starts
 * it over, EXISTS grows it with entries whose uid is not yet known, EXPUNGE
 * takes out the entry it names and closes the gap. That is what keeps
 * message number k and the uid held at k describing the same message
 * whatever arrived in between.
 */
final class MessageCache
{
    /** @var list<?int>|null uid per message, in message-number order, null where not yet known; null until a count arrives */
    private ?array $uids = null;

    /** @var list<?SortKeys> per message, in message-number order, beside $uids */
    private array $sortKeys = [];

    private int $recent = 0;

    /** What uidTable() last built, until an edit makes it stale. */
    private ?UidTable $table = null;

    public function reset(): void
    {
        $this->uids = null;
        $this->sortKeys = [];
        $this->recent = 0;
        $this->table = null;
    }

    public function exists(int $count): void
    {
        $held = $this->uids ?? [];

        if ($this->uids !== null && $count === count($held)) {
            return;
        }

        $this->table = null;
        $this->uids = $count >= count($held)
            ? array_pad($held, $count, null)
            : array_slice($held, 0, $count);
        $this->sortKeys = $count >= count($held)
            ? array_pad($this->sortKeys, $count, null)
            : array_slice($this->sortKeys, 0, $count);
    }

    public function recent(int $count): void
    {
        $this->recent = $count;
    }

    public function expunged(int $msgno): void
    {
        $held = count($this->uids ?? []);

        if ($this->uids === null || $msgno < 1 || $msgno > $held) {
            throw new \RuntimeException("Expunge of non-existent message {$msgno} of {$held}");
        }

        $this->table = null;
        array_splice($this->uids, $msgno - 1, 1);
        array_splice($this->sortKeys, $msgno - 1, 1);
    }

    /**
     * Null until the folder has reported how many messages it holds since
     * it was selected.
     */
    public function count(): ?int
    {
        return $this->uids === null ? null : count($this->uids);
    }

    public function recentCount(): int
    {
        return $this->recent;
    }

    /**
     * The message numbers whose uid is not yet known, lowest first.
     *
     * @return list<int>
     */
    public function unknownUids(): array
    {
        // A table is only kept once every uid is known.
        if ($this->table !== null) {
            return [];
        }

        $unknown = [];
        foreach ($this->counted() as $index => $uid) {
            if ($uid === null) {
                $unknown[] = $index + 1;
            }
        }

        return $unknown;
    }

    /**
     * Null where the uid is not yet known, as for a message the folder does
     * not hold.
     */
    public function uid(int $msgno): ?int
    {
        return $this->counted()[$msgno - 1] ?? null;
    }

    /**
     * Whether a message is known to have this uid, others being unknown or not.
     *
     * @phpstan-impure
     */
    public function hasLearnedUid(int $uid): bool
    {
        return in_array($uid, $this->counted(), true);
    }

    public function learnUid(int $msgno, int $uid): void
    {
        if ($this->uids !== null && array_key_exists($msgno - 1, $this->uids) && $this->uids[$msgno - 1] !== $uid) {
            $this->table = null;
            $this->uids[$msgno - 1] = $uid;
        }
    }

    /**
     * Of these messages, the ones whose sort keys cannot yet answer for the
     * criterion — the sequence imap_sort() builds before it fetches.
     *
     * @param list<int> $msgnos
     *
     * @return list<int>
     */
    public function withoutSortKeys(array $msgnos, SortCriterion $criterion): array
    {
        $this->counted();

        return array_values(array_filter(
            $msgnos,
            fn (int $msgno): bool => !($this->sortKeys[$msgno - 1] ?? null)?->serves($criterion),
        ));
    }

    public function learnSortKeys(int $msgno, SortKeys $keys): void
    {
        if (array_key_exists($msgno - 1, $this->sortKeys)) {
            $this->sortKeys[$msgno - 1] = $keys;
        }
    }

    /**
     * The keys of these messages, those of an empty message for one no fetch
     * has answered for: mail_sort_loadcache() makes an entry for each message
     * to sort before it reads any.
     *
     * @param list<int> $msgnos
     *
     * @return array<int, SortKeys> by message number
     */
    public function sortKeys(array $msgnos): array
    {
        $keys = [];
        foreach ($msgnos as $msgno) {
            if (array_key_exists($msgno - 1, $this->sortKeys)) {
                $keys[$msgno] = $this->sortKeys[$msgno - 1] ?? SortKeys::unread();
            }
        }

        return $keys;
    }

    /**
     * The folder's uid table, a uid not known being 0 in it. Built once per
     * state of the cache when every uid is known: imap_uid() is routinely
     * called once per message, and each call asks this.
     */
    public function uidTable(): UidTable
    {
        if ($this->table !== null) {
            return $this->table;
        }

        $byMsgno = [];
        foreach ($this->counted() as $index => $uid) {
            $byMsgno[$index + 1] = $uid ?? 0;
        }

        $table = new UidTable($byMsgno);

        if (!in_array(0, $byMsgno, true)) {
            $this->table = $table;
        }

        return $table;
    }

    /**
     * The entries, for a question that only has an answer once the folder
     * has said how many messages it holds. Before that there is no folder
     * to ask about, not an empty one — which is what reading null as []
     * would answer.
     *
     * @return list<?int>
     */
    private function counted(): array
    {
        return $this->uids ?? throw new \LogicException('the uids of a folder asked for before its message count arrived');
    }
}
