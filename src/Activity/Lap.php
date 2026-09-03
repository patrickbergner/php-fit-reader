<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

use Emontis\FitReader\Message\Message;

final class Lap
{
    /**
     * @param array<string|int, mixed> $summary
     * @param list<Record>          $records
     * @param list<array{int, int}> $pausedSpans half-open [startSec, endSec] paused ranges from
     *                                            timer events, passed through to the normalizer
     */
    public function __construct(
        public readonly array $summary,
        public readonly array $records,
        public readonly array $pausedSpans = [],
    ) {
    }

    /**
     * @param list<Record>          $records
     * @param list<array{int, int}> $pausedSpans
     */
    public static function fromMessage(Message $m, array $records, array $pausedSpans = []): self
    {
        return new self($m->fields, $records, $pausedSpans);
    }

    public ?string $sport {
        get {
            $v = $this->summary['sport'] ?? null;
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

    /** Average speed in metres per second, falling back to `enhanced_avg_speed`. */
    public ?float $avgSpeed {
        get => self::asFloat($this->summary['avg_speed'] ?? null)
            ?? self::asFloat($this->summary['enhanced_avg_speed'] ?? null);
    }

    /** Maximum speed in metres per second, falling back to `enhanced_max_speed`. */
    public ?float $maxSpeed {
        get => self::asFloat($this->summary['max_speed'] ?? null)
            ?? self::asFloat($this->summary['enhanced_max_speed'] ?? null);
    }

    /** Lowest altitude in metres, falling back to `enhanced_min_altitude`. */
    public ?float $minAltitude {
        get => self::asFloat($this->summary['min_altitude'] ?? null)
            ?? self::asFloat($this->summary['enhanced_min_altitude'] ?? null);
    }

    /** Highest altitude in metres, falling back to `enhanced_max_altitude`. */
    public ?float $maxAltitude {
        get => self::asFloat($this->summary['max_altitude'] ?? null)
            ?? self::asFloat($this->summary['enhanced_max_altitude'] ?? null);
    }

    public ?int $avgHeartRate {
        get => self::asInt($this->summary['avg_heart_rate'] ?? null);
    }

    public ?int $maxHeartRate {
        get => self::asInt($this->summary['max_heart_rate'] ?? null);
    }

    public ?int $avgCadence {
        get => self::asInt($this->summary['avg_cadence'] ?? null);
    }

    public ?int $avgPower {
        get => self::asInt($this->summary['avg_power'] ?? null);
    }

    public ?int $maxPower {
        get => self::asInt($this->summary['max_power'] ?? null);
    }

    public ?int $totalAscent {
        get => self::asInt($this->summary['total_ascent'] ?? null);
    }

    public ?int $totalDescent {
        get => self::asInt($this->summary['total_descent'] ?? null);
    }

    public ?int $totalCalories {
        get => self::asInt($this->summary['total_calories'] ?? null);
    }

    public function field(string $name, mixed $default = null): mixed
    {
        return $this->summary[$name] ?? $default;
    }

    private static function asFloat(mixed $v): ?float
    {
        if (is_float($v)) return $v;
        if (is_int($v))   return (float) $v;
        return null;
    }

    private static function asInt(mixed $v): ?int
    {
        return is_int($v) ? $v : null;
    }
}
