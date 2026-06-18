<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\ContinuousTimelineNormalizer;
use Emontis\FitReader\Activity\Record;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContinuousTimelineNormalizerTest extends TestCase
{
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
}
