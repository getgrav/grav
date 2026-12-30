<?php

use Cron\CronExpression;
use Grav\Common\Scheduler\Cron;

/**
 * Class CronTest
 */
class CronTest extends \PHPUnit\Framework\TestCase
{
    public static function textProvider(): array
    {
        return [
            'day' => ['30 5 * * *', 'Every day at 05:30'],
            'weekday' => ['0 3 * * 1', 'Every week on monday at 03:00'],
            'sunday as 0' => ['0 3 * * 0', 'Every week on sunday at 03:00'],
            'sunday as 7' => ['0 3 * * 7', 'Every week on sunday at 03:00'],
            'list with sunday as 0' => ['0 3 * * 0,3', 'Every week on sunday,wednesday at 03:00'],
            'range from sunday' => ['0 3 * * 0-2', 'Every week on sunday-tuesday at 03:00'],
            'sunday as 0 and 7' => ['0 3 * * 0,7', 'Every week on sunday at 03:00'],
            'every weekday number' => ['0 3 * * 0-7', 'Every week on sunday-saturday at 03:00'],
            'range from sunday as 7' => ['0 3 * * 7-2', 'Every week on sunday-tuesday at 03:00'],
            'range from sunday as a name' => ['0 3 * * SUN-THU', 'Every week on sunday-thursday at 03:00'],
            'range to sunday as 0' => ['0 3 * * 5-0', 'Every week on friday-sunday at 03:00'],
            'weekday name' => ['0 3 * * MON', 'Every week on monday at 03:00'],
            'weekday names in lower case' => ['0 3 * * mon-fri', 'Every week on monday-friday at 03:00'],
            'month name' => ['0 3 1 JAN *', 'Every year on the 1 of january at 03:00'],
            'month names' => ['0 3 1 oct-dec *', 'Every year on the 1 of october-december at 03:00'],
        ];
    }

    /**
     * @dataProvider textProvider
     */
    public function testGetText(string $expression, string $expected): void
    {
        self::assertSame($expected, (new Cron($expression))->getText('en'));
    }

    public static function zeroStepProvider(): array
    {
        return [['*/0'], ['0-30/0'], ['1-5/0']];
    }

    /**
     * A step of 0 is not valid and must not be counted with, that would never end.
     *
     * @dataProvider zeroStepProvider
     */
    public function testZeroStepIsNotExpanded(string $minutes): void
    {
        self::assertSame([], (new Cron("{$minutes} * * * *"))->getMinutes());
    }

    public static function nameProvider(): array
    {
        return [
            ['0 3 * * MON'],
            ['0 3 * * SUN'],
            ['0 3 * * MON,wed'],
            ['0 3 * * MON-FRI'],
            ['0 3 * FEB *'],
            ['0 3 * OCT-DEC MON'],
            ['0 3 * * 7-2'],
            ['0 3 * * 5-0'],
            ['0 3 * * 0,7'],
        ];
    }

    /**
     * @dataProvider nameProvider
     */
    public function testNamesMatchTheSameDaysAsTheScheduler(string $expression): void
    {
        $cron = new Cron($expression);
        $expected = new CronExpression($expression);

        for ($day = 0; $day < 366; $day++) {
            $date = new DateTime("2026-01-01 03:00 UTC +{$day} days");
            self::assertSame($expected->isDue($date, 'UTC'), $cron->matchExact($date), $date->format('D Y-m-d'));
        }
    }
}
