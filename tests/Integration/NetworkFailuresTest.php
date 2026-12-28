<?php

namespace ImapPolyfill\Tests\Integration;

use ImapPolyfill\Tests\CapturesWarnings;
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
    use CapturesWarnings;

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
     * @param list<string> $messages
     */
    private function openMailbox(string $protocol, string $afterCut, array $messages = self::MESSAGES): \IMAP\Connection
    {
        $this->server = new FailingServer($protocol, $afterCut, self::CUT_AFTER, $messages);
        $connection = imap_open($this->server->mailboxSpec(), 'alice', 'secret');
        $this->assertInstanceOf(\IMAP\Connection::class, $connection);
        imap_errors();

        return $connection;
    }

    /**
     * What the first read to find the connection lost leaves in imap_errors(). Over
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
     * @return array<string, array{\Closure(\IMAP\Connection, int): mixed, mixed, list<string>}>
     */
    public static function failedFetches(): array
    {
        return [
            'imap_fetchheader' => [static fn (\IMAP\Connection $c, int $flags) => imap_fetchheader($c, 1, $flags), '', []],
            'imap_fetchmime' => [static fn (\IMAP\Connection $c, int $flags) => imap_fetchmime($c, 1, '1', $flags), '', []],
            'imap_fetchbody' => [static fn (\IMAP\Connection $c, int $flags) => imap_fetchbody($c, 1, '1', $flags), '', []],
            'imap_body' => [static fn (\IMAP\Connection $c, int $flags) => imap_body($c, 1, $flags), '', []],
            'imap_fetchstructure' => [
                static fn (\IMAP\Connection $c, int $flags) => imap_fetchstructure($c, 1, $flags),
                false,
                ['imap_fetchstructure(): No body information available'],
            ],
        ];
    }

    /**
     * @param \Closure(\IMAP\Connection, int): mixed $fetch
     * @param list<string> $warnings
     */
    #[DataProvider('failedFetches')]
    public function test_a_fetch_that_finds_the_server_gone(\Closure $fetch, mixed $answer, array $warnings): void
    {
        $connection = $this->openMailbox('imap', 'close');
        $this->server?->hangUp();

        $this->assertSame([$answer, $warnings], $this->capturingWarnings(static fn () => $fetch($connection, 0)));
        $this->assertSame(['[CLOSED] IMAP connection broken (server response)'], imap_errors());
    }

    /**
     * @param \Closure(\IMAP\Connection, int): mixed $fetch
     * @param list<string> $warnings
     */
    #[DataProvider('failedFetches')]
    public function test_a_fetch_the_server_refuses(\Closure $fetch, mixed $answer, array $warnings): void
    {
        $connection = $this->openMailbox('imap', 'close', ["Subject: One\r\nX-Locked: yes\r\n\r\nBody\r\n"]);

        $this->assertSame([$answer, $warnings], $this->capturingWarnings(static fn () => $fetch($connection, 0)));
        // The extension may log one refusal more than once.
        $this->assertSame(['locked'], array_values(array_unique(imap_errors() ?: [])));
    }

    /**
     * With the server gone, nothing says which message the uid names.
     *
     * @return array<string, array{string, \Closure(\IMAP\Connection, int): mixed}>
     */
    public static function fetchesByUid(): array
    {
        $cases = ['imap_savebody' => ['imap_savebody', static fn (\IMAP\Connection $c, int $flags) => imap_savebody($c, fopen('php://memory', 'w+b'), 1, '1', $flags)]];
        foreach (self::failedFetches() as $function => [$fetch]) {
            $cases[$function] = [$function, $fetch];
        }

        return $cases;
    }

    /**
     * @param \Closure(\IMAP\Connection, int): mixed $fetch
     */
    #[DataProvider('fetchesByUid')]
    public function test_a_fetch_by_uid_that_finds_the_server_gone(string $function, \Closure $fetch): void
    {
        $connection = $this->openMailbox('imap', 'close');
        $this->server?->hangUp();

        $this->assertSame(
            [false, ["{$function}(): UID does not exist"]],
            $this->capturingWarnings(static fn () => $fetch($connection, FT_UID)),
        );
        $this->assertSame(['[CLOSED] IMAP connection broken (server response)'], imap_errors());
    }

    /**
     * @param \Closure(\IMAP\Connection, int): mixed $fetch
     * @param list<string> $warnings
     */
    #[DataProvider('failedFetches')]
    public function test_a_fetch_by_a_uid_read_before_the_server_was_gone(\Closure $fetch, mixed $answer, array $warnings): void
    {
        $connection = $this->openMailbox('imap', 'close');
        $this->assertSame(1, imap_uid($connection, 1));
        $this->server?->hangUp();

        $this->assertSame([$answer, $warnings], $this->capturingWarnings(static fn () => $fetch($connection, FT_UID)));
        $this->assertSame(['[CLOSED] IMAP connection broken (server response)'], imap_errors());
    }

    /**
     * @param \Closure(\IMAP\Connection, int): mixed $fetch
     * @param list<string> $warnings
     */
    #[DataProvider('failedFetches')]
    public function test_a_connection_lost_on_a_message_whose_uid_was_found(\Closure $fetch, mixed $answer, array $warnings): void
    {
        $connection = $this->openMailbox('imap', 'close');
        $this->server?->hangUpOnMessage();

        $this->assertSame([$answer, $warnings], $this->capturingWarnings(static fn () => $fetch($connection, FT_UID)));
        $this->assertSame(['[CLOSED] IMAP connection broken (server response)'], imap_errors());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function numberings(): array
    {
        return ['by message number' => [0], 'by uid' => [FT_UID]];
    }

    #[DataProvider('numberings')]
    public function test_a_pop3_message_is_an_empty_one_once_the_server_is_gone(int $flags): void
    {
        $connection = $this->openMailbox('pop3', 'close');
        $this->server?->hangUp();

        $this->assertSame('', imap_fetchheader($connection, 1, $flags));
        $this->assertSame('', imap_fetchmime($connection, 1, '1', $flags));
        $this->assertEquals(
            (object) [
                'type' => TYPETEXT,
                'encoding' => ENC7BIT,
                'ifsubtype' => 1,
                'subtype' => 'PLAIN',
                'ifdescription' => 0,
                'ifid' => 0,
                'ifdisposition' => 0,
                'ifdparameters' => 0,
                'ifparameters' => 1,
                'parameters' => [(object) ['attribute' => 'CHARSET', 'value' => 'US-ASCII']],
            ],
            imap_fetchstructure($connection, 1, $flags),
        );
        imap_errors();
    }

    public function test_a_pop3_structure_keeps_the_header_read_before_the_server_was_gone(): void
    {
        $connection = $this->openMailbox('pop3', 'close', ["Subject: One\r\nContent-Type: text/html\r\n\r\nBody\r\n"]);
        imap_fetchheader($connection, 1);
        $this->server?->hangUp();

        $structure = imap_fetchstructure($connection, 1);

        $this->assertInstanceOf(\stdClass::class, $structure);
        $this->assertSame('HTML', $structure->subtype);
        imap_errors();
    }

    public function test_a_pop3_connection_lost_under_several_messages_raises_no_warning(): void
    {
        $connection = $this->openMailbox('pop3', 'close', [...self::MESSAGES, "Subject: Three\r\n\r\nBody of three\r\n"]);
        // Read before the loss, so that the polyfill knows it may pipeline
        // the other two: the second write is the one that fails.
        imap_fetchheader($connection, 1);
        $this->server?->hangUp();

        [, $warnings] = $this->capturingWarnings(static fn () => imap_sort($connection, SORTSUBJECT, false));

        $this->assertSame([], $warnings);
        imap_errors();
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
