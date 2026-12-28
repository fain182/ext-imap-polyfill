<?php

// The server side of tests/Support/FailingServer: prints the port it listens
// on, then serves one client over argv[1] ("imap" or "pop3") the messages
// from argv[4] on. The first message it is asked for stops right after
// argv[3], and argv[2] says what follows: "close" hangs up, "stall" keeps the
// rest back. Standard input carries the test's orders, each acknowledged with
// a line once carried out, and its end is the end of this process: "hang up",
// "send the rest", "refuse" every command from now on, "hang up on a message"
// once a FETCH asks for more than uids, or "deliver" one more message, announced
// along with the next answer. A message with an "X-Locked:"
// header is refused to TOP, RETR and DELE, and left out of a FETCH, which then
// ends in a refusal, unless it asks for uids alone. Each message has its number for uid.

use ImapPolyfill\Support\Diagnostics;

require __DIR__.'/../../vendor/autoload.php';

[, $protocol, $afterCut, $cutAfter] = $argv;
$messages = array_slice($argv, 4);

$listener = stream_socket_server('tcp://127.0.0.1:0');
echo substr(strrchr(stream_socket_get_name($listener, false), ':'), 1), "\n";

$client = stream_socket_accept($listener, 10);
$listening = true;
$interrupted = false;
$heldBack = '';
$refusing = false;
$hangingUpOnMessage = false;
$announcement = '';

$hangUp = static function () use ($client, &$listening): void {
    fclose($client);
    $listening = false;
};

$sendMessage = static function (string $answer) use ($client, $afterCut, $cutAfter, $hangUp, &$interrupted, &$heldBack): void {
    if ($interrupted) {
        fwrite($client, $answer);

        return;
    }

    $interrupted = true;
    $cut = strpos($answer, $cutAfter) + strlen($cutAfter);
    fwrite($client, substr($answer, 0, $cut));

    if ($afterCut === 'close') {
        $hangUp();
    } else {
        $heldBack = substr($answer, $cut);
    }
};

/** The value of one FETCH item, for messages of a single text part. */
$fetchItem = static function (string $item, int $number) use (&$messages): string {
    [$header, $text] = explode("\r\n\r\n", $messages[$number - 1], 2);
    $field = static fn (string $name): string => preg_match("/^{$name}: (.*)$/mi", $header, $match) === 1 ? '"'.rtrim($match[1]).'"' : 'NIL';
    $literal = static fn (string $bytes): string => '{'.strlen($bytes)."}\r\n".$bytes;
    $lines = substr_count($text, "\n");

    return match (true) {
        $item === 'UID' => (string) $number,
        $item === 'FLAGS' => '(\Seen)',
        $item === 'INTERNALDATE' => sprintf('"%02d-Feb-2024 10:00:00 +0000"', $number),
        $item === 'RFC822.SIZE' => (string) strlen($messages[$number - 1]),
        $item === 'ENVELOPE' => '('.$field('Date').' '.$field('Subject').str_repeat(' NIL', 7).' '.$field('Message-ID').')',
        $item === 'BODYSTRUCTURE' => '("TEXT" "PLAIN" NIL NIL NIL "7BIT" '.strlen($text)." {$lines})",
        $item === 'RFC822.HEADER', $item === 'BODY[HEADER]' => $literal("{$header}\r\n\r\n"),
        $item === 'BODY[TEXT]', $item === 'BODY[1]' => $literal($text),
        $item === 'BODY[]' => $literal($messages[$number - 1]),
        str_starts_with($item, 'BODY[HEADER.FIELDS') => $literal("\r\n"),
        default => 'NIL',
    };
};

$answerFetch = static function (string $tag, string $set, string $wanted) use ($client, &$messages, $fetchItem, $sendMessage, $hangUp, &$hangingUpOnMessage): void {
    $numbers = [];
    foreach (explode(',', str_replace('*', (string) count($messages), $set)) as $range) {
        $ends = array_map(intval(...), explode(':', $range));
        array_push($numbers, ...range($ends[0], $ends[1] ?? $ends[0]));
    }
    $numbers = array_filter($numbers, static fn (int $number): bool => isset($messages[$number - 1]));

    preg_match_all('/[A-Z][A-Z0-9.]*(?:\[[^\]]*\])?/', str_replace('.PEEK[', '[', strtoupper($wanted)), $items);

    if ($hangingUpOnMessage && $items[0] !== ['UID']) {
        $hangUp();

        return;
    }

    $answer = '';
    $completion = 'OK done';
    foreach ($numbers as $number) {
        if ($items[0] !== ['UID'] && str_contains($messages[$number - 1], 'X-Locked:')) {
            $completion = 'NO locked';

            continue;
        }

        $pairs = array_map(static fn (string $item): string => $item.' '.$fetchItem($item, $number), $items[0]);
        $answer .= "* {$number} FETCH (".implode(' ', $pairs).")\r\n";
    }
    $answer .= "{$tag} {$completion}\r\n";

    if ($items[0] === ['BODY[TEXT]'] && $answer[0] === '*') {
        $sendMessage($answer);
    } else {
        fwrite($client, $answer);
    }
};

$answerImap = static function (string $line) use ($client, &$messages, &$announcement, &$refusing, $answerFetch): void {
    [$tag, $command] = explode(' ', $line, 2);
    $done = "{$tag} OK done\r\n";

    if ($refusing) {
        fwrite($client, "{$tag} NO refused\r\n");

        return;
    }

    fwrite($client, $announcement);
    $announcement = '';

    if (preg_match('/^(UID )?FETCH (\S+) (.*)$/i', $command, $fetch) === 1) {
        $answerFetch($tag, $fetch[2], $fetch[1] === '' ? $fetch[3] : 'UID '.str_replace('UID', '', $fetch[3]));

        return;
    }

    $count = count($messages);
    $all = implode(' ', range(1, max(1, $count)));
    fwrite($client, match (strtoupper(strtok($command, ' '))) {
        'CAPABILITY' => "* CAPABILITY IMAP4rev1\r\n{$done}",
        'SELECT' => "* FLAGS (\\Deleted \\Seen)\r\n* {$count} EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] valid\r\n{$done}",
        'SEARCH' => "* SEARCH {$all}\r\n{$done}",
        'UID' => str_starts_with(strtoupper($command), 'UID SEARCH') ? "* SEARCH {$all}\r\n{$done}" : $done,
        'LOGIN', 'STORE', 'NOOP', 'EXPUNGE' => $done,
        'LOGOUT' => "* BYE logging out\r\n{$done}",
        default => "{$tag} BAD unexpected command: {$command}\r\n",
    });
};

$answerPop3 = static function (string $line) use ($client, $messages, &$refusing, $sendMessage): void {
    $words = explode(' ', $line);
    $command = strtoupper($words[0]);

    if ($refusing || (in_array($command, ['TOP', 'RETR', 'DELE'], true) && str_contains($messages[$words[1] - 1], 'X-Locked:'))) {
        fwrite($client, "-ERR locked\r\n");

        return;
    }

    if ($command === 'RETR') {
        $sendMessage("+OK\r\n{$messages[$words[1] - 1]}.\r\n");

        return;
    }

    $sizes = '';
    foreach ($messages as $index => $message) {
        $sizes .= ($index + 1).' '.strlen($message)."\r\n";
    }

    fwrite($client, match ($command) {
        'CAPA' => "+OK\r\nUSER\r\nTOP\r\nPIPELINING\r\n.\r\n",
        'STAT' => '+OK '.count($messages).' '.strlen(implode('', $messages))."\r\n",
        'LIST' => "+OK\r\n{$sizes}.\r\n",
        'TOP' => "+OK\r\n".explode("\r\n\r\n", $messages[$words[1] - 1], 2)[0]."\r\n\r\n.\r\n",
        'USER', 'PASS', 'DELE', 'NOOP', 'QUIT' => "+OK\r\n",
        default => "-ERR unexpected command: {$line}\r\n",
    });
};

fwrite($client, $protocol === 'imap' ? "* OK ready\r\n" : "+OK ready\r\n");

while (true) {
    $readable = $listening ? [STDIN, $client] : [STDIN];
    $write = $except = null;
    stream_select($readable, $write, $except, null);

    if (in_array(STDIN, $readable, true)) {
        $order = fgets(STDIN);

        if ($order === false) {
            exit;
        }

        switch (trim($order)) {
            case 'hang up':
                $hangUp();
                break;
            case 'refuse':
                $refusing = true;
                break;
            case 'hang up on a message':
                $hangingUpOnMessage = true;
                break;
            case 'deliver':
                $messages[] = "Subject: New\r\n\r\nJust in\r\n";
                $announcement = '* '.count($messages)." EXISTS\r\n";
                break;
            default:
                fwrite($client, $heldBack);
        }

        echo "done\n";

        continue;
    }

    // A client that gave up on the held back answer may have reset the socket.
    $line = Diagnostics::discard(static fn () => fgets($client));

    if ($line === false) {
        $listening = false;
    } elseif ($protocol === 'imap') {
        $answerImap(rtrim($line, "\r\n"));
    } else {
        $answerPop3(rtrim($line, "\r\n"));
    }
}
