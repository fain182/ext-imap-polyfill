<?php

namespace ImapPolyfill\Message;

/**
 * A date as c-client's mail_parse_date() (mail.c) reads one into a
 * MESSAGECACHE: the parser behind imap_search()'s BEFORE, ON and SINCE,
 * behind the date a POP3 message is filed under, and behind the one the
 * local sort and threading order by.
 *
 * It is a scanner over a handful of layouts, not a validator. "dd-Mon-yy",
 * "dd Mon yyyy", "mm/dd/yy", ISO "yyyy-mm-dd" and the compact "yyyymmdd",
 * with an optional day of week in front and a time behind that has to be
 * well formed when it is there. Only "day > 31" and "month > 12" are
 * checked, so 31-Feb is a date, and two-digit years follow RFC 2822:
 * 00-48 are 20xx, 49-998 are 19xx and later. The compact form can yield a
 * month or a day of 0, which c-client keeps.
 *
 * The zone is the one written, as an offset or as one of the names in
 * ZONES. Anything else — no zone, no time, a name that is not in the table
 * — is the zone this process is in now, whatever the date. c-client asks
 * the C library for that and this asks PHP, so the two agree where
 * date.timezone is the system's zone.
 */
final class MailDate
{
    public const BASE_YEAR = 1970;

    /** BASEYEAR plus the largest value MESSAGECACHE's 7-bit year holds. */
    private const MAX_YEAR = self::BASE_YEAR + 127;

    /** MAILTMPLEN: a date this long is refused before it is read. */
    private const MAX_LENGTH = 1024;

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * Hours from UTC, negative to the west: the military letters, and the
     * names c-client is built with by default.
     */
    private const ZONES = [
        'UT' => 0, 'UTC' => 0, 'GMT' => 0, 'Z' => 0,
        'MET' => 1, 'A' => 1, 'EET' => 2, 'B' => 2, 'C' => 3, 'D' => 4, 'E' => 5, 'F' => 6,
        'G' => 7, 'H' => 8, 'JST' => 9, 'I' => 9, 'K' => 10, 'L' => 11, 'M' => 12,
        'N' => -1, 'O' => -2, 'ADT' => -3, 'P' => -3, 'AST' => -4, 'EDT' => -4, 'Q' => -4,
        'EST' => -5, 'CDT' => -5, 'R' => -5, 'CST' => -6, 'MDT' => -6, 'S' => -6,
        'MST' => -7, 'PDT' => -7, 'T' => -7, 'PST' => -8, 'YDT' => -8, 'U' => -8,
        'YST' => -9, 'V' => -9, 'HST' => -10, 'W' => -10, 'X' => -11, 'Y' => -12,
    ];

    /**
     * @param int $zoneHours   0 to 15, the four bits MESSAGECACHE keeps
     * @param int $zoneMinutes 0 to 59
     */
    public function __construct(
        public readonly int $year,
        public readonly int $month,
        public readonly int $day,
        public readonly int $hours = 0,
        public readonly int $minutes = 0,
        public readonly int $seconds = 0,
        public readonly bool $isWestOfUtc = false,
        public readonly int $zoneHours = 0,
        public readonly int $zoneMinutes = 0,
    ) {
    }

    public static function parse(string $text): ?self
    {
        [$date, $complete] = self::scan($text);

        return $complete ? $date : null;
    }

    /**
     * What mail_parse_date() leaves in the MESSAGECACHE it was handed,
     * whatever it answers: it writes the date before it reads the time, so
     * a date followed by a malformed time is refused and still there.
     * pop3_fetchfast() looks at the cache rather than the answer.
     */
    public static function writtenBy(string $text): ?self
    {
        return self::scan($text)[0];
    }

    /**
     * @return array{?self, bool} the date, and whether the time after it read
     */
    private static function scan(string $text): array
    {
        $nul = strpos($text, "\0");
        $text = $nul === false ? $text : substr($text, 0, $nul);

        if ($text === '' || strlen($text) >= self::MAX_LENGTH) {
            return [null, false];
        }

        $s = strtr($text, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ')."\0";
        $i = 0;

        if (ctype_alpha($s[0]) && ctype_alpha($s[1] ?? '') && ctype_alpha($s[2] ?? '')
            && ($s[3] ?? '') === ',' && ($s[4] ?? '') === ' ') {
            $i = 5;
        }

        while ($s[$i] === ' ') {
            $i++;
        }

        if (($m = self::strtoul($s, $i)) === 0) {
            return [null, false];
        }

        $d = $y = 0;

        switch ($s[$i]) {
            case '/':
                if (ctype_digit($s[++$i]) && ($d = self::strtoul($s, $i)) !== 0 && $s[$i] === '/' && ctype_digit($s[++$i])) {
                    $y = self::strtoul($s, $i);

                    if ($s[$i] === "\0") {
                        break;
                    }
                }

                return [null, false];

            case ' ':
                while ($s[$i + 1] === ' ') {
                    $i++;
                }
                // no break: "dd mmm yy" continues as "dd-mmm-yy"
            case '-':
                if (ctype_digit($s[$i + 1])) {
                    $y = $m;
                    $i++;

                    if (($m = self::strtoul($s, $i)) !== 0 && $s[$i++] === '-'
                        && ($d = self::strtoul($s, $i)) !== 0 && $s[$i] === "\0") {
                        break;
                    }

                    return [null, false];
                }

                $d = $m;

                if (strcspn($s, "\0", $i) < 5) {
                    return [null, false];
                }

                $m = self::month($s[$i + 1], $s[$i + 2], $s[$i + 3]);

                if ($m === null) {
                    return [null, false];
                }

                if ($s[$i + 4] === $s[$i]) {
                    $i += 5;
                } else {
                    $delimiter = $s[$i];

                    for ($i += 4; ctype_alpha($s[$i]); $i++);

                    if ($delimiter !== $s[$i++]) {
                        return [null, false];
                    }
                }

                while ($s[$i] === ' ') {
                    $i++;
                }

                if (ctype_digit($s[$i])) {
                    $y = self::strtoul($s, $i);

                    if ($s[$i] === "\0" || $s[$i] === ' ') {
                        break;
                    }
                }
                // no break: what is left is read as the compact form, which
                // a month number is always too small to be
            case "\0":
                if ($m < self::BASE_YEAR * 10000) {
                    return [null, false];
                }

                $y = intdiv($m, 10000);
                $d = ($m % 10000) % 100;
                $m = intdiv($m % 10000, 100);
                break;

            default:
                return [null, false];
        }

        if ($d > 31 || $m > 12) {
            return [null, false];
        }

        if ($y < 49) {
            $y += 2000;
        } elseif ($y < 999) {
            $y += 1900;
        }

        if ($y < self::BASE_YEAR || $y > self::MAX_YEAR) {
            return [null, false];
        }

        $date = new self($y, $m, $d);

        if ($s[$i] === "\0") {
            return [self::inLocalZone($date, 0, 0, 0), true];
        }

        $i++;
        $hours = self::strtoul($s, $i);

        if ($s[$i] !== ':') {
            return [$date, false];
        }

        $i++;
        $minutes = self::strtoul($s, $i);
        $seconds = 0;

        if ($s[$i] === ':') {
            $i++;
            $seconds = self::strtoul($s, $i);
        }

        if ($hours > 23 || $minutes > 59 || $seconds > 60) {
            return [$date, false];
        }

        $zone = 0;

        switch ($s[$i]) {
            case ' ':
                while ($s[$i + 1] === ' ') {
                    $i++;
                }

                if (!ctype_alpha($s[$i + 1])) {
                    // An offset, and nothing after it is read: that is how
                    // "+0100 (CET)" and a zone given only as a comment both
                    // come through.
                    $i++;
                    $west = $s[$i] === '-';

                    if ($west || $s[$i] === '+') {
                        $i++;
                    }

                    $digits = substr($s, $i, 4);
                    $offset = strspn($digits, '0123456789') === 4 && $digits[2] < '6';

                    return [new self(
                        $y,
                        $m,
                        $d,
                        $hours,
                        $minutes,
                        $seconds,
                        $west,
                        $offset ? ((int) substr($digits, 0, 2)) & 15 : 0,
                        $offset ? (int) substr($digits, 2) : 0,
                    ), true];
                }
                // no break: a name after a space is a name after a hyphen
            case '-':
                $zone = ord($s[++$i]);

                if ($zone === 0) {
                    $zone = ord('Z');
                } elseif ($s[++$i] !== "\0") {
                    $zone = self::zoneCode($zone, ord($s[$i++]), $s[$i] === "\0" ? 65 : ord($s[$i++]));

                    if ($s[$i] !== "\0") {
                        $zone = 0;
                    }
                }
        }

        foreach (self::ZONES as $name => $offset) {
            $code = strlen($name) === 1
                ? ord($name)
                : self::zoneCode(ord($name[0]), ord($name[1]), ord($name[2] ?? 'A'));

            if ($code === $zone) {
                return [new self($y, $m, $d, $hours, $minutes, $seconds, $offset < 0, abs($offset)), true];
            }
        }

        return [self::inLocalZone($date, $hours, $minutes, $seconds), true];
    }

    /**
     * A zone name of two or three letters folded into one number, by
     * arithmetic on whatever bytes are there: c-client compares that
     * number, so a name that is no zone can still fold into one.
     */
    private static function zoneCode(int $first, int $second, int $third): int
    {
        return ($first - 65) * 1024 + ($second - 65) * 32 + ($third - 65);
    }

    private static function inLocalZone(self $date, int $hours, int $minutes, int $seconds): self
    {
        $offset = intdiv((int) date('Z'), 60);

        return new self(
            $date->year,
            $date->month,
            $date->day,
            $hours,
            $minutes,
            $seconds,
            $offset < 0,
            intdiv(abs($offset), 60),
            abs($offset) % 60,
        );
    }

    /**
     * mail_date(): the date as an INTERNALDATE. A day or a month of 0 is
     * printed as the first.
     */
    public function toInternalDate(): string
    {
        return sprintf(
            '%2d-%s-%d %02d:%02d:%02d %s%02d%02d',
            $this->day === 0 ? 1 : $this->day,
            self::MONTHS[$this->month === 0 ? 0 : $this->month - 1],
            $this->year,
            $this->hours,
            $this->minutes,
            $this->seconds,
            $this->isWestOfUtc ? '-' : '+',
            $this->zoneHours,
            $this->zoneMinutes,
        );
    }

    /**
     * mail_longdate(): seconds since the epoch, 0 for a date the zone puts
     * before it. A day or a month of 0 counts as the first, and a day past
     * the end of its month runs into the next.
     */
    public function toTimestamp(): int
    {
        return max(0, (int) strtotime($this->toInternalDate()));
    }

    /**
     * mail_shortdate(): the date packed into the 16 bits a search program
     * holds it in. mail_criteria_date() takes 0 for a failed parse, so the
     * one date that packs to 0 — 1970, month 0, day 0 — is refused there.
     */
    public function packed(): int
    {
        return (($this->year - self::BASE_YEAR) << 9) + ($this->month << 5) + $this->day;
    }

    /**
     * How imap_send_sdate() writes the date into a SEARCH command.
     *
     * @throws \LogicException for a month of 0, which c-client writes by
     *                         reading before the start of its month table
     *                         and SearchProgram therefore never asks for
     */
    public function toImap(): string
    {
        if ($this->month === 0) {
            throw new \LogicException('No IMAP date for month 0');
        }

        return $this->day.'-'.self::MONTHS[$this->month - 1].'-'.$this->year;
    }

    /**
     * strtoul(): optional whitespace and sign, then digits. Where there are
     * no digits nothing is consumed — not even the whitespace — and the
     * answer is 0. A negative number wraps to a huge one, which no caller
     * here can accept, so it is answered as the largest int.
     */
    private static function strtoul(string $s, int &$i): int
    {
        $at = $i + strspn($s, " \t\n\v\f\r", $i);
        $negative = $s[$at] === '-';

        if ($s[$at] === '+' || $negative) {
            $at++;
        }

        $digits = strspn($s, '0123456789', $at);

        if ($digits === 0) {
            return 0;
        }

        $i = $at + $digits;
        $value = ltrim(substr($s, $at, $digits), '0');

        if ($negative && $value !== '') {
            return PHP_INT_MAX;
        }

        return strlen($value) > 18 ? PHP_INT_MAX : (int) $value;
    }

    /**
     * The month a three-letter abbreviation names, compared the way
     * c-client compares it: folded into one number by arithmetic on the
     * uppercased bytes, whatever they are.
     */
    private static function month(string $a, string $b, string $c): ?int
    {
        $code = (ord($a) - 65) * 1024 + (ord($b) - 65) * 32 + (ord($c) - 65);

        foreach (self::MONTHS as $index => $name) {
            $upper = strtoupper($name);

            if ($code === (ord($upper[0]) - 65) * 1024 + (ord($upper[1]) - 65) * 32 + (ord($upper[2]) - 65)) {
                return $index + 1;
            }
        }

        return null;
    }
}
