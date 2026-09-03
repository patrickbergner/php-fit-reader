<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

use Emontis\FitReader\Message\Message;

final class Session
{
    /**
     * Lazily-computed; not readonly so it can be cached on first access.
     *
     * @var list<Record>|null
     */
    private ?array $normalizedCache = null;

    /**
     * @param array<string|int, mixed> $summary
     * @param list<Lap>             $laps
     * @param list<Record>          $records     flattened across all laps for convenience
     * @param list<array{int, int}> $pausedSpans half-open [startSec, endSec] paused ranges from
     *                                            timer events, passed through to the normalizer
     * @param array<string|int, mixed>|null $timeInZone raw time_in_zone fields for this session:
     *                                            the zone boundaries and the max/threshold heart
     *                                            rate, resting heart rate and FTP they were
     *                                            computed from
     */
    public function __construct(
        public readonly array $summary,
        public readonly array $laps,
        public readonly array $records,
        public readonly array $pausedSpans = [],
        public readonly ?array $timeInZone = null,
    ) {
    }

    /**
     * @param list<Lap>             $laps
     * @param list<Record>          $allRecords
     * @param list<array{int, int}> $pausedSpans
     * @param array<string|int, mixed>|null $timeInZone
     */
    public static function build(Message $m, array $laps, array $allRecords, array $pausedSpans = [], ?array $timeInZone = null): self
    {
        return new self($m->fields, $laps, $allRecords, $pausedSpans, $timeInZone);
    }

    public ?string $sport {
        get {
            $v = $this->summary['sport'] ?? null;
            return is_string($v) ? $v : null;
        }
    }

    public ?string $subSport {
        get {
            $v = $this->summary['sub_sport'] ?? null;
            return is_string($v) ? $v : null;
        }
    }

    public ?\DateTimeImmutable $startTime {
        get {
            $v = $this->summary['start_time'] ?? null;
            return $v instanceof \DateTimeImmutable ? $v : null;
        }
    }

    public ?float $totalDistance {
        get => self::asFloat($this->summary['total_distance'] ?? null);
    }

    public ?float $totalTimerTime {
        get => self::asFloat($this->summary['total_timer_time'] ?? null);
    }

    public ?float $totalElapsedTime {
        get => self::asFloat($this->summary['total_elapsed_time'] ?? null);
    }

    /** Summary value when present, else a one-pass scan of the records (not memoized). */
    public ?int $avgHeartRate {
        get {
            $v = $this->summary['avg_heart_rate'] ?? null;
            if (is_int($v) && $v > 0) {
                return $v;
            }
            return $this->aggregateRaw('heart_rate', 'avg', zeroIsInvalid: true);
        }
    }

    /** Summary value when present, else a one-pass scan of the records (not memoized). */
    public ?int $maxHeartRate {
        get {
            $v = $this->summary['max_heart_rate'] ?? null;
            if (is_int($v) && $v > 0) {
                return $v;
            }
            return $this->aggregateRaw('heart_rate', 'max', zeroIsInvalid: true);
        }
    }

    /** Summary value when present, else a one-pass scan of the records (not memoized). */
    public ?int $avgCadence {
        get {
            $v = $this->summary['avg_cadence'] ?? null;
            if (is_int($v)) {
                return $v;
            }
            return $this->aggregateRaw('cadence', 'avg', zeroIsInvalid: false);
        }
    }

    /** Summary value when present, else a one-pass scan of the records (not memoized). */
    public ?int $maxCadence {
        get {
            $v = $this->summary['max_cadence'] ?? null;
            if (is_int($v)) {
                return $v;
            }
            return $this->aggregateRaw('cadence', 'max', zeroIsInvalid: false);
        }
    }

    /** Summary value when present, else a one-pass scan of the records (not memoized). */
    public ?int $avgPower {
        get {
            $v = $this->summary['avg_power'] ?? null;
            if (is_int($v)) {
                return $v;
            }
            return $this->aggregateRaw('power', 'avg', zeroIsInvalid: false);
        }
    }

    /** Summary value when present, else a one-pass scan of the records (not memoized). */
    public ?int $maxPower {
        get {
            $v = $this->summary['max_power'] ?? null;
            if (is_int($v)) {
                return $v;
            }
            return $this->aggregateRaw('power', 'max', zeroIsInvalid: false);
        }
    }

    public ?int $totalCalories {
        get {
            $v = $this->summary['total_calories'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    public ?int $totalAscent {
        get {
            $v = $this->summary['total_ascent'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    public ?int $totalDescent {
        get {
            $v = $this->summary['total_descent'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    /**
     * Average speed in metres per second. Falls back to `enhanced_avg_speed`,
     * which is the only one current Garmin devices write.
     */
    public ?float $avgSpeed {
        get => self::asFloat($this->summary['avg_speed'] ?? null)
            ?? self::asFloat($this->summary['enhanced_avg_speed'] ?? null);
    }

    /** Maximum speed in metres per second, with the same enhanced fallback. */
    public ?float $maxSpeed {
        get => self::asFloat($this->summary['max_speed'] ?? null)
            ?? self::asFloat($this->summary['enhanced_max_speed'] ?? null);
    }

    /** Average vertical oscillation in millimetres. */
    public ?float $avgVerticalOscillation {
        get => self::asFloat($this->summary['avg_vertical_oscillation'] ?? null);
    }

    /** Average ground-contact (stance) time in milliseconds. */
    public ?float $avgStanceTime {
        get => self::asFloat($this->summary['avg_stance_time'] ?? null);
    }

    /** Average stance time as a percent of the stride. */
    public ?float $avgStanceTimePercent {
        get => self::asFloat($this->summary['avg_stance_time_percent'] ?? null);
    }

    /** Average step length in millimetres. */
    public ?float $avgStepLength {
        get => self::asFloat($this->summary['avg_step_length'] ?? null);
    }

    /** Average vertical ratio (oscillation ÷ step length), in percent. */
    public ?float $avgVerticalRatio {
        get => self::asFloat($this->summary['avg_vertical_ratio'] ?? null);
    }

    /**
     * Average left/right ground-contact-time balance, as the percentage spent
     * on the left foot (so 50.0 is even). Written by a Running Dynamics Pod or
     * a compatible chest strap.
     */
    public ?float $avgStanceTimeBalance {
        get => self::asFloat($this->summary['avg_stance_time_balance'] ?? null);
    }

    /** Average respiration rate in breaths per minute. */
    public ?float $avgRespirationRate {
        get => self::asFloat($this->summary['enhanced_avg_respiration_rate'] ?? null)
            ?? self::asFloat($this->summary['avg_respiration_rate'] ?? null);
    }

    /** Maximum respiration rate in breaths per minute. */
    public ?float $maxRespirationRate {
        get => self::asFloat($this->summary['enhanced_max_respiration_rate'] ?? null)
            ?? self::asFloat($this->summary['max_respiration_rate'] ?? null);
    }

    /** Minimum respiration rate in breaths per minute. */
    public ?float $minRespirationRate {
        get => self::asFloat($this->summary['enhanced_min_respiration_rate'] ?? null)
            ?? self::asFloat($this->summary['min_respiration_rate'] ?? null);
    }

    // --- Self-assessment ------------------------------------------------------

    /**
     * Perceived exertion as the athlete rated it afterwards, 0-100 – i.e. the
     * familiar 1-10 RPE scale times ten. Unscaled on purpose: this is the raw
     * field, and the file itself carries no hint that it means tenths.
     */
    public ?int $workoutRpe {
        get {
            $v = $this->summary['workout_rpe'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    /**
     * How the athlete felt afterwards, 0-100 in steps of 25: 0 = very weak,
     * 50 = normal, 100 = very strong.
     */
    public ?int $workoutFeel {
        get {
            $v = $this->summary['workout_feel'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    // --- The device's own training metrics ------------------------------------

    /** Aerobic training effect, 0.0-5.0. */
    public ?float $totalTrainingEffect {
        get => self::asFloat($this->summary['total_training_effect'] ?? null);
    }

    /** Anaerobic training effect, 0.0-5.0. */
    public ?float $totalAnaerobicTrainingEffect {
        get => self::asFloat($this->summary['total_anaerobic_training_effect'] ?? null);
    }

    /** The device's own normalized power in watts, beside any you compute. */
    public ?int $normalizedPower {
        get {
            $v = $this->summary['normalized_power'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    /** Total mechanical work in joules. */
    public ?int $totalWork {
        get {
            $v = $this->summary['total_work'] ?? null;
            return is_int($v) ? $v : null;
        }
    }

    /** The device's own training-load figure for this session. */
    public ?float $trainingLoadPeak {
        get => self::asFloat($this->summary['training_load_peak'] ?? null);
    }

    /** Name of the activity profile the session was recorded with ("Radfahren"). */
    public ?string $sportProfileName {
        get {
            $v = $this->summary['sport_profile_name'] ?? null;
            return is_string($v) ? $v : null;
        }
    }

    /**
     * Active ("moving") time in seconds: the clock with pauses removed. Uses
     * the device's `total_timer_time` when present; otherwise derives it from
     * the record cadence, counting gaps larger than $maxGapSeconds (auto-pause)
     * as stopped rather than moving. Null when neither is available.
     */
    public function movingTime(float $maxGapSeconds = 30.0): ?float
    {
        $timer = $this->totalTimerTime;
        if ($timer !== null) {
            return $timer;
        }

        $moving = 0.0;
        $prev   = null;
        $any    = false;
        foreach ($this->records as $r) {
            $t = $r->timestamp?->getTimestamp();
            if ($t === null) {
                continue;
            }
            if ($prev !== null && $t > $prev) {
                $any = true;
                $gap = (float) ($t - $prev);
                if ($gap <= $maxGapSeconds) {
                    $moving += $gap;
                }
            }
            $prev = $t;
        }
        return $any ? $moving : null;
    }

    /**
     * Stopped (paused) time in seconds: elapsed wall-clock minus moving time.
     * Uses `total_elapsed_time` when present, else the record time span. Null
     * when it can't be determined.
     */
    public function stoppedTime(float $maxGapSeconds = 30.0): ?float
    {
        $elapsed = $this->totalElapsedTime ?? $this->recordSpanSeconds();
        $moving  = $this->movingTime($maxGapSeconds);
        if ($elapsed === null || $moving === null) {
            return null;
        }
        return max(0.0, $elapsed - $moving);
    }

    /** Wall-clock span between the first and last timestamped record, in seconds. */
    private function recordSpanSeconds(): ?float
    {
        $first = null;
        $last  = null;
        foreach ($this->records as $r) {
            $t = $r->timestamp?->getTimestamp();
            if ($t === null) {
                continue;
            }
            $first ??= $t;
            $last = $t;
        }
        return ($first !== null && $last !== null && $last >= $first) ? (float) ($last - $first) : null;
    }

    public function field(string $name, mixed $default = null): mixed
    {
        return $this->summary[$name] ?? $default;
    }

    /**
     * Records collapsed onto a 1-second timeline with forward-filled fields and
     * activity pauses removed (this session's timer-event spans are honored on
     * top of the default gap heuristic). See {@see ContinuousTimelineNormalizer}
     * for the rules.
     *
     * @return Record[]
     */
    public function recordsNormalized(): array
    {
        return $this->normalizedCache ??= new ContinuousTimelineNormalizer()->normalize($this->records, $this->pausedSpans);
    }

    private function aggregateRaw(string $field, string $reducer, bool $zeroIsInvalid): ?int
    {
        $sum = 0;
        $max = null;
        $count = 0;
        foreach ($this->records as $r) {
            $v = $r->field($field);
            if (!is_int($v) && !is_float($v)) {
                continue;
            }
            if ($zeroIsInvalid && $v == 0) {
                continue;
            }
            $count++;
            $sum += $v;
            if ($max === null || $v > $max) {
                $max = $v;
            }
        }
        if ($count === 0) {
            return null;
        }
        if ($reducer === 'max') {
            return (int) $max;
        }
        return (int) round($sum / $count);
    }

    private static function asFloat(mixed $v): ?float
    {
        if (is_float($v)) return $v;
        if (is_int($v))   return (float) $v;
        return null;
    }
}
