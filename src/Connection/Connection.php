<?php

namespace IMAP;

use ImapPolyfill\Connection\ConnectionBackend;
use ImapPolyfill\Connection\FolderState;

/**
 * Polyfill for the opaque IMAP\Connection class ext-imap registers natively.
 * Holds connection-level state (selected folder, read-only flag, cached
 * counters) and delegates every wire operation to a ConnectionBackend —
 * either Connection\Protocol (IMAP) or Connection\Pop3\Pop3Backend
 * (POP3), chosen by Session::open() from the mailbox spec. Knows nothing
 * about imap_* contracts, ErrorStack, or return-value conventions.
 */
final class Connection
{
    private ConnectionBackend $backend;

    private bool $closed = false;

    private string $folder;

    private bool $readOnly;

    /**
     * Mirrors c-client stream flags carried across imap_open()/imap_reopen():
     * when CL_EXPUNGE was passed, imap_close() auto-expunges even if called
     * with no flags of its own.
     */
    private bool $expungeOnClose = false;

    private bool $halfOpen = false;

    /**
     * Mirrors c-client's stream->user_flags: the custom keywords this
     * session knows about, in registration order, fed by the SELECT FLAGS
     * responses. imap_headers' "{flag}" segment renders in this order and
     * omits keywords the session never saw listed — observed real-ext-imap
     * behavior: against a server that leaves keywords out of FLAGS (e.g.
     * GreenMail), the segment stays empty even for keywords this same
     * session just stored.
     *
     * @var string[]
     */
    private array $userFlags = [];

    /**
     * Whether the constructor below was reached through the factory, which
     * is the only way in: the real IMAP\Connection has no constructor a
     * caller can reach, and refuses by name rather than by arity.
     */
    private static bool $opening = false;

    /**
     * The one way to build one. Everything the stream cannot describe
     * itself without is required here, where the constructor cannot ask
     * for it — a constructor that asked would refuse `new IMAP\Connection`
     * with the wrong message, ArgumentCountError arriving before any body
     * of ours runs.
     */
    public static function forSession(
        ConnectionBackend $backend,
        string $folder,
        string $mailboxPrefix,
        string $user,
        bool $readOnly = false,
        #[\SensitiveParameter] string $password = '',
        bool $anonymous = false,
    ): self {
        self::$opening = true;

        try {
            return new self($backend, $folder, $mailboxPrefix, $user, $readOnly, $password, $anonymous);
        } finally {
            self::$opening = false;
        }
    }

    public function __construct(
        ?ConnectionBackend $backend = null,
        string $folder = '',
        private string $mailboxPrefix = '',
        private string $user = '',
        bool $readOnly = false,
        /**
         * Kept so imap_reopen() can reach a different server, which is what
         * the real extension does: c-client asks php_imap for credentials
         * again through mm_login(), and php_imap answers from the ones
         * imap_open() stored for the request.
         */
        #[\SensitiveParameter] private string $password = '',
        /**
         * Mirrors c-client's stream->anonymous: an anonymous session has no
         * user name to report, and says so in place of one.
         */
        private bool $anonymous = false,
    ) {
        if (!self::$opening || $backend === null) {
            throw new \Error('Cannot directly construct IMAP\Connection, use imap_open() instead');
        }

        $this->backend = $backend;
        $this->folder = $folder;
        $this->readOnly = $readOnly;
    }

    public function user(): string
    {
        return $this->user;
    }

    /**
     * The extension's object is opaque: it has no properties to print, and
     * can be neither cloned (clone_obj is NULL) nor serialized
     * (ZEND_ACC_NOT_SERIALIZABLE). This one has properties, the password
     * among them, so each of the three is answered by hand, in the engine's
     * words.
     *
     * @return array{}
     */
    public function __debugInfo(): array
    {
        return [];
    }

    public function __clone()
    {
        throw new \Error('Trying to clone an uncloneable object of class IMAP\Connection');
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \Exception("Serialization of 'IMAP\\Connection' is not allowed");
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \Exception("Unserialization of 'IMAP\\Connection' is not allowed");
    }

    public function isAnonymous(): bool
    {
        return $this->anonymous;
    }

    public function password(): string
    {
        return $this->password;
    }

    public function mailboxPrefix(): string
    {
        return $this->mailboxPrefix;
    }

    /**
     * imap_object_destroy(): a connection nobody closed is closed as
     * imap_close() would have, with the flags the stream remembers. That is
     * where a CL_EXPUNGE given to imap_open() takes effect in a script that
     * simply ends, and where a POP3 session gets the QUIT that commits its
     * deletions.
     */
    public function __destruct()
    {
        if ($this->closed) {
            return;
        }

        if ($this->expungeOnClose) {
            try {
                $this->backend->expunge();
            } catch (\RuntimeException) {
                // As in imap_close(): c-client looks at no answer here.
            }
        }

        $this->disconnect();
    }

    /**
     * Ends the session this stream holds, as mail_open() flushes a stream it
     * cannot recycle before it dials the next one: a POP3 server that locks
     * the maildrop would refuse a second session while the first is alive.
     */
    public function disconnect(): void
    {
        try {
            $this->backend->disconnect();
        } catch (\Throwable) {
            // The old connection is being discarded either way.
        }
    }

    /**
     * Swaps in the connection imap_reopen() dialled once disconnect() had
     * ended the one before it.
     */
    public function reconnect(ConnectionBackend $backend, string $mailboxPrefix, string $user, string $folder, bool $readOnly, bool $anonymous = false): void
    {
        $this->backend = $backend;
        $this->mailboxPrefix = $mailboxPrefix;
        $this->user = $user;
        $this->folder = $folder;
        $this->readOnly = $readOnly;
        $this->anonymous = $anonymous;
        $this->halfOpen = false;
        $this->userFlags = [];
    }

    /**
     * The c-client-normalized spec string reported by imap_check()/
     * imap_mailboxmsginfo(): the connection prefix (see
     * MailboxSpec::normalizedPrefixBase) plus the state-dependent pieces —
     * read-only marker, user, and the *currently selected* folder, so it
     * tracks imap_reopen() like stream->mailbox does.
     */
    public function mailboxString(): string
    {
        return $this->mailboxPrefix
            .($this->readOnly ? '/readonly' : '')
            .($this->anonymous ? '/anonymous' : '/user="'.$this->user.'"')
            .'}'.($this->halfOpen ? '<no_mailbox>' : $this->folder);
    }

    /**
     * OP_HALFOPEN: connected and authenticated, with nothing selected and
     * no folder to select later — c-client leaves stream->mailbox empty and
     * php_imap prints the literal "<no_mailbox>" in its place. The spec's
     * folder is remembered all the same, so an imap_reopen() naming it
     * lands where it would have.
     */
    public function markHalfOpen(): void
    {
        $this->halfOpen = true;
    }

    /**
     * The half-open state reached on a connection that stays open: the
     * server is told to leave the folder too, so a command that goes to the
     * wire anyway finds nothing selected rather than the folder from before.
     */
    public function unselect(): void
    {
        $this->backend->unselect();
        $this->halfOpen = true;
    }

    /**
     * Matches ext-imap: any function used on a stream after imap_close()
     * throws, rather than failing silently.
     */
    public function ensureOpen(): void
    {
        if ($this->closed) {
            throw new \ValueError('IMAP\Connection is already closed');
        }
    }

    public function isOpen(): bool
    {
        return !$this->closed;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function expungeOnClose(): bool
    {
        return $this->expungeOnClose;
    }

    public function setExpungeOnClose(bool $expungeOnClose): void
    {
        $this->expungeOnClose = $expungeOnClose;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    /**
     * Switches the currently selected folder and read-only mode, e.g. after
     * imap_reopen(). Does not touch the underlying session itself — callers
     * must select/examine the new folder on the backend separately.
     */
    public function reselect(string $folder, bool $readOnly): void
    {
        $this->folder = $folder;
        $this->readOnly = $readOnly;
        $this->halfOpen = false;
    }

    public function check(): void
    {
        // Nothing is selected for the server to report on.
        if ($this->halfOpen) {
            return;
        }

        $this->backend->check();
    }

    /**
     * Makes sure the current folder is the selected one before an operation,
     * the way every wrapper function needs. Uses EXAMINE instead of SELECT
     * when the connection was opened with OP_READONLY, so a read-only
     * imap_open() doesn't get silently escalated back to read-write on the
     * next call — matching ext-imap, the read-only guarantee itself is
     * enforced by the IMAP server rejecting writes, not by this client.
     *
     * Only actually selects when the selection changed: the counts it returns
     * otherwise come from the untagged responses the backend tracks, which is
     * how c-client reports them too.
     */
    public function selectOrExamine(): FolderState
    {
        // A half-open connection has no selection to make or restore, and
        // an empty folder is what every caller of this reads as "nothing
        // there" — the 0 messages imap_num_msg() reports on one.
        //
        // Divergence: an operation that then goes to the wire anyway, as
        // imap_search() does, gets the server's "command not valid in this
        // state" onto the error stack. c-client answers those from
        // stream->halfopen without asking, so its stack stays empty. The
        // return values match either way.
        if ($this->halfOpen) {
            return new FolderState(0, 0);
        }

        return $this->selectOrExamineFolder($this->folder, $this->readOnly);
    }

    /**
     * Selects/examines a folder other than the currently-remembered one,
     * e.g. to probe a target folder before imap_reopen() commits to it via
     * reselect(). Does not touch $this->folder/$this->readOnly itself.
     */
    public function selectOrExamineFolder(string $folder, bool $readOnly): FolderState
    {
        $state = $this->backend->selectOrExamineFolder($folder, $readOnly);

        $this->registerUserFlags($state->flags);

        return $state;
    }

    /**
     * As above, but the selection is made again rather than answered from
     * what is already selected — imap_reopen()'s, where the second SELECT
     * is itself the point.
     */
    public function reselectFolder(string $folder, bool $readOnly): FolderState
    {
        $state = $this->backend->reselectFolder($folder, $readOnly);

        $this->registerUserFlags($state->flags);

        return $state;
    }

    /**
     * @param string[] $flags system flags are ignored, keywords registered
     */
    public function registerUserFlags(array $flags): void
    {
        foreach ($flags as $flag) {
            if (!str_starts_with($flag, '\\') && !in_array($flag, $this->userFlags, true)) {
                $this->userFlags[] = $flag;
            }
        }
    }

    /**
     * @return string[]
     */
    public function userFlags(): array
    {
        return $this->userFlags;
    }

    /**
     * The protocol driver, reached directly for every wire operation: it is
     * the whole of what this connection can say, the way c-client's callers
     * go through stream->dtb.
     *
     * A method exists on this class instead only when it reads or writes
     * this connection's own state — check() and selectOrExamine() say
     * nothing to a half-open connection, selectOrExamineFolder() registers
     * the keywords the SELECT reported. Anything that would just forward
     * to the driver unchanged belongs on the driver, where the callers can
     * see the one contract that governs it.
     */
    public function backend(): ConnectionBackend
    {
        return $this->backend;
    }
}
