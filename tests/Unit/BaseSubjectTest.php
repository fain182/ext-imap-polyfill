<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Message\BaseSubject;
use PHPUnit\Framework\TestCase;

/**
 * Characterizes the mail_strip_subject() port against RFC 5256 §2.1.
 * Unit-level on purpose: imap_sort(SORTSUBJECT) can't pin these cases in
 * the parity suite, because both this polyfill and real ext-imap hand
 * sorting to any server advertising SORT — the port only runs where the
 * protocol has none, as over POP3.
 */
class BaseSubjectTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function baseSubjects(): array
    {
        return [
            'plain subject' => ['Hello world', 'hello world'],
            'simple re' => ['Re: Hello', 'hello'],
            'fwd prefix' => ['FWD: x', 'x'],
            'fw prefix' => ['Fw: x', 'x'],
            'blob between re and colon' => ['re [2]: banana', 'banana'],
            'non-numeric blob in fw marker' => ['fw [x]: cherry', 'cherry'],
            'leader chain with trailer' => ['[list] Re: [tag] Topic (fwd)', 'topic'],
            'netscape fwd wrapper' => ['[Fwd: apple pie]', 'apple pie'],
            'fwd wrapper with inner blob' => ['[Fwd: [x] hi]', 'hi'],
            'fwd-looking blob with text after is a plain blob' => ['[Fwd: hi] there', 'there'],
            'bare blob leaving empty base is kept' => ['[tag]', '[tag]'],
            'malformed nested blob voids the marker' => ['[bad [nested] blob', '[bad [nested] blob'],
            'whitespace collapse' => ["spaced \t  out", 'spaced out'],
            // Step 2's first pass measures the string before step 1 shortened
            // it, so it starts past the end and strips nothing.
            'trailing whitespace after a collapse stays' => ["  spaced \t  out  ", 'spaced out '],
            '(fwd) after a collapse stays' => ['Hello  world (fwd)', 'hello world (fwd)'],
            'an encoded re is a re' => ['=?utf-8?q?Re=3A_foo?=', 'foo'],
            'an encoded subject is decoded' => ['Re: =?utf-8?b?Y2Fmw6g=?=', "caf\xc3\xa8"],
            'an encoded accented capital loses its case' => ['=?UTF-8?Q?PERCH=C3=89?=', "perch\u{E9}"],
            'one from another charset too' => ['=?ISO-8859-1?Q?PERCH=C9?=', "perch\u{E9}"],
            'only the encoded part loses it' => ["\u{C9} =?UTF-8?Q?=C3=89?=", "\u{C9} \u{E9}"],
            'an accented capital written raw keeps its case' => ["PERCH\u{C9}", "perch\u{C9}"],
            'encoded bytes that are not UTF-8 stay as they are' => ['=?UTF-8?Q?CAF=C9?=', "caf\xC9"],
            'a no-break space is a space' => ['=?UTF-8?Q?RE:=C2=A0Turning_it?=', 'turning it'],
            'reply is not re' =>['Reply: no', 'reply: no'],
            'fwd trailer chain' => ['topic (fwd) (FWD) ', 'topic'],
            'leading (fwd) is not a trailer' => ['(fwd) leading', '(fwd) leading'],
            'marker only' => ['re:', ''],
        ];
    }

    /**
     * @dataProvider baseSubjects
     */
    public function test_extracts_the_rfc5256_base_subject(string $subject, string $expected): void
    {
        $this->assertSame($expected, BaseSubject::of($subject)->text);
    }

    public function test_detects_re_fwd_markers(): void
    {
        $this->assertTrue(BaseSubject::of('Re: x')->isReplyOrForward);
        $this->assertTrue(BaseSubject::of('x (FWD)')->isReplyOrForward);
        $this->assertTrue(BaseSubject::of('[Fwd: x]')->isReplyOrForward);
        $this->assertTrue(BaseSubject::of('re [2]: x')->isReplyOrForward);
        $this->assertFalse(BaseSubject::of('plain')->isReplyOrForward);
        $this->assertFalse(BaseSubject::of('Reply: no')->isReplyOrForward);
        $this->assertFalse(BaseSubject::of('[tag] plain')->isReplyOrForward);
    }
}
