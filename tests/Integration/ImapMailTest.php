<?php

namespace ImapPolyfill\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * imap_mail() hands the message to sendmail_path, which is PHP_INI_SYSTEM —
 * it can't be changed at runtime. Anything that reaches delivery therefore
 * runs in a php subprocess whose sendmail_path captures stdin to a file,
 * which also guarantees no test can ever hand mail to a real MTA. Both the
 * real extension and this polyfill honor sendmail_path, so the capture
 * works identically under the parity job — and since the polyfill ports
 * _php_imap_mail()'s pipe verbatim, the captured stream can be asserted
 * byte for byte.
 */
class ImapMailTest extends TestCase
{
    public function test_rejects_an_empty_to(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('imap_mail(): Argument #1 ($to) cannot be empty');

        imap_mail('', 'Subject', 'body');
    }

    public function test_rejects_an_empty_subject(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('imap_mail(): Argument #2 ($subject) cannot be empty');

        imap_mail('dest@example.test', '', 'body');
    }

    public function test_delivers_all_recipient_headers_and_the_body(): void
    {
        [$answer, $captured] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'A subject', 'the body',"
            ."'X-Custom: 1', 'copy@example.test', 'blind@example.test', 'sender@example.test')"
        );

        $this->assertSame([true, []], $answer);
        $this->assertSame(
            "From: sender@example.test\n"
            ."To: dest@example.test\n"
            ."Cc: copy@example.test\n"
            ."Bcc: blind@example.test\n"
            ."Subject: A subject\n"
            ."X-Custom: 1\n"
            ."\n"
            ."the body\n",
            $captured
        );
    }

    public function test_omits_the_optional_headers_when_not_given(): void
    {
        [$answer, $captured] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'Bare', 'hi')"
        );

        $this->assertSame([true, []], $answer);
        $this->assertSame(
            "To: dest@example.test\n"
            ."Subject: Bare\n"
            ."\n"
            ."hi\n",
            $captured
        );
    }

    public function test_omits_the_optional_headers_given_as_empty_strings(): void
    {
        [$answer, $captured] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'Bare', 'hi', '', '', '', '')"
        );

        $this->assertSame([true, []], $answer);
        $this->assertSame(
            "To: dest@example.test\n"
            ."Subject: Bare\n"
            ."\n"
            ."hi\n",
            $captured
        );
    }

    public function test_writes_the_additional_headers_and_the_body_as_given(): void
    {
        [$answer, $captured] = $this->sendInSubprocess(
            'imap_mail(\'dest@example.test\', \'Verbatim\', "one\r\ntwo\n", "X-First: 1\r\nX-Second: 2")'
        );

        $this->assertSame([true, []], $answer);
        $this->assertSame(
            "To: dest@example.test\n"
            ."Subject: Verbatim\n"
            ."X-First: 1\r\nX-Second: 2\n"
            ."\n"
            ."one\r\ntwo\n\n",
            $captured
        );
    }

    public function test_keeps_folded_header_values_folded(): void
    {
        [$answer, $captured] = $this->sendInSubprocess(
            'imap_mail("one@example.test,\r\n two@example.test", "A folded\n\tsubject", \'hi\')'
        );

        $this->assertSame([true, []], $answer);
        $this->assertSame(
            "To: one@example.test,\r\n two@example.test\n"
            ."Subject: A folded\n\tsubject\n"
            ."\n"
            ."hi\n",
            $captured
        );
    }

    #[\PHPUnit\Framework\Attributes\TestWith(["\n"])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\r"])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\r\n"])]
    public function test_a_line_break_in_a_header_value_adds_no_header(string $break): void
    {
        if (extension_loaded('imap')) {
            $this->markTestSkipped('The real extension writes the line break out.');
        }

        $arguments = [
            'to' => "dest@example.test{$break}X-To: 1{$break}",
            'subject' => "A subject{$break}X-Subject: 1{$break}",
            'message' => 'the body',
            'cc' => "copy@example.test{$break}X-Cc: 1{$break}",
            'bcc' => "blind@example.test{$break}X-Bcc: 1{$break}",
            'return_path' => "sender@example.test{$break}X-From: 1{$break}",
        ];
        [$answer, $captured] = $this->sendInSubprocess('imap_mail(...'.var_export($arguments, true).')');

        $this->assertSame([true, []], $answer);
        $this->assertSame(
            "From: sender@example.test X-From: 1\n"
            ."To: dest@example.test X-To: 1\n"
            ."Cc: copy@example.test X-Cc: 1\n"
            ."Bcc: blind@example.test X-Bcc: 1\n"
            ."Subject: A subject X-Subject: 1\n"
            ."\n"
            ."the body\n",
            $captured
        );
    }

    public function test_warns_but_still_delivers_when_the_message_is_empty(): void
    {
        [$answer, $captured] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'Empty', '')"
        );

        $this->assertSame([true, ['imap_mail(): No message string in mail command']], $answer);
        $this->assertSame(
            "To: dest@example.test\n"
            ."Subject: Empty\n"
            ."\n"
            ."\n",
            $captured
        );
    }

    /**
     * The answer is pclose() not having failed, not the program's exit
     * status. The sleep keeps the program alive until the message is in the
     * pipe, so the write cannot race its exit.
     */
    public function test_answers_true_when_the_delivery_program_exits_non_zero(): void
    {
        [$answer] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'Refused', 'body')",
            'sleep 0.2; exit 3'
        );

        $this->assertSame([true, []], $answer);
    }

    /**
     * More than a pipe holds, to a program that never reads: the write
     * fails once the program is gone, and the extension says nothing of it.
     */
    public function test_says_nothing_when_the_delivery_program_stops_reading(): void
    {
        [$answer] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'Unread', str_repeat('x', 300000))",
            'sleep 0.2'
        );

        $this->assertSame([true, []], $answer);
    }

    /**
     * _php_imap_mail() only gives up on a sendmail_path that is not set at
     * all; an empty one is a command like any other, and the shell runs it.
     */
    public function test_answers_true_when_sendmail_path_is_empty(): void
    {
        [$answer] = $this->sendInSubprocess(
            "imap_mail('dest@example.test', 'Nowhere', 'body')",
            ''
        );

        $this->assertSame([true, []], $answer);
    }

    /**
     * Runs $call (an expression, no trailing semicolon) in a fresh php
     * process and returns what it answered with the warnings it raised,
     * then the message sendmail_path was handed. Left null, $sendmailPath
     * is a program that writes its stdin to the capture file.
     *
     * @return array{array{bool, list<string>}, string}
     */
    private function sendInSubprocess(string $call, ?string $sendmailPath = null): array
    {
        $captureFile = tempnam(sys_get_temp_dir(), 'imap_mail_');
        $this->assertIsString($captureFile);

        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        $code = 'require '.var_export($autoload, true).'; '
            .'echo json_encode(\ImapPolyfill\Support\Diagnostics::collect(static fn () => '.rtrim($call, ';').'));';
        $command = sprintf(
            '%s -d sendmail_path=%s -d display_errors=1 -d error_reporting=E_ALL -r %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($sendmailPath ?? 'cat > '.$captureFile),
            escapeshellarg($code)
        );

        try {
            $output = (string) shell_exec($command);
            $answer = json_decode($output, true);
            $this->assertIsArray($answer, $output);

            return [$answer, (string) file_get_contents($captureFile)];
        } finally {
            if (is_file($captureFile)) {
                unlink($captureFile);
            }
        }
    }
}
