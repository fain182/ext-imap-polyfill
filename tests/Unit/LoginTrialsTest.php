<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Connection\LoginRefused;
use ImapPolyfill\Connection\LoginTrials;
use PHPUnit\Framework\TestCase;

class LoginTrialsTest extends TestCase
{
    private const BROKEN = '[CLOSED] IMAP connection broken (server response)';

    protected function setUp(): void
    {
        LoginTrials::limitTo(3);
    }

    protected function tearDown(): void
    {
        LoginTrials::limitTo(3);
    }

    /**
     * @param list<\Throwable> $answers one per trial, in order
     *
     * @return list<string>
     */
    private function refusedWith(array $answers, ?\Closure $hasServerLeft = null): array
    {
        try {
            LoginTrials::attempt(static function () use (&$answers): void {
                throw array_shift($answers) ?? new \LogicException('The login was tried once more than the script allows.');
            }, $hasServerLeft);
        } catch (LoginRefused $e) {
            return $e->messages();
        }

        $this->fail('Expected the login to be refused.');
    }

    public function test_a_connection_that_breaks_after_a_refusal_is_logged_after_it(): void
    {
        $this->assertSame(
            ['[AUTHENTICATIONFAILED] Invalid credentials', self::BROKEN],
            $this->refusedWith([
                new CommandFailedException('NO', '[AUTHENTICATIONFAILED] Invalid credentials'),
                new ConnectionClosedException(self::BROKEN),
            ]),
        );
    }

    public function test_a_read_that_times_out_after_a_refusal_is_logged_after_it(): void
    {
        $this->assertSame(
            ['Invalid credentials', self::BROKEN],
            $this->refusedWith([new CommandFailedException('NO', 'Invalid credentials'), new \RuntimeException(self::BROKEN)]),
        );
    }

    public function test_a_break_on_the_last_trial_allowed_is_followed_by_the_line_that_says_so(): void
    {
        LoginTrials::limitTo(2);

        $this->assertSame(
            ['Invalid credentials', self::BROKEN, 'Too many login failures'],
            $this->refusedWith([new CommandFailedException('NO', 'Invalid credentials'), new ConnectionClosedException(self::BROKEN)]),
        );
    }

    public function test_a_server_that_said_goodbye_is_not_tried_again(): void
    {
        $this->assertSame(
            ['Invalid credentials'],
            $this->refusedWith([new CommandFailedException('NO', 'Invalid credentials')], static fn (): bool => true),
        );
    }

    public function test_a_connection_lost_before_any_answer_is_a_lost_connection(): void
    {
        $this->expectException(ConnectionClosedException::class);

        LoginTrials::attempt(static function (): void {
            throw new ConnectionClosedException(self::BROKEN);
        });
    }

    public function test_every_trial_refused_ends_with_the_line_that_says_so(): void
    {
        LoginTrials::limitTo(2);

        $this->assertSame(
            ['Invalid credentials', 'Invalid credentials', 'Too many login failures'],
            $this->refusedWith([new CommandFailedException('NO', 'Invalid credentials'), new CommandFailedException('NO', 'Invalid credentials')]),
        );
    }
}
