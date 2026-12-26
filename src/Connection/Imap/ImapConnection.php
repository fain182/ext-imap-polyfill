<?php

namespace ImapPolyfill\Connection\Imap;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\MessageCache;
use ImapPolyfill\Support\CommandArgument;
use ImapPolyfill\Support\ErrorStack;

/**
 * The IMAP command cycle: a tagged command out, its untagged responses in,
 * until the tagged one that completes it. Which commands there are, and what
 * their answers mean, is Connection\Protocol's business.
 */
final class ImapConnection
{
    private readonly MessageCache $messages;

    /** @var list<string>|null */
    private ?array $capabilities = null;

    private bool $upgraded = false;

    private int $sequence = 0;

    private bool $saidGoodbye = false;

    /**
     * Reads the server greeting, which comes before any command.
     */
    public function __construct(private readonly Transport $transport)
    {
        $this->messages = new MessageCache();

        do {
            $greeting = $this->nextResponse();
        } while (!$greeting->isUntagged());

        if ($greeting->keyword !== 'OK') {
            throw new \RuntimeException($greeting->text());
        }
    }

    /** The server is told, but not waited for. */
    public function __destruct()
    {
        if ($this->transport->isOpen()) {
            try {
                $this->transport->write('TAG'.++$this->sequence." LOGOUT\r\n");
            } catch (\RuntimeException) {
            }
        }
    }

    /**
     * @param list<string|Literal> $arguments
     *
     * @return list<Response> the untagged responses
     */
    public function sendAndCollect(string $command, #[\SensitiveParameter] array $arguments = []): array
    {
        $responses = [];
        $this->sendAndEach($command, $arguments, static function (Response $response) use (&$responses): void {
            $responses[] = $response;
        });

        return $responses;
    }

    /**
     * sendAndCollect() for an answer too big to hold at once: a FETCH
     * ENVELOPE over a few tens of thousands of messages outgrows the default
     * memory_limit that way. Each untagged response goes to $each as it is
     * read, and none is kept.
     *
     * What $each throws waits for the command to complete: thrown at once, it
     * would leave the rest of the answer on the wire, to be read as the
     * answer to whatever command comes next.
     *
     * @param list<string|Literal> $arguments
     * @param \Closure(Response): void $each
     */
    public function sendAndEach(string $command, #[\SensitiveParameter] array $arguments, \Closure $each): void
    {
        $thrown = null;
        $guarded = static function (Response $response) use ($each, &$thrown): void {
            if ($thrown === null) {
                try {
                    $each($response);
                } catch (\Throwable $e) {
                    $thrown = $e;
                }
            }
        };

        $tag = $this->send($command, $arguments, $guarded);
        $this->awaitCompletion($tag, $guarded);

        if ($thrown !== null) {
            throw $thrown;
        }
    }

    /**
     * Every command goes out through here, which is what makes the line
     * break check catch all of them. It runs before the first byte is
     * written, since a command refused halfway would leave the server
     * waiting for the rest.
     *
     * @param list<string|Literal> $arguments
     * @param \Closure(Response): void $each
     *
     * @return string the command's tag
     */
    private function send(string $command, #[\SensitiveParameter] array $arguments, \Closure $each): string
    {
        foreach ($arguments as $argument) {
            if (is_string($argument)) {
                CommandArgument::assertOneCommand($argument);
            }
        }

        $tag = 'TAG'.++$this->sequence;
        $line = $tag.' '.$command;

        foreach ($arguments as $argument) {
            if (is_string($argument)) {
                $line .= ' '.$argument;

                continue;
            }

            $this->transport->write($line.' {'.strlen($argument->bytes)."}\r\n");
            $this->awaitContinuation($tag, $each);
            $line = $argument->bytes;
        }

        $this->transport->write($line."\r\n");

        return $tag;
    }

    /**
     * A server may refuse the command here instead of asking for the rest of
     * it: the tagged response comes straight away, and waiting only for a
     * continuation would read past it and time out.
     *
     * @param \Closure(Response): void $each
     */
    private function awaitContinuation(string $tag, \Closure $each): void
    {
        while (!($response = $this->nextResponse())->isContinuation()) {
            if ($response->tag === $tag) {
                throw new CommandFailedException($response->keyword, $response->text());
            }

            if ($response->isUntagged()) {
                $each($response);
            }
        }
    }

    /**
     * c-client logs the tagged response's own text and nothing else — no
     * tag, no status, no echo of the command — and that text is what
     * imap_errors()/imap_last_error() report.
     *
     * @param \Closure(Response): void $each
     */
    private function awaitCompletion(string $tag, \Closure $each): void
    {
        while (($response = $this->nextResponse())->tag !== $tag) {
            if ($response->isUntagged()) {
                $each($response);
            }
        }

        if ($response->keyword !== 'OK') {
            throw new CommandFailedException($response->keyword, $response->text());
        }
    }

    /**
     * Every response the connection reads passes through here, which is where
     * c-client calls mm_notify() — the hook php_imap.c uses to fill the
     * imap_alerts() stack. It has to sit this low: alerts arrive unsolicited,
     * including in the greeting, whatever command happens to be in flight.
     */
    private function nextResponse(): Response
    {
        $response = Response::read($this->transport);

        if ($response->isUntagged()) {
            $this->absorbCounts($response);

            if ($response->keyword === 'BYE') {
                $this->saidGoodbye = true;
            }

            // mm_notify() takes the text only when it literally starts with
            // "[ALERT] ". Tagged replies never get this far in c-client:
            // they reach imap_parse_response() with ntfy off (imap4r1.c).
            if ($response->isStatus() && str_starts_with($response->text(), '[ALERT] ')) {
                ErrorStack::pushAlert($response->text());
            }
        }

        return $response;
    }

    /**
     * c-client upgrades whenever it can (imap4r1.c): STARTTLS goes out on
     * any connection the spec doesn't forbid it on, and a spec that asked
     * for /tls and found no server to negotiate with fails rather than
     * carrying on in the clear.
     *
     * @param bool $required  the spec said /tls
     * @param bool $forbidden the spec said /notls
     */
    public function upgradeToTls(bool $required, bool $forbidden): void
    {
        if ($forbidden) {
            return;
        }

        if (in_array('STARTTLS', $this->capabilities(), true)) {
            $this->startTls();

            return;
        }

        if ($required) {
            throw new \RuntimeException('Unable to negotiate TLS with this server');
        }
    }

    /**
     * Throws rather than carrying on in cleartext when the handshake fails,
     * a rejected certificate included: that is the one outcome /tls exists
     * to prevent.
     */
    private function startTls(): void
    {
        $this->sendAndCollect('STARTTLS');

        if (!$this->transport->encrypt()) {
            throw new \RuntimeException('Unable to negotiate TLS with this server');
        }

        $this->upgraded = true;

        // The server answers a logged-out stranger and an encrypted client
        // differently; c-client re-reads CAPABILITY here for that reason.
        $this->forgetCapabilities();
    }

    /**
     * Whether this connection reached TLS through STARTTLS rather than
     * having been encrypted from its first byte — c-client's LOCAL->tlsflag,
     * which is what the reported Mailbox string spells "/tls".
     */
    public function upgradedToTls(): bool
    {
        return $this->upgraded;
    }

    /**
     * What CAPABILITY last reported, cached like c-client's stream->cap: the
     * command goes out once and its answer is read by everything that gates
     * on it.
     *
     * @return list<string>
     */
    public function capabilities(): array
    {
        if ($this->capabilities !== null) {
            return $this->capabilities;
        }

        foreach ($this->sendAndCollect('CAPABILITY') as $response) {
            if ($response->keyword === 'CAPABILITY') {
                return $this->capabilities = array_map('strval', $response->values());
            }
        }

        throw new \RuntimeException('no CAPABILITY in CAPABILITY response');
    }

    /**
     * Called where c-client clears LOCAL->gotcapability — around STARTTLS and
     * authentication, after which a server may well advertise more than it
     * did to a stranger.
     */
    public function forgetCapabilities(): void
    {
        $this->capabilities = null;
    }

    /** c-client's LOCAL->byeseen: the server has announced it is closing the connection. */
    public function hasSaidGoodbye(): bool
    {
        return $this->saidGoodbye;
    }

    public function login(string $user, #[\SensitiveParameter] string $password): void
    {
        $this->sendAndCollect('LOGIN', [Literal::unlessQuotable($user), Literal::unlessQuotable($password)]);
    }

    /**
     * c-client's imap_anon(): SASL where the server advertises it, and the
     * older LOGIN form otherwise. The anonymous convention wants a contact
     * address, and what c-client offers either way is the client's own host
     * name (net_localhost).
     */
    public function loginAnonymous(string $localHost): void
    {
        if (in_array('AUTH=ANONYMOUS', $this->capabilities(), true)) {
            $this->authenticateAnonymous($localHost);

            return;
        }

        $this->sendAndCollect('LOGIN ANONYMOUS', [Literal::unlessQuotable($localHost)]);
    }

    /**
     * RFC 4505 in the two-step form c-client uses: the mechanism goes out on
     * its own and the trace token answers the challenge, rather than riding
     * along in the command as SASL-IR would allow.
     */
    private function authenticateAnonymous(string $localHost): void
    {
        $ignore = static function (Response $response): void {
        };

        $tag = $this->send('AUTHENTICATE', ['ANONYMOUS'], $ignore);
        $this->awaitContinuation($tag, $ignore);
        $this->transport->write(base64_encode($localHost)."\r\n");
        $this->awaitCompletion($tag, $ignore);
    }

    public function disconnect(): void
    {
        $this->transport->close();
    }

    public function messages(): MessageCache
    {
        return $this->messages;
    }

    /**
     * c-client folds "* n EXISTS", "* n RECENT" and "* n EXPUNGE" into its
     * stream cache wherever they turn up — they are not tied to SELECT, and
     * a server may volunteer them on any command. Tracking them here is what
     * lets the polyfill report counts without re-selecting the folder first.
     */
    private function absorbCounts(Response $response): void
    {
        if ($response->number === null) {
            return;
        }

        match ($response->keyword) {
            'EXISTS' => $this->messages->exists($response->number),
            'RECENT' => $this->messages->recent($response->number),
            'EXPUNGE' => $this->absorbExpunge($response->number),
            default => null,
        };
    }

    /**
     * mail_expunged(): an EXPUNGE naming a message the stream does not have
     * is logged, in c-client's words, and changes nothing. Raising here
     * instead would abandon the reply half read, the tagged completion of
     * whatever command is in flight still on the wire.
     *
     * Between a reset and the new folder's EXISTS the cache describes no
     * folder at all, so an EXPUNGE still in flight for the one being left
     * has nothing there to take out, and nothing to report about either.
     */
    private function absorbExpunge(int $msgno): void
    {
        $count = $this->messages->count();

        if ($count === null) {
            return;
        }

        if ($msgno < 1 || $msgno > $count) {
            ErrorStack::push("Expunge of non-existent message {$msgno}, nmsgs={$count}");

            return;
        }

        $this->messages->expunged($msgno);
    }
}
