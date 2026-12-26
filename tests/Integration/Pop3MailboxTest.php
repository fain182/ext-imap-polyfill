<?php

namespace ImapPolyfill\Tests\Integration;

use ImapPolyfill\Tests\CapturesWarnings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * POP3 message reading, flags/delete, search, and structure. POP3 only has
 * the INBOX, so a test cannot take a folder of its own: it takes the INBOX
 * emptied. Assertions still count from what is there, as the INBOX of a
 * remote server is left alone.
 */
final class Pop3MailboxTest extends GreenmailTestCase
{
    use CapturesWarnings;

    protected function setUp(): void
    {
        // Only a fixture's INBOX: the suite can be pointed at a real mailbox.
        if (in_array(self::host(), ['127.0.0.1', 'localhost', 'greenmail'], true)) {
            self::seedClient()->emptyFolder('INBOX');
        }
    }

    public function test_headerinfo_body_and_fetchbody(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage(
            "From: alice@example.com\r\nTo: bob@example.com\r\nSubject: Hello\r\n\r\nHello body\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $header = imap_headerinfo($connection, $count);
        $this->assertSame('Hello', $header->subject);
        $this->assertSame('alice@example.com', $header->from[0]->mailbox.'@'.$header->from[0]->host);

        $this->assertSame("Hello body\r\n", imap_body($connection, $count));
        $this->assertSame("Hello body\r\n", imap_fetchbody($connection, $count, '1'));

        imap_close($connection);
    }

    public function test_fetch_overview(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage("Subject: Overview Me\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $overview = imap_fetch_overview($connection, (string) $count);

        $this->assertCount(1, $overview);
        $this->assertSame('Overview Me', $overview[0]->subject);
        $this->assertSame($count, $overview[0]->msgno);

        imap_close($connection);
    }

    /**
     * POP3 has no SORT command, so the ordering is computed locally, by RFC
     * 5256 base subjects: "Re: Zulu" sorts on "zulu" and lands ahead of
     * "Zulus". This is the only place the local sort still runs against a
     * live server — over IMAP it is the server's job (ImapSortTest).
     * Asserted on the two seeded messages only.
     */
    public function test_sort_orders_locally_when_the_protocol_has_no_sort(): void
    {
        $folder = self::seedClient()->getFolder('INBOX');
        $folder->appendMessage("Subject: Zulus\r\n\r\nBody");
        $folder->appendMessage("Subject: Re: Zulu\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        $sorted = imap_sort($connection, SORTSUBJECT, false);

        $positions = array_flip($sorted);
        $this->assertLessThan($positions[$count - 1], $positions[$count]);

        imap_close($connection);
    }

    /**
     * c-client's POP3 driver numbers messages 1..n and uses that number as
     * the uid, ignoring the server's UIDL string entirely.
     *
     * Greenmail answers UIDL with "1 1", "2 2", so a uid taken from the UIDL
     * looks identical here and this assertion cannot fail against it. It
     * fails against a server whose UIDL is an opaque token — Dovecot's
     * "000000016a759b25" casts to 16 — which is what `make cross-check`
     * is for.
     */
    public function test_uid_is_the_message_number(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Uid Rule\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame($count, imap_uid($connection, $count));
        $this->assertSame($count, imap_msgno($connection, $count));

        imap_close($connection);
    }

    public function test_uid_stable_across_reconnect(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage("Subject: Uid Me\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        $uid = imap_uid($connection, $count);
        imap_close($connection);

        $reconnected = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $this->assertSame($uid, imap_uid($reconnected, $count));
        $this->assertSame($count, imap_msgno($reconnected, $uid));
        imap_close($reconnected);
    }

    public function test_search_all_and_subject(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $marker = 'Uniq'.uniqid();
        $folder->appendMessage("Subject: {$marker}\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $all = imap_search($connection, 'ALL');
        $this->assertIsArray($all);
        $this->assertContains($count, $all);

        $bySubject = imap_search($connection, 'SUBJECT '.$marker);
        $this->assertSame([$count], $bySubject);

        imap_close($connection);
    }

    public function test_search_matches_header_terms_against_the_decoded_header(): void
    {
        $marker = 'Pop3Mime'.uniqid();
        self::seedClient()->getFolder('INBOX')->appendMessage(
            "From: =?UTF-8?Q?Jos=C3=A9_{$marker}?= <jose@example.com>\r\n"
            ."Subject: =?UTF-8?B?".base64_encode("Caf\u{e9} {$marker}")."?=\r\n"
            ."\r\n"
            ."Body\r\n"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame([$count], imap_search($connection, "SUBJECT \"Caf\u{e9} {$marker}\""));
        $this->assertSame([$count], imap_search($connection, "SUBJECT \"caf\u{e9} ".strtolower($marker).'"'));
        $this->assertSame([$count], imap_search($connection, "FROM \"Jos\u{e9} {$marker}\""));
        $this->assertSame([$count], imap_search($connection, "TEXT \"Caf\u{e9} {$marker}\""));
        $this->assertFalse(imap_search($connection, 'SUBJECT "=?UTF-8?B?"'.' FROM '.$marker));

        imap_close($connection);
    }

    public function test_search_body_reads_the_decoded_text_parts(): void
    {
        $marker = 'Pop3Body'.uniqid();
        self::seedClient()->getFolder('INBOX')->appendMessage(
            "MIME-Version: 1.0\r\n"
            ."Subject: {$marker}\r\n"
            ."Content-Type: multipart/mixed; boundary=\"b\"\r\n"
            ."\r\n"
            ."--b\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: base64\r\n"
            ."Content-Description: Desc{$marker}\r\n"
            ."\r\n"
            .base64_encode("Z\u{fc}rich{$marker}")."\r\n"
            ."--b\r\n"
            ."Content-Type: text/plain; charset=ISO-8859-1\r\n"
            ."Content-Transfer-Encoding: quoted-printable\r\n"
            ."\r\n"
            ."caf=E9 Qp{$marker}\r\n"
            ."--b\r\n"
            ."Content-Type: text/plain\r\n"
            ."Content-Transfer-Encoding: 8bit\r\n"
            ."\r\n"
            ."Stra\u{df}e{$marker}\r\n"
            ."--b\r\n"
            ."Content-Type: application/octet-stream\r\n"
            ."Content-Transfer-Encoding: base64\r\n"
            ."\r\n"
            .base64_encode("Hidden{$marker}")."\r\n"
            ."--b\r\n"
            ."Content-Type: message/rfc822\r\n"
            ."\r\n"
            ."Subject: Nested{$marker}\r\n"
            ."\r\n"
            ."Inner{$marker}\r\n"
            ."--b--\r\n"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame([$count], imap_search($connection, "BODY \"Z\u{fc}rich{$marker}\""));
        $this->assertSame([$count], imap_search($connection, "BODY \"caf\u{e9} Qp{$marker}\""));
        $this->assertSame([$count], imap_search($connection, "BODY \"Stra\u{df}e{$marker}\""));
        $this->assertSame([$count], imap_search($connection, "BODY Inner{$marker}"));
        $this->assertFalse(imap_search($connection, "BODY Hidden{$marker}"));
        $this->assertFalse(imap_search($connection, "BODY Desc{$marker}"));
        $this->assertFalse(imap_search($connection, "BODY Nested{$marker}"));
        $this->assertSame([$count], imap_search($connection, "TEXT Desc{$marker}"));
        $this->assertSame([$count], imap_search($connection, "TEXT Nested{$marker}"));
        $this->assertFalse(imap_search($connection, "TEXT Hidden{$marker}"));

        imap_close($connection);
    }

    public function test_search_dates_compare_the_date_header_as_written(): void
    {
        $marker = 'Pop3Date'.uniqid();
        $folder = self::seedClient()->getFolder('INBOX');
        $folder->appendMessage("Date: Mon, 1 Jan 2024 23:30:00 -0500\r\nSubject: {$marker}Zone\r\n\r\nBody\r\n");
        $folder->appendMessage("Date: 5 Feb 2025 25:00:00 +0000\r\nSubject: {$marker}BadTime\r\n\r\nBody\r\n");
        $folder->appendMessage("Subject: {$marker}NoDate\r\n\r\nBody\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame([$count - 2], imap_search($connection, "ON 1-Jan-2024 SUBJECT {$marker}Zone"));
        $this->assertSame([$count - 1], imap_search($connection, "ON 5-Feb-2025 SUBJECT {$marker}BadTime"));
        $this->assertSame([$count], imap_search($connection, "BEFORE 2-Jan-1970 SUBJECT {$marker}NoDate"));
        $this->assertFalse(imap_search($connection, "SINCE 2-Jan-1970 SUBJECT {$marker}NoDate"));

        imap_close($connection);
    }

    public function test_an_address_search_reads_the_parsed_list(): void
    {
        $marker = 'Pop3Addr'.uniqid();
        $count = $this->seedPop3(
            "Subject: {$marker}\r\n"
            ."From: <bare@x.org>\r\n"
            ."To: one@x.org\r\n"
            ."To: two@x.org\r\n"
            ."Cc: jane@y.org (Jane Roe)\r\n"
            ."Bcc: a@x.org , =?UTF-8?Q?Jos=C3=A9?= <jose@x.org>\r\n"
            ."\r\nBody\r\n"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $search = static fn (string $criteria): array|false => imap_search($connection, "SUBJECT {$marker} {$criteria}");

        $this->assertSame([$count], $search('FROM "BARE@X.ORG"'));
        $this->assertFalse($search('FROM "<bare"'));
        $this->assertSame([$count], $search('TO "two@x.org"'));
        $this->assertSame([$count], $search('CC "Jane Roe <jane"'));
        // A bare comma joins the entries, and an encoded name behind one is
        // no encoded word.
        $this->assertSame([$count], $search('BCC "a@x.org,=?UTF-8?Q?Jos=C3=A9?= <jose"'));
        $this->assertFalse($search("BCC \"Jos\u{e9}\""));

        imap_close($connection);
    }

    /** What cron writes, with no host for the server's own to stand in for. */
    public function test_an_address_without_a_host_is_given_the_missing_host_name(): void
    {
        $marker = 'Pop3Cron'.uniqid();
        $count = $this->seedPop3("Subject: {$marker}\r\nFrom: root (Cron Daemon)\r\nTo: root\r\n\r\nBody\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $overview = imap_fetch_overview($connection, (string) $count)[0];
        $this->assertSame('Cron Daemon <root@".MISSING-HOST-NAME.">', $overview->from);
        $this->assertSame('root@".MISSING-HOST-NAME."', $overview->to);
        $this->assertSame('.MISSING-HOST-NAME.', imap_headerinfo($connection, $count)->from[0]->host);
        $this->assertSame([$count], imap_search($connection, "SUBJECT {$marker} FROM \"MISSING-HOST\""));

        imap_close($connection);
    }

    /** The envelope is parsed once, so its complaint is logged once. */
    public function test_a_search_logs_a_malformed_address_once(): void
    {
        $marker = 'Pop3Bad'.uniqid();
        $count = $this->seedPop3("Subject: {$marker}\r\nTo: a@x.org {$marker}@x.org\r\n\r\nBody\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        imap_search($connection, "SUBJECT {$marker}");
        imap_search($connection, 'TO a@x.org');
        imap_fetch_overview($connection, (string) $count);

        $complaint = "Must use comma to separate addresses: {$marker}@x.org";
        $this->assertCount(1, array_keys(imap_errors() ?: [], $complaint, true));

        imap_close($connection);
    }

    /**
     * One entry per envelope parse, each logging the two malformed
     * addresses. A date reads every envelope before the flags are looked at,
     * a body parses it anew, and a TEXT found in the header parses nothing.
     *
     * @return array<string, array{string, int}>
     */
    public static function searchesOverAMalformedAddress(): array
    {
        return [
            'date' => ['SINCE "1-Jan-2020"', 1],
            'body' => ['BODY "MARKERbody"', 1],
            'subject' => ['SUBJECT "MARKER"', 1],
            'text in the header' => ['TEXT "MARKER"', 0],
            'text in the body' => ['TEXT "MARKERbody"', 1],
            'flag' => ['UNSEEN', 0],
            'date after a flag that fails' => ['SEEN SINCE "1-Jan-2020"', 1],
            'subject before a flag that fails' => ['SUBJECT "MARKER" SEEN', 0],
            'date and body' => ['SINCE "1-Jan-2020" BODY "MARKERbody"', 2],
            'body before a subject' => ['BODY "MARKERbody" SUBJECT "MARKER"', 2],
            'body before a subject that fails' => ['BODY "MARKERbody" SUBJECT "MARKERbody"', 1],
        ];
    }

    #[DataProvider('searchesOverAMalformedAddress')]
    public function test_a_search_logs_a_malformed_address_each_time_the_envelope_is_parsed(string $criteria, int $parses): void
    {
        $marker = 'Pop3Log'.uniqid();
        $this->seedPop3(
            "Date: Mon, 1 Jan 2024 10:00:00 +0000\r\nSubject: {$marker}\r\n"
            ."From: Mail {$marker} <>\r\nTo: a@x.org {$marker}@x.org\r\n\r\n{$marker}body\r\n"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        imap_search($connection, str_replace('MARKER', $marker, $criteria));

        $complaints = [
            "Must use comma to separate addresses: {$marker} <>",
            "Must use comma to separate addresses: {$marker}@x.org",
        ];
        $this->assertSame(
            $parses === 0 ? [] : array_merge(...array_fill(0, $parses, $complaints)),
            array_values(array_intersect(imap_errors() ?: [], $complaints)),
        );

        imap_close($connection);
    }

    /** Parsing the body parses the envelope with it, one already read included. */
    public function test_reading_the_structure_logs_a_malformed_address_again(): void
    {
        $marker = 'Pop3Struct'.uniqid();
        $count = $this->seedPop3("Subject: {$marker}\r\nTo: a@x.org {$marker}@x.org\r\n\r\nBody\r\n");
        $countComplaints = static function (callable $read) use ($marker): int {
            $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
            imap_errors();
            $read($connection);
            $errors = imap_errors() ?: [];
            imap_close($connection);

            return count(array_keys($errors, "Must use comma to separate addresses: {$marker}@x.org", true));
        };

        $this->assertSame(1, $countComplaints(static fn ($connection) => imap_fetchstructure($connection, $count)));
        $this->assertSame(1, $countComplaints(static fn ($connection) => imap_fetchbody($connection, $count, '1')));
        $this->assertSame(2, $countComplaints(static function ($connection) use ($count): void {
            imap_headerinfo($connection, $count);
            imap_fetchstructure($connection, $count);
        }));
    }

    public function test_a_search_folds_case_beyond_ascii(): void
    {
        $marker = 'Pop3Fold'.uniqid();
        $count = $this->seedPop3(
            "Subject: =?UTF-8?B?".base64_encode("CITT\u{c0}{$marker}")."?=\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: base64\r\n"
            ."\r\n"
            .base64_encode("PERCH\u{c9}{$marker} \u{39f}\u{394}\u{39f}\u{3a3}{$marker}")."\r\n"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertSame([$count], imap_search($connection, "BODY \"perch\u{e9}{$marker}\"", SE_FREE, 'UTF-8'));
        $this->assertSame([$count], imap_search($connection, "BODY \"perch\u{e9}{$marker}\""));
        $this->assertSame([$count], imap_search($connection, "BODY \"\u{3bf}\u{3b4}\u{3bf}\u{3c2}{$marker}\""));
        $this->assertSame([$count], imap_search($connection, "SUBJECT \"citt\u{e0}{$marker}\""));

        imap_close($connection);
    }

    public function test_a_search_reads_compatibility_characters_as_the_plain_ones(): void
    {
        $marker = 'pop3compat'.uniqid();
        $word = static fn (string $text): string => '=?UTF-8?B?'.base64_encode($text).'?=';
        $count = $this->seedPop3(
            'Subject: '.$word("Ｈｅｌｌｏ{$marker}")."\r\n"
            .'From: '.$word("Foo™{$marker}")." <a@example.com>\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: base64\r\n"
            ."\r\n"
            .chunk_split(base64_encode(
                "𝐇𝐄𝐋𝐋𝐎{$marker} wait…{$marker} 10\u{A0}euro{$marker} 20\u{202F}euro{$marker} "
                ."cafe\u{301}{$marker} 𝐛𝐨𝐥𝐝{$marker} oﬃce{$marker} straße{$marker} 한국{$marker}"
            ))
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        foreach ([
            "SUBJECT \"hello{$marker}\"",
            "FROM \"footm{$marker}\"",
            "TEXT \"hello{$marker}\"",
            "BODY \"hello{$marker}\"",
            "BODY \"wait...{$marker}\"",
            "BODY \"10 euro{$marker}\"",
            "BODY \"20 euro{$marker}\"",
            "BODY \"caf\u{e9}{$marker}\"",
            "BODY \"oﬃce{$marker}\"",
            "BODY \"straße{$marker}\"",
            "BODY \"한국{$marker}\"",
        ] as $criteria) {
            $this->assertSame([$count], imap_search($connection, $criteria, SE_FREE, 'UTF-8'), $criteria);
        }

        // The case is folded before the character is decomposed, one
        // character to one, so these are not the plain letters.
        foreach (["bold{$marker}", "office{$marker}", "strasse{$marker}"] as $term) {
            $this->assertFalse(imap_search($connection, "BODY \"{$term}\"", SE_FREE, 'UTF-8'), $term);
        }

        imap_close($connection);
    }

    public function test_a_search_without_the_accent_finds_the_accented_letter(): void
    {
        $marker = 'Pop3Accent'.uniqid();
        $count = $this->seedPop3(
            "Subject: =?UTF-8?B?".base64_encode("{$marker} caf\u{e9}")."?=\r\n\r\nBody"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertSame([$count], imap_search($connection, "SUBJECT \"{$marker} cafe\""));

        imap_close($connection);
    }

    /**
     * The charsets c-client's utf8_csvalid table knows, as its refusal lists
     * them. POP3 has no SEARCH, so the charset is c-client's to check rather
     * than a server's.
     */
    private const BADCHARSET = '[BADCHARSET (US-ASCII UTF-8 UTF-7 ISO-8859-1 ISO-8859-2 ISO-8859-3 ISO-8859-4 '
        .'ISO-8859-5 ISO-8859-6 ISO-8859-7 ISO-8859-8 ISO-8859-9 ISO-8859-10 ISO-8859-11 ISO-8859-13 ISO-8859-14 '
        .'ISO-8859-15 ISO-8859-16 KOI8-R KOI8-U KOI8-RU TIS-620 VISCII GBK GB2312 CN-GB ISO-2022-CN CN-GB-12345 '
        .'BIG5 CN-BIG5 BIG-5 ISO-2022-JP EUC-JP SHIFT_JIS SHIFT-JIS ISO-2022-JP-1 ISO-2022-JP-2 ISO-2022-KR EUC-KR '
        .'KSC5601 KSC_5601 KS_C_5601-1987 KS_C_5601-1989 KS_C_5601-1992 KS_C_5601-1997 WINDOWS-874 CP874 '
        .'WINDOWS-936 CP936 WINDOWS-949 CP949 X-WINDOWS-949 WINDOWS-1250 CP1250 WINDOWS-1251 CP1251 WINDOWS-1252 '
        .'CP1252 WINDOWS-1253 CP1253 WINDOWS-1254 CP1254 WINDOWS-1255 CP1255 WINDOWS-1256 CP1256 WINDOWS-1257 '
        .'CP1257 WINDOWS-1258 CP1258 IBM367 IBM437 IBM737 IBM775 IBM850 IBM852 IBM855 IBM857 IBM860 IBM861 IBM862 '
        .'IBM863 IBM864 IBM865 IBM866 IBM869 IBM874 ANSI_X3.4-1968 UNICODE-1-1-UTF-7 UCS-2 UCS-4 UTF-16)] '
        .'Unknown charset: ';

    public function test_search_refuses_a_charset_c_client_does_not_know(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Charset\r\n\r\nBody");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $this->assertFalse(imap_search($connection, 'ALL', SE_FREE, 'X-NO-SUCH'));
        $this->assertSame([self::BADCHARSET.'X-NO-SUCH'], imap_errors());

        imap_close($connection);
    }

    /**
     * Left out, the charset is php_imap.c's NULL and nothing is checked.
     * Passed as '', it is a name, and not one in the table.
     */
    public function test_search_refuses_an_empty_charset_but_not_an_omitted_one(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Charset\r\n\r\nBody");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $this->assertFalse(imap_search($connection, 'ALL', SE_FREE, ''));
        $this->assertSame([self::BADCHARSET], imap_errors());
        $this->assertContains(imap_num_msg($connection), imap_search($connection, 'ALL', SE_FREE) ?: []);

        imap_close($connection);
    }

    /**
     * The terms are converted from the charset named to UTF-8 before they
     * are compared, so a Latin-1 term finds the same word in a UTF-8 body.
     */
    public function test_search_reads_the_terms_in_the_charset_given(): void
    {
        $marker = 'Pop3Latin'.uniqid();
        self::seedClient()->getFolder('INBOX')->appendMessage(
            "Subject: {$marker}\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: 8bit\r\n"
            ."\r\n"
            ."A caf\u{e9}{$marker} in the body\r\n"
        );
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame([$count], imap_search($connection, "BODY \"caf\xe9{$marker}\"", SE_FREE, 'ISO-8859-1'));

        imap_close($connection);
    }

    /**
     * mail_sort_compare() reverses the key and nothing else: messages that
     * tie on it still come back lowest message number first.
     */
    public function test_a_reversed_local_sort_keeps_ties_in_message_order(): void
    {
        $marker = 'Pop3ReverseTie'.uniqid();
        $folder = self::seedClient()->getFolder('INBOX');

        foreach ([1, 2, 3] as $ignored) {
            $folder->appendMessage("Subject: {$marker}\r\n\r\nSame size");
        }

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame(
            [$count - 2, $count - 1, $count],
            imap_sort($connection, SORTSIZE, true, 0, "SUBJECT \"{$marker}\""),
        );

        imap_close($connection);
    }

    /**
     * The local sort compares a text key as text: a numeric mailbox is not
     * ordered as a number, so "713224" comes before "98487".
     */
    public function test_a_local_sort_compares_numeric_text_as_text(): void
    {
        $marker = strtolower('numkey'.uniqid());
        $folder = self::seedClient()->getFolder('INBOX');
        $folder->appendMessage("From: 98487@{$marker}.example\r\nSubject: x\r\n\r\nBody");
        $folder->appendMessage("From: 713224@{$marker}.example\r\nSubject: x\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame(
            [$count, $count - 1],
            imap_sort($connection, SORTFROM, false, 0, "FROM \"{$marker}\""),
        );

        imap_close($connection);
    }

    /**
     * Seeds the POP3 INBOX and opens it, on a session that has read none of
     * the messages: c-client remembers the day of one it has.
     *
     * @return array{\IMAP\Connection, array<int, string>} the connection, and each seeded message's name by its number
     */
    private function openWithBrokenDates(): array
    {
        $dates = [
            'in 2015' => 'Tue, 3 Feb 2015 10:00:00 +0000',
            'a zone that is none' => 'Tue, 12 Oct 2010 16:21:05 H0500',
            'the year 3609' => 'Mon, 30 Jun 3609 15:33:50 +0600',
            'hour 25 in 2018' => 'Fri, 12 Oct 2018 25:00:00 +0000',
            'in 2020' => 'Mon, 3 Feb 2020 10:00:00 +0000',
            'in 2005' => 'Thu, 3 Feb 2005 10:00:00 +0000',
        ];
        $tag = uniqid();
        $folder = self::seedClient()->getFolder('INBOX');

        foreach (array_values($dates) as $index => $date) {
            $folder->appendMessage("Message-ID: <{$index}.{$tag}@example.com>\r\nDate: {$date}\r\nSubject: {$tag} {$index}\r\n\r\nBody\r\n");
        }

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        return [$connection, array_combine(range($count - count($dates) + 1, $count), array_keys($dates))];
    }

    /**
     * @param list<int> $msgnos
     * @param array<int, string> $names
     *
     * @return list<string> the seeded messages' names, the rest of the shared INBOX left out
     */
    private static function namesInOrder(array $msgnos, array $names): array
    {
        $order = [];
        foreach ($msgnos as $msgno) {
            if (isset($names[$msgno])) {
                $order[] = $names[$msgno];
            }
        }

        return $order;
    }

    /**
     * POP3 has no arrival date (DR_NOINTDATE), so every message ties until
     * the session has read its envelope, whose Date: then stands for it. The
     * key a first sort worked out is kept, so reading them later changes
     * nothing.
     */
    public function test_a_sort_by_arrival_keeps_mailbox_order_until_the_envelopes_are_read(): void
    {
        [$connection, $names] = $this->openWithBrokenDates();

        $this->assertSame(array_values($names), self::namesInOrder(imap_sort($connection, SORTARRIVAL, false), $names));

        imap_fetch_overview($connection, array_key_first($names).':'.array_key_last($names));
        $this->assertSame(array_values($names), self::namesInOrder(imap_sort($connection, SORTARRIVAL, false), $names));

        imap_close($connection);
    }

    public function test_a_sort_by_arrival_follows_the_dates_of_envelopes_already_read(): void
    {
        [$connection, $names] = $this->openWithBrokenDates();
        imap_fetch_overview($connection, array_key_first($names).':'.array_key_last($names));

        $this->assertSame(
            ['the year 3609', 'in 2005', 'a zone that is none', 'in 2015', 'hour 25 in 2018', 'in 2020'],
            self::namesInOrder(imap_sort($connection, SORTARRIVAL, false), $names),
        );

        imap_close($connection);
    }

    /**
     * A date refused for its time falls back on the arrival, which no
     * message has before its envelope is read.
     */
    public function test_a_local_sort_reads_dates_the_way_c_client_does(): void
    {
        [$connection, $names] = $this->openWithBrokenDates();

        $order = self::namesInOrder(imap_sort($connection, SORTDATE, false), $names);

        $this->assertSame(
            ['the year 3609', 'hour 25 in 2018', 'in 2005', 'a zone that is none', 'in 2015', 'in 2020'],
            $order,
        );

        imap_close($connection);
    }

    /**
     * Threading fetches the envelope first, which leaves the message the
     * day of a date whose time is refused, and falls back on that.
     */
    public function test_local_threading_reads_dates_the_way_c_client_does(): void
    {
        [$connection, $names] = $this->openWithBrokenDates();

        $tree = imap_thread($connection);
        $roots = [];
        $node = 0;
        do {
            $roots[] = $tree[$node.'.num'];
            $node = $tree[$node.'.branch'];
        } while ($node !== 0);

        $this->assertSame(
            ['the year 3609', 'in 2005', 'a zone that is none', 'in 2015', 'hour 25 in 2018', 'in 2020'],
            self::namesInOrder($roots, $names),
        );

        imap_close($connection);
    }

    /**
     * POP3 sorts locally, and the local sort searches first, criteria or
     * not: the charset is checked either way, and a sort that cannot search
     * comes back empty.
     */
    public function test_sort_refuses_a_charset_c_client_does_not_know(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Sort Charset\r\n\r\nBody");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $this->assertSame([], imap_sort($connection, SORTARRIVAL, false, 0, 'ALL', 'X-NO-SUCH'));
        $this->assertSame([], imap_sort($connection, SORTARRIVAL, false, 0, null, 'X-NO-SUCH'));
        $this->assertSame([self::BADCHARSET.'X-NO-SUCH', self::BADCHARSET.'X-NO-SUCH'], imap_errors());

        imap_close($connection);
    }

    public function test_setflag_and_delete(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage("Subject: Flag Me\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertTrue(imap_setflag_full($connection, (string) $count, '\\Seen'));
        $header = imap_headerinfo($connection, $count);
        $this->assertSame(' ', $header->Unseen);

        $this->assertTrue(imap_delete($connection, (string) $count));
        $this->assertTrue(imap_expunge($connection));
        $this->assertSame($count - 1, imap_num_msg($connection));

        imap_close($connection);
    }

    public function test_a_system_flag_is_named_in_any_case(): void
    {
        $count = $this->seedPop3("Subject: Pop3 Flag Case\r\n\r\nBody");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        imap_setflag_full($connection, (string) $count, '\\seen \\FLAGGED \\deleted');

        $overview = imap_fetch_overview($connection, (string) $count)[0];
        $this->assertSame([1, 1, 1], [$overview->seen, $overview->flagged, $overview->deleted]);

        imap_clearflag_full($connection, (string) $count, '\\SEEN');
        $this->assertSame(0, imap_fetch_overview($connection, (string) $count)[0]->seen);

        imap_expunge($connection);
        $this->assertSame($count - 1, imap_num_msg($connection));

        imap_close($connection);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function flagsPop3DoesNotTake(): array
    {
        return [
            'a keyword' => ['Foo', 'Unknown flag: Foo'],
            'an unknown system flag' => ['\\Bar', 'Unsupported system flag: \\Bar'],
            'a flag only a server sets' => ['\\Recent', 'Unsupported system flag: \\Recent'],
            'nothing between two spaces' => ['\\Seen  \\Seen', 'Empty flag invalid'],
        ];
    }

    #[DataProvider('flagsPop3DoesNotTake')]
    public function test_a_flag_pop3_does_not_take_is_logged_and_left_out(string $flag, string $logged): void
    {
        $count = $this->seedPop3("Subject: Pop3 Flag Name\r\n\r\nBody");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $this->assertTrue(imap_setflag_full($connection, (string) $count, "{$flag} \\Flagged"));

        $this->assertSame([$logged], imap_errors());
        $this->assertSame(1, imap_fetch_overview($connection, (string) $count)[0]->flagged);
        $this->assertFalse(imap_search($connection, 'KEYWORD Foo'));
        $this->assertContains($count, (array) imap_search($connection, 'UNKEYWORD Foo'));

        imap_close($connection);
    }

    public function test_delete_keeps_the_numbering_until_expunge(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage("Subject: Pop3 Keep A\r\n\r\nBody");
        $folder->appendMessage("Subject: Pop3 Keep B\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertTrue(imap_delete($connection, (string) ($count - 1)));
        $this->assertSame($count, imap_num_msg($connection));
        $this->assertStringContainsString('Pop3 Keep B', (string) imap_fetchheader($connection, $count));

        imap_close($connection);
    }

    public function test_expunge_renumbers_and_keeps_the_server_number_as_the_uid(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage("Subject: Pop3 Renumber A\r\n\r\nBody");
        $folder->appendMessage("Subject: Pop3 Renumber B\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        imap_delete($connection, (string) ($count - 1));
        imap_expunge($connection);

        $this->assertSame($count - 1, imap_num_msg($connection));
        $this->assertStringContainsString('Pop3 Renumber B', (string) imap_fetchheader($connection, $count - 1));
        $this->assertSame($count, imap_uid($connection, $count - 1));
        $this->assertSame($count - 1, imap_msgno($connection, $count));

        imap_close($connection);
    }

    public function test_uidnext_stays_past_the_highest_server_number_after_an_expunge(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Uidnext\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        imap_delete($connection, '1');
        imap_expunge($connection);

        $status = imap_status($connection, self::pop3MailboxSpec(), SA_UIDNEXT);
        $this->assertSame($count + 1, $status->uidnext);

        imap_close($connection);
    }

    public function test_every_message_is_recent_for_the_session(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Recent\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame('N', imap_headerinfo($connection, $count)->Recent);
        imap_setflag_full($connection, (string) $count, '\\Seen');
        $this->assertSame('R', imap_headerinfo($connection, $count)->Recent);
        $this->assertSame(1, imap_fetch_overview($connection, (string) $count)[0]->recent);

        imap_close($connection);
    }

    public function test_reopen_starts_a_session_that_forgets_the_flags(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Reopen Seen\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        imap_setflag_full($connection, (string) $count, '\\Seen');
        $this->assertSame('R', imap_headerinfo($connection, $count)->Recent);

        $this->assertTrue(imap_reopen($connection, self::pop3MailboxSpec()));
        $this->assertSame('N', imap_headerinfo($connection, $count)->Recent);

        imap_close($connection);
    }

    /**
     * OP_HALFOPEN means nothing to the POP3 driver: the reopened session is
     * the mailbox, the way any reopen's is.
     */
    public function test_reopen_with_op_halfopen_still_opens_the_mailbox(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Reopen Half\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertTrue(imap_reopen($connection, self::pop3MailboxSpec(), OP_HALFOPEN));
        $this->assertSame($count, imap_num_msg($connection));
        $this->assertStringEndsWith('}INBOX', imap_check($connection)->Mailbox);

        imap_close($connection);
    }

    public function test_reopen_after_an_expunge_numbers_the_messages_afresh(): void
    {
        $folder = self::seedClient()->getFolder('INBOX');
        $folder->appendMessage("Subject: Pop3 Reopen A\r\n\r\nBody");
        $folder->appendMessage("Subject: Pop3 Reopen B\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        imap_delete($connection, '1');
        imap_expunge($connection);

        $this->assertTrue(imap_reopen($connection, self::pop3MailboxSpec()));
        $this->assertSame($count - 1, imap_num_msg($connection));
        $this->assertSame(1, imap_uid($connection, 1));

        imap_close($connection);
    }

    /**
     * A reopen keeps the password, so an unknown /user= is the only way to
     * make its login fail, and Dovecot's passdb accepts any username.
     */
    #[Group('greenmail-only')]
    public function test_a_reopen_that_cannot_log_in_closes_the_stream(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $spec = self::pop3MailboxSpec('INBOX', '/user=nosuchuser');

        $this->assertSame(
            [false, ["imap_reopen(): Couldn't re-open stream"]],
            $this->capturingWarnings(static fn () => imap_reopen($connection, $spec)),
        );

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('IMAP\Connection is already closed');
        imap_num_msg($connection);
    }

    public function test_close_without_expunge_deletes_nothing(): void
    {
        $client = self::seedClient();
        $client->getFolder('INBOX')->appendMessage("Subject: Pop3 Survivor\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        imap_delete($connection, (string) $count);
        imap_close($connection);

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $this->assertSame($count, imap_num_msg($connection));

        imap_close($connection);
    }

    /**
     * POP3 deletes at QUIT, and a connection that is dropped rather than
     * closed still says it.
     */
    public function test_an_expunge_is_kept_by_a_connection_that_was_never_closed(): void
    {
        $count = $this->seedPop3("Subject: Pop3 Dropped\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_delete($connection, (string) $count);
        imap_expunge($connection);
        unset($connection);

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $this->assertSame($count - 1, imap_num_msg($connection));

        imap_close($connection);
    }

    public function test_mail_copy_and_move_fail(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Pop3 Copy\r\n\r\nBody");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertFalse(imap_mail_copy($connection, '1', 'INBOX.Other'));
        $this->assertFalse(imap_mail_move($connection, '1', 'INBOX.Other'));

        imap_close($connection);
    }

    public function test_append_fails(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertFalse(imap_append($connection, 'INBOX', "Subject: x\r\n\r\nbody"));

        imap_close($connection);
    }

    public function test_hierarchy_mutation_fails(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertFalse(imap_createmailbox($connection, 'INBOX.Sub'));
        $this->assertFalse(imap_deletemailbox($connection, 'INBOX.Sub'));
        $this->assertFalse(imap_renamemailbox($connection, 'INBOX', 'INBOX.Renamed'));

        imap_close($connection);
    }

    public function test_subscribe_and_unsubscribe_noop_succeed(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertTrue(imap_subscribe($connection, 'INBOX'));
        $this->assertTrue(imap_unsubscribe($connection, 'INBOX'));

        imap_close($connection);
    }

    /**
     * pop3_lsub() answers from c-client's local subscription file, not from
     * the server, so a session that subscribed nothing has nothing to list.
     */
    public function test_lsub_lists_nothing_that_was_not_subscribed(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertFalse(imap_lsub($connection, self::pop3MailboxSpec(''), '*'));
        $this->assertFalse(imap_getsubscribed($connection, self::pop3MailboxSpec(''), '*'));

        imap_close($connection);
    }

    public function test_list_returns_only_inbox(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $list = imap_list($connection, self::pop3MailboxSpec(), '*');

        $this->assertNotFalse($list);
        $this->assertCount(1, $list);
        $this->assertStringEndsWith('INBOX', $list[0]);

        imap_close($connection);
    }

    /**
     * pop3_list() reports the INBOX with a NIL delimiter and
     * LATT_NOINFERIORS, and php_imap.c writes a NIL delimiter as the NUL
     * character it is in c-client, not as an empty string.
     */
    public function test_getmailboxes_reports_inbox_without_delimiter_or_inferiors(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $list = imap_getmailboxes($connection, self::pop3MailboxSpec(), '*');

        $this->assertIsArray($list);
        $this->assertCount(1, $list);
        $this->assertStringEndsWith('}INBOX', $list[0]->name);
        $this->assertSame(LATT_NOINFERIORS, $list[0]->attributes);
        $this->assertSame("\0", $list[0]->delimiter);

        imap_close($connection);
    }

    public function test_list_reports_inbox_only_where_the_pattern_matches_it(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $prefix = self::pop3MailboxSpec('');

        $this->assertSame([$prefix.'INBOX'], imap_list($connection, $prefix, 'INBOX'));
        $this->assertSame([$prefix.'INBOX'], imap_list($connection, $prefix, 'IN%'));
        $this->assertSame([$prefix.'INBOX'], imap_list($connection, '', $prefix.'*X'));
        $this->assertFalse(imap_list($connection, $prefix, 'Other'));
        $this->assertFalse(imap_list($connection, $prefix, 'inbox'));
        $this->assertFalse(imap_list($connection, $prefix, 'INBOX.%'));
        $this->assertFalse(imap_list($connection, self::pop3MailboxSpec('Other'), '*'));

        imap_close($connection);
    }

    public function test_fetchstructure_single_part(): void
    {
        $client = self::seedClient();
        $folder = $client->getFolder('INBOX');
        $folder->appendMessage("Subject: Structure Me\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nHello");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $structure = imap_fetchstructure($connection, $count);

        $this->assertSame(0, $structure->type); // TYPETEXT
        $this->assertSame('PLAIN', $structure->subtype);

        imap_close($connection);
    }

    /**
     * Dovecot stores the appended message with the bare LF already rewritten
     * as CRLF, so RETR has none left to send.
     */
    #[Group('greenmail-only')]
    public function test_a_bare_lf_in_the_body_is_data_not_a_line_break(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage(
            "Subject: Bare LF\r\n\r\nline one\nline two\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $this->assertSame("line one\nline two\r\n", imap_body($connection, $count));
        $this->assertSame(19, imap_fetchstructure($connection, $count)->bytes);

        imap_close($connection);
    }

    /**
     * POP3 has no BODYSTRUCTURE, so c-client parses the message itself:
     * the sections are cut out of the RETR'd text by that parse.
     */
    public function test_fetchbody_and_fetchmime_cut_the_parts_out_of_a_multipart(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\n\r\n"
            ."--B\r\n\r\nfirst\r\nline\r\n"
            ."--B\r\nContent-Type: application/pdf; name=x.pdf\r\nContent-Disposition: attachment; filename=\"x.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\nQUJD\r\n"
            ."--B--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertSame("first\r\nline", imap_fetchbody($connection, $count, '1'));
        $this->assertSame('QUJD', imap_fetchbody($connection, $count, '2'));
        $this->assertSame('', imap_fetchbody($connection, $count, '3'));
        $this->assertSame(
            "Content-Type: application/pdf; name=x.pdf\r\nContent-Disposition: attachment; filename=\"x.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n",
            imap_fetchmime($connection, $count, '2'),
        );

        $structure = imap_fetchstructure($connection, $count);
        $this->assertSame(169, $structure->bytes);
        $this->assertCount(2, $structure->parts);
        $this->assertSame(1, $structure->parts[0]->lines);
        $this->assertSame(11, $structure->parts[0]->bytes);
        $this->assertSame('US-ASCII', $structure->parts[0]->parameters[0]->value);
        $this->assertSame('ATTACHMENT', $structure->parts[1]->disposition);
        $this->assertSame('x.pdf', $structure->parts[1]->dparameters[0]->value);

        imap_close($connection);
    }

    public function test_a_delimiter_counts_only_at_the_start_of_a_line(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=XX\r\n\r\npreamble\r\n"
            ."--XX\r\n\r\nhello --XX world\r\n--XXY\r\nstill the first part\r\n"
            ."--XX\r\n\r\nsecond\r\n"
            ."--XX--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertSame("hello --XX world\r\n--XXY\r\nstill the first part", imap_fetchbody($connection, $count, '1'));
        $this->assertSame('second', imap_fetchbody($connection, $count, '2'));

        imap_close($connection);
    }

    public function test_an_embedded_message_has_a_structure_of_its_own(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\n\r\n"
            ."--B\r\nContent-Type: message/rfc822\r\n\r\nSubject: inner\r\nFrom: a@example.com\r\n\r\ninner body\r\n"
            ."--B--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $structure = imap_fetchstructure($connection, $count);
        $this->assertSame(2, $structure->parts[0]->type); // TYPEMESSAGE
        $this->assertSame('RFC822', $structure->parts[0]->subtype);
        $this->assertSame(0, $structure->parts[0]->parts[0]->type); // TYPETEXT
        $this->assertSame('inner body', imap_fetchbody($connection, $count, '1.1'));

        imap_close($connection);
    }

    public function test_a_quoted_parameter_keeps_its_semicolon(): void
    {
        $count = $this->seedPop3("MIME-Version: 1.0\r\nContent-Type: text/plain; name=\"a;b.txt\"; charset=us-ascii\r\n\r\nbody\r\n");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $parameters = imap_fetchstructure($connection, $count)->parameters;
        $this->assertSame(['NAME', 'a;b.txt', 'CHARSET', 'us-ascii'], [
            $parameters[0]->attribute, $parameters[0]->value, $parameters[1]->attribute, $parameters[1]->value,
        ]);

        imap_close($connection);
    }

    public function test_a_mime_field_without_mime_version_is_logged_and_read(): void
    {
        $count = $this->seedPop3("Content-Type: multipart/mixed; boundary=B\r\n\r\n--B\r\n\r\nx\r\n--B--\r\n");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $this->assertSame('x', imap_fetchbody($connection, $count, '1'));
        $this->assertSame(['Warning: MIME header encountered in non-MIME message'], imap_errors());

        imap_close($connection);
    }

    /**
     * mail_body() walks the part numbers over the parsed structure, and a
     * number that leads nowhere is an empty string rather than an error.
     */
    public function test_a_section_the_parsed_structure_does_not_have_is_an_empty_string(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\n\r\n"
            ."--B\r\n\r\nfirst\r\n"
            ."--B\r\nContent-Type: message/rfc822\r\n\r\nSubject: inner\r\n\r\ninner body\r\n"
            ."--B--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertSame('first', imap_fetchbody($connection, $count, '1'));
        $this->assertSame('inner body', imap_fetchbody($connection, $count, '2.1'));
        $this->assertSame('', imap_fetchbody($connection, $count, '3'));
        $this->assertSame('', imap_fetchbody($connection, $count, '1.1'));
        $this->assertSame('', imap_fetchbody($connection, $count, '2.2'));
        $this->assertSame('', imap_fetchbody($connection, $count, '2.x'));
        // imap_fetchmime() takes the section to the structure as it is.
        $this->assertSame("Content-Type: message/rfc822\r\n\r\n", imap_fetchmime($connection, $count, '2'));
        foreach (['3', '1.1', '2.2', '2.x', '0'] as $section) {
            $this->assertSame('', imap_fetchmime($connection, $count, $section), "section {$section}");
        }

        imap_close($connection);
    }

    public function test_a_header_folded_with_a_tab_is_read_as_one_field(): void
    {
        $count = $this->seedPop3("MIME-Version: 1.0\r\nContent-Type: text/html;\r\n\tcharset=utf-8\r\n\r\n<p>body</p>\r\n");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $structure = imap_fetchstructure($connection, $count);
        $this->assertSame('HTML', $structure->subtype);
        $this->assertSame(['CHARSET', 'utf-8'], [$structure->parameters[0]->attribute, $structure->parameters[0]->value]);

        imap_close($connection);
    }

    public function test_an_unknown_mime_version_is_logged_and_the_message_still_read_as_mime(): void
    {
        $count = $this->seedPop3("MIME-Version: 2.0\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>body</p>\r\n");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $this->assertSame('HTML', imap_fetchstructure($connection, $count)->subtype);
        $this->assertSame(['Warning: message has unknown MIME version'], imap_errors());

        imap_close($connection);
    }

    /**
     * rfc822.h's MAXMIMEDEPTH is 50: the multipart one level past it is
     * logged and kept as text, with the subtype and boundary it declared
     * and none of the parts inside it.
     */
    public function test_a_multipart_nested_past_the_depth_limit_is_read_as_text(): void
    {
        $message = "Content-Type: text/plain\r\n\r\ndeep\r\n";
        for ($level = 51; $level >= 0; $level--) {
            $message = "Content-Type: multipart/mixed; boundary=b{$level}\r\n\r\n--b{$level}\r\n{$message}\r\n--b{$level}--\r\n";
        }
        $count = $this->seedPop3("MIME-Version: 1.0\r\n".$message);

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $body = imap_fetchstructure($connection, $count);
        $this->assertSame(['Ignoring excessively deep MIME recursion'], imap_errors());

        for ($level = 0; $level < 51; $level++) {
            $this->assertSame(TYPEMULTIPART, $body->type, "level {$level}");
            $body = $body->parts[0];
        }

        $this->assertSame(TYPETEXT, $body->type);
        $this->assertSame('MIXED', $body->subtype);
        $this->assertSame(['BOUNDARY', 'b51'], [$body->parameters[0]->attribute, $body->parameters[0]->value]);
        $this->assertObjectNotHasProperty('parts', $body);

        imap_close($connection);
    }

    /**
     * A text body that declares no charset is given one from its bytes: the
     * escape sequence that opens JIS X 0208 makes it ISO-2022-JP.
     */
    public function test_a_text_without_a_charset_is_iso_2022_jp_when_it_carries_the_escape(): void
    {
        $count = $this->seedPop3("Subject: Kanji in\r\n\r\n\x1b\$B\$3\$s\$K\$A\$O\x1b(B\r\n");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $structure = imap_fetchstructure($connection, $count);
        $this->assertSame('PLAIN', $structure->subtype);
        $this->assertSame(1, $structure->lines);
        $this->assertSame(['CHARSET', 'ISO-2022-JP'], [$structure->parameters[0]->attribute, $structure->parameters[0]->value]);

        imap_close($connection);
    }

    /**
     * A multipart and an embedded message may only be 7bit, 8bit or binary.
     * Any other encoding is logged and the contents are parsed as they lie.
     */
    public function test_an_encoding_on_a_multipart_or_an_embedded_message_is_logged_and_ignored(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            ."--B\r\nContent-Type: message/rfc822\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nSubject: inner\r\n\r\ninner body\r\n"
            ."--B--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();

        $structure = imap_fetchstructure($connection, $count);
        $this->assertSame([
            'Ignoring nested encoding of multipart contents',
            'Ignoring nested encoding of message contents',
        ], imap_errors());
        $this->assertSame(ENCBASE64, $structure->encoding);
        $this->assertSame(ENCQUOTEDPRINTABLE, $structure->parts[0]->encoding);
        $this->assertSame(TYPETEXT, $structure->parts[0]->parts[0]->type);
        $this->assertSame('inner body', imap_fetchbody($connection, $count, '1.1'));

        imap_close($connection);
    }

    /**
     * What is and is not a delimiter: blanks may trail it, a line that only
     * starts like one is text, and where the closing one never comes the
     * last part runs to the end of the message.
     */
    public function test_a_delimiter_may_trail_blanks_and_the_closing_one_may_be_missing(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=XX\r\n\r\n"
            ."--XX \t\r\n\r\n-one dash\r\n--Xnot the boundary\r\nstill the first part\r\n"
            ."--XX\r\n\r\nnever closed\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertCount(2, imap_fetchstructure($connection, $count)->parts);
        $this->assertSame("-one dash\r\n--Xnot the boundary\r\nstill the first part", imap_fetchbody($connection, $count, '1'));
        $this->assertSame("never closed\r\n", imap_fetchbody($connection, $count, '2'));

        imap_close($connection);
    }

    /**
     * Inside a multipart/digest a part is a message unless it says
     * otherwise.
     */
    public function test_a_digest_part_is_a_message_by_default(): void
    {
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/digest; boundary=B\r\n\r\n"
            ."--B\r\n\r\nSubject: one\r\n\r\nbody one\r\n"
            ."--B--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $structure = imap_fetchstructure($connection, $count);
        $this->assertCount(1, $structure->parts);
        $this->assertSame([TYPEMESSAGE, 'RFC822'], [$structure->parts[0]->type, $structure->parts[0]->subtype]);
        $this->assertSame(TYPETEXT, $structure->parts[0]->parts[0]->type);
        $this->assertSame('body one', imap_fetchbody($connection, $count, '1.1'));

        imap_close($connection);
    }

    /**
     * A multipart in which no delimiter is found still has one part: an
     * empty text/plain in US-ASCII.
     */
    public function test_a_multipart_without_a_delimiter_has_one_empty_text_part(): void
    {
        $count = $this->seedPop3("MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\n\r\nno delimiter anywhere\r\n");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $structure = imap_fetchstructure($connection, $count);
        $this->assertCount(1, $structure->parts);
        $part = $structure->parts[0];
        $this->assertSame([TYPETEXT, 'PLAIN'], [$part->type, $part->subtype]);
        $this->assertObjectNotHasProperty('bytes', $part);
        $this->assertSame(['CHARSET', 'US-ASCII'], [$part->parameters[0]->attribute, $part->parameters[0]->value]);
        $this->assertSame('', imap_fetchbody($connection, $count, '1'));

        imap_close($connection);
    }

    /**
     * A base64 text part that does not decode is left out of the search,
     * and the parts after it are still read.
     */
    public function test_search_body_skips_a_base64_part_that_does_not_decode(): void
    {
        $marker = 'Pop3Bad64'.uniqid();
        $count = $this->seedPop3(
            "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=B\r\n\r\n"
            ."--B\r\nContent-Type: text/plain\r\nContent-Transfer-Encoding: base64\r\n\r\n=Broken{$marker}\r\n"
            ."--B\r\nContent-Type: text/plain\r\n\r\nSound{$marker}\r\n"
            ."--B--\r\n"
        );

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $this->assertFalse(imap_search($connection, "BODY Broken{$marker}"));
        $this->assertSame([$count], imap_search($connection, "BODY Sound{$marker}"));

        imap_close($connection);
    }

    /**
     * The usual way to save a message: the header ends with its empty line,
     * so the two calls put end to end are the message again.
     */
    public function test_header_and_body_together_are_the_message(): void
    {
        $count = $this->seedPop3("Subject: Whole Message\r\nFrom: a@example.com\r\n\r\nFirst line\r\nSecond line\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $header = (string) imap_fetchheader($connection, $count);

        $this->assertStringEndsWith("\r\n\r\n", $header);
        $this->assertStringEndsNotWith("\r\n\r\n\r\n", $header);
        $this->assertSame(imap_fetchbody($connection, $count, ''), $header.imap_body($connection, $count));

        imap_close($connection);
    }

    /**
     * POP3 has no arrival date, so a message is dated by its own header,
     * in the zone the header gave.
     */
    public function test_a_message_is_dated_by_its_date_header(): void
    {
        $count = $this->seedPop3("Subject: Pop3 Dated\r\nDate: Tue, 03 Feb 2015 10:20:30 +0100\r\n\r\nBody\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $info = imap_headerinfo($connection, $count);

        $this->assertSame(' 3-Feb-2015 10:20:30 +0100', $info->MailDate);
        $this->assertSame(1422955230, $info->udate);
        $this->assertSame(1422955230, imap_fetch_overview($connection, (string) $count)[0]->udate);

        imap_close($connection);
    }

    public function test_a_message_without_a_date_header_is_dated_at_the_epoch(): void
    {
        $count = $this->seedPop3("Subject: Pop3 Undated\r\n\r\nBody\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $info = imap_headerinfo($connection, $count);

        $this->assertSame(' 1-Jan-1970 00:00:00 +0000', $info->MailDate);
        $this->assertSame(0, $info->udate);

        imap_close($connection);
    }

    /**
     * The header is read by mail_parse_date(), which is not a date parser
     * of the general kind: it stops at the offset, takes no notice of the
     * day of the week, and keeps the day of a date whose time it refuses.
     */
    public function test_the_date_header_is_read_the_way_c_client_reads_it(): void
    {
        $dated = [
            'Tue, 3 Feb 2015 10:20:30 +0100 (W. Europe Standard Time)' => [' 3-Feb-2015 10:20:30 +0100', 1422955230],
            'Wed, 3 Feb 2015 10:20:30 +0100' => [' 3-Feb-2015 10:20:30 +0100', 1422955230],
            '3 Feb 2015 10:20:30 EST' => [' 3-Feb-2015 10:20:30 -0500', 1422976830],
            '5 Feb 2025 25:00:00 +0000' => [' 5-Feb-2025 00:00:00 +0000', 1738713600],
            'yesterday' => [' 1-Jan-1970 00:00:00 +0000', 0],
            '' => [' 1-Jan-1970 00:00:00 +0000', 0],
        ];
        $folder = self::seedClient()->getFolder('INBOX');

        foreach (array_keys($dated) as $date) {
            $folder->appendMessage("Subject: Pop3 Date Forms\r\nDate: {$date}\r\n\r\nBody\r\n");
        }

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $number = imap_num_msg($connection) - count($dated);

        foreach ($dated as $date => [$mailDate, $udate]) {
            $info = imap_headerinfo($connection, ++$number);

            $this->assertSame($mailDate, $info->MailDate, $date);
            $this->assertSame($udate, $info->udate, $date);
        }

        imap_close($connection);
    }

    /**
     * POP3 has no flags to store, so the session keeps them: a message
     * read is seen until the connection closes, unless the read peeked.
     */
    public function test_reading_a_message_marks_it_seen_for_the_session(): void
    {
        $this->seedPop3("Subject: Pop3 Peeked\r\n\r\nBody\r\n");
        $count = $this->seedPop3("Subject: Pop3 Read\r\n\r\nBody\r\n");
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        imap_fetchheader($connection, $count);
        // Nothing of the message's text is handed out for these either: a
        // part that is not there, and a MIME header a single part has none of.
        imap_fetchbody($connection, $count, '9');
        imap_fetchmime($connection, $count, '1');
        $this->assertSame(0, imap_fetch_overview($connection, (string) $count)[0]->seen);

        imap_body($connection, $count - 1, FT_PEEK);
        imap_body($connection, $count);

        $this->assertSame(0, imap_fetch_overview($connection, (string) ($count - 1))[0]->seen);
        $this->assertSame(1, imap_fetch_overview($connection, (string) $count)[0]->seen);
        $this->assertNotContains($count, (array) imap_search($connection, 'UNSEEN'));
        $this->assertContains($count - 1, (array) imap_search($connection, 'UNSEEN'));

        imap_close($connection);
    }

    private function seedPop3(string $message): int
    {
        self::seedClient()->getFolder('INBOX')->appendMessage($message);
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        imap_close($connection);

        return $count;
    }

    public function test_status_answers_from_the_message_count(): void
    {
        self::seedClient()->getFolder('INBOX')->appendMessage("Subject: Status Me\r\n\r\nBody");

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);

        $status = imap_status($connection, self::pop3MailboxSpec(), SA_ALL);

        $this->assertNotFalse($status);
        $this->assertSame(SA_ALL, $status->flags);
        $this->assertSame($count, $status->messages);

        // POP3 carries no flags of its own, so every message a session finds
        // is new to it and none of them is read.
        $this->assertSame($count, $status->recent);
        $this->assertSame($count, $status->unseen);

        $this->assertSame($count + 1, $status->uidnext);

        // The value is invented by the driver rather than reported by the
        // server, so only its presence is the contract.
        $this->assertIsInt($status->uidvalidity);

        imap_close($connection);
    }

    /**
     * pop3_status() hands mm_status() the flags it was asked for, and
     * php_imap.c writes only the items those flags name.
     */
    public function test_status_reports_only_the_items_asked_for(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());

        $status = imap_status($connection, self::pop3MailboxSpec(), SA_MESSAGES | SA_UNSEEN);

        $this->assertSame(['flags', 'messages', 'unseen'], array_keys(get_object_vars($status)));
        $this->assertSame(SA_MESSAGES | SA_UNSEEN, $status->flags);

        imap_close($connection);
    }

    /**
     * pop3_valid() accepts INBOX and nothing else, so mail_status() finds
     * no driver for any other name.
     */
    public function test_status_of_a_folder_other_than_inbox_is_refused(): void
    {
        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        imap_errors();
        $mailbox = self::pop3MailboxSpec('Archive');

        $this->assertFalse(imap_status($connection, $mailbox, SA_ALL));
        $this->assertSame(["Can't get status of mailbox {$mailbox}: invalid remote specification"], imap_errors());

        imap_close($connection);
    }

    /**
     * pop3_open() takes each message's size from LIST, and pop3_cache()
     * replaces it with the octets RETR sent once the message has been read
     * whole — which pop3_fetchfast() does for the header first wherever the
     * server does not advertise TOP. The message ends without a line break,
     * which the server adds before the terminating dot and LIST need not
     * count.
     */
    public function test_the_size_is_the_one_list_gives_until_the_message_is_read(): void
    {
        $raw = 'Subject: Pop3Size'.uniqid()."\r\n\r\nNo final line break";
        self::seedClient()->getFolder('INBOX')->appendMessage($raw);

        $connection = imap_open(self::pop3MailboxSpec(), self::user(), self::password());
        $count = imap_num_msg($connection);
        [$listed, $top] = self::listedSize($count);
        $retrieved = strlen($raw."\r\n");

        $this->assertSame((string) ($top && $listed > 0 ? $listed : $retrieved), imap_headerinfo($connection, $count)->Size);

        imap_body($connection, $count);

        $this->assertSame((string) $retrieved, imap_headerinfo($connection, $count)->Size);

        imap_close($connection);
    }

    /**
     * What the server's own LIST says for the message, and whether its CAPA
     * advertises TOP, over a session of its own.
     *
     * @return array{int, bool}
     */
    private static function listedSize(int $msgno): array
    {
        $socket = fsockopen(self::pop3Host(), self::pop3Port(), $errno, $errstr, 10);
        self::assertIsResource($socket, $errstr);

        foreach (['USER '.self::user(), 'PASS '.self::password(), 'CAPA', "LIST {$msgno}", 'QUIT'] as $command) {
            fwrite($socket, $command."\r\n");
        }

        $lines = [];
        while (($line = fgets($socket)) !== false) {
            $lines[] = rtrim($line, "\r\n");
        }
        fclose($socket);

        $listing = preg_grep("/^\\+OK {$msgno} \\d+/", $lines);
        self::assertCount(1, $listing);

        return [(int) explode(' ', (string) reset($listing))[2], in_array('TOP', $lines, true)];
    }
}
