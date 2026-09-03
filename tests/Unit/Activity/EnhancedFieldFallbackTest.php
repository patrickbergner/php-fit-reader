<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\Lap;
use Emontis\FitReader\Activity\Record;
use Emontis\FitReader\Activity\Session;
use Emontis\FitReader\Message\Message;
use PHPUnit\Framework\TestCase;

/**
 * Current Garmin devices write only the `enhanced_*` variants of speed and
 * altitude, so an accessor that reads the legacy field alone comes back null on
 * most real-world files. The legacy field still wins where both are present.
 */
final class EnhancedFieldFallbackTest extends TestCase
{
    public function testRecordSpeedFallsBackToEnhancedField(): void
    {
        self::assertSame(4.88, new Record(['enhanced_speed' => 4.88])->speed);
        self::assertSame(2.5, new Record(['speed' => 2.5])->speed);
        self::assertSame(2.5, new Record(['speed' => 2.5, 'enhanced_speed' => 4.88])->speed);
        self::assertNull(new Record([])->speed);
    }

    public function testSessionSpeedFallsBackToEnhancedFields(): void
    {
        $enhanced = new Session(['enhanced_avg_speed' => 4.799, 'enhanced_max_speed' => 7.287], [], []);
        self::assertSame(4.799, $enhanced->avgSpeed);
        self::assertSame(7.287, $enhanced->maxSpeed);

        $legacy = new Session(['avg_speed' => 3.0, 'enhanced_avg_speed' => 4.799], [], []);
        self::assertSame(3.0, $legacy->avgSpeed);

        $empty = new Session([], [], []);
        self::assertNull($empty->avgSpeed);
        self::assertNull($empty->maxSpeed);
    }

    public function testLapSpeedAndAltitudeFallBackToEnhancedFields(): void
    {
        $lap = new Lap([
            'enhanced_avg_speed'    => 4.799,
            'enhanced_max_speed'    => 7.287,
            'enhanced_min_altitude' => 127.0,
            'enhanced_max_altitude' => 146.2,
        ], []);

        self::assertSame(4.799, $lap->avgSpeed);
        self::assertSame(7.287, $lap->maxSpeed);
        self::assertSame(127.0, $lap->minAltitude);
        self::assertSame(146.2, $lap->maxAltitude);
    }

    public function testLapScalarAccessors(): void
    {
        $lap = Lap::fromMessage(new Message(19, 'lap', [
            'avg_heart_rate' => 118,
            'max_heart_rate' => 130,
            'avg_cadence'    => 79,
            'avg_power'      => 353,
            'max_power'      => 441,
            'total_ascent'   => 17,
            'total_descent'  => 3,
            'total_calories' => 74,
        ]), []);

        self::assertSame(118, $lap->avgHeartRate);
        self::assertSame(130, $lap->maxHeartRate);
        self::assertSame(79, $lap->avgCadence);
        self::assertSame(353, $lap->avgPower);
        self::assertSame(441, $lap->maxPower);
        self::assertSame(17, $lap->totalAscent);
        self::assertSame(3, $lap->totalDescent);
        self::assertSame(74, $lap->totalCalories);
        self::assertNull(new Lap([], [])->avgHeartRate);
    }
}
