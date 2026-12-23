<?php

namespace ImapPolyfill\Mail;

use ImapPolyfill\Support\Diagnostics;

/**
 * The body of imap_mail(): a line-for-line port of php_imap.c's
 * _php_imap_mail() Unix path, except for line breaks in a header value
 * (see toHeaderValue()) — validate, then pipe the hand-assembled
 * header block and body into sendmail_path. Deliberately NOT delegated to
 * mail(): mail() rewrites header order, terminates lines with CRLF, and
 * enforces its own $additional_headers policy, all of which would diverge
 * from the real extension's verbatim LF-terminated output. The real
 * extension's Windows build spoke SMTP (TSendMail) instead, which this
 * package has no client for: there, an empty sendmail_path throws rather
 * than answering a true a host configured for SMTP could make no sense of.
 */
final class OutgoingMail
{
    public static function send(
        string $to,
        string $subject,
        string $message,
        ?string $additionalHeaders,
        ?string $cc,
        ?string $bcc,
        ?string $returnPath,
    ): bool {
        if ($to === '') {
            throw new \ValueError('imap_mail(): Argument #1 ($to) cannot be empty');
        }
        if ($subject === '') {
            throw new \ValueError('imap_mail(): Argument #2 ($subject) cannot be empty');
        }

        $to = self::toHeaderValue($to);
        $subject = self::toHeaderValue($subject);
        $cc = self::toHeaderValue($cc ?? '');
        $bcc = self::toHeaderValue($bcc ?? '');
        $returnPath = self::toHeaderValue($returnPath ?? '');

        if ($message === '') {
            // Allowed, like the real extension — warn and send anyway.
            Diagnostics::warn('imap_mail(): No message string in mail command');
        }

        $sendmailPath = (string) ini_get('sendmail_path');
        // On Windows an empty sendmail_path is not a missing configuration,
        // it is the wrong one to be looking for: the extension's build there
        // sent over SMTP and never read this ini. Anywhere else the
        // extension runs the empty command, which succeeds, and answers true
        // for a message nobody received.
        if ($sendmailPath === '' && PHP_OS_FAMILY === 'Windows') {
            throw \ImapPolyfill\Support\UnsupportedFeature::smtp();
        }

        // C's popen() reports nothing through PHP; PHP's does.
        $sendmail = \ImapPolyfill\Support\Diagnostics::discard(static fn () => popen($sendmailPath, 'w'));

        if ($sendmail === false) {
            Diagnostics::warn('imap_mail(): Could not execute mail delivery program');

            return false;
        }

        $mail = '';
        if ($returnPath !== '') {
            // ext-imap writes the return path as a literal From: header,
            // not as the envelope sender.
            $mail .= "From: {$returnPath}\n";
        }
        $mail .= "To: {$to}\n";
        if ($cc !== '') {
            $mail .= "Cc: {$cc}\n";
        }
        if ($bcc !== '') {
            $mail .= "Bcc: {$bcc}\n";
        }
        $mail .= "Subject: {$subject}\n";
        if ($additionalHeaders !== null && $additionalHeaders !== '') {
            $mail .= "{$additionalHeaders}\n";
        }
        $mail .= "\n{$message}\n";

        // A program that exits before reading everything: C's fprintf()
        // fails without a word, PHP's fwrite() raises a notice.
        Diagnostics::discard(static fn () => fwrite($sendmail, $mail));

        return pclose($sendmail) !== -1;
    }

    /**
     * The extension writes these values as given, so a line break in one,
     * such as a subject taken from a web form, adds headers to the message.
     * A break followed by a space or a tab only folds the header, and stays:
     * a long recipient list needs it to keep within the line length servers
     * accept. $additionalHeaders does not come through here: it is a header
     * block already.
     */
    private static function toHeaderValue(string $value): string
    {
        // Atomic, or the CR of a folded CRLF would match on its own.
        return preg_replace('/(?>\r\n|\r|\n)(?![ \t])/', ' ', rtrim($value, "\r\n"));
    }
}
