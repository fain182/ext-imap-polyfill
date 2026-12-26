<?php

// The server side of tests/Support/FailingServer: prints the port it listens
// on, then serves one client over argv[1] ("imap" or "pop3") the messages
// from argv[4] on. The first message it is asked for stops right after
// argv[3], and argv[2] says what follows: "close" hangs up, "stall" keeps the
// rest back. Standard input carries the test's orders, each acknowledged with
// a line once carried out, and its end is the end of this process. A message with
// an "X-Locked:" header is refused to FETCH, and over POP3 to DELE. A FETCH of uids
// is answered for every message, each having its number for uid.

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

$answerImap = static function (string $line) use ($client, $messages, $sendMessage): void {
    [$tag, $command] = explode(' ', $line, 2);
    $done = "{$tag} OK done\r\n";

    if (preg_match('/^FETCH (\d+) /i', $command, $fetch) === 1 && str_contains($messages[$fetch[1] - 1], 'X-Locked:')) {
        fwrite($client, "{$tag} NO locked\r\n");

        return;
    }

    if (preg_match('/^FETCH (\d+) \(?BODY(?:\.PEEK)?\[TEXT\]\)?$/i', $command, $fetch) === 1) {
        $text = explode("\r\n\r\n", $messages[$fetch[1] - 1], 2)[1];
        $sendMessage("* {$fetch[1]} FETCH (BODY[TEXT] {".strlen($text)."}\r\n{$text})\r\n{$done}");

        return;
    }

    if (preg_match('/^FETCH \S+ \(?UID\)?$/i', $command) === 1) {
        foreach (array_keys($messages) as $index) {
            fwrite($client, '* '.($index + 1).' FETCH (UID '.($index + 1).")\r\n");
        }
        fwrite($client, $done);

        return;
    }

    $count = count($messages);
    fwrite($client, match (strtoupper(strtok($command, ' '))) {
        'CAPABILITY' => "* CAPABILITY IMAP4rev1\r\n{$done}",
        'SELECT' => "* FLAGS (\\Deleted \\Seen)\r\n* {$count} EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] valid\r\n{$done}",
        'LOGIN', 'STORE', 'NOOP', 'EXPUNGE' => $done,
        'LOGOUT' => "* BYE logging out\r\n{$done}",
        default => "{$tag} BAD unexpected command: {$command}\r\n",
    });
};

$answerPop3 = static function (string $line) use ($client, $messages, $sendMessage): void {
    $words = explode(' ', $line);

    if (strtoupper($words[0]) === 'RETR') {
        $sendMessage("+OK\r\n{$messages[$words[1] - 1]}.\r\n");

        return;
    }

    $sizes = '';
    foreach ($messages as $index => $message) {
        $sizes .= ($index + 1).' '.strlen($message)."\r\n";
    }

    fwrite($client, match (strtoupper($words[0])) {
        'CAPA' => "+OK\r\nUSER\r\nTOP\r\n.\r\n",
        'STAT' => '+OK '.count($messages).' '.strlen(implode('', $messages))."\r\n",
        'LIST' => "+OK\r\n{$sizes}.\r\n",
        'TOP' => "+OK\r\n".explode("\r\n\r\n", $messages[$words[1] - 1], 2)[0]."\r\n\r\n.\r\n",
        'DELE' => str_contains($messages[$words[1] - 1], 'X-Locked:') ? "-ERR locked\r\n" : "+OK\r\n",
        'USER', 'PASS', 'NOOP', 'QUIT' => "+OK\r\n",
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

        if (trim($order) === 'hang up') {
            $hangUp();
        } else {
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
