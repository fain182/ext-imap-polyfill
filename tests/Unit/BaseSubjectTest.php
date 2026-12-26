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
            'plain subject' => ['Hello world', 'HELLO WORLD'],
            'simple re' => ['Re: Hello', 'HELLO'],
            'fwd prefix' => ['FWD: x', 'X'],
            'fw prefix' => ['Fw: x', 'X'],
            'blob between re and colon' => ['re [2]: banana', 'BANANA'],
            'non-numeric blob in fw marker' => ['fw [x]: cherry', 'CHERRY'],
            'leader chain with trailer' => ['[list] Re: [tag] Topic (fwd)', 'TOPIC'],
            'netscape fwd wrapper' => ['[Fwd: apple pie]', 'APPLE PIE'],
            'fwd wrapper with inner blob' => ['[Fwd: [x] hi]', 'HI'],
            'fwd-looking blob with text after is a plain blob' => ['[Fwd: hi] there', 'THERE'],
            'bare blob leaving empty base is kept' => ['[tag]', '[TAG]'],
            'malformed nested blob voids the marker' => ['[bad [nested] blob', '[BAD [NESTED] BLOB'],
            'whitespace collapse' => ["spaced \t  out", 'SPACED OUT'],
            // Step 2's first pass measures the string before step 1 shortened
            // it, so it starts past the end and strips nothing.
            'trailing whitespace after a collapse stays' => ["  spaced \t  out  ", 'SPACED OUT '],
            '(fwd) after a collapse stays' => ['Hello  world (fwd)', 'HELLO WORLD (FWD)'],
            'an encoded re is a re' => ['=?utf-8?q?Re=3A_foo?=', 'FOO'],
            'an encoded subject is decoded' => ['Re: =?utf-8?b?Y2Fmw6g=?=', "CAFE\u{300}"],
            'an encoded accented letter is decomposed' => ['=?UTF-8?Q?perch=C3=A9?=', "PERCHE\u{301}"],
            'one from another charset too' => ['=?ISO-8859-1?Q?PERCH=C9?=', "PERCHE\u{301}"],
            'only the encoded part is' => ["\u{C9} =?UTF-8?Q?=C3=89?=", "\u{C9} E\u{301}"],
            'an accented capital written raw keeps its case' => ["PERCH\u{C9}", "PERCH\u{C9}"],
            'encoded bytes that are not UTF-8 stay as they are' => ['=?UTF-8?Q?CAF=C9?=', "CAF\xC9"],
            'a no-break space is a space' => ['=?UTF-8?Q?RE:=C2=A0Turning_it?=', 'TURNING IT'],
            'reply is not re' =>['Reply: no', 'REPLY: NO'],
            'fwd trailer chain' => ['topic (fwd) (FWD) ', 'TOPIC'],
            'leading (fwd) is not a trailer' => ['(fwd) leading', '(FWD) LEADING'],
            'marker only' => ['re:', ''],
            'full width letters are plain ones' => ['=?UTF-8?B?'.base64_encode('Ｈｅｌｌｏ friend').'?=', 'HELLO FRIEND'],
            'written raw they are not' => ['Ｈｅｌｌｏ friend', 'Ｈｅｌｌｏ FRIEND'],
            'bold capitals are plain ones' => ['=?UTF-8?B?'.base64_encode('𝐇𝐄𝐋𝐋𝐎').'?=', 'HELLO'],
            'bold small letters keep their case' => ['=?UTF-8?B?'.base64_encode('𝐇𝐞𝐥𝐥𝐨').'?=', 'Hello'],
            'a ligature keeps its case' => ['=?UTF-8?B?'.base64_encode('oﬃce').'?=', 'OffiCE'],
            'a sharp s stays one letter' => ['=?UTF-8?B?'.base64_encode('straße').'?=', 'STRAßE'],
            'a hangul syllable is not decomposed' => ['=?UTF-8?B?'.base64_encode('한국').'?=', '한국'],
            'neither is an enclosed letter' => ['=?UTF-8?B?'.base64_encode('🄰bc').'?=', '🄰BC'],
            'an encoded word too long to be one' => ['=?UTF-8?Q?'.str_repeat('a', 70).'?=', '=?UTF-8?Q?'.str_repeat('A', 70).'?='],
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
