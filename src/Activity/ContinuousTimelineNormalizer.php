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
 * Every row is a snapshot at its own timestamp: it holds the last valid value
 * of each field up to that second. The timeline starts at the first sample and
 * continues in steps of $stepSeconds; the last row before a pause and the very
 * last one may come early, so that they end on a real second of the activity.
 *
 * Activity pauses are collapsed rather than filled: a gap longer than
 * $maxGapSeconds — or a span the file flagged with `timer` stop/start events,
 * passed to {@see normalize()} as $pausedSpans — is skipped instead of emitting
 * hundreds of forward-filled rows with a frozen position. After a pause the
 * steps are counted from its end. Every output record carries two counters:
 * `active_seconds` (its gap-free position on the collapsed timeline) and
 * `elapsed_seconds` (wall-clock since the first record, which jumps forward
 * across each collapsed pause). Set $maxGapSeconds to INF to disable collapsing
 * and restore a fully-continuous fill.
 *
 * Configuration knobs are all constructor-injected with sensible defaults:
 *
 * - $stepSeconds: timeline cadence. Default 1.
 * - $maxGapSeconds: a gap between consecutive records longer than this (in
 *   seconds, flagged pauses not counted) is treated as an activity pause and
 *   collapsed; gaps at or below it are forward-filled as usual. INF disables
 *   pause collapsing entirely. Default 30 (matching
 *   {@see Session::movingTime()}'s auto-pause threshold).
 * - $zeroIsInvalid: fields where a value at or near 0 (|v| <= 0.05, so exact
 *   zeros and noisy near-zero float readings both count) means "no signal":
 *   skipped, then the previous valid value is carried. Default ['heart_rate'].
 * - $include: whitelist of field names to retain from the raw data. Null
 *   or [] means "all". Default null.
 * - $exclude: blacklist of field names to drop. Applied after $include.
 *   Default [].
 * - $noFill: fields that must NOT be forward/back-filled. Set on rows whose
 *   step had a sample, null elsewhere. Useful for instantaneous metrics
 *   like speed/cadence/power where carrying forward a stale value would
 *   misrepresent reality. `position` stands for `position_lat` and
 *   `position_long` as well, being the same measurement. Default
 *   DEFAULT_NO_FILL.
 * - $derive: per-field derivers applied to each output record after fill, in
 *   declaration order. Each entry is either a deriver
 *   `fn(?Record $prev, Record $curr): mixed`, or a {@see DeriverFactory}
 *   (built via {@see perRun()}) that yields a fresh deriver at the start of
 *   every normalize() run — use the factory form for stateful derivers (the
 *   GPS speed/pace ones) when one normalizer instance is reused across several
 *   runs/sessions, so rolling state never leaks between them. The returned
 *   value replaces (or sets) that field on the record. Derivers bypass
 *   $include / $exclude — they always run, always see `position` and always
 *   write. Default [].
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
     * Only a new GPS fix yields a value. On rows without one — other sensors,
     * or a recording interval longer than a second, where the normalizer
     * repeats the last position — the result is null, and the normalizer
     * carries the last value forward (unless the field is listed in `noFill`).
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
     * in the closure: the most recent GPS fix (used as the "previous point"
     * for the next Δdistance), and a rolling window of recent values for
     * optional smoothing.
     *
     * @param callable(float $meters, int $seconds): ?float $convert
     * @return callable(?Record, Record): ?float
     */
    private static function gpsSpeedDeriver(callable $convert, int $smoothingSeconds): callable
    {
        /** @var array{GeoPoint, int}|null $lastFix position and second of the latest GPS fix */
        $lastFix = null;
        /** @var list<array{ts: int, v: float}> $history */
        $history = [];
        return function (?Record $_prev, Record $curr) use (&$lastFix, &$history, $convert, $smoothingSeconds): ?float {
            $position = $curr->position;
            $fixedAt  = $curr->positionTimestamp?->getTimestamp();

            // A filled row repeats a fix already seen; taking it for a new one
            // would turn the seconds between two fixes into a standstill
            // followed by a jump.
            $inst = null;
            if ($position !== null && $fixedAt !== null && $fixedAt !== ($lastFix[1] ?? null)) {
                if ($lastFix !== null && $fixedAt > $lastFix[1]) {
                    $meters = self::haversineMeters($lastFix[0]->lat, $lastFix[0]->lng, $position->lat, $position->lng);
                    $inst   = $convert($meters, $fixedAt - $lastFix[1]);
                }
                $lastFix = [$position, $fixedAt];
            }

            $now = $curr->timestamp?->getTimestamp();
            if ($smoothingSeconds <= 0 || $now === null) {
                return $inst !== null ? round($inst, 2) : null;
            }
            if ($history !== [] && $history[count($history) - 1]['ts'] > $now) {
                $history = []; // back in time: the deriver is being reused for another run
            }
            if ($inst !== null) {
                $history[] = ['ts' => $now, 'v' => $inst];
            }
            while ($history !== [] && $history[0]['ts'] <= $now - $smoothingSeconds) {
                array_shift($history);
            }
            return $history !== [] ? round(array_sum(array_column($history, 'v')) / count($history), 2) : null;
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
        $pauses = is_finite($this->maxGapSeconds) ? self::mergeSpans($pausedSpans) : [];

        /** @var array<int, array{ts: \DateTimeImmutable, records: list<Record>}> $samples the raw records by second */
        $samples = [];
        foreach ($raw as $r) {
            $ts = $r->timestamp;
            if ($ts === null) {
                continue;
            }
            $sec = $ts->getTimestamp();
            // Drop records that fall inside a flagged pause — handles the device
            // that keeps recording (stationary) while paused, so the span itself,
            // not just an absence of records, drives the collapse below.
            if (self::inPausedInterior($sec, $pauses)) {
                continue;
            }
            $samples[$sec] ??= ['ts' => $ts, 'records' => []];
            $samples[$sec]['records'][] = $r;
        }
        if ($samples === []) {
            return [];
        }
        ksort($samples);

        // The rows: each active stretch from its first second to its last one,
        // in steps. Counting active_seconds along covers every second of every
        // stretch exactly once.
        $rowSecs    = [];
        $activeSecs = [];
        $covered    = 0;
        foreach ($this->activeStretches(array_keys($samples), $pauses) as [$from, $to]) {
            for ($sec = $from; $sec < $to; $sec += $this->stepSeconds) {
                $rowSecs[]    = $sec;
                $activeSecs[] = $covered + $sec - $from;
            }
            $rowSecs[]    = $to;
            $activeSecs[] = $covered + $to - $from;
            $covered     += $to - $from + 1;
        }

        // Per row: its timestamp, the last valid value per field name among the
        // samples since the previous row, and the last GPS fix among them.
        $timestamps = [];
        $ownValues  = [];
        $ownFixes   = [];
        $fieldNames = [];
        $sampleSecs = array_keys($samples);
        $ts         = $samples[$sampleSecs[0]]['ts'];
        $s          = 0;
        foreach ($rowSecs as $row => $sec) {
            $vals  = [];
            $fixAt = null;
            for (; $s < count($sampleSecs) && $sampleSecs[$s] <= $sec; $s++) {
                $ts = $samples[$sampleSecs[$s]]['ts'];
                foreach ($samples[$sampleSecs[$s]]['records'] as $r) {
                    foreach ($r->all() as $name => $value) {
                        if (!$this->isValid($name, $value)) {
                            continue;
                        }
                        $vals[$name] = $value;
                        $fieldNames[$name] = true;
                    }
                    if ($r->field('position') !== null || $r->field('position_lat') !== null || $r->field('position_long') !== null) {
                        $fixAt = $ts;
                    }
                }
            }
            $timestamps[$row] = $ts->getTimestamp() === $sec ? $ts : $ts->setTimestamp($sec);
            $ownValues[$row]  = $vals;
            self::collapsePosition($vals);
            if ($fixAt !== null && ($vals['position'] ?? null) instanceof GeoPoint) {
                $ownFixes[$row] = [$vals['position'], $fixAt];
            }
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
        $rows   = array_keys($rowSecs);
        $filled = array_fill_keys($rows, []);
        $noFill = array_flip($this->noFill);
        if (isset($noFill['position'])) {
            $noFill += ['position_lat' => true, 'position_long' => true];
        }
        foreach ($allowed as $name) {
            $column = [];
            foreach ($rows as $row) {
                if (array_key_exists($name, $ownValues[$row])) {
                    $column[$row] = $ownValues[$row][$name];
                }
            }
            foreach (isset($noFill[$name]) ? $column : self::fill($column, $rows) as $row => $value) {
                $filled[$row][$name] = $value;
            }
        }
        $fixes = isset($noFill['position']) ? $ownFixes : self::fill($ownFixes, $rows);

        // Pause-aware counters. active_seconds is the row's gap-free position on
        // the collapsed timeline; elapsed_seconds is wall-clock since the first
        // row, so it jumps forward across every collapsed pause. Injected
        // straight into $filled (bypassing the include allow-list) so derivers
        // can read them too; either is suppressible via $exclude.
        $emitActive  = !in_array('active_seconds', $this->exclude, true);
        $emitElapsed = !in_array('elapsed_seconds', $this->exclude, true);
        foreach ($rowSecs as $row => $sec) {
            if ($emitActive) {
                $filled[$row]['active_seconds'] = $activeSecs[$row];
            }
            if ($emitElapsed) {
                $filled[$row]['elapsed_seconds'] = $sec - $rowSecs[0];
            }
        }

        // Derive pass: run each deriver and collect values into a parallel
        // map. We still need to build an intermediate Record per row so
        // derivers receive the documented (?Record $prev, Record $curr)
        // contract; those intermediate Records are discarded after this loop.
        // They always carry the position, even one that is excluded from (or
        // not included in) the output.
        //
        // Materialize derivers once for THIS run: a DeriverFactory is built
        // fresh here so its closure state is scoped to this normalize() call
        // and never leaks across runs; a bare deriver is used as-is.
        $derivers = [];
        foreach ($this->derive as $field => $d) {
            $derivers[$field] = $d instanceof DeriverFactory ? $d->build() : $d;
        }

        $derived = array_fill_keys(array_keys($derivers), []);
        $prev = null;
        foreach ($rows as $row) {
            $fields = $filled[$row];
            $fields['timestamp'] = $timestamps[$row];
            if (isset($fixes[$row])) {
                $fields['position'] = $fixes[$row][0];
            }
            $record = new Record($fields, $fixes[$row][1] ?? null);
            foreach ($derivers as $field => $fn) {
                $value = $fn($prev, $record);
                $derived[$field][$row] = $value;
                $fields[$field] = $value;
                $record = new Record($fields, $fixes[$row][1] ?? null);
            }
            $prev = $record;
        }

        // Fill derived fields with the same forward + leading-back-fill
        // semantics used for raw fields. $noFill is the opt-out.
        foreach ($derived as $field => $column) {
            if (!isset($noFill[$field])) {
                $known = array_filter($column, static fn (mixed $v): bool => $v !== null);
                $derived[$field] = self::fill($known, $rows) + $column;
            }
        }

        // Final build: merge raw filled + derived filled into one Record per
        // row. Derived values are written last so they take precedence over
        // any same-named raw field (matching the previous in-place semantics).
        // Skip the lat/long → position re-collapse if the caller explicitly
        // excluded `position`.
        $emitPosition = !in_array('position', $this->exclude, true);
        $records = [];
        foreach ($rows as $row) {
            $fields = $filled[$row];
            $fields['timestamp'] = $timestamps[$row];
            if ($emitPosition) {
                self::collapsePosition($fields);
            }
            foreach ($derived as $field => $column) {
                $fields[$field] = $column[$row];
            }
            $records[] = new Record($fields, $fixes[$row][1] ?? null);
        }
        return $records;
    }

    /**
     * Split the timeline into its active stretches, first and last second
     * included: a new one begins after a flagged pause, and after a gap that
     * exceeds maxGapSeconds even without the flagged pauses in it. The seconds
     * between a sample and a flagged pause are active, so they stay part of a
     * stretch although nothing was recorded there.
     *
     * @param non-empty-list<int>   $samples the seconds with a sample, ascending
     * @param list<array{int, int}> $pauses  as returned by mergeSpans()
     * @return non-empty-list<array{int, int}>
     */
    private function activeStretches(array $samples, array $pauses): array
    {
        $stretches = [];
        $from = $last = $samples[0];
        $p = 0;
        foreach ($samples as $sec) {
            $flagged = [];
            $running = $sec - $last;
            for (; $p < count($pauses) && $pauses[$p][0] < $sec; $p++) {
                [$stop, $start] = $pauses[$p];
                if ($start > $last) {
                    $flagged[] = $pauses[$p];
                    $running  -= $start - max($stop, $last);
                }
            }
            if ($running > $this->maxGapSeconds) {
                $stretches[] = [$from, $last];
                $from = $sec;
            } else {
                foreach ($flagged as [$stop, $start]) {
                    $to = max($last, $stop - 1);
                    if ($to >= $from) {
                        $stretches[] = [$from, $to];
                    }
                    $from = $start;
                }
            }
            $last = $sec;
        }
        $stretches[] = [$from, $last];
        return $stretches;
    }

    /**
     * Sort spans and join those that overlap. Spans that merely touch stay
     * apart: a record on the second between them is a boundary to keep.
     *
     * @param list<array{int, int}> $spans
     * @return list<array{int, int}>
     */
    private static function mergeSpans(array $spans): array
    {
        sort($spans);
        $merged = [];
        foreach ($spans as [$start, $end]) {
            $i = count($merged) - 1;
            if ($end <= $start) {
                continue;
            }
            if ($i >= 0 && $start < $merged[$i][1]) {
                $merged[$i] = [$merged[$i][0], max($merged[$i][1], $end)];
            } else {
                $merged[] = [$start, $end];
            }
        }
        return $merged;
    }

    /**
     * Carry each value of a column forward to the next one, and the first value
     * back to the rows before it.
     *
     * @template T
     * @param array<int, T> $column values by row, without the rows that have none
     * @param list<int>     $rows
     * @return array<int, T>
     */
    private static function fill(array $column, array $rows): array
    {
        if ($column === []) {
            return [];
        }
        $filled = [];
        $value  = $column[array_key_first($column)];
        foreach ($rows as $row) {
            $value        = $column[$row] ?? $value;
            $filled[$row] = $value;
        }
        return $filled;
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
