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

    /**
     * Any value comes back from any of the ways a server may write it. The
     * seed is fixed, so a failure is the same one on the next run.
     */
    public function test_random_values_survive_the_wire(): void
    {
        mt_srand(1);

        for ($case = 0; $case < 2000; $case++) {
            [$wire, $values] = self::randomList(4);
            $transport = new FakeTransport(["* X {$wire}", '* OK next']);

            $this->assertSame([$values], Response::read($transport)->values(), "case {$case}: ".json_encode($wire, JSON_INVALID_UTF8_SUBSTITUTE));
            $this->assertSame('next', Response::read($transport)->text(), "case {$case} left the wire out of step");
        }
    }

    /**
     * A damaged response is read as something else or refused as a server
     * that broke its contract, which the imap_* functions turn into false.
     */
    public function test_a_damaged_response_is_read_or_refused(): void
    {
        mt_srand(1);
        $read = $refused = 0;

        for ($case = 0; $case < 2000; $case++) {
            $line = self::damaged('* X '.self::randomList(3)[0]);

            try {
                Response::read(new FakeTransport([$line]))->values();
                $read++;
            } catch (\RuntimeException) {
                $refused++;
            } catch (\Throwable $e) {
                $this->fail("case {$case}: ".json_encode($line, JSON_INVALID_UTF8_SUBSTITUTE).' raised '.$e);
            }
        }

        $this->assertGreaterThan(0, $read);
        $this->assertGreaterThan(0, $refused);
    }

    /** @return array{string, list<mixed>} the list as a server writes it, and as it is to be read */
    private static function randomList(int $depth): array
    {
        $wire = $values = [];

        for ($left = mt_rand(0, 4); $left > 0; $left--) {
            [$wire[], $values[]] = $depth > 0 && mt_rand(0, 2) === 0 ? self::randomList($depth - 1) : self::randomValue();
        }

        return ['('.implode(' ', $wire).')', $values];
    }

    /** @return array{string, int|string|null} */
    private static function randomValue(): array
    {
        $atoms = ['FLAGS', '\\Seen', '007', 'nil2', 'a"b', '[Gmail]/a]', 'BODY[]', 'BODY[1.2.MIME]<0>', 'BODY[HEADER.FIELDS (TO CC)]'];

        switch (mt_rand(0, 4)) {
            case 0:
                return [['NIL', 'nil', 'Nil'][mt_rand(0, 2)], null];
            case 1:
                $number = mt_rand(0, 4294967295);

                return [(string) $number, $number];
            case 2:
                $atom = $atoms[mt_rand(0, count($atoms) - 1)];

                return [$atom, $atom];
            default:
                return self::randomString();
        }
    }

    /** @return array{string, string} */
    private static function randomString(): array
    {
        $string = '';
        for ($left = mt_rand(0, 12); $left > 0; $left--) {
            // Mostly the characters the syntax gives a meaning to.
            $string .= mt_rand(0, 3) > 0 ? ' ()"\\{}[]a1NIL'[mt_rand(0, 13)] : chr(mt_rand(0, 255));
        }

        if (strpbrk($string, "\r\n\0") === false && mt_rand(0, 1) === 0) {
            return ['"'.addcslashes($string, '"\\').'"', $string];
        }

        return [['', '~'][mt_rand(0, 1)].'{'.strlen($string)."}\r\n".$string, $string];
    }

    private static function damaged(string $line): string
    {
        for ($left = mt_rand(1, 3); $left > 0; $left--) {
            $at = mt_rand(strlen('* X '), strlen($line));
            [$before, $after] = [substr($line, 0, $at), substr($line, $at)];

            $line = match (mt_rand(0, 3)) {
                0 => $before."()\"\\{}[] \0\r\n1"[mt_rand(0, 12)].$after,
                1 => $before.substr($after, 1),
                2 => $before,
                3 => $before.substr($after, 0, 5).$after,
            };
        }

        return $line;
    }
}
