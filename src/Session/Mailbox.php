<?php

namespace ImapPolyfill\Session;

use ImapPolyfill\Connection\FolderState;
use ImapPolyfill\Connection\MessageNotFoundException;
use ImapPolyfill\Connection\UidMode;
use ImapPolyfill\Connection\UidTable;
use ImapPolyfill\Mailbox\MailboxReference;
use ImapPolyfill\Mailbox\MalformedSpec;
use ImapPolyfill\Mailbox\Service;
use ImapPolyfill\Message\BodyStructure;
use ImapPolyfill\Message\Envelope;
use ImapPolyfill\Message\HeaderInfo;
use ImapPolyfill\Message\HeadersLine;
use ImapPolyfill\Message\MessageSequence;
use ImapPolyfill\Message\MessageSummary;
use ImapPolyfill\Message\Overview;
use ImapPolyfill\Message\SearchProgram;
use ImapPolyfill\Message\SortCriterion;
use ImapPolyfill\Message\SortKey;
use ImapPolyfill\Message\ThreadBuilder;
use ImapPolyfill\Message\ThreadMessage;
use ImapPolyfill\Support\Diagnostics;
use ImapPolyfill\Support\ErrorStack;

/**
 * Operations on the mailbox currently selected on an open \IMAP\Connection:
 * searching, fetching, flagging, and appending messages within it.
 */
final class Mailbox
{
    /** mail.h's SE_NOSERVER. */
    private const SE_NOSERVER = 0x10;

    /** The pattern php_imap.c holds imap_append()'s $internal_date to, unanchored as it is there. */
    private const INTERNAL_DATE = '/[0-3][0-9]-((Jan)|(Feb)|(Mar)|(Apr)|(May)|(Jun)|(Jul)|(Aug)|(Sep)|(Oct)|(Nov)|(Dec))-[0-9]{4} [0-2][0-9]:[0-5][0-9]:[0-5][0-9] [+-][0-9]{4}/';

    public function __construct(private readonly \IMAP\Connection $connection)
    {
    }

    /**
     * @return int[]|false
     */
    public function search(string $criteria, int $flags, ?string $charset): array|false
    {
        if ($flags !== 0 && ($flags & ~(SE_UID | SE_FREE)) !== 0) {
            throw new \ValueError('imap_search(): Argument #3 ($flags) must be a bitmask of SE_FREE, and SE_UID');
        }

        $uidMode = UidMode::fromFlags($flags, SE_UID);

        $this->connection->ensureOpen();

        // c-client parses the criteria into a SEARCHPGM before anything goes
        // out, and a keyword its struct has no field for fails the search
        // rather than reaching a server that might have understood it.
        try {
            $program = SearchProgram::parse($criteria);
        } catch (\RuntimeException $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        // Nothing to look through: c-client answers from the count it
        // holds rather than asking, so no SEARCH goes out and a folder
        // that has gone away is not an error, just empty.
        $status = $this->selectedFolder();

        if ($status === false || $status->exists < 1) {
            return false;
        }

        try {
            $ids = $this->connection->backend()->search($program, $uidMode, $charset);
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        if ($ids === []) {
            return false;
        }

        return array_map('intval', $ids);
    }

    /**
     * Selects the folder and answers its status, or false when
     * $messageNum is past the end of it.
     *
     * c-client checks the number against the count it already holds and
     * answers from that: past the end is simply absent, so no FETCH goes
     * out and nothing reaches the error stack — it warns instead, naming
     * the function the caller entered through. A UID is not a position in
     * the folder, so it is not checked this way. A selection that fails
     * outright is another matter, and is reported as any failure is.
     */
    private function selectionCovering(int $messageNum, UidMode $uidMode, string $function): FolderState|false
    {
        $status = $this->selectedFolder();

        if ($status === false) {
            return false;
        }

        if ($uidMode !== UidMode::Uid && $messageNum > $status->exists) {
            return $this->absent($function, $uidMode);
        }

        return $status;
    }

    /**
     * The selected folder as c-client holds it, or false with the failure
     * on the error stack. Says nothing about any particular message.
     */
    private function selectedFolder(): FolderState|false
    {
        try {
            return $this->connection->selectOrExamine();
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }
    }

    /**
     * The message is not there. c-client answers that from the cache it
     * already holds rather than from a failed FETCH, so php_imap.c warns
     * (php_error_docref) and leaves the error stack alone.
     *
     * Always false, so callers can `return $this->absent(...)` whatever
     * they return alongside it. Declared bool because a standalone false
     * return type needs PHP 8.2 and this package supports 8.1.
     *
     * @return false
     */
    private function absent(string $function, UidMode $uidMode): bool
    {
        Diagnostics::warn(
            $uidMode === UidMode::Uid
                ? "{$function}(): UID does not exist"
                : "{$function}(): Bad message number",
        );

        return false;
    }

    /**
     * Whether the folder has no message with this uid.
     *
     * c-client settles that from the uid cache it already holds, before it
     * builds any command, so a uid that is not there is answered as absent
     * however malformed the rest of the call was. This is the same question
     * asked the other way round.
     *
     * With the connection lost before this uid was read, or its FETCH
     * refused, mail_msgno() answers 0 as for a uid that is not there. The
     * reason is on the error stack then: $failure, where that is what made
     * the caller ask.
     */
    private function uidIsAbsent(int $uid, FolderState $selection, ?\Throwable $failure = null): bool
    {
        // An empty folder has no uids, and asking it for the ones it has is
        // itself an error on some servers ("1:*" over nothing). Counted from
        // the selection, which follows every untagged EXISTS, an APPEND's
        // into this folder included, as c-client's nmsgs does.
        if ($selection->exists < 1) {
            return true;
        }

        try {
            return !$this->connection->backend()->holdsUid($uid);
        } catch (\RuntimeException $e) {
            ErrorStack::push(($failure ?? $e)->getMessage());

            return true;
        }
    }

    /**
     * One FETCH item for one message, which is the whole of what
     * imap_body(), imap_fetchbody(), imap_fetchmime(), imap_fetchheader()
     * and imap_savebody() ask the server for.
     *
     * The message being absent is answered as absence rather than as
     * failure, in the two shapes a server reports it: an empty response,
     * and — because a UID was never checked against the count up front —
     * a rejected FETCH whose uid the folder turns out not to have.
     */
    private function fetchItem(int $messageNum, string $item, UidMode $uidMode, string $function): string|false
    {
        $selection = $this->selectionCovering($messageNum, $uidMode, $function);

        if ($selection === false) {
            return false;
        }

        try {
            $data = $this->connection->backend()->fetch([$item], [$messageNum], null, $uidMode);
        } catch (\Throwable $e) {
            return $this->answerFailedFetch($e, $messageNum, $uidMode, $selection, $function);
        }

        if (!array_key_exists($messageNum, $data)) {
            return $this->absent($function, $uidMode);
        }

        // Every item asked for here is an nstring, and NIL is a legal
        // answer to it: c-client caches no text, and hands back "".
        return (string) $data[$messageNum];
    }

    /**
     * Any failure but the uid being absent, a lost connection included, is
     * an empty string with the reason on the stack: imap_msgdata() and
     * imap_structure() hand it to mm_log(), and every mail_fetch_*() goes on
     * to answer "".
     */
    private function answerFailedFetch(\Throwable $failure, int $messageNum, UidMode $uidMode, FolderState $selection, string $function): string|false
    {
        if ($uidMode === UidMode::Uid && $this->uidIsAbsent($messageNum, $selection, $failure)) {
            return $this->absent($function, $uidMode);
        }

        ErrorStack::push($failure->getMessage());

        return '';
    }

    public function fetchHeader(int $messageNum, int $flags): string|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_fetchheader(): Argument #2 ($message_num) must be greater than 0');
        }

        if ($flags !== 0 && ($flags & ~(FT_UID | FT_PREFETCHTEXT | FT_INTERNAL)) !== 0) {
            throw new \ValueError('imap_fetchheader(): Argument #3 ($flags) must be a bitmask of FT_UID, FT_PREFETCHTEXT, and FT_INTERNAL');
        }

        return $this->fetchItem($messageNum, 'RFC822.HEADER', UidMode::fromFlags($flags, FT_UID), 'imap_fetchheader');
    }

    public function headerInfo(int $messageNum, int $fromLength = 0, int $subjectLength = 0): \stdClass|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_headerinfo(): Argument #2 ($message_num) must be greater than 0');
        }

        // 1024 is c-client's MAILTMPLEN, the buffer php_imap.c formats into.
        if ($fromLength < 0 || $fromLength > 1024) {
            throw new \ValueError('imap_headerinfo(): Argument #3 ($from_length) must be between 0 and 1024');
        }

        if ($subjectLength < 0 || $subjectLength > 1024) {
            throw new \ValueError('imap_headerinfo(): Argument #4 ($subject_length) must be between 0 and 1024');
        }

        if ($this->selectionCovering($messageNum, UidMode::Msgno, 'imap_headerinfo') === false) {
            return false;
        }

        $summary = null;

        try {
            $this->connection->backend()->eachSummary(
                [$messageNum],
                UidMode::Msgno,
                static function (int $msgno, MessageSummary $fetched) use (&$summary): void {
                    $summary = $fetched;
                },
            );
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        if ($summary?->envelope === null) {
            return false;
        }

        return HeaderInfo::build(
            $summary->envelope,
            $summary->flags,
            $summary->internalDate,
            (string) $summary->size,
            $messageNum,
            $fromLength,
            $subjectLength,
        );
    }

    /**
     * @return \stdClass[]|false
     */
    public function fetchOverview(string $sequence, int $flags): array|false
    {
        if ($flags !== 0 && ($flags & ~FT_UID) !== 0) {
            throw new \ValueError('imap_fetch_overview(): Argument #3 ($flags) must be FT_UID or 0');
        }

        $uidMode = UidMode::fromFlags($flags, FT_UID);

        $this->connection->ensureOpen();

        try {
            $status = $this->connection->selectOrExamine();
            $exists = $status->exists;

            $protocol = $this->connection->backend();
            $set = MessageSequence::parse($sequence);

            // c-client settles the set before anything goes out: against the
            // count it holds for message numbers, and against the uids it
            // holds for uids, which is why a uid range costs the folder
            // rather than the range.
            $folder = $uidMode === UidMode::Uid ? $protocol->uidTable() : new UidTable([]);
            $ids = $uidMode === UidMode::Uid
                ? $set->uids($folder)
                : $set->messageNumbers($exists);

            if ($ids === []) {
                return [];
            }

            $built = [];
            $protocol->eachSummary(
                $ids,
                $uidMode,
                static function (int $id, MessageSummary $summary) use (&$built, $uidMode, $folder): void {
                    if ($summary->envelope === null) {
                        return;
                    }

                    $built[$id] = Overview::build(
                        $summary->envelope,
                        $summary->flags,
                        $summary->internalDate,
                        $summary->size,
                        $summary->uid,
                        $uidMode === UidMode::Uid ? $folder->msgnoOf($id) : $id,
                    );
                },
            );
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            // Observed real ext-imap behavior: a broken connection yields an
            // empty result set here, not false (unlike most other fetch
            // functions in this file).
            return [];
        }

        return self::inOrderAsked($ids, $built);
    }

    public function fetchStructure(int $messageNum, int $flags): \stdClass|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_fetchstructure(): Argument #2 ($message_num) must be greater than 0');
        }

        if ($flags !== 0 && ($flags & ~FT_UID) !== 0) {
            throw new \ValueError('imap_fetchstructure(): Argument #3 ($flags) must be FT_UID or 0');
        }

        $uidMode = UidMode::fromFlags($flags, FT_UID);

        $selection = $this->selectionCovering($messageNum, $uidMode, 'imap_fetchstructure');

        if ($selection === false) {
            return false;
        }

        try {
            $parsed = $this->connection->backend()->fetchBodyStructure($messageNum, (bool) ($flags & FT_UID));
        } catch (MessageNotFoundException) {
            return $this->absent('imap_fetchstructure', $uidMode);
        } catch (\Throwable $e) {
            if ($this->answerFailedFetch($e, $messageNum, $uidMode, $selection, 'imap_fetchstructure') === '') {
                Diagnostics::warn('imap_fetchstructure(): No body information available');
            }

            return false;
        }

        return BodyStructure::build($parsed);
    }

    public function fetchBody(int $messageNum, string $section, int $flags): string|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_fetchbody(): Argument #2 ($message_num) must be greater than 0');
        }

        if ($flags !== 0 && ($flags & ~(FT_UID | FT_PEEK | FT_INTERNAL)) !== 0) {
            throw new \ValueError('imap_fetchbody(): Argument #4 ($flags) must be a bitmask of FT_UID, FT_PEEK, and FT_INTERNAL');
        }

        return $this->fetchSection($messageNum, $section, $flags, 'imap_fetchbody');
    }

    /**
     * The body of one section, for the two functions that fetch one:
     * imap_fetchbody() and imap_savebody(), which warn under their own name
     * when the message is not there.
     */
    private function fetchSection(int $messageNum, string $section, int $flags, string $function): string|false
    {
        $uidMode = UidMode::fromFlags($flags, FT_UID);
        // mail_fetch_body()'s "kludge for old section 0 header": "0" is the
        // message's own header, and a section ending in ".0" is the header
        // of the message attached as the part in front of it. The test is
        // c-client's strstr(), so the first ".0" has to be the last thing
        // in the section, and ".0" alone ties the section off empty, which
        // is the message's own header again.
        if ($section === '.0') {
            $section = '0';
        }

        $attachedIn = strlen($section) > 2 && strpos($section, '.0') === strlen($section) - 2
            ? substr($section, 0, -2)
            : null;
        $wireSection = match (true) {
            $section === '0' => 'HEADER',
            $attachedIn !== null => $attachedIn.'.HEADER',
            default => $section,
        };

        // Asked here and again inside fetchItem() below, because the probe
        // between the two must not run for a message that is not there: it
        // would report the server's refusal where the caller is owed the
        // warning naming the message. Settling it twice costs nothing — the
        // selection is cached, and a message that is absent has answered and
        // returned before the second one.
        $selection = $this->selectionCovering($messageNum, $uidMode, $function);

        if ($selection === false) {
            return false;
        }

        // Past the empty section (the whole message), mail_body() reads a
        // section as part numbers and nothing else, so HEADER, TEXT or
        // 1.MIME never reach the wire: mail_fetch_body() answers an empty
        // string for them.
        if ($section !== '' && preg_match('/^\d+(?:\.\d+)*$/', $section) !== 1) {
            return '';
        }

        // A numbered section may not be there at all, and c-client answers
        // that from the structure rather than from the server: asking for
        // part 2 of a message that has one part is an empty string, not
        // the body over again. It has to be settled before the body is
        // asked for, not after — a server that cannot read the message at
        // all still owes the same empty string, and one of the fixtures
        // refuses the FETCH outright when the charset means nothing to it.
        //
        // Section 1 is the exception worth making: every structure has
        // one, so the answer is known without asking, and it is the
        // section every caller reaches for first.
        if (!in_array($wireSection, ['', '1', 'HEADER'], true)) {
            try {
                $structure = $this->connection->backend()->fetchBodyStructure($messageNum, $uidMode === UidMode::Uid);
            } catch (MessageNotFoundException) {
                return $this->absent($function, $uidMode);
            } catch (\Throwable $e) {
                return $this->answerFailedFetch($e, $messageNum, $uidMode, $selection, $function);
            }

            $part = BodyStructure::resolveSection($structure, $attachedIn ?? $wireSection);

            // mail_fetch_header() answers "" for a part that is not there
            // or is not a message/rfc822.
            if ($part === null || ($attachedIn !== null && !$part->isEmbeddedMessage())) {
                return '';
            }
        }

        return $this->fetchItem($messageNum, self::bodyItem($wireSection, $flags), $uidMode, $function);
    }

    /**
     * BODY[section], asked for without marking the message \Seen when the
     * caller passed FT_PEEK.
     */
    private static function bodyItem(string $section, int $flags): string
    {
        return ($flags & FT_PEEK) ? "BODY.PEEK[{$section}]" : "BODY[{$section}]";
    }

    public function fetchMime(int $messageNum, string $section, int $flags): string|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_fetchmime(): Argument #2 ($message_num) must be greater than 0');
        }

        if ($flags !== 0 && ($flags & ~(FT_UID | FT_PEEK | FT_INTERNAL)) !== 0) {
            throw new \ValueError('imap_fetchmime(): Argument #4 ($flags) must be a bitmask of FT_UID, FT_PEEK, and FT_INTERNAL');
        }

        return $this->fetchItem(
            $messageNum,
            self::bodyItem("{$section}.MIME", $flags),
            UidMode::fromFlags($flags, FT_UID),
            'imap_fetchmime',
        );
    }

    public function bodyStruct(int $messageNum, string $section): \stdClass|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_bodystruct(): Argument #2 ($message_num) must be greater than 0');
        }

        // c-client's mail_body() indexes a single BODYSTRUCTURE fetch by
        // section, unlike imap_fetchbody(): there is no msgno/uid
        // equivalent of BODYSTRUCTURE for one section, so this is always
        // a msgno, never a uid (no FT_UID here, unlike imap_fetchbody()).
        if ($this->selectionCovering($messageNum, UidMode::Msgno, 'imap_bodystruct') === false) {
            return false;
        }

        try {
            $parsed = $this->connection->backend()->fetchBodyStructure($messageNum, false);
        } catch (MessageNotFoundException) {
            return $this->absent('imap_bodystruct', UidMode::Msgno);
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        $node = BodyStructure::resolveSection($parsed, $section);

        if ($node === null) {
            return false;
        }

        return BodyStructure::populate($node);
    }

    /**
     * @param resource|string $file
     */
    public function saveBody(mixed $file, int $messageNum, string $section, int $flags): bool
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_savebody(): Argument #3 ($message_num) must be greater than 0');
        }

        if ($flags !== 0 && ($flags & ~(FT_UID | FT_PEEK | FT_INTERNAL)) !== 0) {
            throw new \ValueError('imap_savebody(): Argument #5 ($flags) must be a bitmask of FT_UID, FT_PEEK, and FT_INTERNAL');
        }

        $uidMode = UidMode::fromFlags($flags, FT_UID);

        // Settled before the destination is touched, the way c-client
        // settles it: from the counts and the uid table it already holds.
        // Opening first would truncate a file the caller asked to fill with
        // a message that was never there.
        $selection = $this->selectionCovering($messageNum, $uidMode, 'imap_savebody');

        if ($selection === false) {
            return false;
        }

        if ($uidMode === UidMode::Uid && $this->uidIsAbsent($messageNum, $selection)) {
            return $this->absent('imap_savebody', $uidMode);
        }

        $isResource = is_resource($file);
        if ($isResource) {
            $handle = $file;
        } else {
            // php_stream_open_wrapper() is called with REPORT_ERRORS, so the
            // extension reports a path it cannot open the way fopen() does,
            // under its own name.
            [$handle, $warnings] = Diagnostics::collect(static fn () => fopen((string) $file, 'wb'));

            foreach ($warnings as $warning) {
                Diagnostics::warn((string) preg_replace('/^fopen\(/', 'imap_savebody(', $warning));
            }

            if ($handle === false) {
                return false;
            }
        }

        // A section that isn't there is written as nothing and still counts
        // as success — ext-imap's C implementation never looks at what
        // mail_fetchbody_full() produced. A message that isn't there is a
        // different answer: that one is settled before any of this, and
        // false is what it gets.
        $body = $this->fetchSection($messageNum, $section, $flags, 'imap_savebody');

        if ($body === false) {
            if (!$isResource) {
                fclose($handle);
            }

            return false;
        }

        fwrite($handle, $body);

        if (!$isResource) {
            fclose($handle);
        }

        return true;
    }

    public function body(int $messageNum, int $flags): string|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_body(): Argument #2 ($message_num) must be greater than 0');
        }

        if (($flags & ~(FT_UID | FT_PEEK | FT_INTERNAL)) !== 0) {
            throw new \ValueError('imap_body(): Argument #3 ($flags) must be a bitmask of FT_UID, FT_PEEK, and FT_INTERNAL');
        }

        return $this->fetchItem(
            $messageNum,
            self::bodyItem('TEXT', $flags),
            UidMode::fromFlags($flags, FT_UID),
            'imap_body',
        );
    }

    public function copy(string $sequence, string $folder, int $options): bool
    {
        $this->connection->ensureOpen();

        if (($options & ~(CP_UID | CP_MOVE)) !== 0) {
            throw new \ValueError('imap_mail_copy(): Argument #4 ($flags) must be a bitmask of CP_UID, and CP_MOVE');
        }

        return $this->copyTo($sequence, $folder, $options);
    }

    public function move(string $sequence, string $folder, int $options): bool
    {
        $this->connection->ensureOpen();

        if (($options & ~CP_UID) !== 0) {
            throw new \ValueError('imap_mail_move(): Argument #4 ($flags) must be CP_UID or 0');
        }

        return $this->copyTo($sequence, $folder, $options | CP_MOVE);
    }

    private function copyTo(string $sequence, string $folder, int $options): bool
    {
        $uidMode = UidMode::fromFlags($options, CP_UID);

        try {
            $this->connection->selectOrExamine();
            // Unlike APPEND and STATUS, c-client's COPY sends the mailbox
            // argument verbatim on the wire — a "{host}folder" spec is not
            // unwrapped and simply names a nonexistent folder server-side.
            $this->connection->backend()->copy($sequence, $folder, $uidMode);
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        // c-client's CP_MOVE predates the IMAP MOVE extension: it marks
        // the source messages \Deleted after copying and leaves the
        // expunge to the caller. Its answer is the COPY's alone: a STORE
        // the server refuses only reaches the error stack.
        if ($options & CP_MOVE) {
            $this->storeFlags($sequence, '\\Deleted', $uidMode, '+FLAGS.SILENT');
        }

        return true;
    }

    public function uid(int $messageNum): int|false
    {
        $this->connection->ensureOpen();

        if ($messageNum < 1) {
            throw new \ValueError('imap_uid(): Argument #2 ($message_num) must be greater than 0');
        }

        try {
            if ($messageNum <= $this->connection->selectOrExamine()->exists) {
                return $this->connection->backend()->uidTable()->uidOf($messageNum);
            }
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        // Raised past the catch: what the caller's handler throws on it is
        // the caller's, not a failure to record.
        Diagnostics::warn('imap_uid(): Bad message number');

        return false;
    }

    public function msgno(int $messageUid): int
    {
        $this->connection->ensureOpen();

        if ($messageUid < 1) {
            throw new \ValueError('imap_msgno(): Argument #2 ($message_uid) must be greater than 0');
        }

        $status = $this->selectedFolder();

        if ($status === false || $status->exists < 1) {
            return 0;
        }

        try {
            $folder = $this->connection->backend()->uidTable();

            return $folder->holds($messageUid) ? $folder->msgnoOf($messageUid) : 0;
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return 0;
        }
    }

    public function setFlagFull(string $sequence, string $flag, int $options): bool
    {
        $this->connection->ensureOpen();

        if (($options & ~ST_UID) !== 0) {
            throw new \ValueError('imap_setflag_full(): Argument #4 ($options) must be ST_UID or 0');
        }

        return $this->storeFlags($sequence, $flag, UidMode::fromFlags($options, ST_UID), '+FLAGS.SILENT');
    }

    public function clearFlagFull(string $sequence, string $flag, int $options): bool
    {
        $this->connection->ensureOpen();

        if (($options & ~ST_UID) !== 0) {
            throw new \ValueError('imap_clearflag_full(): Argument #4 ($options) must be ST_UID or 0');
        }

        return $this->storeFlags($sequence, $flag, UidMode::fromFlags($options, ST_UID), '-FLAGS.SILENT');
    }

    /**
     * Always true, whatever the server said: php_imap.c's
     * imap_setflag_full/imap_clearflag_full return RETURN_TRUE
     * unconditionally, having thrown away mail_setflag_full()'s void.
     */
    private function storeFlags(string $sequence, string $flag, UidMode $uidMode, string $item): bool
    {
        $command = $uidMode === UidMode::Uid ? 'UID STORE' : 'STORE';

        try {
            $this->connection->selectOrExamine();
            $this->connection->backend()->store($command, [$sequence, $item, $flag]);
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());
        }

        return true;
    }

    public function expunge(): bool
    {
        $this->connection->ensureOpen();

        try {
            $this->connection->selectOrExamine();
            $this->connection->backend()->expunge();
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());
        }

        return true;
    }

    public function append(string $folder, string $message, ?string $options, ?string $internalDate): bool
    {
        if ($internalDate !== null && preg_match(self::INTERNAL_DATE, $internalDate) !== 1) {
            Diagnostics::warn('imap_append(): Internal date not correctly formatted');
            $internalDate = null;
        }

        $this->connection->ensureOpen();

        try {
            $folderName = MailboxReference::ofFolder($folder, Service::from($this->connection->backend()->driverName()))->bareReference;
        } catch (MalformedSpec) {
            ErrorStack::push(MalformedSpec::of($folder, 'append to mailbox')->getMessage());

            return false;
        }

        try {
            $this->connection->backend()->appendMessage($folderName, $message, $options, $internalDate);
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @return string[]
     */
    public function headers(): array
    {
        $this->connection->ensureOpen();

        try {
            $status = $this->connection->selectOrExamine();
            $exists = $status->exists;

            if ($exists === 0) {
                return [];
            }

            $ids = range(1, $exists);
            $userFlags = $this->connection->userFlags();
            $built = [];
            $this->connection->backend()->eachSummary(
                $ids,
                UidMode::Msgno,
                static function (int $msgno, MessageSummary $summary) use (&$built, $userFlags): void {
                    $built[$msgno] = HeadersLine::build(
                        $summary->envelope ?? Envelope::empty(),
                        $summary->flags,
                        $summary->internalDate,
                        $summary->size,
                        $msgno,
                        $userFlags,
                    );
                },
            );
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return [];
        }

        return self::inOrderAsked($ids, $built);
    }

    /**
     * @return int[]|false
     */
    public function sort(int $criteria, bool $reverse, int $flags, ?string $searchCriteria, ?string $charset): array|false
    {
        $this->connection->ensureOpen();

        $criterion = SortCriterion::tryFromConstant($criteria)
            ?? throw new \ValueError('imap_sort(): Argument #2 ($criteria) must be one of the SORT* constants');

        if ($flags && ($flags & ~(SE_UID | SE_NOPREFETCH)) !== 0) {
            throw new \ValueError('imap_sort(): Argument #4 ($flags) must be a bitmask of SE_UID, and SE_NOPREFETCH');
        }

        // The sort's own search criteria go through the same mail_criteria()
        // as imap_search()'s, and a keyword it cannot build fails the sort
        // outright rather than sorting the whole folder instead.
        try {
            $program = $searchCriteria !== null ? SearchProgram::parse($searchCriteria) : null;
        } catch (\RuntimeException $e) {
            ErrorStack::push($e->getMessage());

            return false;
        }

        try {
            $status = $this->connection->selectOrExamine();
            $exists = $status->exists;

            // c-client hands the whole sort to the server whenever it
            // advertises SORT, and only falls back to its own algorithms when
            // the server has none or rejects the command (imap4r1.c
            // imap_sort). An absent search program is the empty SEARCHPGM,
            // which serializes to ALL.
            if ($this->connection->backend()->hasCapability('SORT')) {
                $sorted = $this->connection->backend()->sort(
                    ($reverse ? 'REVERSE ' : '').SortKey::wireName($criterion),
                    $charset ?? 'US-ASCII',
                    $program,
                    UidMode::fromFlags($flags, SE_UID),
                );

                if ($sorted !== null) {
                    return $sorted;
                }
            }

            // Only the local algorithms need the count: an empty folder
            // has no range to walk. The server was still asked first, so a
            // connection that has gone is reported rather than passed over.
            if ($exists === 0) {
                return [];
            }

            // mail_sort_msgs() searches with the sort's charset before it
            // sorts, an absent program included, so a charset it cannot
            // read fails the sort. With neither there is nothing to ask.
            if ($program !== null || $charset !== null) {
                $ids = $this->connection->backend()->search($program ?? SearchProgram::parse('ALL'), UidMode::Msgno, $charset);

                if ($ids === []) {
                    return [];
                }
            } else {
                $ids = range(1, $exists);
            }

            $keys = $this->connection->backend()->sortKeys($ids, $criterion);
            $uids = $flags & SE_UID ? $this->connection->backend()->uids(array_keys($keys)) : null;
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            // php_imap.c fills an array from whatever mail_sort() gave it,
            // so a failed sort is an empty result rather than false.
            return [];
        }

        $byMsgno = [];
        foreach ($keys as $msgno => $messageKeys) {
            $byMsgno[$msgno] = $messageKeys->key($criterion);
        }
        $msgnos = array_keys($byMsgno);

        // mail_sort_compare() flips the key comparison only: a tie still
        // goes to the lower message number when the sort is reversed. A
        // text key is compared as text (compare_cstring()), never as the
        // number "98487" or "0884502441557" would be to <=>.
        usort($msgnos, static function (int $a, int $b) use ($byMsgno, $reverse): int {
            $cmp = is_string($byMsgno[$a]) && is_string($byMsgno[$b])
                ? strcmp($byMsgno[$a], $byMsgno[$b]) <=> 0
                : $byMsgno[$a] <=> $byMsgno[$b];

            return ($reverse ? -$cmp : $cmp) ?: $a <=> $b;
        });

        if ($uids === null) {
            return $msgnos;
        }

        $sorted = array_map(static fn (int $msgno): int => $uids[$msgno], $msgnos);
        $end = array_search(0, $sorted, true);

        // mail_sort_cache() ends its list with a 0, so php_imap.c reads up
        // to the first uid the server did not tell.
        return $end === false ? $sorted : array_slice($sorted, 0, $end);
    }

    /**
     * @return array<string, int>|false
     */
    public function thread(int $flags): array|false
    {
        $this->connection->ensureOpen();

        try {
            $status = $this->connection->selectOrExamine();
            $exists = $status->exists;

            if ($exists === 0) {
                return self::emptyTree();
            }

            // c-client threads on the server whenever it advertises the
            // algorithm asked for, and only falls back to its own REFERENCES
            // implementation otherwise (imap4r1.c imap_thread). php_imap.c
            // always asks for REFERENCES over the whole mailbox ("ALL").
            //
            // php_imap.c passes $flags through unchecked, and SE_NOSERVER
            // keeps the server out of it. PHP registers no constant for that
            // bit: its SO_NOSERVER is 0x8, which mail.h calls SO_FREE.
            if (!($flags & self::SE_NOSERVER) && $this->connection->backend()->hasCapability('THREAD=REFERENCES')) {
                $byUid = (bool) ($flags & SE_UID);
                $groups = $this->connection->backend()->thread(
                    'REFERENCES',
                    'US-ASCII',
                    null,
                    $byUid ? UidMode::Uid : UidMode::Msgno,
                );

                if ($groups !== null) {
                    $tree = ThreadBuilder::flatten(ThreadBuilder::containersFromServer($groups, $byUid), $byUid);

                    return $tree === [] ? self::emptyTree() : $tree;
                }
            }

            // Read ahead of the envelopes, as mail_thread_references() does: a
            // message whose envelope is refused is still named by its uid.
            if ($flags & SE_UID) {
                $this->connection->backend()->uidTable();
            }

            $ids = range(1, $exists);
            $fromOverview = $this->connection->backend()->hasOverview();
            $built = [];
            $this->connection->backend()->eachSummary(
                $ids,
                UidMode::Msgno,
                static function (int $msgno, MessageSummary $summary) use (&$built, $fromOverview): void {
                    $built[$msgno] = ThreadMessage::of($msgno, $summary, $fromOverview);
                },
            );
        } catch (\Throwable $e) {
            ErrorStack::push($e->getMessage());

            return self::emptyTree();
        }

        $messages = self::inOrderAsked($ids, $built);
        $root = ThreadBuilder::build($messages);
        $tree = ThreadBuilder::flatten($root, (bool) ($flags & SE_UID));

        if ($tree === []) {
            return self::emptyTree();
        }

        return $tree;
    }

    /**
     * What was built per message, in the order the ids were asked for
     * rather than the order the server answered in; a message it did not
     * answer for is left out.
     *
     * @template T
     *
     * @param list<int> $ids
     * @param array<int, T> $built
     *
     * @return list<T>
     */
    private static function inOrderAsked(array $ids, array $built): array
    {
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($built[$id])) {
                $ordered[] = $built[$id];
            }
        }

        return $ordered;
    }

    /**
     * php_imap.c has one answer for a mail_thread() that gave back nothing,
     * whether the folder was empty or the command failed: a warning, and
     * false. Declared bool for the reason absent() is.
     *
     * @return false
     */
    private static function emptyTree(): bool
    {
        Diagnostics::warn('imap_thread(): Function returned an empty tree');

        return false;
    }
}
