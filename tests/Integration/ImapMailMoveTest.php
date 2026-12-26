<?php

namespace ImapPolyfill\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

class ImapMailMoveTest extends GreenmailTestCase
{
    public function test_moves_a_message_and_marks_the_source_deleted_without_expunging(): void
    {
        $sourceName = 'MoveSrcBox'.uniqid();
        $targetName = 'MoveDstBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->createFolder($targetName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Moving\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $result = imap_mail_move($connection, '1', $targetName);

        $this->assertTrue($result);
        $status = imap_status($connection, self::mailboxSpec($targetName), SA_MESSAGES);
        $this->assertSame(1, $status->messages);

        // c-client's "move" is copy + \Deleted: the source message stays
        // until an explicit expunge.
        $overview = imap_fetch_overview($connection, '1:1');
        $this->assertSame(1, $overview[0]->deleted);
        $this->assertSame(1, imap_num_msg($connection));
    }

    public function test_cp_uid_moves_by_uid_when_it_diverges_from_msgno(): void
    {
        [$sourceName, $survivorUid] = $this->makeMsgnoUidMismatchFixture(
            'MoveUidBox'.uniqid(),
            "Subject: Survivor\r\n\r\nKeep me"
        );
        $targetName = 'MoveDstBox'.uniqid();
        $this->makeFolder($targetName);

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $result = imap_mail_move($connection, (string) $survivorUid, $targetName, CP_UID);

        $this->assertTrue($result);
        $status = imap_status($connection, self::mailboxSpec($targetName), SA_MESSAGES);
        $this->assertSame(1, $status->messages);
    }

    public function test_rejects_options_other_than_cp_uid(): void
    {
        $sourceName = 'MoveSrcBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Moving\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('imap_mail_move(): Argument #4 ($flags) must be CP_UID or 0');
        imap_mail_move($connection, '1', $sourceName, 9999);
    }

    /**
     * A folder opened read-only takes the COPY and refuses the STORE that
     * marks the source \Deleted: the copy is made, so the answer is true.
     *
     * Greenmail-only because Dovecot answers OK to a STORE it ignores.
     */
    #[Group('greenmail-only')]
    public function test_answers_true_when_only_marking_the_source_deleted_was_refused(): void
    {
        $sourceName = 'MoveSrcBox'.uniqid();
        $targetName = 'MoveDstBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->createFolder($targetName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Moving\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password(), OP_READONLY);
        imap_errors();

        $this->assertTrue(imap_mail_move($connection, '1', $targetName));
        $this->assertCount(1, imap_errors() ?: []);
        $this->assertSame(1, imap_status($connection, self::mailboxSpec($targetName), SA_MESSAGES)->messages);
        $this->assertSame(0, imap_fetch_overview($connection, '1')[0]->deleted);
    }
}
