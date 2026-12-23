<?php

namespace ImapPolyfill\Connection\Imap;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Responses\ContinuationResponse;
use DirectoryTree\ImapEngine\Connection\Responses\Data\Data;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\ImapEngine\Connection\Responses\Response;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Support\Str;
use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Connection\MessageCache;
use ImapPolyfill\Support\CommandArgument;
use ImapPolyfill\Support\ErrorStack;

/**
 * ImapEngine's connection with its send/collect cycle exposed.
 *
 * ImapEngine keeps each command's responses behind a protected $result, so
 * the commands it has no method for — LSUB, msgno-space SEARCH/FETCH/STORE/
 * COPY, SETQUOTA — cannot be issued through its public API at all. This is
 * the only extension point the polyfill needs; the response shapes the
 * imap_* layer expects are built in Connection\Protocol.
 */
final class ImapEngineConnection extends ImapConnection
{
    private ?MessageCache $messages = null;

    /** @var list<string>|null */
    private ?array $capabilities = null;

    private bool $upgraded = false;

    /**
     * @param list<string|array{0: string, 1: string}> $tokens
     *
     * @return ResponseCollection<array-key, \DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse>
     */
    public function sendAndCollect(string $command, array $tokens = []): ResponseCollection
    {
        $this->send($command, $tokens, $tag);

        $this->assertTaggedResponse($tag);

        return $this->result->responses()->untagged();
    }

    /**
     * sendAndCollect() for an answer too big to hold twice: ImapEngine keeps
     * every response of a command, as a token tree, until the command is
     * done, and a FETCH ENVELOPE over a few tens of thousands of messages
     * outgrows the default memory_limit that way. Each untagged response
     * goes to $each as it is read, and none is kept.
     *
     * What $each throws waits for the command to complete: thrown at once, it
     * would leave the rest of the answer on the wire, to be read as the
     * answer to whatever command comes next.
     *
     * @param list<string|array{0: string, 1: string}> $tokens
     * @param \Closure(UntaggedResponse): void $each
     */
    public function sendAndEach(string $command, array $tokens, \Closure $each): void
    {
        $this->send($command, $tokens, $tag);
        $thrown = null;

        while (true) {
            $reply = $this->nextReply();

            if ($reply instanceof UntaggedResponse) {
                if ($thrown === null) {
                    try {
                        $each($reply);
                    } catch (\Throwable $e) {
                        $thrown = $e;
                    }
                }
            } elseif ($reply instanceof TaggedResponse && $reply->tag()->is($tag)) {
                if (!$reply->successful()) {
                    throw self::failure($reply);
                }

                if ($thrown !== null) {
                    throw $thrown;
                }

                return;
            }
        }
    }

    /**
     * Every command goes out through here, ImapEngine's own included, which
     * is the only place the check catches all of them. A literal arrives as
     * an array and is left alone: an APPEND message is nothing but CRLFs.
     *
     * @param list<string|array{0: string, 1: string}> $tokens
     */
    public function send(string $name, array $tokens = [], ?string &$tag = null): void
    {
        foreach ($tokens as $token) {
            if (is_string($token)) {
                CommandArgument::assertOneCommand($token);
            }
        }

        parent::send($name, $tokens, $tag);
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
     * ImapEngine's own STARTTLS, with the handshake's answer read.
     *
     * It sends the command, asserts the tagged response, and then throws away
     * what stream_socket_enable_crypto() returned — so a certificate the
     * client rejects leaves a connection that carries on in cleartext, which
     * is the one outcome /tls exists to prevent.
     */
    public function startTls(): void
    {
        $this->send('STARTTLS', tag: $tag);

        $this->assertTaggedResponse($tag);

        if ($this->stream->setSocketSetCrypto(true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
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
     * Certificate validation has to be in the context from the start: the
     * socket is opened in cleartext and only meets a certificate later, at
     * the STARTTLS upgrade, by which time the context is fixed. ImapEngine
     * sets none for a plain tcp socket, so /novalidate-cert would go missing
     * on exactly the upgraded connections.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    protected function getSocketOptions(string $transport, array $options = []): array
    {
        $socketOptions = parent::getSocketOptions($transport, $options);
        $validateCert = $options['validate_cert'] ?? true;

        $socketOptions['ssl'] = [
            'verify_peer' => $validateCert,
            'verify_peer_name' => $validateCert,
        ] + ($socketOptions['ssl'] ?? []);

        return $socketOptions;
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
        return $this->capabilities ??= array_values(
            array_map('strval', $this->capability()->tokensAfter(2))
        );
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

        $this->sendAndCollect('LOGIN ANONYMOUS', [Str::literal($localHost)]);
    }

    /**
     * RFC 4505 in the two-step form c-client uses: the mechanism goes out on
     * its own and the trace token answers the challenge, rather than riding
     * along in the command as SASL-IR would allow.
     */
    private function authenticateAnonymous(string $localHost): void
    {
        $this->send('AUTHENTICATE', ['ANONYMOUS'], $tag);

        // A server that advertised the mechanism and then refuses it answers
        // the tagged line straight away, with no challenge. Waiting only for
        // a continuation would read past it and time out, so both shapes are
        // let through and the refusal is reported as the server wrote it.
        $this->assertNextResponse(
            static fn (Response $response) => $response instanceof ContinuationResponse || $response instanceof TaggedResponse,
            static fn (Response $response) => $response instanceof ContinuationResponse,
            static fn (TaggedResponse $response) => new CommandFailedException(
                (string) ($response->tokenAt(1) ?? ''),
                implode(' ', array_map('strval', $response->tokensAfter(2))),
            ),
        );

        $this->write(base64_encode($localHost));

        $this->assertTaggedResponse($tag);
    }

    /**
     * c-client logs the tagged response's own text and nothing else — no
     * tag, no status, no echo of the command — and that text is what
     * imap_errors()/imap_last_error() report. ImapEngine quotes the whole
     * exchange in its exception message instead, so every rejected command
     * is re-raised here.
     *
     * The rejection is recognised by the response being the tagged one, not
     * by which of ImapEngine's assertions was waiting: a server may answer
     * the announcement of a literal with the tagged response, and that one
     * is read by assertContinuationResponse().
     *
     * @template T of Response
     *
     * @param callable(Response): bool $filter
     * @param callable(T): bool $assertion
     * @param callable(T): \Throwable $exception
     *
     * @return T
     */
    protected function assertNextResponse(callable $filter, callable $assertion, callable $exception): Response
    {
        return parent::assertNextResponse(
            $filter,
            $assertion,
            static fn (Response $response): \Throwable => $response instanceof TaggedResponse
                ? self::failure($response)
                : $exception($response),
        );
    }

    private static function failure(TaggedResponse $response): CommandFailedException
    {
        return new CommandFailedException(
            (string) ($response->tokenAt(1) ?? ''),
            implode(' ', array_map('strval', $response->tokensAfter(2))),
        );
    }

    /**
     * Every reply the connection parses passes through here, which is where
     * c-client calls mm_notify() — the hook php_imap.c uses to fill the
     * imap_alerts() stack. It has to sit this low: alerts arrive unsolicited,
     * including in the greeting, and most are dropped by the response filter
     * of whatever command happened to be in flight.
     */
    protected function nextReply(): Data|Token|Response|null
    {
        try {
            $reply = parent::nextReply();
        } catch (ImapConnectionClosedException $e) {
            throw new ConnectionClosedException($e->getMessage(), 0, $e);
        }

        if ($reply instanceof UntaggedResponse) {
            $this->absorbCounts($reply);

            if (($alert = self::alertText($reply)) !== null) {
                ErrorStack::pushAlert($alert);
            }
        }

        return $reply;
    }

    public function messages(): MessageCache
    {
        return $this->messages ??= new MessageCache();
    }

    /**
     * c-client folds "* n EXISTS", "* n RECENT" and "* n EXPUNGE" into its
     * stream cache wherever they turn up — they are not tied to SELECT, and
     * a server may volunteer them on any command. Tracking them here is what
     * lets the polyfill report counts without re-selecting the folder first.
     */
    private function absorbCounts(UntaggedResponse $response): void
    {
        $keyword = (string) ($response->tokenAt(2) ?? '');
        $number = (int) (string) $response->type();

        match ($keyword) {
            'EXISTS' => $this->messages()->exists($number),
            'RECENT' => $this->messages()->recent($number),
            'EXPUNGE' => $this->absorbExpunge($number),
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
        $count = $this->messages()->count();

        if ($count === null) {
            return;
        }

        if ($msgno < 1 || $msgno > $count) {
            ErrorStack::push("Expunge of non-existent message {$msgno}, nmsgs={$count}");

            return;
        }

        $this->messages()->expunged($msgno);
    }

    /**
     * The alert php_imap.c's mm_notify() would record, prefix and all — it
     * stores the untouched response text, and only when it literally starts
     * with "[ALERT] ".
     *
     * c-client notifies on untagged OK/PREAUTH/NO/BAD/BYE only: tagged
     * replies reach imap_parse_response() with ntfy off (imap4r1.c), so an
     * "[ALERT]" on a command's own completion line is never recorded.
     */
    private static function alertText(UntaggedResponse $response): ?string
    {
        if (!in_array((string) $response->type(), ['OK', 'PREAUTH', 'NO', 'BAD', 'BYE'], true)) {
            return null;
        }

        $code = $response->tokenAt(2);
        if (!$code instanceof ResponseCodeData || (string) $code !== '[ALERT]') {
            return null;
        }

        // "[ALERT]" with nothing after it never matches mm_notify's
        // "[ALERT] " comparison, trailing space included.
        $text = $response->tokensAfter(3);

        if ($text === []) {
            return null;
        }

        // Reassembled from the parsed tokens, since the raw line is gone by
        // now: parentheses and quoting survive the round trip, but a run of
        // whitespace inside the text collapses to a single space, where
        // c-client hands the line to mm_notify() untouched.
        return '[ALERT] '.implode(' ', array_map('strval', $text));
    }
}
