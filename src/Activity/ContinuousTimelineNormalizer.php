<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

use Emontis\FitReader\Value\GeoPoint;

/**
 * Strava (and a few other writers) split each logical 1 second sample into
 * several `record` messages at the same timestamp, each carrying a disjoint
 * subset of fields. This class collapses such a stream onto a continuous
 * step-second timeline (one record per step) and forward-fills missing fields
 * from the last known sample, so downstream consumers see one fully-populated
 * row per second.
 *
 * Activity pauses are collapsed rather than filled: a gap longer than
 * $maxGapSeconds — or a span the file flagged with `timer` stop/start events,
 * passed to {@see normalize()} as $pausedSpans — is skipped instead of emitting
 * hundreds of forward-filled rows with a frozen position. Every output record
 * carries two counters: `active_seconds` (its gap-free position on the
 * collapsed timeline) and `elapsed_seconds` (wall-clock since the first record,
 * which jumps forward across each collapsed pause). Set $maxGapSeconds to INF
 * to disable collapsing and restore a fully-continuous fill.
 *
 * Configuration knobs are all constructor-injected with sensible defaults:
 *
 * - $stepSeconds: timeline cadence. Default 1.
 * - $maxGapSeconds: a gap between consecutive records longer than this (in
 *   seconds) is treated as an activity pause and collapsed; gaps at or below it
 *   are forward-filled as usual. INF disables pause collapsing entirely.
 *   Default 30 (matching {@see Session::movingTime()}'s auto-pause threshold).
 * - $zeroIsInvalid: fields where a value at or near 0 (|v| <= 0.05, so exact
 *   zeros and noisy near-zero float readings both count) means "no signal":
 *   skipped, then the previous valid value is carried. Default ['heart_rate'].
 * - $include: whitelist of field names to retain from the raw data. Null
 *   or [] means "all". Default null.
 * - $exclude: blacklist of field names to drop. Applied after $include.
 *   Default [].
 * - $noFill: fields that must NOT be forward/back-filled. Set on buckets
 *   that had a sample, null elsewhere. Useful for instantaneous metrics
 *   like speed/cadence/power where carrying forward a stale value would
 *   misrepresent reality. Default DEFAULT_NO_FILL.
 * - $derive: per-field derivers applied to each output record after fill, in
 *   declaration order. Each entry is either a deriver
 *   `fn(?Record $prev, Record $curr): mixed`, or a {@see DeriverFactory}
 *   (built via {@see perRun()}) that yields a fresh deriver at the start of
 *   every normalize() run — use the factory form for stateful derivers (the
 *   GPS speed/pace ones) when one normalizer instance is reused across several
 *   runs/sessions, so rolling state never leaks between them. The returned
 *   value replaces (or sets) that field on the record. Derivers bypass
 *   $include / $exclude — they always run and always write. Default [].
 */
final class ContinuousTimelineNormalizer
{
    /** Field names where a value at/near 0 means "no signal", not a real measurement. */
    public const DEFAULT_ZERO_IS_INVALID = ['heart_rate'];

    /**
     * Magnitude at or below which a `zeroIsInvalid` field counts as "no signal".
     * Catches exact 0 and float readings that are only nominally non-zero
     * (e.g. a 0.03 heart rate) that some writers emit in place of a clean 0.
     */
    private const ZERO_EPSILON = 0.05;

    /**
     * Instantaneous-metric fields whose stale values shouldn't be carried
     * forward when no fresh sample is available.
     */
    public const DEFAULT_NO_FILL = [];

    /** @var list<string> */
    private array $zeroIsInvalid;
    /** @var list<string>|null */
    private ?array $include;
    /** @var list<string> */
    private array $exclude;
    /** @var list<string> */
    private array $noFill;
    /** @var array<string, (callable(?Record, Record): mixed)|DeriverFactory> */
    private array $derive;

    /**
     * @param list<string>                                   $zeroIsInvalid
     * @param list<string>|null                              $include
     * @param list<string>                                   $exclude
     * @param list<string>                                   $noFill
     * @param array<string, (callable(?Record, Record): mixed)|DeriverFactory> $derive
     */
    public function __construct(
        private int $stepSeconds = 1,
        array $zeroIsInvalid = self::DEFAULT_ZERO_IS_INVALID,
        ?array $include = null,
        array $exclude = [],
        array $noFill = self::DEFAULT_NO_FILL,
        array $derive = [],
        private float $maxGapSeconds = 30.0,
    ) {
        if ($stepSeconds < 1) {
            throw new \InvalidArgumentException('stepSeconds must be >= 1');
        }
        if ($maxGapSeconds <= 0.0) {
            throw new \InvalidArgumentException('maxGapSeconds must be > 0 (use INF to disable pause collapsing)');
        }
        $this->zeroIsInvalid = $zeroIsInvalid;
        $this->include       = ($include === null || $include === []) ? null : $include;
        $this->exclude       = $exclude;
        $this->noFill        = $noFill;
        $this->derive        = $derive;
    }

    /**
     * Wrap a deriver factory for use in the `derive` map. The normalizer calls
     * `$factory` once at the start of every {@see normalize()} run to build a
     * fresh deriver, so a stateful deriver (e.g. the GPS speed/pace ones)
     * never carries rolling state across runs when one normalizer instance is
     * applied to several record sets (e.g. one session at a time).
     *
     * @param callable(): (callable(?Record, Record): mixed) $factory
     */
    public static function perRun(callable $factory): DeriverFactory
    {
        return new DeriverFactory($factory);
    }

    /** Meters per mile, for pace conversions. */
    private const METERS_PER_MILE = 1609.344;

    /**
     * Built-in deriver: instantaneous speed in **meters per second**, derived
     * from the great-circle (haversine) distance between the previous and
     * current GPS samples divided by the elapsed time. Returns null until a
     * second GPS sample is seen.
     *
     * The deriver tracks the most recent record that carried a real GPS fix,
     * so it works correctly even when interleaved with non-GPS records (as
     * long as `position` / `position_lat` / `position_long` are kept out of
     * the normalizer's fill set — otherwise stale carried-forward positions
     * would yield zero deltas).
     *
     * If $smoothingSeconds > 0, the value is replaced with the arithmetic
     * mean over the trailing window (useful for taming jittery GPS speeds).
     *
     * @return callable(?Record, Record): ?float
     */
    public static function metersPerSecondFromGps(int $smoothingSeconds = 0): callable
    {
        return self::gpsSpeedDeriver(
            static fn (float $m, int $s): float => $m / $s,
            $smoothingSeconds,
        );
    }

    /**
     * Built-in deriver: speed in **kilometers per hour**, derived from GPS.
     * See {@see metersPerSecondFromGps()}.
     *
     * @return callable(?Record, Record): ?float
     */
    public static function kilometersPerHourFromGps(int $smoothingSeconds = 0): callable
    {
        return self::gpsSpeedDeriver(
            static fn (float $m, int $s): float => ($m / $s) * 3.6,
            $smoothingSeconds,
        );
    }

    /**
     * Built-in deriver: speed in **miles per hour**, derived from GPS.
     * See {@see metersPerSecondFromGps()}.
     *
     * @return callable(?Record, Record): ?float
     */
    public static function milesPerHourFromGps(int $smoothingSeconds = 0): callable
    {
        return self::gpsSpeedDeriver(
            static fn (float $m, int $s): float => ($m / $s) * (3600.0 / self::METERS_PER_MILE),
            $smoothingSeconds,
        );
    }

    /**
     * Built-in deriver: pace in **minutes per kilometer**, derived from GPS.
     * Returns null while stationary (zero meters covered) since pace is
     * undefined there. See {@see metersPerSecondFromGps()}.
     *
     * @return callable(?Record, Record): ?float
     */
    public static function minutesPerKilometerFromGps(int $smoothingSeconds = 0): callable
    {
        return self::gpsSpeedDeriver(
            static function (float $m, int $s): ?float {
                return $m > 0.0 ? ($s / $m) * (1000.0 / 60.0) : null;
            },
            $smoothingSeconds,
        );
    }

    /**
     * Built-in deriver: pace in **minutes per mile**, derived from GPS.
     * Returns null while stationary. See {@see metersPerSecondFromGps()}.
     *
     * @return callable(?Record, Record): ?float
     */
    public static function minutesPerMileFromGps(int $smoothingSeconds = 0): callable
    {
        return self::gpsSpeedDeriver(
            static function (float $m, int $s): ?float {
                return $m > 0.0 ? ($s / $m) * (self::METERS_PER_MILE / 60.0) : null;
            },
            $smoothingSeconds,
        );
    }

    /**
     * Shared core for the GPS-based derivers. Maintains two pieces of state
     * in the closure: the most recent record that had a real GPS fix (used
     * as the "previous point" for the next Δdistance), and a rolling
     * window of recent values for optional smoothing.
     *
     * @param callable(float $meters, int $seconds): ?float $convert
     * @return callable(?Record, Record): ?float
     */
    private static function gpsSpeedDeriver(callable $convert, int $smoothingSeconds): callable
    {
        $lastGps = null;
        $history = [];
        return function (?Record $_prev, Record $curr) use (&$lastGps, &$history, $convert, $smoothingSeconds): ?float {
            $p2 = $curr->position;
            $t2 = $curr->timestamp;

            $inst = null;
            if ($p2 !== null && $t2 !== null) {
                if ($lastGps !== null) {
                    /** @var Record $lastGps */
                    $p1 = $lastGps->position;
                    $t1 = $lastGps->timestamp;
                    if ($p1 !== null && $t1 !== null) {
                        $dt = $t2->getTimestamp() - $t1->getTimestamp();
                        if ($dt > 0) {
                            $meters = self::haversineMeters($p1->lat, $p1->lng, $p2->lat, $p2->lng);
                            $inst = $convert($meters, $dt);
                        }
                    }
                }
                $lastGps = $curr;
            }

            if ($smoothingSeconds <= 0) {
                return $inst !== null ? round($inst, 2) : null;
            }
            $now = $t2?->getTimestamp();
            if ($now === null) {
                return $inst !== null ? round($inst, 2) : null;
            }
            $history[] = ['ts' => $now, 'v' => $inst];
            $cutoff = $now - $smoothingSeconds;
            while ($history !== [] && $history[0]['ts'] < $cutoff) {
                array_shift($history);
            }
            $sum = 0.0;
            $n   = 0;
            foreach ($history as $e) {
                if ($e['v'] !== null) {
                    $sum += $e['v'];
                    $n++;
                }
            }
            return $n > 0 ? round($sum / $n, 2) : null;
        };
    }

    /** Great-circle distance in meters between two lat/lng pairs (haversine). */
    private static function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6_371_008.8; // IUGG mean Earth radius in meters
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dPhi = deg2rad($lat2 - $lat1);
        $dLam = deg2rad($lng2 - $lng1);
        $a = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLam / 2) ** 2;
        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * @param Record[]              $raw
     * @param list<array{int, int}> $pausedSpans half-open [startSec, endSec] UTC ranges the
     *                                            device flagged as paused (from timer events);
     *                                            each is collapsed like an over-threshold gap.
     *                                            Ignored when collapsing is off (maxGapSeconds = INF).
     * @return list<Record>
     */
    public function normalize(array $raw, array $pausedSpans = []): array
    {
        // INF disables pause collapsing: every gap is bridged (the original
        // fully-continuous behavior) and explicit pause spans are ignored.
        $collapse = is_finite($this->maxGapSeconds);
        if (!$collapse) {
            $pausedSpans = [];
        }

        $buckets = [];
        foreach ($raw as $r) {
            $ts = $r->timestamp;
            if ($ts === null) {
                continue;
            }
            $sec = $ts->getTimestamp();
            // Drop records that fall inside a flagged pause — handles the device
            // that keeps recording (stationary) while paused, so the span itself,
            // not just an absence of records, drives the collapse below.
            if ($collapse && self::inPausedInterior($sec, $pausedSpans)) {
                continue;
            }
            $key = intdiv($sec, $this->stepSeconds);
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['ts' => $ts, 'records' => []];
            } elseif ($ts < $buckets[$key]['ts']) {
                $buckets[$key]['ts'] = $ts;
            }
            $buckets[$key]['records'][] = $r;
        }
        if ($buckets === []) {
            return [];
        }

        // Bridge each gap between consecutive occupied buckets with synthesized
        // empty step buckets, so forward-fill yields one row per step — EXCEPT
        // across a pause (a gap longer than maxGapSeconds, or a flagged span),
        // which is left as a single jump so a multi-minute stop doesn't become
        // hundreds of forward-filled rows with a frozen position.
        ksort($buckets);
        $occupiedKeys = array_keys($buckets);
        for ($i = 1, $n = count($occupiedKeys); $i < $n; $i++) {
            $prevKey = $occupiedKeys[$i - 1];
            $curKey  = $occupiedKeys[$i];
            $t1 = $buckets[$prevKey]['ts']->getTimestamp();
            $t2 = $buckets[$curKey]['ts']->getTimestamp();
            if ($collapse && $this->isPause($t1, $t2, $pausedSpans)) {
                continue;
            }
            for ($k = $prevKey + 1; $k < $curKey; $k++) {
                $buckets[$k] = [
                    'ts'      => new \DateTimeImmutable('@' . ($k * $this->stepSeconds)),
                    'records' => [],
                ];
            }
        }
        ksort($buckets);
        $bucketKeys = array_keys($buckets);

        // Per bucket: last valid value per field name.
        $perBucketValues = [];
        $fieldNames = [];
        foreach ($bucketKeys as $key) {
            $vals = [];
            foreach ($buckets[$key]['records'] as $r) {
                foreach ($r->all() as $name => $value) {
                    if (!$this->isValid($name, $value)) {
                        continue;
                    }
                    $vals[$name] = $value;
                    $fieldNames[$name] = true;
                }
            }
            $perBucketValues[$key] = $vals;
        }

        // Apply include / exclude to the raw field set.
        $allowed = array_keys($fieldNames);
        if ($this->include !== null) {
            $allowed = array_values(array_intersect($allowed, $this->include));
        }
        if ($this->exclude !== []) {
            $allowed = array_values(array_diff($allowed, $this->exclude));
        }

        // Fill (or don't, for no-fill fields).
        $filled = array_fill_keys($bucketKeys, []);
        $noFill = array_flip($this->noFill);
        foreach ($allowed as $name) {
            if (isset($noFill[$name])) {
                foreach ($bucketKeys as $key) {
                    if (array_key_exists($name, $perBucketValues[$key])) {
                        $filled[$key][$name] = $perBucketValues[$key][$name];
                    }
                }
                continue;
            }

            $firstIdx = null;
            $last = null;
            $haveLast = false;
            foreach ($bucketKeys as $i => $key) {
                if (array_key_exists($name, $perBucketValues[$key])) {
                    $last = $perBucketValues[$key][$name];
                    $haveLast = true;
                    if ($firstIdx === null) {
                        $firstIdx = $i;
                    }
                }
                if ($haveLast) {
                    $filled[$key][$name] = $last;
                }
            }
            if ($firstIdx === null || $firstIdx === 0) {
                continue;
            }
            $firstValue = $perBucketValues[$bucketKeys[$firstIdx]][$name];
            for ($i = 0; $i < $firstIdx; $i++) {
                $filled[$bucketKeys[$i]][$name] = $firstValue;
            }
        }

        // Pause-aware counters. active_seconds is the row's gap-free position on
        // the collapsed timeline (index × step); elapsed_seconds is wall-clock
        // since the first kept bucket, so it jumps forward across every collapsed
        // pause. Injected straight into $filled (bypassing the include allow-list)
        // so derivers can read them too; either is suppressible via $exclude.
        $emitActive  = !in_array('active_seconds', $this->exclude, true);
        $emitElapsed = !in_array('elapsed_seconds', $this->exclude, true);
        if ($emitActive || $emitElapsed) {
            $firstTs = $buckets[$bucketKeys[0]]['ts']->getTimestamp();
            foreach ($bucketKeys as $i => $key) {
                if ($emitActive) {
                    $filled[$key]['active_seconds'] = $i * $this->stepSeconds;
                }
                if ($emitElapsed) {
                    $filled[$key]['elapsed_seconds'] = $buckets[$key]['ts']->getTimestamp() - $firstTs;
                }
            }
        }

        // Derive pass: run each deriver and collect values into a parallel
        // map. We still need to build an intermediate Record per bucket so
        // derivers receive the documented (?Record $prev, Record $curr)
        // contract; those intermediate Records are discarded after this loop.
        //
        // Materialize derivers once for THIS run: a DeriverFactory is built
        // fresh here so its closure state is scoped to this normalize() call
        // and never leaks across runs; a bare deriver is used as-is.
        $derivers = [];
        foreach ($this->derive as $field => $d) {
            $derivers[$field] = $d instanceof DeriverFactory ? $d->build() : $d;
        }

        $derivedPerBucket = array_fill_keys($bucketKeys, []);
        $prev = null;
        foreach ($bucketKeys as $key) {
            $fields = $filled[$key];
            $fields['timestamp'] = $buckets[$key]['ts'];
            self::collapsePosition($fields);
            $record = new Record($fields);
            foreach ($derivers as $field => $fn) {
                $value = $fn($prev, $record);
                $derivedPerBucket[$key][$field] = $value;
                $fields[$field] = $value;
                $record = new Record($fields);
            }
            $prev = $record;
        }

        // Fill derived fields with the same forward + leading-back-fill
        // semantics used for raw fields. $noFill is the opt-out.
        foreach (array_keys($this->derive) as $field) {
            if (isset($noFill[$field])) {
                continue;
            }
            $firstIdx = null;
            $last = null;
            $haveLast = false;
            foreach ($bucketKeys as $i => $key) {
                $v = $derivedPerBucket[$key][$field] ?? null;
                if ($v !== null) {
                    $last = $v;
                    $haveLast = true;
                    if ($firstIdx === null) {
                        $firstIdx = $i;
                    }
                }
                if ($haveLast) {
                    $derivedPerBucket[$key][$field] = $last;
                }
            }
            if ($firstIdx === null || $firstIdx === 0) {
                continue;
            }
            $firstValue = $derivedPerBucket[$bucketKeys[$firstIdx]][$field];
            for ($i = 0; $i < $firstIdx; $i++) {
                $derivedPerBucket[$bucketKeys[$i]][$field] = $firstValue;
            }
        }

        // Final build: merge raw filled + derived filled into one Record per
        // bucket. Derived values are written last so they take precedence over
        // any same-named raw field (matching the previous in-place semantics).
        // Skip the lat/long → position re-collapse if the caller explicitly
        // excluded `position`; the derive pass above already gets it via its
        // own intermediate collapsePosition() call so derivers still see it.
        $emitPosition = !in_array('position', $this->exclude, true);
        $records = [];
        foreach ($bucketKeys as $key) {
            $fields = $filled[$key];
            $fields['timestamp'] = $buckets[$key]['ts'];
            if ($emitPosition) {
                self::collapsePosition($fields);
            }
            foreach ($derivedPerBucket[$key] as $name => $value) {
                $fields[$name] = $value;
            }
            $records[] = new Record($fields);
        }
        return $records;
    }

    private function isValid(string|int $name, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($name)
            && in_array($name, $this->zeroIsInvalid, true)
            && (is_int($value) || is_float($value))
            && abs((float) $value) <= self::ZERO_EPSILON
        ) {
            return false;
        }
        return true;
    }

    /**
     * Is the transition between two consecutive buckets a pause? True when the
     * gap exceeds maxGapSeconds, or when it overlaps a span the file flagged as
     * paused — such transitions are left as a single jump rather than filled.
     *
     * @param list<array{int, int}> $pausedSpans
     */
    private function isPause(int $t1, int $t2, array $pausedSpans): bool
    {
        if (($t2 - $t1) > $this->maxGapSeconds) {
            return true;
        }
        foreach ($pausedSpans as [$start, $end]) {
            if ($start < $t2 && $end > $t1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does this UTC second fall strictly inside a flagged pause span? Boundary
     * seconds (the last pre-pause and first post-pause samples) are kept.
     *
     * @param list<array{int, int}> $pausedSpans
     */
    private static function inPausedInterior(int $sec, array $pausedSpans): bool
    {
        foreach ($pausedSpans as [$start, $end]) {
            if ($sec > $start && $sec < $end) {
                return true;
            }
        }
        return false;
    }

    /**
     * Re-collapse position_lat / position_long into a `position` GeoPoint
     * when both scalars are present but `position` itself isn't, mirroring
     * {@see \Emontis\FitReader\Protocol\Decoder::collapsePosition()}.
     *
     * @param array<string|int, mixed> $fields
     */
    private static function collapsePosition(array &$fields): void
    {
        if (!isset($fields['position'])
            && isset($fields['position_lat'], $fields['position_long'])
            && is_float($fields['position_lat'])
            && is_float($fields['position_long'])
        ) {
            $fields['position'] = new GeoPoint($fields['position_lat'], $fields['position_long']);
        }
    }
}
