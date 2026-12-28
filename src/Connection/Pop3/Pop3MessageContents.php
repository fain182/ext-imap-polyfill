<?php

namespace ImapPolyfill\Connection\Pop3;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Message\InternalDate;
use ImapPolyfill\Message\MailDate;
use ImapPolyfill\Support\ErrorStack;

/**
 * What the session's messages contain, read off the server on first need and
 * kept as pop3.c keeps it. A uid here is the number the server knows the
 * message by, which an expunge does not change.
 */
final class Pop3MessageContents
{
    /**
     * The one message last read whole, as pop3_cache() keeps LOCAL->txt and
     * LOCAL->cached: the next RETR replaces it.
     */
    private ?RawMessage $lastRetr = null;

    /** pop3_cache()'s LOCAL->cached: the uid $lastRetr belongs to, 0 for none */
    private int $lastRetrUid = 0;

    /** @var array<int, RawMessage> uid => the header alone, from TOP n 0 or cut off a RETR */
    private array $headerCache = [];

    /** @var array<int, int> uid => the length of its RETR answer, for every message ever read whole */
    private array $retrSizes = [];

    /** @var array<int, MimeBody> uid => the RETR answer parsed, without its text */
    private array $structureCache = [];

    /** @var array<int, int> uid => the length of the RETR answer its structure was parsed from */
    private array $parsedLengths = [];

    /** @var list<string>|null what CAPA answered after login; null for a server without it */
    private ?array $capabilities = null;

    private bool $capabilitiesRead = false;

    /** @var array<int, int>|null uid => the size LIST gave it, read on first need */
    private ?array $listedSizes = null;

    /** The connection found lost during this call, until logLoss() reports it. */
    private ?ConnectionClosedException $loss = null;

    /**
     * @param bool $loser the spec's /loser: pop3.c then trusts neither LIST
     *                    nor TOP, and reads sizes and headers off RETR
     */
    public function __construct(
        private readonly Pop3Protocol $protocol,
        private readonly bool $loser,
    ) {
    }

    /**
     * Reads ahead the headers readHeader() is about to ask for one message at a
     * time, as one pipelined batch of TOP n 0, where the server advertises
     * both TOP and PIPELINING. pop3.c never pipelines; this changes how many
     * round trips the answer takes and nothing about the answer, as each
     * header is cached exactly as readHeader() would have cached it. A message
     * the server refused is left for readHeader() to ask again.
     *
     * Without TOP a header is read with RETR, as a whole message is, and a
     * pipelined batch of RETR would hold every message's text at once where
     * readWhole() keeps one: neither is read ahead.
     *
     * @param list<int> $uids
     */
    public function readHeadersAhead(array $uids): void
    {
        $uids = array_values(array_filter($uids, fn (int $uid): bool => !isset($this->headerCache[$uid])));

        if (count($uids) < 2 || !$this->hasTop() || !in_array('PIPELINING', $this->readCapabilities() ?? [], true)) {
            return;
        }

        foreach ($this->protocol->topEach($uids, 0) as $uid => $header) {
            $this->headerCache[$uid] = new RawMessage($header);
        }
    }

    /**
     * pop3_header(): TOP n 0 where the server advertised TOP, RETR where it
     * did not, each read once per message. A message already read whole
     * takes its header from that RETR, where pop3_header() would still send
     * TOP: pop3_cache() does not fill the header text.
     */
    public function readHeader(int $uid): RawMessage
    {
        if (!isset($this->headerCache[$uid])) {
            if ($this->hasTop()) {
                $raw = $this->ask(fn (): string => $this->protocol->top($uid, 0));

                if ($raw !== null) {
                    $this->headerCache[$uid] = new RawMessage($raw);
                }
            } else {
                $this->readWhole($uid);
            }
        }

        return $this->headerCache[$uid] ?? new RawMessage('');
    }

    /**
     * pop3_fetchfast(): a message's date is its envelope's, so every
     * envelope not parsed yet is parsed, and its malformed addresses logged.
     *
     * @param list<int> $uids
     */
    public function readEnvelopes(array $uids): void
    {
        $this->readHeadersAhead($uids);

        foreach ($uids as $uid) {
            $this->readHeader($uid)->getEnvelope();
        }
    }

    /**
     * The size LIST gave the message, where pop3_open() would have read one;
     * the length of the RETR answer otherwise. That length also replaces
     * LIST's figure once the message has been read whole, as pop3_cache()
     * writes it over rfc822_size: a server's LIST is free to disagree with
     * the octets it sends (Dovecot's leaves out the CRLF it adds to a
     * message that lacks a final one).
     *
     * pop3_fetchfast() reads the header before it looks at the size, so on
     * a server without TOP the header's RETR has already replaced LIST's
     * figure by then: LIST only ever shows through where TOP is advertised.
     */
    public function readSize(int $uid): int
    {
        $this->readHeader($uid);

        if (!isset($this->retrSizes[$uid])) {
            if (($listed = $this->readListedSizes()[$uid] ?? 0) > 0) {
                return $listed;
            }

            $this->readWhole($uid);
        }

        // A RETR the server refused leaves what pop3_fetchfast() had before
        // it: the header's own length.
        return $this->retrSizes[$uid] ?? strlen($this->readHeader($uid)->getHeaderBlock());
    }

    /**
     * Parsed once per message, as c-client keeps the BODY in the message
     * cache: what the parse logs is logged the first time only. The BODY
     * keeps offsets, not text: a part is cut out of readWhole(), which
     * re-reads the message with RETR once another one has replaced it, as
     * pop3_cache() does.
     */
    public function readStructure(int $uid): MimeBody
    {
        if (!isset($this->structureCache[$uid])) {
            $message = $this->readWhole($uid);

            // Not handed over: mail_fetch_structure() ignores what pop3_text()
            // answered, and parses the header it has over a body of nothing.
            // That is for this answer only, and the next asks again.
            if ($this->lastRetrUid !== $uid) {
                return MimeBody::parse($this->headerCache[$uid] ?? $message);
            }

            // mail_fetch_structure() frees the envelope it has when the body
            // is not parsed yet, and parses both: what a malformed address
            // logs is logged again.
            $this->readHeader($uid)->parseEnvelope();

            $this->structureCache[$uid] = MimeBody::parse($message);
            $this->parsedLengths[$uid] = strlen($message->getRaw());
        }

        return $this->structureCache[$uid];
    }

    /**
     * mail_fetch_body() and mail_fetch_mime() over the parsed message: a
     * section that names no body is an empty string, as c-client answers
     * it from the structure.
     */
    public function readSection(string $section, int $uid): string
    {
        if ($section === '') {
            return $this->readWhole($uid)->getRaw();
        }

        if ($section === 'TEXT') {
            return $this->readWhole($uid)->getBody();
        }

        if ($section === 'HEADER') {
            return $this->readHeader($uid)->getHeaderBlock();
        }

        if (str_ends_with($section, '.MIME')) {
            return $this->readStructure($uid)->section(substr($section, 0, -5))?->mimeText($this->readParsedText($uid)) ?? '';
        }

        return $this->readStructure($uid)->section($section)?->text($this->readParsedText($uid)) ?? '';
    }

    /**
     * @return list<string>
     */
    public function readBodyTexts(int $uid, bool $headers): array
    {
        return $this->readStructure($uid)->searchableTexts($this->readParsedText($uid), $headers);
    }

    /**
     * The date a POP3 message is filed under is the one it was written on:
     * mail_fetch_structure() hands the Date: header to mail_parse_date()
     * for a message whose elt has no day yet, and mail_date() prints what
     * that left. A date it stopped reading at a malformed time keeps its
     * day, at midnight; one it left without a day is January 1st of
     * whatever year it got to, 1970 where it got to none.
     */
    public function readInternalDate(int $uid): string
    {
        $written = $this->readHeader($uid)->getHeaders()['date'] ?? null;
        $date = $written === null ? null : MailDate::writtenBy($written);

        if ($date === null) {
            return InternalDate::UNREAD;
        }

        if ($date->day === 0) {
            $date = new MailDate($date->year, 1, 1, $date->hours, $date->minutes, $date->seconds, $date->isWestOfUtc, $date->zoneHours, $date->zoneMinutes);
        }

        return $date->toInternalDate();
    }

    /**
     * mail_sort_loadcache() never fetches a date from a driver that has none
     * (DR_NOINTDATE): a message sorts by the one it was given when its
     * envelope was read, and the rest all sort alike.
     */
    public function getSortDate(int $uid): string
    {
        return ($this->headerCache[$uid] ?? null)?->hasEnvelope() ? $this->readInternalDate($uid) : InternalDate::UNREAD;
    }

    /** Lets go of the text of a message that is no longer in the mailbox. */
    public function forgetText(int $uid): void
    {
        if ($uid === $this->lastRetrUid) {
            $this->lastRetr = null;
            $this->lastRetrUid = 0;
        }
    }

    /**
     * Once per call, however many messages it left empty. The extension logs
     * nothing here; Pop3Protocol::stream() says why this does.
     */
    public function logLoss(): void
    {
        if ($this->loss !== null) {
            ErrorStack::push($this->loss->getMessage());
            $this->loss = null;
        }
    }

    /**
     * A message the server will not hand over, or lost the connection
     * before sending, is an empty one, here and in readHeader(). Of a refusal
     * nothing is logged: pop3_send() never calls mm_log(),
     * pop3_header() answers "" and mail_fetch_structure() builds an empty
     * envelope from it, so the messages around it are still listed. The
     * refusal is not kept: pop3_cache() leaves nothing cached, and the
     * next read asks the server again. It goes on to mark the message
     * deleted, which is not ported: an expunge would then destroy what the
     * server only failed to send.
     */
    private function readWhole(int $uid): RawMessage
    {
        if ($this->lastRetr === null || $this->lastRetrUid !== $uid) {
            $raw = $this->ask(fn (): string => $this->protocol->retr($uid));

            if ($raw === null) {
                return new RawMessage('');
            }

            $this->lastRetr = new RawMessage($raw);
            $this->lastRetrUid = $uid;
            $this->headerCache[$uid] ??= new RawMessage($this->lastRetr->getHeaderBlock());
            $this->retrSizes[$uid] = strlen($this->lastRetr->getRaw());
        }

        return $this->lastRetr;
    }

    /**
     * The text readStructure()'s offsets are cut out of. A server sending the
     * message at another length than the one parsed would have every part
     * cut at the wrong place, so that answer is refused.
     */
    private function readParsedText(int $uid): RawMessage
    {
        $this->readStructure($uid);

        if (!isset($this->parsedLengths[$uid])) {
            return new RawMessage('');
        }

        $message = $this->readWhole($uid);
        $length = strlen($message->getRaw());
        if ($length !== $this->parsedLengths[$uid]) {
            throw new \RuntimeException("POP3 server sent message {$uid} as {$length} octets, after {$this->parsedLengths[$uid]} earlier in the session");
        }

        return $message;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $command
     *
     * @return T|null null when the server refused, or the connection was lost
     */
    private function ask(\Closure $command): mixed
    {
        try {
            return $command();
        } catch (CommandFailedException) {
            return null;
        } catch (ConnectionClosedException $e) {
            $this->loss ??= $e;

            return null;
        }
    }

    /** /loser trusts no TOP, and reads no CAPA to find one. */
    private function hasTop(): bool
    {
        return !$this->loser && in_array('TOP', $this->readCapabilities() ?? [], true);
    }

    /**
     * pop3_open() sends LIST once, at open, and only to a server that
     * answered CAPA: an older one's LIST was not to be trusted. It is read
     * here on first need instead, which no answer can tell apart, as a POP3
     * server keeps the session's sizes fixed.
     *
     * @return array<int, int>
     */
    private function readListedSizes(): array
    {
        if ($this->listedSizes === null) {
            // pop3_open() goes without the sizes of a server that refuses LIST.
            $this->listedSizes = !$this->loser && $this->readCapabilities() !== null
                ? $this->ask($this->protocol->list(...)) ?? []
                : [];
        }

        return $this->listedSizes;
    }

    /**
     * pop3_auth() reads CAPA again once logged in, and that answer is the
     * one pop3_open() and pop3_header() go by.
     *
     * @return list<string>|null
     */
    private function readCapabilities(): ?array
    {
        if (!$this->capabilitiesRead) {
            $this->capabilities = $this->ask($this->protocol->capa(...));
            $this->capabilitiesRead = true;
        }

        return $this->capabilities;
    }
}
