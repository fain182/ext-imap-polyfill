<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Pop3\MimeBody;
use ImapPolyfill\Connection\Pop3\RawMessage;
use PHPUnit\Framework\TestCase;

/**
 * The one input of the rfc822_parse_content() port the parity suite cannot
 * hold: the genuine extension crashes on it, so there is nothing to compare
 * against. Everything else about MimeBody is characterized over POP3 in
 * Pop3MailboxTest.
 */
class MimeBodyTest extends TestCase
{
    public function test_an_empty_digest_part_is_a_message_with_no_message_inside(): void
    {
        $message = new RawMessage(
            "MIME-Version: 1.0\r\nContent-Type: multipart/digest; boundary=B\r\n\r\n"
            ."--B\r\n\r\nSubject: one\r\n\r\nbody one\r\n"
            ."--B\r\n"
            ."--B--\r\n"
        );

        $body = MimeBody::parse($message);
        $parts = $body->toBodyPart()->parts;

        $this->assertCount(2, $parts);
        $this->assertSame([TYPEMESSAGE, 'RFC822', 0, []], [$parts[1]->type, $parts[1]->subtype, $parts[1]->bytes, $parts[1]->parts]);
        $this->assertSame('', $body->section('2')?->text($message));
        $this->assertNull($body->section('2.1'));
        $this->assertSame('body one', $body->section('1.1')?->text($message));
    }
}
