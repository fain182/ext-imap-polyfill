<?php

namespace ImapPolyfill\Connection;

use ImapPolyfill\Connection\Imap\ImapConnection;
use ImapPolyfill\Connection\Imap\Literal;
use ImapPolyfill\Connection\Imap\Response;
use ImapPolyfill\Connection\Imap\SocketTransport;
use ImapPolyfill\Mailbox\MailboxSpec;
use ImapPolyfill\Message\BodyPart;
use ImapPolyfill\Message\Envelope;
use ImapPolyfill\Message\InternalDate;
use ImapPolyfill\Message\MailDate;
use ImapPolyfill\Message\MessageSummary;
use ImapPolyfill\Message\SearchKey;
use ImapPolyfill\Message\SearchProgram;
use ImapPolyfill\Message\SortCriterion;
use ImapPolyfill\Message\SortKeys;
use ImapPolyfill\Support\CommandArgument;
use ImapPolyfill\Support\ErrorStack;
use ImapPolyfill\Support\Timeouts;

/**
 * The ConnectionBackend an \IMAP\Connection speaks IMAP through: it builds
 * every command the polyfill needs and turns the responses into what the
 * imap_* layer consumes.
 *
 * The two are one class because for IMAP there is nothing in between: a
 * separate backend forwarding each of these methods under a second name
 * would only make readers learn which of the two names does something. The
 * POP3 side splits them (Pop3Backend over Pop3Protocol) because there the
 * backend has a job of its own — synthesizing the flags, the uids and the
 * searching that POP3 has no wire equivalent for.
 */
final class Protocol implements ConnectionBackend
{
    /** c-client's MAXCOMMAND, the longest message set it puts in one command. */
    private const MAX_SEQUENCE_LENGTH = 1000;

    private ?string $selectedFolder = null;

    private bool $selectedReadOnly = false;

    /** @var list<string> the flags the last real SELECT/EXAMINE advertised */
    private array $selectedFlags = [];

    public function __construct(
        private readonly ImapConnection $connection,
        private readonly string $host,
    ) {
    }

    /** Connects and logs in. */
    public static function dial(MailboxSpec $spec, #[\SensitiveParameter] Credentials $credentials): self
    {
        $encrypted = $spec->encryption() === 'ssl';

        $connection = new ImapConnection(SocketTransport::dial(
            $spec->host,
            $spec->port,
            $encrypted,
            !$spec->switches->novalidate,
            Timeouts::seconds(IMAP_OPENTIMEOUT),
            Timeouts::socketSeconds(),
        ));

        if (!$encrypted) {
            $connection->upgradeToTls($spec->switches->tls, $spec->switches->notls);
        }

        if ($credentials->anonymous) {
            // c-client offers the client's own host name as the
            // anonymous contact address (net_localhost).
            $connection->loginAnonymous(gethostname() ?: 'localhost');
        } else {
            $credentials->assertPlaintextLoginAllowed($connection->capabilities());
            LoginTrials::attempt(
                static function () use ($connection, $credentials): void {
                    $connection->login($credentials->user, $credentials->password);
                },
                static fn (): bool => $connection->hasSaidGoodbye(),
            );
        }

        // c-client clears its capability cache across authentication:
        // a server routinely advertises more to a logged-in client
        // than it did to a stranger, and the gated commands
        // (SORT, THREAD, QUOTA) read the second answer.
        $connection->forgetCapabilities();

        return new self($connection, $spec->host);
    }

    public function driverName(): string
    {
        return 'imap';
    }

    public function hasOverview(): bool
    {
        return true;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function upgradedToTls(): bool
    {
        return $this->connection->upgradedToTls();
    }

    /**
     * Selects the folder again whatever is already selected, which is what
     * imap_reopen() does even when it names the folder already open:
     * c-client sends the second SELECT (seen on the wire), and the server
     * clears \Recent for the session as RFC 3501 says a SELECT does.
     */
    public function reselectFolder(string $folder, bool $readOnly): FolderState
    {
        $this->selectedFolder = null;

        return $this->selectOrExamineFolder($folder, $readOnly);
    }

    public function unselect(): void
    {
        $this->selectedFolder = null;
        $this->connection->messages()->reset();

        // c-client sends it and never reads the answer (imap4r1.c,
        // imap_open), so a server refusing it, because nothing was
        // selected, leaves the error stack alone. A socket that is gone
        // still surfaces, as ConnectionClosedException.
        try {
            $this->connection->sendAndCollect('UNSELECT');
        } catch (CommandFailedException) {
        }
    }

    public function selectOrExamineFolder(string $folder, bool $readOnly): FolderState
    {
        // c-client selects a mailbox once and keeps it: the counts it reports
        // afterwards come from untagged responses arriving on whatever
        // command runs next, not from re-selecting. Re-selecting per call
        // costs a round trip on every single imap_* function, and against a
        // mailbox of any size that round trip is the dominant cost.
        if ($folder === $this->selectedFolder && $readOnly === $this->selectedReadOnly) {
            $messages = $this->connection->messages();

            if (($count = $messages->count()) !== null) {
                return new FolderState($count, $messages->recentCount(), flags: $this->selectedFlags);
            }
        }

        $messages = $this->connection->messages();
        $messages->reset();

        // The counts arrive as untagged EXISTS and RECENT, which the message
        // cache has already absorbed by the time the command completes.
        $responses = $this->connection->sendAndCollect(
            $readOnly ? 'EXAMINE' : 'SELECT',
            [Literal::unlessQuotable($folder)],
        );

        $flags = [];

        foreach ($responses as $response) {
            if ($response->keyword === 'FLAGS') {
                $advertised = $response->values()[0] ?? null;
                foreach (is_array($advertised) ? $advertised : [] as $flag) {
                    $flags[] = (string) $flag;
                }
            }
        }

        // An untagged EXISTS is required of a SELECT/EXAMINE response by both
        // IMAP4rev1 and IMAP4rev2, so its absence is a parse that went wrong
        // rather than a server being terse — and a folder that answers zero
        // messages reads as a working polyfill on an empty one.
        $count = $messages->count()
            ?? throw new \RuntimeException('no EXISTS in '.($readOnly ? 'EXAMINE' : 'SELECT').' response');

        $this->selectedFolder = $folder;
        $this->selectedReadOnly = $readOnly;
        $this->selectedFlags = $flags;

        return new FolderState($count, $messages->recentCount(), $flags);
    }

    /**
     * @return int[]
     */
    public function search(SearchProgram $program, UidMode $uidMode, ?string $charset = null): array
    {
        // imap_search() answers a program that asks for nothing but ALL from
        // the stream, without a command and without the charset, which is
        // never looked at: its "silly ALL or seq-only search" branch.
        if (self::onlyAll($program)) {
            $count = $this->connection->messages()->count();

            if ($uidMode === UidMode::Msgno && $count !== null) {
                return $count === 0 ? [] : range(1, $count);
            }

            $table = $this->uidTable();

            return $uidMode === UidMode::Uid ? $table->uids() : array_keys($table->byMsgno());
        }

        $tokens = self::searchTokens($program);
        $command = $uidMode === UidMode::Uid ? 'UID SEARCH' : 'SEARCH';

        // CHARSET comes before the criteria, as in c-client's imap_search():
        // without it the server has no way to read a term whose bytes fall
        // outside ASCII, and answers BAD rather than searching.
        if ($charset !== null && $charset !== '') {
            $tokens = ['CHARSET', self::astring($charset), ...$tokens];
        }

        // A server may spread the answer over several SEARCH responses, and
        // c-client reports the ids of each to mm_searched() as it reads it.
        $ids = [];

        foreach ($this->connection->sendAndCollect($command, $tokens) as $response) {
            if ($response->keyword === 'SEARCH') {
                array_push($ids, ...array_map('intval', $response->values()));
            }
        }

        return $ids;
    }

    /**
     * Server-side sort, the way c-client's imap_sort() issues it: "UID SORT"
     * or "SORT", the caller's charset or US-ASCII, and the search program the
     * results are drawn from ("ALL" when imap_sort() got no criteria).
     *
     * Returns null when the server rejects the command outright (BAD), which
     * is c-client's cue to sort locally instead.
     *
     * @return int[]|null
     */
    public function sort(string $program, string $charset, ?SearchProgram $search, UidMode $uidMode): ?array
    {
        $ids = $this->delegated(
            $uidMode === UidMode::Uid ? 'UID SORT' : 'SORT',
            'SORT',
            ["({$program})", self::astring($charset), ...self::searchTokens($search)],
        );

        return $ids === null ? null : array_map('intval', $ids);
    }

    /**
     * Server-side threading, issued the way c-client's imap_thread_work()
     * does: "UID THREAD" or "THREAD", the algorithm name as a bare atom, the
     * caller's charset or US-ASCII, and the search program.
     *
     * Returns the nested id groups of the untagged THREAD response as plain
     * arrays — "(1)(2 3 (4)(5))" comes back as [[1], [2, 3, [4], [5]]] —
     * leaving the tree shaping to Message\ThreadBuilder. Null when the
     * server rejects the command, c-client's cue to thread locally.
     *
     * @return array<int, mixed>|null
     */
    public function thread(string $algorithm, string $charset, ?SearchProgram $search, UidMode $uidMode): ?array
    {
        return $this->delegated(
            $uidMode === UidMode::Uid ? 'UID THREAD' : 'THREAD',
            'THREAD',
            [$algorithm, self::astring($charset), ...self::searchTokens($search)],
        );
    }

    /**
     * The two commands c-client hands the whole job to the server for, and
     * the one refusal it takes for an answer: a BAD is the server saying it
     * cannot do this, which is imap_sort()/imap_thread()'s cue to do it
     * locally instead (imap4r1.c). Every other failure is a failure.
     *
     * Null for that BAD; otherwise the untagged response's values, which the
     * caller reads as the ids or the tree it asked for.
     *
     * @param list<string|Literal> $arguments
     *
     * @return list<mixed>|null
     */
    private function delegated(string $command, string $responseType, array $arguments): ?array
    {
        try {
            $responses = $this->connection->sendAndCollect($command, $arguments);
        } catch (CommandFailedException $e) {
            if ($e->status() !== 'BAD') {
                throw $e;
            }

            return null;
        }

        foreach ($responses as $response) {
            if ($response->keyword === $responseType) {
                return $response->values();
            }
        }

        return [];
    }

    /**
     * @param string[] $items
     * @param int[] $ids
     *
     * @return array<int, mixed>
     */
    public function fetch(array $items, array $ids, ?int $to, UidMode $uidMode): array
    {
        if ($to === null) {
            return $this->fetchMessages($ids, $items, $uidMode);
        }

        $from = (int) reset($ids);

        return $this->fetchSet($from.':'.$to, $items, $uidMode, static fn (int $id): bool => $id >= $from && $id <= $to);
    }

    /**
     * Read off the message cache the way c-client's mail_uid() reads it off
     * the stream: only the messages whose uid is not yet known are asked
     * for, which after the first call is none, or the few an EXISTS has
     * since added.
     */
    public function uidTable(): UidTable
    {
        $messages = $this->connection->messages();

        // Nothing selected, so nothing cached to read or fill.
        if ($messages->count() === null) {
            /** @var array<int, int> $uids */
            $uids = $this->fetchSet('1:*', ['UID'], UidMode::Msgno, static fn (int $msgno): bool => true);

            return new UidTable($uids);
        }

        try {
            $this->learnUids();
        } catch (\RuntimeException $e) {
            ErrorStack::push($e->getMessage());
        }

        return $messages->uidTable();
    }

    /**
     * Asks for the uids not yet known. The answer may bring an EXISTS with
     * it, for messages it was not asked about: those are asked for in turn.
     */
    private function learnUids(): void
    {
        $messages = $this->connection->messages();
        $last = 0;

        // An empty folder has no uids, and asking it for the ones it has is
        // itself an error on some servers ("1:*" over nothing).
        while (($unknown = array_filter($messages->unknownUids(), static fn (int $msgno): bool => $msgno > $last)) !== []) {
            $last = end($unknown);

            $this->fetchUids(reset($unknown).':'.$last);
        }
    }

    public function holdsUid(int $uid): bool
    {
        $messages = $this->connection->messages();

        if ($messages->hasLearnedUid($uid)) {
            return true;
        }

        if ($messages->unknownUids() === []) {
            return false;
        }

        try {
            $this->fetchUids((string) $uid, UidMode::Uid);
        } catch (\RuntimeException $e) {
            if (!$messages->hasLearnedUid($uid)) {
                throw $e;
            }
        }

        return $messages->hasLearnedUid($uid);
    }

    /** readFetch() learns the uids: those a failure cut off do not take the others with them. */
    private function fetchUids(string $set, UidMode $uidMode = UidMode::Msgno): void
    {
        $this->readFetch($set, ['UID'], $uidMode, static function (): void {
        });
    }

    public function uids(array $msgnos): array
    {
        $messages = $this->connection->messages();
        $unknown = array_values(array_filter($msgnos, static fn (int $msgno): bool => $messages->uid($msgno) === null));

        if ($unknown !== []) {
            try {
                array_map($this->fetchUids(...), self::sequenceSets($unknown));
            } catch (\RuntimeException $e) {
                ErrorStack::push($e->getMessage());
            }
        }

        $uids = [];
        foreach ($msgnos as $msgno) {
            $uids[$msgno] = $messages->uid($msgno) ?? 0;
        }

        return $uids;
    }

    /**
     * @param string[] $args sequence set, item, flags
     */
    public function store(string $command, array $args): void
    {
        [$sequence, $item, $flags] = $args;

        $this->connection->sendAndCollect($command, [$sequence, $item, self::parenthesize($flags)]);
    }

    /** imap_send()'s FLAGS argument: parentheses only where the caller gave none. */
    private static function parenthesize(string $flags): string
    {
        $flags = trim($flags);

        return str_starts_with($flags, '(') ? $flags : '('.$flags.')';
    }

    /**
     * @return list<ListedFolder>
     */
    public function folders(string $reference, string $pattern): array
    {
        return $this->folderList('LIST', $reference, $pattern);
    }

    /**
     * @return list<ListedFolder>
     */
    public function subscribedFolders(string $reference, string $pattern): array
    {
        return $this->folderList('LSUB', $reference, $pattern);
    }

    public function copy(string $sequence, string $folder, UidMode $uidMode): void
    {
        $this->connection->sendAndCollect(
            $uidMode === UidMode::Uid ? 'UID COPY' : 'COPY',
            [$sequence, Literal::unlessQuotable($folder)],
        );
    }

    public function noop(): void
    {
        $this->connection->sendAndCollect('NOOP');
    }

    public function expunge(): void
    {
        $this->connection->sendAndCollect('EXPUNGE');
    }

    public function disconnect(): void
    {
        $this->connection->disconnect();
    }

    public function createFolder(string $name): void
    {
        $this->connection->sendAndCollect('CREATE', [Literal::unlessQuotable($name)]);
    }

    public function deleteFolder(string $name): void
    {
        $this->connection->sendAndCollect('DELETE', [Literal::unlessQuotable($name)]);
    }

    public function renameFolder(string $from, string $to): void
    {
        $this->connection->sendAndCollect('RENAME', [Literal::unlessQuotable($from), Literal::unlessQuotable($to)]);
    }

    public function subscribeFolder(string $name): void
    {
        $this->connection->sendAndCollect('SUBSCRIBE', [Literal::unlessQuotable($name)]);
    }

    public function unsubscribeFolder(string $name): void
    {
        $this->connection->sendAndCollect('UNSUBSCRIBE', [Literal::unlessQuotable($name)]);
    }

    public function appendMessage(string $folder, string $message, ?string $flags, ?string $internalDate): void
    {
        $tokens = [Literal::unlessQuotable($folder)];

        if ($flags !== null) {
            $tokens[] = self::parenthesize($flags);
        }

        // imap_append_single() reads the date and writes its own: a day of
        // week in front, say, is dropped rather than sent for the server to
        // refuse.
        if ($internalDate !== null) {
            $date = MailDate::parse($internalDate) ?? throw new \RuntimeException('Bad date in append');
            $tokens[] = '"'.$date->toInternalDate().'"';
        }

        $tokens[] = new Literal($message);

        $this->connection->sendAndCollect('APPEND', $tokens);
    }

    public function fetchBodyStructure(int $messageNum, bool $byUid): BodyPart
    {
        $data = $this->fetch(['BODYSTRUCTURE'], [$messageNum], null, $byUid ? UidMode::Uid : UidMode::Msgno);

        // No response for the message is the server saying it is not
        // there, which the caller answers for; fetchSet() has already
        // refused one that came back without the item asked for.
        if (!isset($data[$messageNum])) {
            throw new MessageNotFoundException('message not found: '.$messageNum);
        }

        $structure = $data[$messageNum];

        if (!is_array($structure)) {
            throw new \RuntimeException('BODYSTRUCTURE in FETCH response is not a list');
        }

        return BodyPart::fromBodyStructure($structure);
    }

    /**
     * imap_fetch()'s FT_NEEDENV request, in its order: beside ENVELOPE, the
     * header text of what ENVELOPE has no slot for. c-client's list names
     * Newsgroups, Followup-To and the Content-* fields too; References is
     * the one an envelope here carries.
     */
    public function eachSummary(array $ids, UidMode $uidMode, \Closure $each): void
    {
        $messages = $this->connection->messages();
        $handOn = static function (int $id, array $message) use ($each, $uidMode, $messages): void {
            $each($id, new MessageSummary(
                (int) ($message['UID'] ?? ($uidMode === UidMode::Uid ? $id : $messages->uid($id)) ?? 0),
                self::flagList($message['FLAGS'] ?? []),
                (string) ($message['INTERNALDATE'] ?? InternalDate::UNREAD),
                (int) ($message['RFC822.SIZE'] ?? 0),
                array_key_exists('ENVELOPE', $message)
                    ? self::envelope($message['ENVELOPE'], (string) ($message['BODY[HEADER.FIELDS (REFERENCES)]'] ?? ''))
                    : null,
            ));
        };

        $unread = $this->fetchEach(
            $ids,
            ['UID', 'ENVELOPE', 'BODY.PEEK[HEADER.FIELDS (REFERENCES)]', 'INTERNALDATE', 'RFC822.SIZE', 'FLAGS'],
            $uidMode,
            $handOn,
        );

        foreach ($unread as $id) {
            $handOn($id, []);
        }
    }

    public function flagsAndSizes(array $msgnos): array
    {
        $read = array_fill_keys($msgnos, ['flags' => [], 'size' => 0]);

        $this->fetchEach(
            $msgnos,
            ['FLAGS', 'RFC822.SIZE'],
            UidMode::Msgno,
            static function (int $msgno, array $message) use (&$read): void {
                $read[$msgno] = ['flags' => self::flagList($message['FLAGS'] ?? []), 'size' => (int) ($message['RFC822.SIZE'] ?? 0)];
            },
        );

        return $read;
    }

    /**
     * @return list<string>
     */
    private static function flagList(mixed $flags): array
    {
        if (!is_array($flags) || !array_is_list($flags) || array_filter($flags, 'is_string') !== $flags) {
            throw new \RuntimeException('FLAGS in FETCH response is not a list of flags');
        }

        return $flags;
    }

    /**
     * imap_sort()'s pass 1: of the messages to sort, only those the cache
     * cannot yet answer for are fetched, envelopes included only when the
     * criterion reads one. Each answer becomes its keys as it is read, so
     * what a whole folder's envelopes would weigh is never held at once.
     */
    public function sortKeys(array $msgnos, SortCriterion $criterion): array
    {
        $messages = $this->connection->messages();
        $missing = $messages->withoutSortKeys($msgnos, $criterion);

        if ($missing !== []) {
            $fast = ['UID', 'INTERNALDATE', 'RFC822.SIZE'];
            $this->fetchEach(
                $missing,
                $criterion->needsEnvelope() ? [...$fast, 'ENVELOPE'] : $fast,
                UidMode::Msgno,
                static function (int $msgno, array $message) use ($messages): void {
                    $internalDate = (string) ($message['INTERNALDATE'] ?? InternalDate::UNREAD);
                    $size = (int) ($message['RFC822.SIZE'] ?? 0);

                    $messages->learnSortKeys($msgno, array_key_exists('ENVELOPE', $message)
                        ? SortKeys::withEnvelope(self::envelope($message['ENVELOPE'], ''), $internalDate, $size)
                        : SortKeys::fast($internalDate, $size));
                },
            );
        }

        return $messages->sortKeys($msgnos);
    }

    private static function envelope(mixed $envelope, string $referencesHeader): Envelope
    {
        if ($envelope !== null && !is_array($envelope)) {
            throw new \RuntimeException('ENVELOPE in FETCH response is not a list');
        }

        return Envelope::fromImap($envelope, $referencesHeader);
    }

    /**
     * @param string[] $items
     *
     * @return array<string, int>
     */
    public function folderStatus(string $folder, array $items): array
    {
        $responses = $this->connection->sendAndCollect('STATUS', [
            Literal::unlessQuotable($folder),
            '('.implode(' ', $items).')',
        ]);

        $status = [];
        foreach ($responses as $response) {
            if ($response->keyword !== 'STATUS') {
                continue;
            }

            // "* STATUS <mailbox> (<item> <value>...)"
            $data = $response->values()[1] ?? null;
            foreach (is_array($data) ? self::pairs($data) : [] as $name => $value) {
                $status[strtolower($name)] = (int) $value;
            }

            break;
        }

        return $status;
    }

    /**
     * RFC 4314 GETACL. The mailbox goes out as an astring, verbatim: like
     * COPY and unlike APPEND/STATUS, c-client hands it to the wire without
     * parsing a "{host}" prefix off it.
     *
     * @return array<string, string> identifier => rights
     */
    public function getAcl(string $mailbox): array
    {
        $this->ensureAclCapability();

        $responses = $this->connection->sendAndCollect('GETACL', [self::astring($mailbox)]);

        $acl = [];
        foreach ($responses as $response) {
            if ($response->keyword !== 'ACL') {
                continue;
            }

            // "* ACL <mailbox> <identifier> <rights> [<identifier> <rights>...]"
            $values = $response->values();
            for ($i = 1; $i + 2 <= count($values); $i += 2) {
                $acl[(string) $values[$i]] = (string) $values[$i + 1];
            }
        }

        return $acl;
    }

    public function setAcl(string $mailbox, string $id, string $rights): void
    {
        $this->ensureAclCapability();

        $this->connection->sendAndCollect('SETACL', [
            self::astring($mailbox),
            self::astring($id),
            self::astring($rights),
        ]);
    }

    /** A server that does not answer CAPABILITY has none, as in imap_capability(). */
    public function hasCapability(string $capability): bool
    {
        try {
            return $this->isAdvertised($capability);
        } catch (\RuntimeException $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }
    }

    private function isAdvertised(string $capability): bool
    {
        return in_array($capability, $this->connection->capabilities(), true);
    }

    /**
     * GETQUOTAROOT answers with the same untagged QUOTA responses as GETQUOTA
     * (plus a QUOTAROOT line this polyfill doesn't surface, since ext-imap's
     * callback only fires on QUOTA).
     *
     * @return array<int, array{name: string, usage: int, limit: int}>
     */
    public function getQuota(string $quotaRoot): array
    {
        return $this->quotaCommand('GETQUOTA', $quotaRoot);
    }

    /**
     * @return array<int, array{name: string, usage: int, limit: int}>
     */
    public function getQuotaRoot(string $mailbox): array
    {
        return $this->quotaCommand('GETQUOTAROOT', $mailbox);
    }

    public function setQuota(string $quotaRoot, int $mailboxSize): void
    {
        $this->ensureQuotaCapability();

        $this->connection->sendAndCollect('SETQUOTA', [
            Literal::unlessQuotable($quotaRoot),
            "(STORAGE {$mailboxSize})",
        ]);
    }

    /**
     * c-client's LEVELACL gate (imap_acl_work), the ACL twin of the quota
     * one below, down to the message it logs.
     */
    private function ensureAclCapability(): void
    {
        if (!$this->isAdvertised('ACL')) {
            throw new \RuntimeException('ACL not available on this IMAP server');
        }
    }

    /**
     * c-client's LEVELQUOTA gate: without the capability no command is sent
     * and this exact message lands on the error stack.
     */
    private function ensureQuotaCapability(): void
    {
        if (!$this->isAdvertised('QUOTA')) {
            throw new \RuntimeException('Quota not available on this IMAP server');
        }
    }

    /**
     * A FETCH of the messages named one by one, as c-client sends one: runs
     * of consecutive ids written as ranges, and a set that still would not
     * fit MAXCOMMAND split over several commands (imap_send()'s SEQUENCE
     * argument). A whole folder is one short line that way, where a comma
     * list of it runs past the line length servers accept.
     *
     * @param int[] $ids
     * @param string[] $items
     *
     * @return array<int, mixed>
     */
    private function fetchMessages(array $ids, array $items, UidMode $uidMode): array
    {
        $named = array_flip($ids);
        $byId = [];

        foreach (self::sequenceSets($ids) as $set) {
            $byId += $this->fetchSet($set, $items, $uidMode, static fn (int $id): bool => isset($named[$id]));
        }

        return $byId;
    }

    /**
     * fetchMessages() where a message that cannot be had is no failure of the
     * others: each one goes to $each with the items that arrived, as soon as
     * it has them all and otherwise at the end, and what went wrong to the
     * error stack. A server may refuse a whole set for one
     * message of it, so those a refusal left out are asked for again one by
     * one, as c-client does.
     *
     * @param list<int> $ids
     * @param list<string> $items
     * @param \Closure(int, array<string, mixed>): void $each
     *
     * @return list<int> the messages nothing arrived for
     */
    private function fetchEach(array $ids, array $items, UidMode $uidMode, \Closure $each): array
    {
        $wanted = self::answerNames($items);
        $missing = array_fill_keys($ids, true);
        $partial = [];
        $handOn = static function (int $id, array $message) use ($each, &$missing): void {
            unset($missing[$id]);
            $each($id, $message);
        };

        $file = static function (int $id, array $pairs) use ($wanted, $handOn, &$missing, &$partial): void {
            if (!isset($missing[$id])) {
                return;
            }

            $message = array_merge($partial[$id] ?? [], $pairs);

            if (array_diff($wanted, array_keys($message)) === []) {
                unset($partial[$id]);
                $handOn($id, $message);
            } else {
                $partial[$id] = $message;
            }
        };
        $refused = false;
        $fetch = function (string $set) use ($items, $uidMode, $file, &$refused): void {
            try {
                $this->readFetch($set, $items, $uidMode, $file);
            } catch (CommandFailedException $e) {
                ErrorStack::push($e->getMessage());
                $refused = true;
            }
        };

        try {
            array_map($fetch, self::sequenceSets($ids));

            if ($refused && count($ids) > 1) {
                array_map($fetch, array_map(strval(...), array_keys($missing)));
            }
        } catch (ConnectionClosedException $e) {
            ErrorStack::push($e->getMessage());
        }

        // Not before the last command: a response may name a message that is
        // yet to be asked for, with a flag another session changed.
        foreach ($partial as $id => $message) {
            $handOn($id, $message);
        }

        return array_keys($missing);
    }

    /**
     * @param int[] $ids
     *
     * @return string[]
     */
    private static function sequenceSets(array $ids): array
    {
        $ranges = [];
        $first = $last = null;

        foreach ($ids as $id) {
            if ($last !== null && $id === $last + 1) {
                $last = $id;

                continue;
            }

            if ($first !== null) {
                $ranges[] = $first === $last ? (string) $first : $first.':'.$last;
            }

            $first = $last = $id;
        }

        if ($first !== null) {
            $ranges[] = $first === $last ? (string) $first : $first.':'.$last;
        }

        $sets = [];
        $set = '';

        foreach ($ranges as $range) {
            if ($set !== '' && strlen($set) + 1 + strlen($range) > self::MAX_SEQUENCE_LENGTH) {
                $sets[] = $set;
                $set = '';
            }

            $set .= ($set === '' ? '' : ',').$range;
        }

        if ($set !== '') {
            $sets[] = $set;
        }

        return $sets;
    }

    /**
     * A single requested item collapses to its scalar value per id instead of
     * a one-key array, the shape the imap_* layer has always consumed.
     *
     * c-client never reads a FETCH response as the answer to the command in
     * flight: imap_parse_unsolicited() files every one under the message it
     * names, item by item, and the caller then reads its own message's
     * cache. So a FETCH for a message nobody asked about — a flag change
     * another session made, volunteered mid-command as RFC 3501 §7 allows —
     * answers nothing here either, and two responses for one message add up
     * rather than the second replacing the first. A message that was asked
     * for and came back without an item it was asked for is the server
     * breaking its contract, not a value to make up: the wrappers report it
     * as they report any other failed command.
     *
     * @param string[] $items
     * @param \Closure(int): bool $asked whether the set sent names this id
     *
     * @return array<int, mixed>
     */
    private function fetchSet(string $set, array $items, UidMode $uidMode, \Closure $asked): array
    {
        $byId = [];
        $this->readFetch($set, $items, $uidMode, static function (int $id, array $pairs) use ($asked, &$byId): void {
            if ($asked($id)) {
                $byId[$id] = array_merge($byId[$id] ?? [], $pairs);
            }
        });

        $wanted = self::answerNames($items);
        $result = [];
        foreach ($byId as $id => $pairs) {
            $result[$id] = $this->fetched($id, $pairs, $wanted);
        }

        return $result;
    }

    /**
     * Sends the FETCH, and hands $each every FETCH response as it is read,
     * whichever message it names. A uid it carries is learned, asked for or
     * not, as imap_parse_unsolicited() files it.
     *
     * @param string[] $items
     * @param \Closure(int, array<string, mixed>): void $each
     */
    private function readFetch(string $set, array $items, UidMode $uidMode, \Closure $each): void
    {
        $messages = $this->connection->messages();

        $this->connection->sendAndEach(
            $uidMode === UidMode::Uid ? 'UID FETCH' : 'FETCH',
            [$set, '('.implode(' ', $items).')'],
            static function (Response $response) use ($uidMode, $each, $messages): void {
                if ($response->keyword !== 'FETCH') {
                    return;
                }

                $data = $response->values()[0] ?? null;
                if (!is_array($data)) {
                    return;
                }

                $pairs = self::pairs($data);

                if (isset($pairs['UID'])) {
                    $messages->learnUid((int) $response->number, (int) $pairs['UID']);
                }

                // An unsolicited FETCH carries no UID even during a UID FETCH,
                // which leaves it naming no message this command is about.
                $id = $uidMode === UidMode::Uid
                    ? (isset($pairs['UID']) ? (int) $pairs['UID'] : null)
                    : $response->number;

                if ($id !== null) {
                    $each($id, $pairs);
                }
            },
        );
    }

    /**
     * BODY.PEEK[...] is a request-only spelling; the server answers with the
     * plain BODY[...] name.
     *
     * @param string[] $items
     *
     * @return list<string>
     */
    private static function answerNames(array $items): array
    {
        return array_map(static fn (string $item): string => str_replace('.PEEK[', '[', self::itemName($item)), array_values($items));
    }

    /**
     * @param array<string, mixed> $pairs
     * @param list<string> $wanted
     */
    private function fetched(int $id, array $pairs, array $wanted): mixed
    {
        // imap_parse_header() runs rfc822_parse_msg() over a message's
        // header text whenever it arrives, to merge it into the cached
        // envelope, and the address complaints land on the error stack
        // even though the ENVELOPE answer wins. c-client parses it only
        // the first time a connection sees it; this parses it every
        // time, which is what the extension does on a fresh connection.
        foreach (['RFC822.HEADER', 'BODY[HEADER]'] as $header) {
            if (is_string($pairs[$header] ?? null)) {
                Envelope::fromHeader($pairs[$header], $this->host());
            }
        }

        foreach ($wanted as $item) {
            if (!array_key_exists($item, $pairs)) {
                throw new \RuntimeException("FETCH response for {$id} lacks {$item}");
            }
        }

        return count($wanted) === 1 ? $pairs[$wanted[0]] : $pairs;
    }

    /**
     * imap_parse_unsolicited() passes a LIST or LSUB response on only when
     * it opens with its attribute list and goes on to a name; one that does
     * not is not a folder it reports, so it is not one here either.
     *
     * @return list<ListedFolder>
     */
    private function folderList(string $command, string $reference, string $pattern): array
    {
        $responses = $this->connection->sendAndCollect($command, [Literal::unlessQuotable($reference), Literal::unlessQuotable($pattern)]);

        $result = [];
        foreach ($responses as $response) {
            if ($response->keyword !== $command) {
                continue;
            }

            [$attributes, $delimiter, $name] = $response->values() + [null, null, null];

            if (!is_array($attributes) || is_array($delimiter) || $name === null || is_array($name)) {
                continue;
            }

            $result[] = new ListedFolder(
                (string) $name,
                $delimiter === null ? null : (string) $delimiter,
                array_map('strval', $attributes),
            );
        }

        return $result;
    }

    /**
     * @return array<int, array{name: string, usage: int, limit: int}>
     */
    private function quotaCommand(string $command, string $argument): array
    {
        $this->ensureQuotaCapability();

        $responses = $this->connection->sendAndCollect($command, [Literal::unlessQuotable($argument)]);

        $resources = [];
        foreach ($responses as $response) {
            if ($response->keyword !== 'QUOTA') {
                continue;
            }

            // "* QUOTA <root> (<name> <usage> <limit>...)"
            $triple = $response->values()[1] ?? null;
            if (!is_array($triple)) {
                continue;
            }

            for ($i = 0; $i + 3 <= count($triple); $i += 3) {
                $resources[] = [
                    'name' => (string) $triple[$i],
                    'usage' => (int) $triple[$i + 1],
                    'limit' => (int) $triple[$i + 2],
                ];
            }
        }

        return $resources;
    }

    /**
     * An astring the way c-client's imap_send_astring() writes one: bare when
     * every character is an ATOM-CHAR, quoted otherwise. Sending "US-ASCII"
     * quoted where c-client sends it bare is enough for a strict server (e.g.
     * GreenMail) to reject the whole command.
     */
    private static function onlyAll(SearchProgram $program): bool
    {
        foreach ($program->criteria as $criterion) {
            if ($criterion->key !== SearchKey::All) {
                return false;
            }
        }

        return true;
    }

    /**
     * The search program as SEARCH, SORT and THREAD carry it, written from
     * the parsed criteria the way imap_send_spgm() writes c-client's: each
     * keyword in capitals, each value as an IMAP string, each date as
     * imap_send_sdate() prints it. No program, or one that names nothing, is
     * "ALL". The keywords keep the caller's order rather than c-client's
     * fixed one; a SEARCH is an AND, and the order changes nothing it finds.
     *
     * @return list<string|Literal>
     */
    private static function searchTokens(?SearchProgram $program): array
    {
        $tokens = [];

        foreach ($program === null ? [] : $program->criteria as $criterion) {
            $tokens[] = $criterion->key->value;

            if ($criterion->argument !== null) {
                $tokens[] = $criterion->key->takesDate() ? $criterion->argument : self::searchString($criterion->argument);
            }
        }

        return $tokens === [] ? ['ALL'] : $tokens;
    }

    /**
     * imap_send_astring(): an atom where nothing in the value needs more, a
     * quoted string for the empty value or an atom special, and a literal
     * for anything a quoted string cannot carry — 8-bit bytes, NUL, CR, LF,
     * and the quote and backslash IMAP2 had no escape for. A control
     * character goes out as a literal too, where c-client quotes it: both
     * spell the same string.
     */
    private static function searchString(string $value): string|Literal
    {
        if (preg_match('/[\x00-\x1F\x7F-\xFF"\\\\]/', $value) === 1) {
            return new Literal($value);
        }

        if ($value === '' || preg_match('/[ (){*%]/', $value) === 1) {
            return '"'.$value.'"';
        }

        return $value;
    }

    private static function astring(string $value): string|Literal
    {
        CommandArgument::assertOneCommand($value);

        return preg_match('/^[^\x00-\x20\x7F(){%*"\\\\\]]+$/', $value) === 1 ? $value : Literal::unlessQuotable($value);
    }

    /**
     * Walks a FETCH/STATUS data list as item-name/value pairs.
     *
     * @param list<mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function pairs(array $data): array
    {
        $pairs = [];

        for ($i = 0, $count = count($data); $i < $count; $i += 2) {
            if (!is_scalar($data[$i])) {
                throw new \RuntimeException('Data item in server response has no name');
            }

            // An item the server sent no value for reads as NIL. c-client
            // raises nothing here either: each item's parser is handed
            // whatever text follows, empty included.
            $pairs[self::itemName((string) $data[$i])] = $data[$i + 1] ?? null;
        }

        return $pairs;
    }

    /**
     * The one spelling an item is looked up under. c-client capitalizes the
     * name before it compares it (imap_parse_unsolicited()), and the field
     * names in a HEADER.FIELDS section are astrings, which a server may
     * quote whatever the command did, as Courier does.
     */
    private static function itemName(string $item): string
    {
        return str_replace('"', '', strtoupper($item));
    }
}
