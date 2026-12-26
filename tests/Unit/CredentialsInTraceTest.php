<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Credentials;
use ImapPolyfill\Connection\LoginTrials;
use ImapPolyfill\Connection\Protocol;
use ImapPolyfill\Mailbox\MailboxSpec;
use PHPUnit\Framework\TestCase;

/**
 * The frames between imap_open() and the socket carry the password inside a
 * Credentials object, which an error reporter that prints the arguments of a
 * trace would print with it.
 */
class CredentialsInTraceTest extends TestCase
{
    private const PASSWORD = 'not-for-the-log';

    private string $ignoreArgs;

    protected function setUp(): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('Exercises the polyfill\'s own classes, which real ext-imap does not have.');
        }

        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('#[\\SensitiveParameter] is PHP 8.2.');
        }

        $this->ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if (isset($this->ignoreArgs)) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
    }

    public function test_a_connection_that_fails_leaves_no_password_in_the_trace(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
        fclose($listener);

        try {
            Protocol::dial(MailboxSpec::parse("{127.0.0.1:{$port}/notls}INBOX"), new Credentials('alice', self::PASSWORD));
            $this->fail('Nothing listens on that port.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString(self::PASSWORD, print_r($e->getTrace(), true));
        }
    }

    public function test_a_login_that_fails_leaves_no_password_in_the_trace(): void
    {
        $credentials = new Credentials('alice', self::PASSWORD);

        try {
            LoginTrials::attempt(static function () use ($credentials): void {
                throw new \RuntimeException('The socket is gone, '.$credentials->user);
            });
            $this->fail('The login threw.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString(self::PASSWORD, print_r($e->getTrace(), true));
        }
    }
}
