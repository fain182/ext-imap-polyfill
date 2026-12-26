<?php

namespace ImapPolyfill\Tests\Integration;

use ImapPolyfill\Tests\Support\FailingServer;

class ImapExpungeTest extends GreenmailTestCase
{
    public function test_removes_messages_marked_as_deleted(): void
    {
        $folderName = 'ExpungeBox' . uniqid();
        $seedClient = $this->makeFolder($folderName);
        $seedClient->getFolder($folderName)->appendMessage("Subject: Hello\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($folderName), self::user(), self::password());
        imap_delete($connection, '1');

        $result = imap_expunge($connection);

        $this->assertTrue($result);
        $this->assertSame(0, imap_num_msg($connection));
    }

    public function test_a_message_pop3_refuses_to_delete_does_not_keep_the_others(): void
    {
        $server = new FailingServer('pop3', 'close', 'never cut', [
            "Subject: One\r\n\r\nBody\r\n",
            "Subject: Two\r\nX-Locked: yes\r\n\r\nBody\r\n",
            "Subject: Three\r\n\r\nBody\r\n",
        ]);
        $connection = imap_open($server->mailboxSpec(), 'alice', 'secret');
        $this->assertInstanceOf(\IMAP\Connection::class, $connection);
        imap_errors();
        imap_delete($connection, '1:3');

        $this->assertTrue(imap_expunge($connection));

        $this->assertFalse(imap_errors());
        $this->assertSame(1, imap_num_msg($connection));
        $this->assertSame(2, imap_uid($connection, 1));
        $this->assertSame([1], imap_search($connection, 'DELETED'));
    }
}
