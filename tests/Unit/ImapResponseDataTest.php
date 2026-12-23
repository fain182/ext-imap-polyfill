<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Connection\Imap\Response;
use ImapPolyfill\Tests\Support\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImapResponseDataTest extends TestCase
{
    /** @return iterable<string, array{string, list<mixed>}> */
    public static function responses(): iterable
    {
        yield 'nothing' => ['* SEARCH', []];
        yield 'numbers' => ['* SEARCH 1 4294967295', [1, 4294967295]];
        yield 'digits an int would lose' => ['* SEARCH 007 99999999999999999999', ['007', '99999999999999999999']];
        yield 'nested lists' => ['* THREAD (1)(2 3 (4)(5 6))', [[1], [2, 3, [4], [5, 6]]]];
        yield 'quoted strings are never NIL or a number' => ['* X ("NIL" NIL nil "" "12" 12)', [['NIL', null, null, '', '12', 12]]];
        yield 'escapes' => ['* X "a \\"b\\" \\\\ c)"', ['a "b" \\ c)']];
        yield 'strings with no space between' => ['* X ("a""b"("c"))', [['a', 'b', ['c']]]];
        yield '8-bit bytes' => ["* X (caf\xe9 \"caf\xe9\")", [["caf\xe9", "caf\xe9"]]];
        yield 'brackets in a name' => ['* LIST (\\Noselect) "/" [Gmail]/a]b', [['\\Noselect'], '/', '[Gmail]/a]b']];
        yield 'a literal' => ["* 1 FETCH (BODY[TEXT] {6}\r\na)\r\n( UID 7)", [['BODY[TEXT]', "a)\r\n( ", 'UID', 7]]];
        yield 'an empty literal' => ["* 1 FETCH (BODY[TEXT] {0}\r\n UID 7)", [['BODY[TEXT]', '', 'UID', 7]]];
        yield 'two literals' => ["* X ({1}\r\na ~{1}\r\n\0)", [['a', "\0"]]];
        yield 'a literal that looks like an announcement' => ["* X ({3}\r\n{9} b)", [['{9}', 'b']]];
        yield 'a section with a list' => [
            "* 1 FETCH (BODY[HEADER.FIELDS (REFERENCES)] {2}\r\n\r\n)",
            [['BODY[HEADER.FIELDS (REFERENCES)]', "\r\n"]],
        ];
    }

    /** @param list<mixed> $values */
    #[DataProvider('responses')]
    public function test_the_values_of_a_response(string $line, array $values): void
    {
        $this->assertSame($values, Response::read(new FakeTransport([$line]))->values());
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'an unterminated list' => ['* X (a (b)'];
        yield 'an unmatched parenthesis' => ['* X a)'];
        yield 'an unterminated string' => ['* X "a'];
    }

    #[DataProvider('malformed')]
    public function test_malformed_data_is_refused(string $line): void
    {
        $response = Response::read(new FakeTransport([$line]));

        $this->expectException(\RuntimeException::class);

        $response->values();
    }

    public function test_a_long_string_is_read_whole(): void
    {
        $string = str_repeat('a\\"', 500000);

        $this->assertSame([str_repeat('a"', 500000)], Response::read(new FakeTransport(["* X \"{$string}\""]))->values());
    }
}
