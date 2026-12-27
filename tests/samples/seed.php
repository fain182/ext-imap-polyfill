<?php

/**
 * Appends the mail fetch.sh downloaded to an account's INBOX:
 *
 *     php tests/samples/seed.php <mail directory> <server> <port> <user> <password>
 */

require __DIR__.'/../../vendor/autoload.php';

use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use ImapPolyfill\Tests\Support\SeedClient;

[, $directory, $server, $port, $user, $password] = $argv;

$sources = [
    'cpython/Lib/test/test_email/data/msg_*.txt',
    'mail-mime-parser/tests/_data/emails/*.txt',
    'mail/spec/fixtures/emails/*/*.eml',
    'mailparser/test/fixtures/*.eml',
    'php-mime-mail-parser/tests/mails/*',
    'php-imap/tests/messages/*.eml',
];

/**
 * A server started a moment ago may greet clients before it has created its
 * users.
 */
function connect(string $server, int $port, string $user, string $password): SeedClient
{
    for ($attempt = 1; ; $attempt++) {
        try {
            $client = new SeedClient('127.0.0.1', $port, $user, $password);
            $client->openFolder('INBOX');

            return $client;
        } catch (\Throwable $failure) {
            if ($attempt === 60) {
                throw new \RuntimeException("{$server} is not ready after a minute", previous: $failure);
            }

            sleep(1);
        }
    }
}

/**
 * Courier's POP3 server wraps a message with raw 8-bit bytes in a header, a
 * part's included, in a new one whose boundary changes at every download.
 */
function isRewrittenByCourier(string $message): bool
{
    return preg_match('/^[A-Za-z-]+:.*[\x80-\xFF]/m', $message) === 1;
}

/**
 * Courier cuts the last byte off a header with no blank line after it in
 * answer to BODY[HEADER], which c-client asks for, but not to RFC822.HEADER,
 * which this package does.
 */
function withBlankLine(string $message): string
{
    return str_contains($message, "\r\n\r\n") ? $message : rtrim($message, "\r\n")."\r\n\r\n";
}

$inbox = connect($server, (int) $port, $user, $password)->getFolder('INBOX');
$appended = 0;
$leftOut = 0;

foreach ($sources as $source) {
    $files = glob($directory.'/'.$source) ?: throw new \RuntimeException("No mail in {$source}");

    foreach ($files as $file) {
        $message = preg_replace('/\r?\n/', "\r\n", file_get_contents($file));

        if ($server === 'courier') {
            if (isRewrittenByCourier($message)) {
                $leftOut++;

                continue;
            }

            $message = withBlankLine($message);
        }

        try {
            $inbox->appendMessage($message);
            $appended++;
        } catch (ImapCommandException) {
            // Cyrus refuses mail with a malformed header.
            $leftOut++;
        }
    }
}

printf("%s: %d messages, %d left out.\n", $server, $appended, $leftOut);

exit($appended === 0 ? 1 : 0);
