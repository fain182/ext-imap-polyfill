<?php

namespace ImapPolyfill\Connection;

/**
 * A login the server refused for good. c-client logs each refusal as it
 * comes and a last line once the trials are spent, so the error stack holds
 * one entry per trial and that line after them: messages() is all of it, in
 * order. A server that hangs up before the trials are spent ends the loop
 * there, and the refusals logged so far are all there is.
 */
final class LoginRefused extends \RuntimeException
{
    private const EXHAUSTED = 'Too many login failures';

    /**
     * @param non-empty-list<string> $refusals the server's text for each trial
     */
    public function __construct(private readonly array $refusals, private readonly bool $exhausted = true)
    {
        parent::__construct($exhausted ? self::EXHAUSTED : $refusals[count($refusals) - 1]);
    }

    /**
     * @return non-empty-list<string>
     */
    public function messages(): array
    {
        return $this->exhausted ? [...$this->refusals, self::EXHAUSTED] : $this->refusals;
    }
}
