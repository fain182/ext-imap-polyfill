<?php

namespace ImapPolyfill\Tests\Integration;

use ImapPolyfill\Tests\CapturesWarnings;
use ImapPolyfill\Tests\Support\FailingServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every function that reads messages, against a server that refuses one of
 * them, refuses everything, hangs up, or announces new mail in the middle of
 * the call. A new function is one more row of calls().
 */
final class FailedFetchTest extends TestCase
{
    use CapturesWarnings;

    private const ONE = "Date: Mon, 05 Feb 2024 10:00:00 +0000\r\nSubject: One\r\nMessage-ID: <1@example.com>\r\n\r\nFirst body\r\n";

    private const TWO = "Date: Sun, 04 Feb 2024 10:00:00 +0000\r\nSubject: Two\r\nMessage-ID: <2@example.com>\r\n\r\nBody of two\r\n";

    private const LOCKED = "X-Locked: yes\r\n".self::TWO;

    private const BLANK_LINES = [
        ' U       1) 1-Jan-1970                        (n chars)',
        ' U       2) 1-Jan-1970                        (n chars)',
    ];

    private const BLANK_POP3_LINES = [
        'N        1) 1-Jan-1970                        (n chars)',
        'N        2) 1-Jan-1970                        (n chars)',
    ];

    private const NO_UID = 'UID does not exist';

    private ?FailingServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        imap_errors();
    }

    /**
     * @param 'imap'|'pop3' $protocol
     * @param list<string> $messages
     */
    private function openMailbox(string $protocol, array $messages): \IMAP\Connection
    {
        $this->server = new FailingServer($protocol, 'close', 'body', $messages);
        $connection = imap_open($this->server->mailboxSpec(), 'alice', 'secret');
        $this->assertInstanceOf(\IMAP\Connection::class, $connection);
        imap_errors();

        return $connection;
    }

    /**
     * What each call reports, in a form short enough for a table.
     *
     * @return array<string, \Closure(\IMAP\Connection): mixed>
     */
    private static function calls(): array
    {
        $msgnos = static fn (array $overviews): array => array_column($overviews, 'msgno');
        $counts = static fn (\stdClass|false $info): array|false => $info === false ? false : [$info->Nmsgs, $info->Unread, $info->Deleted];
        $save = static function (\IMAP\Connection $c, int $flags): array {
            $file = fopen('php://memory', 'w+b');
            $saved = imap_savebody($c, $file, 2, '2', $flags);
            rewind($file);

            return [$saved, stream_get_contents($file)];
        };
        $tree = static fn (array|false $tree): array|false => $tree === false ? false : array_values(array_filter($tree, static fn (string $key): bool => str_ends_with($key, '.num'), ARRAY_FILTER_USE_KEY));

        return [
            'uid' => static fn ($c) => imap_uid($c, 2),
            'msgno' => static fn ($c) => imap_msgno($c, 2),
            'search all by uid' => static fn ($c) => imap_search($c, 'ALL', SE_UID),
            'search by date' => static fn ($c) => imap_search($c, 'BEFORE 1-Jan-2020'),
            'overview' => static fn ($c) => $msgnos(imap_fetch_overview($c, '1:2')),
            'overview by uid' => static fn ($c) => $msgnos(imap_fetch_overview($c, '1:2', FT_UID)),
            // Without the size: over POP3 the extension has it from the LIST it sent on opening the session.
            'headers' => static fn ($c) => preg_replace('/\(\d+ chars\)$/', '(n chars)', imap_headers($c)),
            'headerinfo' => static fn ($c) => (imap_headerinfo($c, 2) ?: null)?->Msgno,
            'mailboxmsginfo' => static fn ($c) => $counts(imap_mailboxmsginfo($c)),
            'mailboxmsginfo, size' => static fn ($c) => (imap_mailboxmsginfo($c) ?: null)?->Size,
            'check' => static fn ($c) => (imap_check($c) ?: null)?->Nmsgs,
            'thread' => static fn ($c) => $tree(imap_thread($c)),
            'thread by uid' => static fn ($c) => $tree(imap_thread($c, SE_UID)),
            'sort by date' => static fn ($c) => imap_sort($c, SORTDATE, false),
            'sort by date, reversed' => static fn ($c) => imap_sort($c, SORTDATE, true),
            'sort by arrival' => static fn ($c) => imap_sort($c, SORTARRIVAL, false),
            'sort by subject' => static fn ($c) => imap_sort($c, SORTSUBJECT, false),
            'sort by sender' => static fn ($c) => imap_sort($c, SORTFROM, false),
            'sort by size' => static fn ($c) => imap_sort($c, SORTSIZE, false),
            'sort of a search' => static fn ($c) => imap_sort($c, SORTDATE, false, 0, 'SEEN'),
            'sort by date, by uid' => static fn ($c) => imap_sort($c, SORTDATE, false, SE_UID),
            'fetchbody' => static fn ($c) => imap_fetchbody($c, 2, '2'),
            'fetchbody by uid' => static fn ($c) => imap_fetchbody($c, 2, '2', FT_UID),
            'fetchbody, attached header' => static fn ($c) => imap_fetchbody($c, 2, '1.0'),
            'savebody' => static fn ($c) => $save($c, 0),
            'savebody by uid' => static fn ($c) => $save($c, FT_UID),
            'body by uid' => static fn ($c) => imap_body($c, 2, FT_UID),
            'fetchheader by uid' => static fn ($c) => imap_fetchheader($c, 2, FT_UID),
            'fetchmime by uid' => static fn ($c) => imap_fetchmime($c, 2, '1', FT_UID),
            'fetchstructure by uid' => static fn ($c) => (bool) imap_fetchstructure($c, 2, FT_UID),
            'bodystruct' => static fn ($c) => imap_bodystruct($c, 2, '2'),
        ];
    }

    /**
     * By call: what it answers, and the warning it raises after its name.
     *
     * @return array<string, array<string, array{0: mixed, 1?: string}>>
     */
    private static function expected(): array
    {
        $nothingRead = [
            'uid' => [0],
            'msgno' => [0],
            'search all by uid' => [[0, 0]],
            'search by date' => [false],
            'overview' => [[]],
            'overview by uid' => [[]],
            'headers' => [self::BLANK_LINES],
            'headerinfo' => [null],
            'mailboxmsginfo' => [[2, 2, 0]],
            'check' => [null],
            'thread' => [[1, 2]],
            'thread by uid' => [[0, 0]],
            'sort by date' => [[1, 2]],
            'sort by date, reversed' => [[1, 2]],
            'sort by arrival' => [[1, 2]],
            'sort by subject' => [[1, 2]],
            'sort by sender' => [[1, 2]],
            'sort by size' => [[1, 2]],
            'sort of a search' => [[]],
            'sort by date, by uid' => [[]],
            'fetchbody' => [''],
            'fetchbody by uid' => [false, 'imap_fetchbody(): '.self::NO_UID],
            'fetchbody, attached header' => [''],
            'savebody' => [[true, '']],
            'savebody by uid' => [[false, ''], 'imap_savebody(): '.self::NO_UID],
            'body by uid' => [false, 'imap_body(): '.self::NO_UID],
            'fetchheader by uid' => [false, 'imap_fetchheader(): '.self::NO_UID],
            'fetchmime by uid' => [false, 'imap_fetchmime(): '.self::NO_UID],
            'fetchstructure by uid' => [false, 'imap_fetchstructure(): '.self::NO_UID],
            'bodystruct' => [false],
        ];

        $emptyPop3Messages = [
            'uid' => [2],
            'msgno' => [2],
            'search all by uid' => [[1, 2]],
            'search by date' => [[1, 2]],
            'overview' => [[1, 2]],
            'overview by uid' => [[1, 2]],
            'headers' => [self::BLANK_POP3_LINES],
            'headerinfo' => ['   2'],
            'mailboxmsginfo' => [[2, 2, 0]],
            'check' => [null],
            'thread' => [[1, 2]],
            'thread by uid' => [[1, 2]],
            'sort by date' => [[1, 2]],
            'sort by date, reversed' => [[1, 2]],
            'sort by arrival' => [[1, 2]],
            'sort by subject' => [[1, 2]],
            'sort by sender' => [[1, 2]],
            'sort by size' => [[1, 2]],
            'sort of a search' => [[]],
            'sort by date, by uid' => [[1, 2]],
            'fetchbody' => [''],
            'fetchbody by uid' => [''],
            'fetchbody, attached header' => [''],
            'savebody' => [[true, '']],
            'savebody by uid' => [[true, '']],
            'body by uid' => [''],
            'fetchheader by uid' => [''],
            'fetchmime by uid' => [''],
            'fetchstructure by uid' => [true],
            'bodystruct' => [false],
        ];

        return [
            'imap, one message refused' => [
                'uid' => [2],
                'msgno' => [2],
                'search all by uid' => [[1, 2]],
                'overview' => [[1]],
                'overview by uid' => [[1]],
                'headers' => [['         1) 1-Feb-2024                      One (n chars)', self::BLANK_LINES[1]]],
                'headerinfo' => [null],
                'mailboxmsginfo' => [[2, 1, 0]],
                'mailboxmsginfo, size' => [strlen(self::ONE)],
                'check' => [2],
                'thread' => [[2, 1]],
                'thread by uid' => [[2, 1]],
                'sort by date' => [[2, 1]],
                'sort by date, reversed' => [[1, 2]],
                'sort by arrival' => [[2, 1]],
                'sort by subject' => [[2, 1]],
                'sort by sender' => [[1, 2]],
                'sort by size' => [[2, 1]],
                'sort of a search' => [[2, 1]],
                'sort by date, by uid' => [[2, 1]],
                'fetchbody' => [''],
                'fetchbody by uid' => [''],
                'fetchbody, attached header' => [''],
                'savebody' => [[true, '']],
                'savebody by uid' => [[true, '']],
                'body by uid' => [''],
                'fetchheader by uid' => [''],
                'fetchmime by uid' => [''],
                'fetchstructure by uid' => [false, 'imap_fetchstructure(): No body information available'],
                'bodystruct' => [false],
            ],
            'imap, everything refused' => $nothingRead,
            'imap, connection lost' => $nothingRead,
            // The answers that do not depend on when the third message is noticed.
            'imap, new mail' => [
                'uid' => [2],
                'msgno' => [2],
                'search all by uid' => [[1, 2, 3]],
                'overview' => [[1, 2]],
                'overview by uid' => [[1, 2]],
                'check' => [3],
            ],
            'pop3, one message refused' => [
                'search by date' => [[2]],
                'headers' => [['N        1) 5-Feb-2024                      One (n chars)', self::BLANK_POP3_LINES[1]]],
                'mailboxmsginfo, size' => [strlen(self::ONE.self::LOCKED)],
                'check' => [2],
                'thread' => [[2, 1]],
                'thread by uid' => [[2, 1]],
                'sort by date' => [[2, 1]],
                'sort by subject' => [[2, 1]],
                'sort by date, by uid' => [[2, 1]],
            ] + $emptyPop3Messages,
            'pop3, everything refused' => $emptyPop3Messages,
            'pop3, connection lost' => $emptyPop3Messages,
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failures(): iterable
    {
        foreach (self::expected() as $failure => $answers) {
            foreach (array_keys($answers) as $call) {
                yield "{$failure}: {$call}" => [$failure, $call];
            }
        }
    }

    #[DataProvider('failures')]
    public function test_a_failed_fetch_leaves_only_its_message_empty(string $failure, string $call): void
    {
        [$protocol, $what] = explode(', ', $failure);
        $second = $what === 'one message refused' ? self::LOCKED : self::TWO;
        $connection = $this->openMailbox($protocol, [self::ONE, $second]);

        match ($what) {
            'everything refused' => $this->server?->refuseEverything(),
            'connection lost' => $this->server?->hangUp(),
            'new mail' => $this->server?->deliver(),
            'one message refused' => null,
        };

        $answer = self::expected()[$failure][$call];

        $this->assertSame(
            [$answer[0], array_slice($answer, 1)],
            $this->capturingWarnings(static fn () => self::calls()[$call]($connection)),
        );
    }

    public function test_the_reason_is_on_the_error_stack(): void
    {
        $connection = $this->openMailbox('imap', [self::ONE, self::LOCKED]);

        imap_headers($connection);

        // The extension may log one refusal more than once.
        $this->assertSame(['locked'], array_values(array_unique(imap_errors() ?: [])));
    }

    public function test_a_loss_is_logged_once_for_a_call_that_reads_one_message(): void
    {
        $connection = $this->openMailbox('imap', [self::ONE, self::TWO]);
        $this->server?->hangUp();

        $this->assertFalse(imap_headerinfo($connection, 1));
        $this->assertSame(['[CLOSED] IMAP connection broken (server response)'], imap_errors());
    }

    public function test_a_pop3_loss_is_logged_by_the_call_that_found_it(): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('The extension logs no POP3 loss (README, "Notes on individual functions").');
        }

        $connection = $this->openMailbox('pop3', [self::ONE, self::TWO]);
        $this->server?->hangUp();

        imap_fetch_overview($connection, '1:2');

        $this->assertSame(['POP3 connection closed unexpectedly'], imap_errors());
        imap_uid($connection, 1);
        imap_num_msg($connection);
        imap_search($connection, 'ALL');
        $this->assertFalse(imap_errors());
    }

    public function test_a_pop3_loss_is_logged_once_for_the_connection(): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('The extension logs no POP3 loss (README, "Notes on individual functions").');
        }

        $connection = $this->openMailbox('pop3', [self::ONE, self::TWO]);
        $this->server?->hangUp();
        imap_fetch_overview($connection, '1:2');
        imap_errors();

        imap_fetch_overview($connection, '1:2');
        imap_body($connection, 1);
        imap_fetchstructure($connection, 2);

        $this->assertFalse(imap_errors());
    }
}
