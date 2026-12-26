<?php

namespace ImapPolyfill\Connection;

/**
 * A login the server refused for good. c-client logs the answer to each
 * trial as it comes, and a last line if the trials are spent: messages() is
 * all of it, in the order the error stack holds it.
 */
final class LoginRefused extends \RuntimeException
{
    private const EXHAUSTED = 'Too many login failures';

    /**
     * @param non-empty-list<string> $answers what each trial was answered with
     * @param bool $exhausted whether the last of them was the last trial allowed
     */
    public function __construct(private readonly array $answers, private readonly bool $exhausted)
    {
        parent::__construct($exhausted ? self::EXHAUSTED : $answers[count($answers) - 1]);
    }

    /**
     * @return non-empty-list<string>
     */
    public function messages(): array
    {
        return $this->exhausted ? [...$this->answers, self::EXHAUSTED] : $this->answers;
    }
}
