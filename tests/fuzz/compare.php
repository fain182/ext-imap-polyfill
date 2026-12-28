<?php

/**
 * Reads the two engines' answers for the same corpus and reports where they
 * differ.
 *
 *     php tests/fuzz/compare.php corpus answers.polyfill answers.real
 *
 * Exits non-zero when anything is left after the documented divergences are
 * set aside, and prints one shortest input per (call, kind of difference) —
 * a thousand mutations of the same seed hit the same bug a thousand times,
 * and the first line of a report nobody reads is the one that says so.
 */

$corpusPath = $argv[1] ?? null;
$polyfillPath = $argv[2] ?? null;
$realPath = $argv[3] ?? null;

foreach ([$corpusPath, $polyfillPath, $realPath] as $path) {
    if ($path === null || !is_file($path)) {
        fwrite(STDERR, "usage: compare.php <corpus> <answers.polyfill> <answers.real>\n");

        exit(2);
    }
}

$corpus = array_map(hex2bin(...), file($corpusPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));

/**
 * A difference this project has decided not to answer: c-client
 * canonicalises to decomposed UTF-8 (php_imap.c passes U8T_DECOMPOSE),
 * where this package returns the text as the charset wrote it. Normalizing
 * is how the fuzzer tells that difference from a real
 * one, rather than drowning in it. See the imap_utf8 row of the README.
 * Its tables also take compatibility characters apart ("№" to "No").
 * Text outside the encoded words is not canonicalised, so the extension's
 * side can hold composed characters too: both sides are decomposed.
 */
function isTheDocumentedDecomposition(string $label, string $polyfill, string $real): bool
{
    if (($label !== 'utf8' && $label !== 'mime_header_decode') || !class_exists(\Normalizer::class)) {
        return false;
    }

    $decomposed = static fn (string $answer): string => preg_replace_callback(
        '/hex:([0-9a-f]*)/',
        static fn (array $match): string => 'hex:'.bin2hex(decompose(hex2bin($match[1]))),
        $answer,
    );

    return $decomposed($polyfill) === $decomposed($real);
}

/**
 * The decomposed form of every part of the text that is UTF-8 at all.
 *
 * Normalizer refuses a string holding one invalid byte, and half the corpus
 * is mutated header text, so decomposing the whole answer at once answers
 * "no" for exactly the inputs a fuzzer spends its time on — the documented
 * divergence would then be reported as a new finding on every run. Each
 * maximal valid run is decomposed on its own instead, which is what
 * decomposing character by character would come to.
 */
function decompose(string $text): string
{
    return (string) preg_replace_callback(
        '/(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]'
            .'|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
            .'|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}'
            .'|\xF4[\x80-\x8F][\x80-\xBF]{2})+/',
        static function (array $match): string {
            $normalized = \Normalizer::normalize($match[0], \Normalizer::FORM_KD);

            return is_string($normalized) ? $normalized : $match[0];
        },
        $text,
    );
}

/**
 * imap_mime_header_decode() ends a text at its first NUL in the extension,
 * and this package keeps the rest (see MimeText::segment()).
 */
function isTheDocumentedCutAtNul(string $label, string $polyfill, string $real): bool
{
    if ($label !== 'mime_header_decode') {
        return false;
    }

    $cut = preg_replace_callback(
        '/(?<='.keyed('text', 'hex:').')[0-9a-f]*/',
        static fn (array $match): string => bin2hex(explode("\0", hex2bin($match[0]), 2)[0]),
        $polyfill,
    );

    return $cut === $real;
}

/**
 * The other difference left unanswered on purpose: imap_fetch_overview()
 * cuts the From and To lists to their first address in c-client's envelope
 * cache, so a later imap_headerinfo() on the same message reports one
 * address there (PHILOSOPHY.md says why it is not ported). The crawl asks
 * the two in that order. Set aside where the extension's list is the
 * polyfill's first address, its address string the start of the
 * polyfill's, and nothing else in the answer differs. Where the first
 * address opens a group, the extension's string ends in the group's "name: ".
 */
function isTheDocumentedEnvelopeCut(string $label, string $polyfill, string $real): bool
{
    if ($label !== 'headerinfo') {
        return false;
    }

    foreach (['from', 'to'] as $field) {
        $polyfillList = valueOf($polyfill, $field);
        $realList = valueOf($real, $field);
        $polyfillAddress = valueOf($polyfill, $field.'address');
        $realAddress = valueOf($real, $field.'address');

        if ($polyfillList === null || $realList === null || $polyfillAddress === null || $realAddress === null) {
            continue;
        }

        $cutList = str_starts_with($polyfillList, substr($realList, 0, -1).',') && str_ends_with($realList, ']');
        $realText = hexText($realAddress);
        $cutAddress = str_starts_with(hexText($polyfillAddress), str_ends_with($realText, ': ') ? $realText : $realText.', ');

        if ($cutList && $cutAddress) {
            $polyfill = str_replace(
                [keyed($field, $polyfillList), keyed($field.'address', $polyfillAddress)],
                [keyed($field, $realList), keyed($field.'address', $realAddress)],
                $polyfill,
            );
        }
    }

    return $polyfill === $real;
}

/**
 * The extension's answer without what this package leaves out on purpose:
 *
 * - the Usenet headers, which are out of scope (PHILOSOPHY.md);
 * - the codes c-client gives to a type or an encoding it does not know, past
 *   the end of its table, and the message it logs the first time a process
 *   meets one (see Message\\BodyPart).
 */
function withoutTheUnported(string $label, string $real): string
{
    if ($label === 'headerinfo' || $label === 'parse_headers') {
        foreach (['newsgroups', 'followup_to'] as $header) {
            $real = preg_replace('/'.keyed($header, 'hex:[0-9a-f]*').',?/', '', $real);
        }
    }

    if ($label === 'fetchstructure' || $label === 'bodystruct') {
        $real = preg_replace('/'.keyed('type', 'int:').'(9|1\d)\b/', keyed('type', 'int:8'), $real);
        $real = preg_replace('/'.keyed('encoding', 'int:').'([6-9]|10)\b/', keyed('encoding', 'int:5'), $real);
    }

    return withoutUnknownNames($real);
}

/**
 * The answer's error stack without the messages about names c-client does
 * not know, and numbered again as if they had never been there.
 */
function withoutUnknownNames(string $answer): string
{
    return preg_replace_callback(
        '/(?<=\terrors=\[)[^\]]+/',
        static function (array $stack): string {
            preg_match_all('/=>(hex:[0-9a-f]*)/', $stack[0], $messages);
            $kept = array_values(array_filter(
                $messages[1],
                static fn (string $message): bool => !preg_match('/^(Unknown MIME|MIME (type|encoding) table overflow)/', hexText($message)),
            ));

            return implode(',', array_map(static fn (int $position, string $message): string => $position.'=>'.$message, array_keys($kept), $kept));
        },
        $answer,
    );
}

function keyed(string $key, string $value): string
{
    return 'hex:'.bin2hex($key).'=>'.$value;
}

function hexText(string $value): string
{
    return str_starts_with($value, 'hex:') ? (string) hex2bin(substr($value, 4)) : $value;
}

/**
 * The serialized value of a top-level property of an answer, or null where
 * the answer has none: a hex string, or a bracketed list or object, read up
 * to its matching bracket (hex carries no brackets of its own).
 */
function valueOf(string $answer, string $key): ?string
{
    $marker = keyed($key, '');
    $position = strpos($answer, $marker);

    if ($position === false) {
        return null;
    }

    $start = $position + strlen($marker);

    if (!in_array($answer[$start] ?? '', ['[', '{'], true)) {
        preg_match('/[^,\]}]*/', $answer, $match, 0, $start);

        return $match[0];
    }

    $depth = 0;
    for ($end = $start, $length = strlen($answer); $end < $length; $end++) {
        $depth += match ($answer[$end]) {
            '[', '{' => 1,
            ']', '}' => -1,
            default => 0,
        };

        if ($depth === 0) {
            return substr($answer, $start, $end - $start + 1);
        }
    }

    return null;
}

/**
 * How two answers differ, coarsely enough that a thousand mutations of the
 * same bug land in one bucket.
 *
 * Every input is its own structure, so keying on the answers themselves
 * gives one "finding" per input and buries the four or five that are real.
 * What survives here is which of the three parts disagreed — the value, the
 * error stack, the warnings — and whether the values disagree in shape or
 * only in the bytes they carry.
 */
function difference(string $polyfill, string $real): string
{
    $parts = [];
    $left = explode("\t", $polyfill);
    $right = explode("\t", $real);

    foreach (['value', 'errors', 'warnings'] as $position => $name) {
        if (($left[$position] ?? '') === ($right[$position] ?? '')) {
            continue;
        }

        $skeleton = static fn (string $answer): string => preg_replace(
            ['/hex:[0-9a-f]*/', '/\d+/'],
            ['S', 'N'],
            $answer,
        );

        $parts[] = $name.($skeleton($left[$position] ?? '') === $skeleton($right[$position] ?? '')
            ? '(bytes)'
            : '(shape)');
    }

    return implode('+', $parts);
}

/**
 * An answer with its hex put back into quoted text. Nobody reads two
 * hundred bytes of hex, and a report nobody reads finds nothing.
 */
function readable(string $answer): string
{
    return preg_replace_callback(
        '/hex:([0-9a-f]*)/',
        static fn (array $match): string => var_export(hex2bin($match[1]), true),
        $answer,
    );
}

$polyfill = fopen($polyfillPath, 'r');
$real = fopen($realPath, 'r');

$differences = [];
$known = 0;
$compared = 0;

while (($left = fgets($polyfill)) !== false) {
    $right = fgets($real);

    if ($right === false) {
        fwrite(STDERR, "The two answer files are not the same length: one engine stopped early.\n");

        exit(2);
    }

    $compared++;

    if ($left === $right) {
        continue;
    }

    [$index, $label, $polyfillAnswer] = explode("\t", rtrim($left, "\n"), 3);
    $right = withoutTheUnported($label, $right);
    [, , $realAnswer] = explode("\t", rtrim($right, "\n"), 3);
    $index = (int) $index;

    if ($left === $right || isTheDocumentedDecomposition($label, $left, $right)
        || isTheDocumentedCutAtNul($label, $left, $right) || isTheDocumentedEnvelopeCut($label, $left, $right)) {
        $known++;

        continue;
    }

    $shape = $label.' '.difference($polyfillAnswer, $realAnswer);
    $input = $corpus[$index] ?? '';

    if (!isset($differences[$shape]) || strlen($input) < strlen($differences[$shape]['input'])) {
        $differences[$shape] = [
            'input' => $input,
            'label' => $label,
            'polyfill' => $polyfillAnswer,
            'real' => $realAnswer,
            'count' => 0,
        ];
    }

    $differences[$shape]['count']++;
}

printf("%d answers compared, %d documented divergences set aside.\n", $compared, $known);

if ($differences === []) {
    echo "No divergence.\n";

    exit(0);
}

printf("%d distinct divergences:\n\n", count($differences));

foreach ($differences as $difference) {
    printf("[%s] hit %d times, shortest input:\n", $difference['label'], $difference['count']);
    printf("  input    %s\n", var_export($difference['input'], true));
    printf("  polyfill %s\n", readable($difference['polyfill']));
    printf("  real     %s\n\n", readable($difference['real']));
}

exit(1);
