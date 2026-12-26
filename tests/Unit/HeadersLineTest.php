<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Message\Envelope;
use ImapPolyfill\Message\HeadersLine;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Unit-level on purpose: the "{flag}" segment only renders keywords the
 * session saw in a SELECT FLAGS response, and GreenMail never lists
 * custom keywords there, so no integration scenario can produce it. Nor
 * can one hold the 10000 messages the number column takes to overflow.
 */
class HeadersLineTest extends TestCase
{
    public function test_renders_registered_keywords_between_from_and_subject_in_registration_order(): void
    {
        $line = HeadersLine::build(
            Envelope::fromHeader("From: Alice <alice@example.com>\r\nSubject: Hello\r\n\r\n", 'example.com'),
            ['KeyB', '\\Seen', 'KeyA', 'NeverRegistered'],
            '12-Jul-2026 10:00:00 +0000',
            42,
            1,
            ['KeyA', 'KeyB'],
        );

        $this->assertStringContainsString('Alice                {KeyA KeyB} Hello (42 chars)', $line);
    }

    public function test_renders_no_flag_segment_when_no_keyword_is_registered(): void
    {
        $line = HeadersLine::build(
            Envelope::fromHeader("From: Alice <alice@example.com>\r\nSubject: Hello\r\n\r\n", 'example.com'),
            ['SomeKeyword', '\\Seen'],
            '12-Jul-2026 10:00:00 +0000',
            42,
            1,
        );

        $this->assertStringContainsString('Alice                Hello (42 chars)', $line);
    }

    #[TestWith([9999, ' U    9999) 1-Jan-2024 Bob'])]
    #[TestWith([10000, ' U    10000 1-Jan-2024 Bob'])]
    #[TestWith([123456, ' U    12345 1-Jan-2024 Bob'])]
    public function test_the_date_and_the_sender_keep_their_columns_whatever_the_message_number(int $msgno, string $expected): void
    {
        $line = HeadersLine::build(
            Envelope::fromHeader("From: Bob <bob@example.com>\r\nSubject: Hello\r\n\r\n", 'example.com'),
            [],
            '01-Jan-2024 10:00:00 +0000',
            42,
            $msgno,
        );

        $this->assertSame($expected, substr($line, 0, 26));
    }
}
