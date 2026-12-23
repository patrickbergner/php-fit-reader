<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

/**
 * The seconds (Unix time) one lap or session covers, first and last included.
 *
 * @internal
 */
final readonly class TimeRange
{
    private function __construct(
        private int $first,
        private int $last,
    ) {
    }

    /**
     * The ranges of a file's laps, or of its sessions, from their summary
     * fields. Each range ends before the next one starts, so a record on the
     * second where one lap ends and the next begins belongs to the latter only.
     * A summary without a start_time has no range.
     *
     * @param array<int, array<string|int, mixed>> $summaries
     * @return array<int, self|null> same keys as $summaries
     */
    public static function ofSummaries(array $summaries): array
    {
        $starts = [];
        foreach ($summaries as $i => $summary) {
            $start = $summary['start_time'] ?? null;
            if ($start instanceof \DateTimeInterface) {
                $starts[$i] = $start->getTimestamp();
            }
        }
        asort($starts);

        $ranges = array_fill_keys(array_keys($summaries), null);
        $next   = null;
        foreach (array_reverse($starts, true) as $i => $first) {
            $last       = self::lastSecond($summaries[$i], $first);
            $ranges[$i] = new self($first, $next === null ? $last : min($last, $next - 1));
            $next       = $first;
        }
        return $ranges;
    }

    public function contains(?\DateTimeInterface $time): bool
    {
        $second = $time?->getTimestamp();
        return $second !== null && $second >= $this->first && $second <= $this->last;
    }

    /**
     * @param iterable<Record> $records
     * @return list<Record> those with a timestamp inside this range
     */
    public function recordsOf(iterable $records): array
    {
        $inside = [];
        foreach ($records as $record) {
            if ($this->contains($record->timestamp)) {
                $inside[] = $record;
            }
        }
        return $inside;
    }

    /**
     * @param list<array{int, int}> $spans half-open [startSec, endSec] ranges
     * @return list<array{int, int}> those that overlap this range
     */
    public function spansOf(array $spans): array
    {
        return array_values(array_filter(
            $spans,
            fn (array $s): bool => $s[0] < $this->last && $s[1] > $this->first,
        ));
    }

    /** @param array<string|int, mixed> $summary */
    private static function lastSecond(array $summary, int $first): int
    {
        // start_time is a whole second, the elapsed time isn't: round up, or
        // the last record falls outside.
        $elapsed = $summary['total_elapsed_time'] ?? null;
        if ((is_int($elapsed) || is_float($elapsed)) && $elapsed > 0) {
            return $first + (int) ceil($elapsed);
        }
        // Without it, the message's own timestamp marks the end — unless the
        // writer put the summaries up front.
        $written = $summary['timestamp'] ?? null;
        if ($written instanceof \DateTimeInterface && $written->getTimestamp() > $first) {
            return $written->getTimestamp();
        }
        return PHP_INT_MAX; // open end: up to the next one's start
    }
}
