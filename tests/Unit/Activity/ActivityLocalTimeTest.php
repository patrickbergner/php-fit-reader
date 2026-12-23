<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\Activity;
use Emontis\FitReader\Value\FitTimestamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityLocalTimeTest extends TestCase
{
    private const OFFSET = 7200; // +02:00

    public function testUtcOffsetAndLocalTimes(): void
    {
        $utc      = new \DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $localFit = ($utc->getTimestamp() - FitTimestamp::FIT_EPOCH_OFFSET) + self::OFFSET;

        $activity = new Activity(
            fileId:      ['time_created' => $utc],
            fileCreator: null,
            sessions:    [],
            deviceInfos: [],
            events:      [],
            summary:     ['timestamp' => $utc, 'local_timestamp' => $localFit],
        );

        self::assertSame(self::OFFSET, $activity->utcOffsetSeconds);

        // Same instant, expressed in +02:00.
        self::assertSame('2026-06-01T12:00:00+02:00', $activity->localTimeCreated?->format('c'));
        self::assertSame('2026-06-01T12:00:00+02:00', $activity->toLocalTime($utc)?->format('c'));
        self::assertNull($activity->toLocalTime(null));
    }

    public function testNoLocalTimestampLeavesTimesUntouched(): void
    {
        $utc      = new \DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $activity = new Activity(
            fileId:      ['time_created' => $utc],
            fileCreator: null,
            sessions:    [],
            deviceInfos: [],
            events:      [],
            summary:     null,
        );

        self::assertNull($activity->utcOffsetSeconds);
        // Falls back to the UTC instant unchanged.
        self::assertSame('2026-06-01T10:00:00+00:00', $activity->localTimeCreated?->format('c'));
    }

    /** @return iterable<string, array{int, ?int}> */
    public static function localClockOffsets(): iterable
    {
        yield 'India'                           => [19800, 19800];
        yield 'Newfoundland'                    => [-12600, -12600];
        yield 'Line Islands'                    => [50400, 50400];
        yield 'a second short of two hours'     => [7199, 7200];
        yield 'no quarter-hour'                 => [1234, null];
        yield 'further east than any time zone' => [54000, null];
        yield 'further west than any time zone' => [-46800, null];
        yield 'days off'                        => [-500000, null];
    }

    #[DataProvider('localClockOffsets')]
    public function testOnlyPlausibleOffsetsCountAsATimeZone(int $clockOffset, ?int $expected): void
    {
        $utc      = new \DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $activity = self::activityAt($utc, $utc->getTimestamp() - FitTimestamp::FIT_EPOCH_OFFSET + $clockOffset);

        self::assertSame($expected, $activity->utcOffsetSeconds);
        self::assertSame($expected ?? 0, $activity->localTimeCreated?->getOffset());
        self::assertEquals($utc, $activity->localTimeCreated, 'still the same instant');
    }

    public function testZeroLocalTimestampIsTreatedAsMissing(): void
    {
        $utc      = new \DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $activity = self::activityAt($utc, 0);

        self::assertNull($activity->utcOffsetSeconds);
        self::assertSame('2026-06-01T10:00:00+00:00', $activity->localTimeCreated?->format('c'));
    }

    private static function activityAt(\DateTimeImmutable $utc, int $localTimestamp): Activity
    {
        return new Activity(['time_created' => $utc], null, [], [], [], ['timestamp' => $utc, 'local_timestamp' => $localTimestamp]);
    }
}
