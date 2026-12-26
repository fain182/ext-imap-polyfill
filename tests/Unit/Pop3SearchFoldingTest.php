<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Pop3\Pop3SearchEvaluator;
use ImapPolyfill\Message\SearchProgram;
use ImapPolyfill\Mime\MimeText;
use PHPUnit\Framework\TestCase;

final class Pop3SearchFoldingTest extends TestCase
{
    public function test_a_term_is_found_wherever_the_chunks_of_a_long_body_divide_it(): void
    {
        foreach (range(65520, 65540) as $before) {
            $this->assertTrue(self::bodyContains(str_repeat('x', $before).'perché no', 'PERCHÉ NO'), (string) $before);
        }

        $this->assertFalse(self::bodyContains(str_repeat('é', 100000), 'perché'));
    }

    public function test_combining_marks_are_not_reordered(): void
    {
        $this->assertSame("\u{301}\u{316}", MimeText::canonicalize("\u{301}\u{316}"));
    }

    public function test_a_superscript_zero_is_a_zero(): void
    {
        $this->assertSame('0', MimeText::canonicalize('⁰'));
    }

    public function test_a_body_that_grows_when_decomposed_is_not_held_whole(): void
    {
        $body = str_repeat("\u{FDFA}", 1000000);
        $allowed = max(memory_get_peak_usage(), memory_get_usage() + 2 * strlen($body));

        $this->assertFalse(self::bodyContains($body, 'perché'));
        $this->assertLessThanOrEqual($allowed, memory_get_peak_usage());
    }

    private static function bodyContains(string $body, string $term): bool
    {
        return Pop3SearchEvaluator::matches(
            Pop3SearchEvaluator::getCriteriaInSearchOrder(SearchProgram::parse('BODY "'.$term.'"')),
            static fn () => throw new \LogicException('BODY read the header'),
            static fn (): array => [$body],
            [],
            null,
        );
    }
}
