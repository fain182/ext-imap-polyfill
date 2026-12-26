<?php

namespace ImapPolyfill\Tests\Integration;

use ImapPolyfill\Tests\Support\FailingServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The network failures users of imap_* run into: a connection lost while a
 * message is being read, a server that stalls past the read timeout, and one
 * that hung up on an idle session.
 */
final class NetworkFailuresTest extends TestCase
{
    /** Inside a line, where a network cuts. */
    private const CUT_AFTER = 'Second li';

    private const MESSAGES = [
        "Subject: One\r\n\r\nFirst line of one\r\nSecond line of one\r\nThird line of one\r\n",
        "Subject: Two\r\n\r\nBody of two\r\n",
    ];

    private ?FailingServer $server = null;

    private int $readTimeout;

    protected function setUp(): void
    {
        $this->readTimeout = (int) imap_timeout(IMAP_READTIMEOUT);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        imap_timeout(IMAP_READTIMEOUT, $this->readTimeout);
    }

    /**
     * @param 'imap'|'pop3' $protocol
     * @param 'close'|'stall' $afterCut
     */
    private function openMailbox(string $protocol, string $afterCut): \IMAP\Connection
    {
        $this->server = new FailingServer($protocol, $afterCut, self::CUT_AFTER, self::MESSAGES);
        $connection = imap_open($this->server->mailboxSpec(), 'alice', 'secret');
        $this->assertInstanceOf(\IMAP\Connection::class, $connection);
        imap_errors();

        return $connection;
    }

    /**
     * What a call on a connection already lost leaves in imap_errors(). Over
     * POP3 the extension leaves nothing: pop3_fake() reports the loss through
     * mm_notify(), which php_imap.c keeps only for an [ALERT]. This package
     * logs it on purpose (README, "Notes on individual functions").
     *
     * @param 'imap'|'pop3' $protocol
     * @param list<string> $errors
     *
     * @return list<string>|false
     */
    private function loggedAfterTheLoss(string $protocol, array $errors): array|false
    {
        return $protocol === 'pop3' && extension_loaded('imap') ? false : $errors;
    }

    /**
     * @return array<string, array{'imap'|'pop3', string, list<string>|false, list<string>}>
     */
    public static function interruptedMessages(): array
    {
        return [
            'imap' => ['imap', '', ['[CLOSED] IMAP connection broken (server response)'], ['[CLOSED] IMAP connection lost']],
            'pop3' => ['pop3', "First line of one\r\n", false, ['POP3 connection broken in command']],
        ];
    }

    /**
     * @param 'imap'|'pop3' $protocol
     * @param list<string>|false $errors
     * @param list<string> $nextErrors
     */
    #[DataProvider('interruptedMessages')]
    public function test_a_connection_closed_in_the_middle_of_a_message(string $protocol, string $body, array|false $errors, array $nextErrors): void
    {
        $connection = $this->openMailbox($protocol, 'close');

        $this->assertSame($body, imap_body($connection, 1));
        $this->assertSame($errors, imap_errors());

        $this->assertSame('', imap_body($connection, 2));
        $this->assertSame($this->loggedAfterTheLoss($protocol, $nextErrors), imap_errors());
    }

    /**
     * @return array<string, array{'imap'|'pop3', string, list<string>|false, list<string>}>
     */
    public static function stalledMessages(): array
    {
        return [
            'imap' => ['imap', '', ['[CLOSED] IMAP connection broken (server response)'], ['[CLOSED] IMAP connection lost']],
            'pop3' => ['pop3', "First line of one\r\n", false, ['POP3 connection broken in command']],
        ];
    }

    /**
     * The rest of the first message is on the wire before the second one is
     * asked for, so a connection still in use would read it as the answer.
     *
     * @param 'imap'|'pop3' $protocol
     * @param list<string>|false $errors
     * @param list<string> $nextErrors
     */
    #[DataProvider('stalledMessages')]
    public function test_the_late_rest_of_a_message_is_not_taken_for_the_next_one(string $protocol, string $body, array|false $errors, array $nextErrors): void
    {
        imap_timeout(IMAP_READTIMEOUT, 1);
        $connection = $this->openMailbox($protocol, 'stall');

        $this->assertSame($body, imap_body($connection, 1));
        $this->assertSame($errors, imap_errors());

        $this->server?->sendTheRest();

        $this->assertSame('', imap_body($connection, 2));
        $this->assertSame($this->loggedAfterTheLoss($protocol, $nextErrors), imap_errors());
    }

    /**
     * @return array<string, array{'imap'|'pop3', int}>
     */
    public static function idleSessions(): array
    {
        return [
            'imap' => ['imap', 0],
            'imap, expunging' => ['imap', CL_EXPUNGE],
            'pop3' => ['pop3', 0],
            'pop3, expunging' => ['pop3', CL_EXPUNGE],
        ];
    }

    /**
     * @param 'imap'|'pop3' $protocol
     */
    #[DataProvider('idleSessions')]
    public function test_ping_and_close_after_the_server_hung_up(string $protocol, int $flags): void
    {
        $connection = $this->openMailbox($protocol, 'close');
        imap_delete($connection, '1');
        $this->server?->hangUp();

        $this->assertFalse(imap_ping($connection));
        $this->assertFalse(imap_errors());

        $this->assertTrue(imap_close($connection, $flags));
        $this->assertFalse(imap_errors());
    }

    /**
     * Without a ping first, it is the expunge that finds the server gone.
     *
     * @param 'imap'|'pop3' $protocol
     */
    #[DataProvider('protocols')]
    public function test_an_expunging_close_is_the_first_to_find_the_server_gone(string $protocol): void
    {
        $connection = $this->openMailbox($protocol, 'close');
        imap_delete($connection, '1');
        $this->server?->hangUp();

        $this->assertTrue(imap_close($connection, CL_EXPUNGE));
        $this->assertFalse(imap_errors());
    }

    /**
     * @return array<string, array{'imap'|'pop3'}>
     */
    public static function protocols(): array
    {
        return ['imap' => ['imap'], 'pop3' => ['pop3']];
    }
}
