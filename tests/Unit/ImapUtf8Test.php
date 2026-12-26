<?php

namespace ImapPolyfill\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImapUtf8Test extends TestCase
{
    public function test_passes_through_unencoded_text(): void
    {
        $this->assertSame('standard text', imap_utf8('standard text'));
    }

    public function test_decodes_quoted_printable_encoded_word(): void
    {
        $this->assertSame('Kilgore Trout', imap_utf8('=?iso-8859-1?Q?Kilgore_Trout?='));
    }

    public function test_decodes_base64_encoded_word(): void
    {
        $this->assertSame('éé', imap_utf8('=?UTF-8?B?w6nDqQ==?='));
    }

    public function test_decodes_utf8_to_precomposed_form_not_decomposed(): void
    {
        // Regression: mb_decode_mimeheader() has been observed to return
        // NFD (decomposed, "e" + combining acute accent) on some platforms
        // instead of the NFC (precomposed) bytes the base64 payload actually
        // encodes — same glyphs, different bytes. Must not depend on mbstring's
        // internal engine for a same-charset (UTF-8 to UTF-8) decode.
        $this->assertSame('c3a9c3a9', bin2hex(imap_utf8('=?UTF-8?B?w6nDqQ==?=')));
    }

    public function test_joins_adjacent_encoded_words_dropping_the_gap(): void
    {
        $this->assertSame('HelloWorld', imap_utf8('=?UTF-8?B?SGVsbG8=?= =?UTF-8?B?V29ybGQ=?='));
    }

    /**
     * The extension answers these decomposed (Hangul as jamo, "㈱" as
     * "(株)"), so they are compared here and not under parity.
     *
     * @return array<string, array{string, string}>
     */
    public static function koreanAndJapaneseWords(): array
    {
        return [
            // What Outlook writes for Korean, a name iconv does not have.
            'ks_c_5601-1987' => ['=?ks_c_5601-1987?B?vsiz5w==?=', '안녕'],
            'windows-949' => ['=?windows-949?B?vsiz5w==?=', '안녕'],
            'euc-kr holding a Windows-949 character' => ['=?euc-kr?B?jGO55g==?=', '똠방'],
            'euc-kr cut inside a character' => ['=?euc-kr?B?vsiz574=?=', "안녕\u{FFFD}"],
            'shift_jis holding an NEC character' => ['=?shift_jis?B?h4qOUpNj?=', '㈱山田'],
            'euc-jp holding an NEC character' => ['=?euc-jp?B?req7s8XE?=', '㈱山田'],
            'iso-2022-jp holding an NEC character' => ['=?iso-2022-jp?B?GyRCLWo7M0VEGyhC?=', '㈱山田'],
        ];
    }

    #[DataProvider('koreanAndJapaneseWords')]
    public function test_a_charset_is_read_as_the_set_mail_labels_with_it(string $input, string $expected): void
    {
        $this->assertSame($expected, imap_utf8($input));
    }
}
