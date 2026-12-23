<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\ContinuousTimelineNormalizer;
use Emontis\FitReader\Activity\Record;
use Emontis\FitReader\Value\GeoPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContinuousTimelineNormalizerTest extends TestCase
{
    /** Meters per degree of latitude on the sphere the GPS derivers use. */
    private const METERS_PER_DEGREE = 6_371_008.8 * M_PI / 180;

    /**
     * Three consecutive 1-second records; the middle one carries the value
     * under test for the `zeroIsInvalid` field `power`.
     *
     * @return Record[]
     */
    private static function recordsWithMiddlePower(float $middle): array
    {
        return [
            new Record(['timestamp' => new \DateTimeImmutable('@1000'), 'power' => 100.0]),
            new Record(['timestamp' => new \DateTimeImmutable('@1001'), 'power' => $middle]),
            new Record(['timestamp' => new \DateTimeImmutable('@1002'), 'power' => 200.0]),
        ];
    }

    /** @return Record[] */
    private static function normalizeMiddlePower(float $middle): array
    {
        return new ContinuousTimelineNormalizer(zeroIsInvalid: ['power'])
            ->normalize(self::recordsWithMiddlePower($middle));
    }

    /** @return iterable<string, array{float}> */
    public static function nearZeroValues(): iterable
    {
        yield 'exact zero'         => [0.0];
        yield 'small positive'     => [0.03];
        yield 'small negative'     => [-0.04];
        yield 'upper boundary'     => [0.05];
        yield 'lower boundary'     => [-0.05];
    }

    /**
     * A `zeroIsInvalid` field whose magnitude is at or below 0.05 counts as
     * "no signal": the reading is dropped and the previous valid value carried.
     */
    #[DataProvider('nearZeroValues')]
    public function testNearZeroIsTreatedAsMissingAndForwardFilled(float $middle): void
    {
        $out = self::normalizeMiddlePower($middle);

        self::assertCount(3, $out);
        self::assertSame(100.0, $out[1]->field('power'), 'near-zero reading should be dropped and 100.0 carried forward');
    }

    /** @return iterable<string, array{float}> */
    public static function outsideThresholdValues(): iterable
    {
        yield 'just above positive' => [0.06];
        yield 'just below negative' => [-0.06];
        yield 'clearly non-zero'    => [42.0];
    }

    /** A value further from zero than 0.05 is a real measurement and kept as-is. */
    #[DataProvider('outsideThresholdValues')]
    public function testValuesOutsideThresholdAreKept(float $middle): void
    {
        $out = self::normalizeMiddlePower($middle);

        self::assertCount(3, $out);
        self::assertSame($middle, $out[1]->field('power'));
    }

    /** The near-zero rule only applies to fields listed in `zeroIsInvalid`. */
    public function testNearZeroIsKeptForFieldsNotMarkedZeroInvalid(): void
    {
        // Default zeroIsInvalid is ['heart_rate'] — `power` is not covered here.
        $out = new ContinuousTimelineNormalizer()
            ->normalize(self::recordsWithMiddlePower(0.03));

        self::assertSame(0.03, $out[1]->field('power'));
    }

    // --- Pause handling ------------------------------------------------------

    /**
     * $count consecutive 1 Hz records from epoch $startSec, each with a
     * monotonically increasing `distance` so collapsed vs filled rows are
     * trivially distinguishable.
     *
     * @return list<Record>
     */
    private static function oneHzRun(int $startSec, int $count, float $startDistance = 0.0): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = new Record([
                'timestamp' => new \DateTimeImmutable('@' . ($startSec + $i)),
                'distance'  => $startDistance + $i,
            ]);
        }
        return $out;
    }

    /** A gap longer than maxGapSeconds collapses to a single jump, not filled rows. */
    public function testLongGapIsCollapsedNotFilled(): void
    {
        // 10 s of records, a 300 s gap (> 30 s default), then 10 s more.
        $raw = array_merge(self::oneHzRun(1000, 10), self::oneHzRun(1310, 10, 100.0));
        $out = new ContinuousTimelineNormalizer()->normalize($raw);

        // 20 rows, not 320 — the pause is one jump, not 300 frozen rows.
        self::assertCount(20, $out);
        // The row after the last pre-pause row is the first post-pause row.
        self::assertSame(9.0, $out[9]->field('distance'));
        self::assertSame(100.0, $out[10]->field('distance'));
    }

    /** A gap at or below maxGapSeconds is still bridged and forward-filled. */
    public function testShortGapIsStillForwardFilled(): void
    {
        // 5 s of records, a 20 s gap (<= 30 s), 5 s more = a continuous 30 s span.
        $raw = array_merge(self::oneHzRun(1000, 5), self::oneHzRun(1025, 5, 50.0));
        $out = new ContinuousTimelineNormalizer()->normalize($raw);

        self::assertCount(30, $out);
        // A synthesized gap row carries the forward-filled last pre-gap distance.
        self::assertSame(4.0, $out[10]->field('distance'));
    }

    /**
     * An explicit pause span collapses even a short pause the gap heuristic
     * would miss, dropping records the device kept writing inside it.
     */
    public function testExplicitPausedSpanDropsInteriorRecordsAndCollapses(): void
    {
        // Continuous 1 Hz for 60 s, but the file flags 1010..1040 as paused.
        $raw   = self::oneHzRun(1000, 60);
        $spans = [[1010, 1040]];
        $out   = new ContinuousTimelineNormalizer()->normalize($raw, $spans);

        // Kept: 1000..1010 (11) + 1040..1059 (20) = 31; the 29 interior dropped.
        self::assertCount(31, $out);
        self::assertSame(10.0, $out[10]->field('distance')); // last pre-pause (ts 1010)
        self::assertSame(40.0, $out[11]->field('distance')); // first post-pause (ts 1040)
    }

    /** active_seconds stays contiguous across a collapse; elapsed_seconds jumps. */
    public function testCountersTrackActiveVsElapsedAcrossACollapsedPause(): void
    {
        $raw = array_merge(self::oneHzRun(1000, 10), self::oneHzRun(1310, 10, 100.0));
        $out = new ContinuousTimelineNormalizer()->normalize($raw);

        self::assertSame(0, $out[0]->field('active_seconds'));
        self::assertSame(0, $out[0]->field('elapsed_seconds'));
        self::assertSame(9, $out[9]->field('active_seconds'));
        self::assertSame(9, $out[9]->field('elapsed_seconds'));
        // Across the collapsed pause: active advances by one step, elapsed by the
        // real wall-clock gap (1310 - 1000 = 310).
        self::assertSame(10, $out[10]->field('active_seconds'));
        self::assertSame(310, $out[10]->field('elapsed_seconds'));
    }

    /** maxGapSeconds: INF disables collapsing and restores the continuous fill. */
    public function testInfiniteMaxGapRestoresContinuousFill(): void
    {
        $raw = array_merge(self::oneHzRun(1000, 10), self::oneHzRun(1310, 10, 100.0));
        $out = new ContinuousTimelineNormalizer(maxGapSeconds: INF)->normalize($raw);

        // 1000..1319 inclusive = 320 rows, every second filled.
        self::assertCount(320, $out);
    }

    /** Either counter can be suppressed by naming it in $exclude. */
    public function testCountersCanBeExcluded(): void
    {
        $out = new ContinuousTimelineNormalizer(exclude: ['active_seconds', 'elapsed_seconds'])
            ->normalize(self::oneHzRun(1000, 3));

        self::assertArrayNotHasKey('active_seconds', $out[0]->all());
        self::assertArrayNotHasKey('elapsed_seconds', $out[0]->all());
    }

    /** A non-positive maxGapSeconds is a programmer error. */
    public function testNonPositiveMaxGapSecondsThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ContinuousTimelineNormalizer(maxGapSeconds: 0.0);
    }

    /**
     * With a record every 10 s, a pause of 2 s costs 2 s of active time — not
     * the whole gap between the two records around it.
     */
    public function testShortPauseBetweenSparseRecordsOnlyTakesItsOwnTime(): void
    {
        $raw = array_map(
            static fn (int $t): Record => new Record(['timestamp' => new \DateTimeImmutable('@' . $t), 'distance' => (float) $t]),
            range(1000, 1100, 10),
        );
        $out = new ContinuousTimelineNormalizer()->normalize($raw, [[1041, 1043]]);

        $seconds = self::seconds($out);
        self::assertSame([...range(1000, 1040), ...range(1043, 1100)], $seconds, 'one row per second the timer ran');
        self::assertSame(range(0, 98), array_map(static fn (Record $r): mixed => $r->field('active_seconds'), $out));
        self::assertSame(100, $out[98]->field('elapsed_seconds'));
    }

    /** Stop, start and stop again within one second: a record on that second stays, a missing one isn't made up. */
    public function testPausesThatTouchCollapseWithoutLosingTheRecordBetweenThem(): void
    {
        $spans = [[1010, 1020], [1020, 1030]];

        $out = new ContinuousTimelineNormalizer()->normalize([...self::oneHzRun(1000, 11), ...self::oneHzRun(1030, 5)], $spans);
        self::assertSame([...range(1000, 1010), ...range(1030, 1034)], self::seconds($out));

        $out = new ContinuousTimelineNormalizer()->normalize([...self::oneHzRun(1000, 11), ...self::oneHzRun(1020, 1), ...self::oneHzRun(1030, 5)], $spans);
        self::assertSame([...range(1000, 1010), 1020, ...range(1030, 1034)], self::seconds($out));
    }

    // --- Steps longer than a second -------------------------------------------

    /** Every row holds what was true at its own timestamp, and the counters agree with it. */
    public function testRowsOfALongerStepAreSnapshotsAtTheirTimestamp(): void
    {
        // Starts on an odd second and ends within a step.
        $out = new ContinuousTimelineNormalizer(stepSeconds: 10)->normalize(self::oneHzRun(1009, 56));

        self::assertSame([1009, 1019, 1029, 1039, 1049, 1059, 1064], self::seconds($out));
        self::assertSame([0.0, 10.0, 20.0, 30.0, 40.0, 50.0, 55.0], array_map(static fn (Record $r): ?float => $r->distance, $out));
        foreach (['active_seconds', 'elapsed_seconds'] as $counter) {
            self::assertSame([0, 10, 20, 30, 40, 50, 55], array_map(static fn (Record $r): mixed => $r->field($counter), $out));
        }
    }

    public function testStepsStartOverAfterAPause(): void
    {
        $raw = [...self::oneHzRun(1000, 25), ...self::oneHzRun(1103, 15, 100.0)];
        $out = new ContinuousTimelineNormalizer(stepSeconds: 10)->normalize($raw);

        self::assertSame([1000, 1010, 1020, 1024, 1103, 1113, 1117], self::seconds($out));
        self::assertSame([0, 10, 20, 24, 25, 35, 39], array_map(static fn (Record $r): mixed => $r->field('active_seconds'), $out));
        self::assertSame([0, 10, 20, 24, 103, 113, 117], array_map(static fn (Record $r): mixed => $r->field('elapsed_seconds'), $out));
    }

    /** What counts is the time without a record, not the distance between two steps. */
    public function testGapBelowTheThresholdIsBridgedAtAnyStep(): void
    {
        // 22 s without a record, within the default 30 s.
        $raw = [...self::oneHzRun(1000, 20), ...self::oneHzRun(1041, 60, 41.0)];
        $out = new ContinuousTimelineNormalizer(stepSeconds: 20)->normalize($raw);

        self::assertSame([1000, 1020, 1040, 1060, 1080, 1100], self::seconds($out));
        self::assertSame([0.0, 19.0, 19.0, 60.0, 80.0, 100.0], array_map(static fn (Record $r): ?float => $r->distance, $out));
    }

    // --- GPS-derived speed and pace --------------------------------------------

    /** @return iterable<string, array{int, int, list<string>}> */
    public static function recordingIntervals(): iterable
    {
        foreach ([1, 2, 3, 5, 10] as $interval) {
            foreach ([1, 7] as $step) {
                yield "a fix every {$interval} s, step {$step} s" => [$interval, $step, []];
            }
            // The position is then rebuilt from the coordinates on every row.
            yield "a fix every {$interval} s, position excluded" => [$interval, 1, ['position']];
        }
    }

    /**
     * Constant 5 m/s is 18 km/h on every row, however rarely the device records
     * a position: the filled rows in between are neither standstill nor jump.
     *
     * @param list<string> $exclude
     */
    #[DataProvider('recordingIntervals')]
    public function testGpsSpeedDoesNotDependOnTheRecordingInterval(int $interval, int $step, array $exclude): void
    {
        $out = new ContinuousTimelineNormalizer(stepSeconds: $step, exclude: $exclude, derive: [
            'raw'    => ContinuousTimelineNormalizer::kilometersPerHourFromGps(),
            'smooth' => ContinuousTimelineNormalizer::kilometersPerHourFromGps(30),
            'pace'   => ContinuousTimelineNormalizer::minutesPerKilometerFromGps(10),
        ])->normalize(self::northbound(1000, 1300, $interval, 5.0));

        self::assertSame([18.0], self::distinct($out, 'raw'));
        self::assertSame([18.0], self::distinct($out, 'smooth'));
        self::assertSame([3.33], self::distinct($out, 'pace'));
    }

    /** Rows before the first fix are filled with it, which must not move it back in time. */
    public function testLateFirstFixDoesNotSlowDownTheFirstSpeed(): void
    {
        $out = new ContinuousTimelineNormalizer(derive: ['v' => ContinuousTimelineNormalizer::metersPerSecondFromGps()])
            ->normalize([...self::oneHzRun(980, 20), ...self::northbound(1000, 1010, 1, 5.0)]);

        self::assertCount(31, $out);
        self::assertSame([5.0], self::distinct($out, 'v'));
    }

    /** At one fix per second, a window of n seconds averages n values. */
    public function testSmoothingWindowIsExactlyAsLongAsRequested(): void
    {
        $raw = [];
        $lat = 50.0;
        foreach ([0, 0, 0, 12, 0, 0, 0] as $i => $meters) {
            $lat += $meters / self::METERS_PER_DEGREE;
            $raw[] = new Record(['timestamp' => new \DateTimeImmutable('@' . (1000 + $i)), 'position' => new GeoPoint($lat, 8.0)]);
        }
        $smoothed = static fn (int $window): array => array_map(
            static fn (Record $r): mixed => $r->field('v'),
            new ContinuousTimelineNormalizer(derive: ['v' => ContinuousTimelineNormalizer::metersPerSecondFromGps($window)])->normalize($raw),
        );

        self::assertSame([0.0, 0.0, 0.0, 12.0, 0.0, 0.0, 0.0], $smoothed(1));
        self::assertSame([0.0, 0.0, 0.0, 6.0, 6.0, 0.0, 0.0], $smoothed(2));
        self::assertSame([0.0, 0.0, 0.0, 4.0, 4.0, 4.0, 0.0], $smoothed(3));
    }

    /** A normalizer may be used again, for the same records or for earlier ones. */
    public function testReusedDeriverStartsOverWhenTimeGoesBack(): void
    {
        $normalizer = new ContinuousTimelineNormalizer(derive: ['v' => ContinuousTimelineNormalizer::metersPerSecondFromGps(10)]);

        self::assertSame([5.0], self::distinct($normalizer->normalize(self::northbound(1000, 1060, 1, 5.0)), 'v'));
        self::assertSame([3.0], self::distinct($normalizer->normalize(self::northbound(1000, 1060, 1, 3.0)), 'v'));
    }

    /** @return iterable<string, array{array{include?: list<string>, exclude?: list<string>, noFill?: list<string>}}> */
    public static function outputsWithoutPosition(): iterable
    {
        yield 'include something else' => [['include' => ['heart_rate']]];
        yield 'exclude all of it'      => [['exclude' => ['position', 'position_lat', 'position_long']]];
        yield 'do not fill it'         => [['noFill' => ['position']]];
    }

    /**
     * include, exclude and noFill shape the output; GPS derivers work all the same.
     *
     * @param array{include?: list<string>, exclude?: list<string>, noFill?: list<string>} $config
     */
    #[DataProvider('outputsWithoutPosition')]
    public function testGpsDeriversWorkWithoutPositionInTheOutput(array $config): void
    {
        $out = new ContinuousTimelineNormalizer(...$config, derive: ['v' => ContinuousTimelineNormalizer::metersPerSecondFromGps()])
            ->normalize(self::northbound(1000, 1012, 3, 5.0));

        self::assertNull($out[1]->position, 'no fix in this second');
        self::assertSame([5.0], self::distinct($out, 'v'));
    }

    public function testNoFillPositionLeavesRowsWithoutAFixEmpty(): void
    {
        $out = new ContinuousTimelineNormalizer(noFill: ['position'])->normalize(self::northbound(1000, 1010, 5, 5.0));

        $located = array_keys(array_filter($out, static fn (Record $r): bool => $r->position !== null));
        self::assertSame([0, 5, 10], $located);
        // The coordinates are the same measurement as the position.
        self::assertSame([0, 5, 10], array_keys(array_filter($out, static fn (Record $r): bool => $r->field('position_lat') !== null)));
        self::assertSame([0, 5, 10], array_keys(array_filter($out, static fn (Record $r): bool => $r->field('position_long') !== null)));
    }

    /**
     * A steady track due north with a fix every $interval seconds, as the
     * decoder delivers it: both coordinates and the combined position.
     *
     * @return list<Record>
     */
    private static function northbound(int $from, int $to, int $interval, float $metersPerSecond): array
    {
        $out = [];
        for ($t = $from; $t <= $to; $t += $interval) {
            $lat   = 50.0 + ($t - $from) * $metersPerSecond / self::METERS_PER_DEGREE;
            $out[] = new Record([
                'timestamp'     => new \DateTimeImmutable('@' . $t),
                'heart_rate'    => 120,
                'position_lat'  => $lat,
                'position_long' => 8.0,
                'position'      => new GeoPoint($lat, 8.0),
            ]);
        }
        return $out;
    }

    /**
     * @param list<Record> $records
     * @return list<int>
     */
    private static function seconds(array $records): array
    {
        return array_map(static fn (Record $r): int => $r->timestamp?->getTimestamp() ?? 0, $records);
    }

    /**
     * @param list<Record> $records
     * @return list<mixed> the different values a field takes
     */
    private static function distinct(array $records, string $field): array
    {
        return array_values(array_unique(array_map(static fn (Record $r): mixed => $r->field($field), $records), SORT_REGULAR));
    }
}
