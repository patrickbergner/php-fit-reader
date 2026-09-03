<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\Session;
use PHPUnit\Framework\TestCase;

/**
 * Session-level running dynamics, the athlete's own post-activity rating and
 * the metrics the device computed for itself. Thin reads over already-scaled
 * profile fields, so the fixtures use post-decode values.
 */
final class SessionSummaryFieldsTest extends TestCase
{
    public function testRunningDynamicsAccessors(): void
    {
        $s = new Session([
            'avg_vertical_oscillation' => 88.5,
            'avg_vertical_ratio'       => 9.3,
            'avg_step_length'          => 938.4,
            'avg_stance_time'          => 304.3,
            'avg_stance_time_percent'  => 39.41,
            'avg_stance_time_balance'  => 49.74,
        ], [], []);

        self::assertSame(88.5, $s->avgVerticalOscillation);
        self::assertSame(9.3, $s->avgVerticalRatio);
        self::assertSame(938.4, $s->avgStepLength);
        self::assertSame(304.3, $s->avgStanceTime);
        self::assertSame(39.41, $s->avgStanceTimePercent);
        self::assertSame(49.74, $s->avgStanceTimeBalance);
    }

    public function testRespirationPrefersEnhancedFields(): void
    {
        $enhanced = new Session([
            'enhanced_avg_respiration_rate' => 35.71,
            'enhanced_max_respiration_rate' => 42.84,
            'enhanced_min_respiration_rate' => 25.87,
        ], [], []);

        self::assertSame(35.71, $enhanced->avgRespirationRate);
        self::assertSame(42.84, $enhanced->maxRespirationRate);
        self::assertSame(25.87, $enhanced->minRespirationRate);

        $legacy = new Session(['avg_respiration_rate' => 20.0], [], []);
        self::assertSame(20.0, $legacy->avgRespirationRate);
        self::assertNull($legacy->maxRespirationRate);
    }

    public function testSelfAssessmentIsReturnedUnscaled(): void
    {
        // Garmin writes RPE as the 1-10 scale times ten, and "feel" as 0-100 in
        // steps of 25. Both are handed on raw – the file carries no hint of the
        // factor, so scaling them here would be guesswork.
        $s = new Session(['workout_rpe' => 80, 'workout_feel' => 75], [], []);
        self::assertSame(80, $s->workoutRpe);
        self::assertSame(75, $s->workoutFeel);

        $none = new Session([], [], []);
        self::assertNull($none->workoutRpe);
        self::assertNull($none->workoutFeel);
    }

    public function testDeviceTrainingMetrics(): void
    {
        $s = new Session([
            'total_training_effect'           => 4.4,
            'total_anaerobic_training_effect' => 1.2,
            'normalized_power'                => 301,
            'total_work'                      => 522601,
            'training_load_peak'              => 8.57,
            'sport_profile_name'              => 'Radfahren',
        ], [], []);

        self::assertSame(4.4, $s->totalTrainingEffect);
        self::assertSame(1.2, $s->totalAnaerobicTrainingEffect);
        self::assertSame(301, $s->normalizedPower);
        self::assertSame(522601, $s->totalWork);
        self::assertSame(8.57, $s->trainingLoadPeak);
        self::assertSame('Radfahren', $s->sportProfileName);
    }
}
