<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Message\MailDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Characterizes the mail_parse_date() port against mail.c, each date
 * printed the way mail_date() prints the MESSAGECACHE it was read into.
 * The process is put in a zone no test date names, so that a date read in
 * the local zone shows.
 */
class MailDateTest extends TestCase
{
    private const LOCAL = '+0530';

    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Kolkata');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function dates(): array
    {
        $midnight = ' 3-Feb-2015 00:00:00 '.self::LOCAL;

        return [
            // The layouts of the date
            'hyphens' => ['3-Feb-2015', $midnight],
            'spaces' => ['3 Feb 2015', $midnight],
            'leading zero' => ['03 Feb 2015', $midnight],
            'leading spaces' => ['   3 Feb 2015', $midnight],
            'several spaces between' => ['3  Feb  2015', $midnight],
            'day of week' => ['Tue, 3 Feb 2015', $midnight],
            'a day of week that is not the day' => ['Wed, 3 Feb 2015', $midnight],
            'a day of week that is no day' => ['Xyz, 3 Feb 2015', $midnight],
            'lowercase month' => ['3 feb 2015', $midnight],
            'month spelled out' => ['3 February 2015', $midnight],
            'two-digit day' => ['13 Feb 2015', '13-Feb-2015 00:00:00 '.self::LOCAL],
            'a day the month does not have' => ['31 Feb 2015', '31-Feb-2015 00:00:00 '.self::LOCAL],
            'american' => ['2/3/15', $midnight],
            'american, four-digit year' => ['2/3/2015', $midnight],
            'iso' => ['2015-02-03', $midnight],
            'compact' => ['20150203', $midnight],
            'compact, day 0' => ['20150200', ' 1-Feb-2015 00:00:00 '.self::LOCAL],
            'compact, month and day 0' => ['19990000', ' 1-Jan-1999 00:00:00 '.self::LOCAL],

            // The year
            'two digits, this century' => ['3 Feb 15', $midnight],
            'two digits, the last of this century' => ['3 Feb 48', ' 3-Feb-2048 00:00:00 '.self::LOCAL],
            'two digits, last century' => ['3 Feb 70', ' 3-Feb-1970 00:00:00 '.self::LOCAL],
            'three digits' => ['3 Feb 115', $midnight],
            'the first year' => ['1 Jan 1970', ' 1-Jan-1970 00:00:00 '.self::LOCAL],
            'the last year' => ['3 Feb 2097', ' 3-Feb-2097 00:00:00 '.self::LOCAL],

            // The time
            'time and offset' => ['Tue, 03 Feb 2015 10:20:30 +0100', ' 3-Feb-2015 10:20:30 +0100'],
            'no seconds' => ['3 Feb 2015 10:20 +0100', ' 3-Feb-2015 10:20:00 +0100'],
            'single-digit hour' => ['3 Feb 2015 9:05:07 +0100', ' 3-Feb-2015 09:05:07 +0100'],
            'midnight' => ['3 Feb 2015 00:00:00 +0100', ' 3-Feb-2015 00:00:00 +0100'],
            'the last second' => ['3 Feb 2015 23:59:59 +0100', ' 3-Feb-2015 23:59:59 +0100'],
            'a leap second' => ['3 Feb 2015 23:59:60 +0100', ' 3-Feb-2015 23:59:60 +0100'],
            'hyphenated date and a time' => ['3-Feb-2015 10:20:30 +0100', ' 3-Feb-2015 10:20:30 +0100'],

            // Offsets
            'east' => ['3 Feb 2015 10:20:30 +0200', ' 3-Feb-2015 10:20:30 +0200'],
            'west' => ['3 Feb 2015 10:20:30 -0500', ' 3-Feb-2015 10:20:30 -0500'],
            'half hour east' => ['3 Feb 2015 10:20:30 +0530', ' 3-Feb-2015 10:20:30 +0530'],
            'half hour west' => ['3 Feb 2015 10:20:30 -0330', ' 3-Feb-2015 10:20:30 -0330'],
            'quarter hour' => ['3 Feb 2015 10:20:30 +0545', ' 3-Feb-2015 10:20:30 +0545'],
            'the widest offset' => ['3 Feb 2015 10:20:30 +1259', ' 3-Feb-2015 10:20:30 +1259'],
            'zero' => ['3 Feb 2015 10:20:30 +0000', ' 3-Feb-2015 10:20:30 +0000'],
            'zero, west' => ['3 Feb 2015 10:20:30 -0000', ' 3-Feb-2015 10:20:30 -0000'],
            'no sign' => ['3 Feb 2015 10:20:30 0100', ' 3-Feb-2015 10:20:30 +0100'],
            'several spaces before the offset' => ['3 Feb 2015 10:20:30   +0100', ' 3-Feb-2015 10:20:30 +0100'],
            'hours that do not fit four bits' => ['3 Feb 2015 10:20:30 +2500', ' 3-Feb-2015 10:20:30 +0900'],
            'sixteen hours' => ['3 Feb 2015 10:20:30 +1600', ' 3-Feb-2015 10:20:30 +0000'],
            'sixty minutes' => ['3 Feb 2015 10:20:30 +0160', ' 3-Feb-2015 10:20:30 +0000'],
            'sixty minutes, west' => ['3 Feb 2015 10:20:30 -0160', ' 3-Feb-2015 10:20:30 -0000'],
            'three digits of offset' => ['3 Feb 2015 10:20:30 +100', ' 3-Feb-2015 10:20:30 +0000'],
            'a colon in the offset' => ['3 Feb 2015 10:20:30 +01:00', ' 3-Feb-2015 10:20:30 +0000'],
            'a sign alone' => ['3 Feb 2015 10:20:30 -', ' 3-Feb-2015 10:20:30 -0000'],
            'a space alone' => ['3 Feb 2015 10:20:30 ', ' 3-Feb-2015 10:20:30 +0000'],

            // What follows an offset is not read
            'zone name in a comment' => ['3 Feb 2015 10:20:30 +0100 (CET)', ' 3-Feb-2015 10:20:30 +0100'],
            'comment of several words' => ['Tue, 3 Feb 2015 10:20:30 +0100 (W. Europe Standard Time)', ' 3-Feb-2015 10:20:30 +0100'],
            'comment holding an offset' => ['3 Feb 2015 10:20:30 -0800 (GMT-08:00)', ' 3-Feb-2015 10:20:30 -0800'],
            'name after the offset' => ['3 Feb 2015 10:20:30 +0100 CET', ' 3-Feb-2015 10:20:30 +0100'],
            'five digits' => ['3 Feb 2015 10:20:30 +01000', ' 3-Feb-2015 10:20:30 +0100'],
            'a comment in place of the zone' => ['3 Feb 2015 10:20:30 (CET)', ' 3-Feb-2015 10:20:30 +0000'],

            // Names
            'UT' => ['3 Feb 2015 10:20:30 UT', ' 3-Feb-2015 10:20:30 +0000'],
            'UTC' => ['3 Feb 2015 10:20:30 UTC', ' 3-Feb-2015 10:20:30 +0000'],
            'GMT' => ['3 Feb 2015 10:20:30 GMT', ' 3-Feb-2015 10:20:30 +0000'],
            'lowercase name' => ['3 Feb 2015 10:20:30 gmt', ' 3-Feb-2015 10:20:30 +0000'],
            'MET' => ['3 Feb 2015 10:20:30 MET', ' 3-Feb-2015 10:20:30 +0100'],
            'EET' => ['3 Feb 2015 10:20:30 EET', ' 3-Feb-2015 10:20:30 +0200'],
            'JST' => ['3 Feb 2015 10:20:30 JST', ' 3-Feb-2015 10:20:30 +0900'],
            'ADT' => ['3 Feb 2015 10:20:30 ADT', ' 3-Feb-2015 10:20:30 -0300'],
            'AST' => ['3 Feb 2015 10:20:30 AST', ' 3-Feb-2015 10:20:30 -0400'],
            'EDT' => ['3 Feb 2015 10:20:30 EDT', ' 3-Feb-2015 10:20:30 -0400'],
            'EST' => ['3 Feb 2015 10:20:30 EST', ' 3-Feb-2015 10:20:30 -0500'],
            'CDT' => ['3 Feb 2015 10:20:30 CDT', ' 3-Feb-2015 10:20:30 -0500'],
            'CST' => ['3 Feb 2015 10:20:30 CST', ' 3-Feb-2015 10:20:30 -0600'],
            'MDT' => ['3 Feb 2015 10:20:30 MDT', ' 3-Feb-2015 10:20:30 -0600'],
            'MST' => ['3 Feb 2015 10:20:30 MST', ' 3-Feb-2015 10:20:30 -0700'],
            'PDT' => ['3 Feb 2015 10:20:30 PDT', ' 3-Feb-2015 10:20:30 -0700'],
            'PST' => ['3 Feb 2015 10:20:30 PST', ' 3-Feb-2015 10:20:30 -0800'],
            'YDT' => ['3 Feb 2015 10:20:30 YDT', ' 3-Feb-2015 10:20:30 -0800'],
            'YST' => ['3 Feb 2015 10:20:30 YST', ' 3-Feb-2015 10:20:30 -0900'],
            'HST' => ['3 Feb 2015 10:20:30 HST', ' 3-Feb-2015 10:20:30 -1000'],
            'name after a hyphen' => ['3 Feb 2015 10:20:30-EST', ' 3-Feb-2015 10:20:30 -0500'],
            'a hyphen alone' => ['3 Feb 2015 10:20:30-', ' 3-Feb-2015 10:20:30 +0000'],
            'several spaces before the name' => ['3 Feb 2015 10:20:30   EST', ' 3-Feb-2015 10:20:30 -0500'],
            'three bytes that fold into a letter' => ['3 Feb 2015 10:20:30 ACB', ' 3-Feb-2015 10:20:30 +0100'],

            // Military letters
            'Z' => ['3 Feb 2015 10:20:30 Z', ' 3-Feb-2015 10:20:30 +0000'],
            'A' => ['3 Feb 2015 10:20:30 A', ' 3-Feb-2015 10:20:30 +0100'],
            'I' => ['3 Feb 2015 10:20:30 I', ' 3-Feb-2015 10:20:30 +0900'],
            'K' => ['3 Feb 2015 10:20:30 K', ' 3-Feb-2015 10:20:30 +1000'],
            'M' => ['3 Feb 2015 10:20:30 M', ' 3-Feb-2015 10:20:30 +1200'],
            'N' => ['3 Feb 2015 10:20:30 N', ' 3-Feb-2015 10:20:30 -0100'],
            'Y' => ['3 Feb 2015 10:20:30 Y', ' 3-Feb-2015 10:20:30 -1200'],

            // Read in the zone of the process
            'no zone' => ['3 Feb 2015 10:20:30', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'no zone, no seconds' => ['3 Feb 2015 10:20', ' 3-Feb-2015 10:20:00 '.self::LOCAL],
            'J, the letter no zone has' => ['3 Feb 2015 10:20:30 J', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'a name not in the table' => ['3 Feb 2015 10:20:30 CET', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'summer time not built in' => ['3 Feb 2015 10:20:30 BST', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'two letters that are no zone' => ['3 Feb 2015 10:20:30 ZZ', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'a name of four letters' => ['3 Feb 2015 10:20:30 CEST', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'a name and a comment' => ['3 Feb 2015 10:20:30 EST (Eastern)', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'a name and an offset' => ['3 Feb 2015 10:20:30 GMT+1', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'an offset with no space before it' => ['3 Feb 2015 10:20:30-0500', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
            'a letter with no space before it' => ['3 Feb 2015 10:20:30Z', ' 3-Feb-2015 10:20:30 '.self::LOCAL],
        ];
    }

    #[DataProvider('dates')]
    public function test_a_date_is_read_as_mail_parse_date_reads_it(string $written, string $expected): void
    {
        $this->assertSame($expected, MailDate::parse($written)?->toInternalDate());
        $this->assertSame($expected, MailDate::writtenBy($written)?->toInternalDate());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadable(): array
    {
        return [
            'nothing' => [''],
            'a word' => ['now'],
            'another word' => ['tomorrow'],
            'a number' => ['3'],
            'a time' => ['10:20:30'],
            'day of week with no space' => ['Tue,3 Feb 2015'],
            'day of week spelled out' => ['Tuesday, 3 Feb 2015'],
            'day of week alone' => ['Tue, '],
            'day 0' => ['0 Feb 2015'],
            'day 32' => ['32 Feb 2015'],
            'month 13' => ['13/3/2015'],
            'no such month' => ['3 Foo 2015'],
            'month cut short' => ['3 Fe'],
            'no year' => ['3 Feb'],
            'before the first year' => ['31 Dec 1969'],
            'two digits, before the first year' => ['3 Feb 49'],
            'after the last year' => ['1 Jan 2098'],
            'iso with a time' => ['2015-02-03 10:20:30'],
            'iso with a T' => ['2015-02-03T10:20:30Z'],
            'american with a time' => ['2/3/15 10:20:30'],
            'compact, before the first year' => ['19691231'],
            'as long as MAILTMPLEN' => ['3 Feb 2015'.str_repeat(' ', 1014)],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_a_date_it_cannot_read_leaves_nothing(string $written): void
    {
        $this->assertNull(MailDate::parse($written));
        $this->assertNull(MailDate::writtenBy($written));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedTimes(): array
    {
        return [
            'hour 24' => ['3 Feb 2015 24:00:00 +0100'],
            'minute 60' => ['3 Feb 2015 10:60:00 +0100'],
            'second 61' => ['3 Feb 2015 10:20:61 +0100'],
            'dots' => ['3 Feb 2015 10.20.30 +0100'],
            'hour alone' => ['3 Feb 2015 10'],
            'a word' => ['3 Feb 2015 noon'],
            'a zone and no time' => ['3 Feb 2015 +0100'],
            'a negative hour' => ['3 Feb 2015 -1:00:00'],
        ];
    }

    /**
     * mail_parse_date() writes the date before it reads the time, and
     * leaves the time and the zone as it cleared them.
     */
    #[DataProvider('malformedTimes')]
    public function test_a_malformed_time_is_refused_and_leaves_the_date(string $written): void
    {
        $this->assertNull(MailDate::parse($written));
        $this->assertSame(' 3-Feb-2015 00:00:00 +0000', MailDate::writtenBy($written)?->toInternalDate());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function localZones(): array
    {
        return [
            'utc' => ['UTC', '+0000'],
            'east' => ['Asia/Tokyo', '+0900'],
            'west' => ['Etc/GMT+3', '-0300'],
            'three quarters of an hour' => ['Asia/Kathmandu', '+0545'],
            'half an hour west' => ['Pacific/Marquesas', '-0930'],
        ];
    }

    #[DataProvider('localZones')]
    public function test_a_date_without_a_zone_is_in_the_zone_of_the_process(string $zone, string $offset): void
    {
        date_default_timezone_set($zone);

        $this->assertSame(' 3-Feb-2015 10:20:30 '.$offset, MailDate::parse('3 Feb 2015 10:20:30')?->toInternalDate());
        $this->assertSame(' 3-Feb-2015 00:00:00 '.$offset, MailDate::parse('3 Feb 2015')?->toInternalDate());
    }

    public function test_the_fields_are_the_ones_read(): void
    {
        $date = MailDate::parse('Tue, 3 Feb 2015 10:20:30 -0330');

        $this->assertNotNull($date);
        $this->assertSame([2015, 2, 3, 10, 20, 30], [$date->year, $date->month, $date->day, $date->hours, $date->minutes, $date->seconds]);
        $this->assertTrue($date->isWestOfUtc);
        $this->assertSame([3, 30], [$date->zoneHours, $date->zoneMinutes]);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function timestamps(): array
    {
        return [
            'an offset to the east' => ['Tue, 3 Feb 2015 10:20:30 +0100', 1422955230],
            'an offset to the west' => ['3 Feb 2015 10:20:30 EST', 1422976830],
            'a leap day' => ['29 Feb 2016 12:00:00 +0000', 1456747200],
            'a day past the end of its month' => ['31 Feb 2015 00:00:00 +0000', 1425340800],
            'still 1969 in UTC' => ['1 Jan 1970 00:30:00 +0100', 0],
        ];
    }

    #[DataProvider('timestamps')]
    public function test_the_timestamp_is_the_one_mail_longdate_works_out(string $written, int $expected): void
    {
        $this->assertSame($expected, MailDate::parse($written)?->toTimestamp());
    }
}
