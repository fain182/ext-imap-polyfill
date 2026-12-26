<?php

namespace ImapPolyfill\Tests\Integration;

use ImapPolyfill\Tests\Support\SeedClient;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A message whose first line is the empty one that ends its header. Greenmail
 * does not serve one as it was stored: it drops the empty line and takes the
 * first paragraph for the header.
 */
final class DovecotPop3HeaderlessTest extends DovecotTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function bodies(): array
    {
        return [
            'one paragraph' => ["body only\r\nsecond\r\n"],
            'two paragraphs' => ["para1\r\n\r\npara2\r\n"],
        ];
    }

    #[DataProvider('bodies')]
    public function test_a_message_without_a_header_is_all_body(string $body): void
    {
        (new SeedClient(self::host(), self::port(), self::user(), self::password()))->getFolder('INBOX')->appendMessage("\r\n".$body);

        $connection = imap_open(
            sprintf('{%s:%d/pop3/tls-sslv23/novalidate-cert}INBOX', self::host(), self::pop3Port()),
            self::user(),
            self::password(),
        );
        $count = imap_num_msg($connection);

        $this->assertSame("\r\n", imap_fetchheader($connection, $count));
        $this->assertSame($body, imap_body($connection, $count));
        $this->assertSame($body, imap_fetchbody($connection, $count, '1'));

        imap_close($connection);
    }
}
