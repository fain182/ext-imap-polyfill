<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Protocol;
use ImapPolyfill\Connection\UidMode;
use ImapPolyfill\Message\SearchProgram;
use ImapPolyfill\Tests\SpeaksToAFakeServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a caller's string is allowed to put on the wire. Some arguments go
 * out bare — a flag list, a body section, a message sequence — and a line
 * break in one of those would end the command and start a second one, in a
 * session that has already logged in.
 *
 * Host-only: a divergence from the extension, which sends those bytes.
 */
class WireArgumentTest extends TestCase
{
    use SpeaksToAFakeServer;

    /**
     * @return iterable<string, array{\Closure(Protocol): void, string}>
     */
    public static function bareArguments(): iterable
    {
        yield 'a flag' => [
            fn (Protocol $p) => $p->store('STORE', ['1', '+FLAGS.SILENT', "(\\Seen)\r\nX9 STORE 1:* +FLAGS (\\Deleted)"]),
            'X9 STORE',
        ];

        yield 'a body section' => [
            fn (Protocol $p) => $p->fetch(["BODY[1]\r\nX9 LOGOUT"], [1], null, UidMode::Msgno),
            'X9 LOGOUT',
        ];

        yield 'a message sequence' => [
            fn (Protocol $p) => $p->copy("1\r\nX9 EXPUNGE", 'Archive', UidMode::Msgno),
            'X9 EXPUNGE',
        ];

        yield 'a search charset' => [
            fn (Protocol $p) => $p->search(SearchProgram::parse('SEEN'), UidMode::Msgno, "UTF-8\r\nX9 LOGOUT"),
            'X9 LOGOUT',
        ];
    }

    /**
     * @param \Closure(Protocol): void $call
     */
    #[DataProvider('bareArguments')]
    public function test_an_argument_carrying_a_line_break_never_reaches_the_wire(\Closure $call, string $injected): void
    {
        $protocol = $this->protocolServing([]);

        try {
            $call($protocol);
            $this->fail('Expected the line break to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Command argument contains a line break', $e->getMessage());
        }

        $this->stream->assertNotWritten($injected);
    }

    /** The refusal is about the shape, not the bytes: a literal is exempt. */
    public function test_an_appended_message_still_travels_with_its_line_breaks(): void
    {
        $protocol = $this->protocolServing([
            '+ Ready for literal data',
            'TAG1 OK APPEND completed',
        ]);

        $protocol->appendMessage('INBOX', "Subject: hi\r\n\r\nbody\r\n", null, null);

        $this->stream->assertWritten("Subject: hi\r\n\r\nbody\r\n");
    }

    /**
     * The commands ImapEngine has its own method for reach the wire through
     * the same send(), and their arguments are the caller's too — a folder
     * name from imap_createmailbox(). Nothing is refused there, because
     * ImapEngine hands them over as literals, whose byte count says where
     * they end. That is the dependency behaviour the guard leans on, so it
     * is checked rather than assumed.
     */
    public function test_a_folder_name_holding_a_line_break_travels_as_a_literal(): void
    {
        $protocol = $this->protocolServing([
            '+ Ready for literal data',
            'TAG1 OK CREATE completed',
        ]);

        $protocol->createFolder("Archive\r\n2025");

        $this->stream->assertWritten('TAG1 CREATE {13}');
        $this->stream->assertWritten("Archive\r\n2025");
    }

    /**
     * ImapEngine refuses a control character anywhere in a command line, so
     * a quoted string cannot carry one. A literal can: its bytes are not
     * part of the line.
     */
    public function test_a_search_string_holding_a_control_character_travels_as_a_literal(): void
    {
        $protocol = $this->protocolServing([
            '+ Ready for literal data',
            '* SEARCH 2',
            'TAG1 OK SEARCH completed',
        ]);

        $this->assertSame([2], $protocol->search(SearchProgram::parse("SUBJECT \"a\tb\""), UidMode::Msgno));

        $this->stream->assertWritten('TAG1 SEARCH SUBJECT {3}');
        $this->stream->assertWritten("a\tb");
    }

    public function test_an_acl_identifier_holding_a_control_character_travels_as_a_literal(): void
    {
        $protocol = $this->protocolServing([
            '* CAPABILITY IMAP4rev1 ACL',
            'TAG1 OK CAPABILITY completed',
            '+ Ready for literal data',
            'TAG2 OK SETACL completed',
        ]);

        $protocol->setAcl('INBOX', "a\tb", 'lr');

        $this->stream->assertWritten('TAG2 SETACL INBOX {3}');
        $this->stream->assertWritten("a\tb lr");
    }

    /** The user-facing half: true whatever happened, reason on the stack. */
    public function test_imap_setflag_full_answers_true_and_leaves_the_reason_on_the_stack(): void
    {
        $protocol = $this->protocolServing([
            '* 3 EXISTS',
            'TAG1 OK [READ-WRITE] SELECT completed',
        ]);
        $connection = \IMAP\Connection::forSession($protocol, 'INBOX', '{fake.example.com:143/imap', 'user');

        $this->assertTrue(imap_setflag_full($connection, '1', "\\Seen)\r\nX9 STORE 1:* +FLAGS (\\Deleted"));
        $this->assertSame('Command argument contains a line break', imap_last_error());
        $this->stream->assertNotWritten('X9 STORE');
    }
}
