<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\CommandFailedException;
use ImapPolyfill\Connection\ConnectionClosedException;
use ImapPolyfill\Connection\LoginRefused;
use ImapPolyfill\Connection\LoginTrials;
use PHPUnit\Framework\TestCase;

class LoginTrialsTest extends TestCase
{
    protected function tearDown(): void
    {
        LoginTrials::limitTo(3);
    }

    public function test_a_server_that_hangs_up_on_a_refusal_has_refused(): void
    {
        $answers = [
            new CommandFailedException('NO', '[AUTHENTICATIONFAILED] Invalid credentials'),
            new ConnectionClosedException('Server closed the connection (EOF)'),
        ];

        try {
            LoginTrials::attempt(static function () use (&$answers): void {
                throw array_shift($answers);
            });
            $this->fail('Expected the login to be refused.');
        } catch (LoginRefused $e) {
            $this->assertSame(['[AUTHENTICATIONFAILED] Invalid credentials'], $e->messages());
        }
    }

    public function test_a_connection_lost_before_any_answer_is_a_lost_connection(): void
    {
        $this->expectException(ConnectionClosedException::class);

        LoginTrials::attempt(static function (): void {
            throw new ConnectionClosedException('Server closed the connection (EOF)');
        });
    }

    public function test_every_trial_refused_ends_with_the_line_that_says_so(): void
    {
        LoginTrials::limitTo(2);

        try {
            LoginTrials::attempt(static function (): void {
                throw new CommandFailedException('NO', 'Invalid credentials');
            });
            $this->fail('Expected the login to be refused.');
        } catch (LoginRefused $e) {
            $this->assertSame(['Invalid credentials', 'Invalid credentials', 'Too many login failures'], $e->messages());
        }
    }
}
