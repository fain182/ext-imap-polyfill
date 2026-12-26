<?php

namespace ImapPolyfill\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

class ImapMailCopyTest extends GreenmailTestCase
{
    public function test_copies_a_message_to_another_folder(): void
    {
        $sourceName = 'CopySrcBox'.uniqid();
        $targetName = 'CopyDstBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->createFolder($targetName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Travelling\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $result = imap_mail_copy($connection, '1', $targetName);

        $this->assertTrue($result);
        $status = imap_status($connection, self::mailboxSpec($targetName), SA_MESSAGES);
        $this->assertSame(1, $status->messages);

        // A plain copy leaves the source message untouched.
        $overview = imap_fetch_overview($connection, '1:1');
        $this->assertSame(0, $overview[0]->deleted);
    }

    public function test_returns_false_for_a_full_spec_target(): void
    {
        $sourceName = 'CopySrcBox'.uniqid();
        $targetName = 'CopyDstBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->createFolder($targetName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Travelling\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        // Unlike imap_append()/imap_status(), COPY takes the bare folder
        // name: c-client sends the mailbox argument verbatim, so a
        // "{host}folder" spec names a nonexistent folder server-side.
        $this->assertFalse(imap_mail_copy($connection, '1', self::mailboxSpec($targetName)));
    }

    public function test_cp_move_marks_the_source_message_deleted_without_expunging(): void
    {
        $sourceName = 'CopySrcBox'.uniqid();
        $targetName = 'CopyDstBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->createFolder($targetName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Travelling\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $result = imap_mail_copy($connection, '1', $targetName, CP_MOVE);

        $this->assertTrue($result);
        $status = imap_status($connection, self::mailboxSpec($targetName), SA_MESSAGES);
        $this->assertSame(1, $status->messages);

        $overview = imap_fetch_overview($connection, '1:1');
        $this->assertSame(1, $overview[0]->deleted);
        $this->assertSame(1, imap_num_msg($connection));
    }

    public function test_returns_false_for_a_nonexistent_target_folder(): void
    {
        $sourceName = 'CopySrcBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Travelling\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $this->assertFalse(imap_mail_copy($connection, '1', 'NoSuchFolder'.uniqid()));
    }

    public function test_rejects_options_outside_cp_uid_and_cp_move(): void
    {
        $sourceName = 'CopySrcBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Travelling\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password());

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('imap_mail_copy(): Argument #4 ($flags) must be a bitmask of CP_UID, and CP_MOVE');
        imap_mail_copy($connection, '1', $sourceName, 16);
    }

    /**
     * A folder opened read-only takes the COPY and refuses the STORE that
     * marks the source \Deleted: the copy is made, so the answer is true.
     *
     * Greenmail-only because Dovecot answers OK to a STORE it ignores.
     */
    #[Group('greenmail-only')]
    public function test_cp_move_answers_true_when_only_marking_the_source_deleted_was_refused(): void
    {
        $sourceName = 'CopyMoveSrcBox'.uniqid();
        $targetName = 'CopyMoveDstBox'.uniqid();
        $seedClient = $this->makeFolder($sourceName);
        $seedClient->createFolder($targetName);
        $seedClient->getFolder($sourceName)->appendMessage("Subject: Moving\r\n\r\nBody");

        $connection = imap_open(self::mailboxSpec($sourceName), self::user(), self::password(), OP_READONLY);
        imap_errors();

        $this->assertTrue(imap_mail_copy($connection, '1', $targetName, CP_MOVE));
        $this->assertCount(1, imap_errors() ?: []);
        $this->assertSame(1, imap_status($connection, self::mailboxSpec($targetName), SA_MESSAGES)->messages);
        $this->assertSame(0, imap_fetch_overview($connection, '1')[0]->deleted);
    }
}
