<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

use Emontis\FitReader\Value\FitTimestamp;

final class Activity
{
    /**
     * @param array<string|int, mixed>      $fileId       raw file_id fields
     * @param array<string|int, mixed>|null $fileCreator  raw file_creator fields
     * @param Session[]                     $sessions
     * @param array<int, array<string|int, mixed>> $deviceInfos
     * @param array<int, array<string|int, mixed>> $events
     * @param array<string|int, mixed>|null $summary      raw activity message fields
     * @param array<string|int, mixed>|null $deviceSettings raw zones_target fields: the max
     *                                      heart rate, threshold heart rate and FTP the
     *                                      device was configured with
     */
    public function __construct(
        public readonly array $fileId,
        public readonly ?array $fileCreator,
        public readonly array $sessions,
        public readonly array $deviceInfos,
        public readonly array $events,
        public readonly ?array $summary,
        public readonly ?array $deviceSettings = null,
    ) {
    }

    public ?string $manufacturer {
        get {
            $v = $this->fileId['manufacturer'] ?? null;
            return is_string($v) ? $v : (is_int($v) ? (string) $v : null);
        }
    }

    public ?\DateTimeImmutable $timeCreated {
        get {
            $v = $this->fileId['time_created'] ?? null;
            return $v instanceof \DateTimeImmutable ? $v : null;
        }
    }

    public int $numSessions {
        get => count($this->sessions);
    }

    public ?float $totalTimerTime {
        get {
            $v = $this->summary['total_timer_time'] ?? null;
            if (is_float($v)) return $v;
            if (is_int($v))   return (float) $v;
            return null;
        }
    }

    /**
     * Activity-wide UTC offset in seconds (e.g. 7200 for CEST), derived from
     * the `activity` summary's `local_timestamp` (local wall-clock) versus
     * `timestamp` (the same instant in UTC). Null when the file doesn't carry
     * a usable local timestamp: some writers leave it zero or fill it with
     * something that is no time zone's offset. FIT timestamps are UTC; this
     * recovers the local zone.
     */
    public ?int $utcOffsetSeconds {
        get {
            $summary = $this->summary;
            if ($summary === null) {
                return null;
            }
            $ts    = $summary['timestamp'] ?? null;
            $local = $summary['local_timestamp'] ?? null;
            if ($ts instanceof \DateTimeInterface && is_int($local)) {
                return self::plausibleOffset($local - ($ts->getTimestamp() - FitTimestamp::FIT_EPOCH_OFFSET));
            }
            return null;
        }
    }

    /** `timeCreated` expressed in the activity's local time zone. */
    public ?\DateTimeImmutable $localTimeCreated {
        get => $this->toLocalTime($this->timeCreated);
    }

    /**
     * Express any UTC instant from this activity (a session start, a record
     * timestamp, …) in its local time zone. Returns the value unchanged (UTC)
     * when no local offset is known, and null for a null input.
     */
    public function toLocalTime(?\DateTimeInterface $utc): ?\DateTimeImmutable
    {
        if ($utc === null) {
            return null;
        }
        $dt     = \DateTimeImmutable::createFromInterface($utc);
        $offset = $this->utcOffsetSeconds;
        return $offset === null ? $dt : $dt->setTimezone(self::offsetZone($offset));
    }

    /**
     * Time zones are whole quarter-hours between -12:00 and +14:00. Snap an
     * offset to one of them when it is off by no more than a minute (the two
     * timestamps may be taken a moment apart); anything else is not a zone.
     */
    private static function plausibleOffset(int $seconds): ?int
    {
        $zone = (int) round($seconds / 900) * 900;
        return abs($seconds - $zone) <= 60 && $zone >= -12 * 3600 && $zone <= 14 * 3600 ? $zone : null;
    }

    private static function offsetZone(int $seconds): \DateTimeZone
    {
        $sign = $seconds < 0 ? '-' : '+';
        $abs  = abs($seconds);
        return new \DateTimeZone(sprintf('%s%02d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60)));
    }
}
