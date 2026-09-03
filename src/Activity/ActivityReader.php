<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

use Emontis\FitReader\Exception\InvalidFileException;
use Emontis\FitReader\Io\BinaryStream;
use Emontis\FitReader\Message\Message;
use Emontis\FitReader\Protocol\Decoder;

/**
 * Builds an Activity aggregate from a decoded message stream.
 *
 * Different writers order messages differently — Garmin devices interleave
 * record/lap/session as data arrives, while Strava (and some other tools)
 * write the session/lap summaries up front before the records. To handle
 * both, we gather messages by type in a single pass, then split records
 * and laps across sessions by start_time / total_elapsed_time range.
 */
final class ActivityReader
{
    public static function read(string $path, bool $verifyCrc = true): Activity
    {
        $stream  = BinaryStream::fromPath($path);
        $decoder = new Decoder($stream, verifyCrc: $verifyCrc);
        try {
            return self::buildFrom($decoder->messages());
        } finally {
            $stream->close();
        }
    }

    /** @param iterable<Message> $messages */
    public static function buildFrom(iterable $messages): Activity
    {
        $fileId       = null;
        $fileCreator  = null;
        $devices      = [];
        $events       = [];
        $activitySum  = null;
        /** @var Record[] $records */
        $records      = [];
        /** @var Message[] $lapMessages */
        $lapMessages  = [];
        /** @var Message[] $sessionMessages */
        $sessionMessages = [];
        $zonesTarget  = null;
        /** @var array<int, array<string|int, mixed>> $timeInZones */
        $timeInZones  = [];

        foreach ($messages as $m) {
            switch ($m->name) {
                case 'file_id':
                    if ($fileId === null) {
                        $fileId = $m->fields;
                        $type   = $fileId['type'] ?? null;
                        if ($type !== 'activity') {
                            throw new InvalidFileException(
                                'Not an activity file (file_id.type = ' . var_export($type, true) . ')'
                            );
                        }
                    }
                    break;
                case 'file_creator':
                    $fileCreator = $m->fields;
                    break;
                case 'device_info':
                    $devices[] = $m->fields;
                    break;
                case 'event':
                    $events[] = $m->fields;
                    break;
                case 'record':
                    $records[] = Record::fromMessage($m);
                    break;
                case 'lap':
                    $lapMessages[] = $m;
                    break;
                case 'session':
                    $sessionMessages[] = $m;
                    break;
                case 'activity':
                    $activitySum = $m->fields;
                    break;
                case 'zones_target':
                    $zonesTarget ??= $m->fields;
                    break;
                case 'time_in_zone':
                    $timeInZones[] = $m->fields;
                    break;
            }
        }

        if ($fileId === null) {
            throw new InvalidFileException('FIT file has no file_id message');
        }

        $pausedSpans = self::pausedSpansFromEvents($events);
        $sessions = self::assembleSessions($sessionMessages, $lapMessages, $records, $pausedSpans, $timeInZones);

        return new Activity(
            fileId:      $fileId,
            fileCreator: $fileCreator,
            sessions:    $sessions,
            deviceInfos: $devices,
            events:      $events,
            summary:     $activitySum,
            deviceSettings: $zonesTarget,
        );
    }

    /**
     * @param Message[]             $sessionMsgs
     * @param Message[]             $lapMsgs
     * @param Record[]              $records
     * @param list<array{int, int}> $pausedSpans
     * @param array<int, array<string|int, mixed>> $timeInZones raw time_in_zone messages
     * @return Session[]
     */
    private static function assembleSessions(array $sessionMsgs, array $lapMsgs, array $records, array $pausedSpans, array $timeInZones = []): array
    {
        if ($sessionMsgs === []) {
            return [];
        }

        // Pre-sort by start_time so multi-session activities partition cleanly.
        $cmpStart = static fn (Message $a, Message $b) => self::ts($a->fields['start_time'] ?? null) <=> self::ts($b->fields['start_time'] ?? null);
        usort($sessionMsgs, $cmpStart);
        usort($lapMsgs, $cmpStart);
        usort($records, static fn (Record $a, Record $b) => ($a->timestamp?->getTimestamp() ?? PHP_INT_MAX) <=> ($b->timestamp?->getTimestamp() ?? PHP_INT_MAX));

        // Fast path: single session — everything (records, laps, pause spans)
        // goes to it.
        if (count($sessionMsgs) === 1) {
            $sm   = $sessionMsgs[0];
            $laps = array_map(
                static fn (Message $lm) => Lap::fromMessage($lm, self::recordsInRange($records, $lm->fields), self::lapSpans($pausedSpans, $lm->fields)),
                $lapMsgs,
            );
            return [Session::build($sm, $laps, $records, $pausedSpans, self::timeInZoneFor($timeInZones, $sm->fields, 1))];
        }

        // Multi-session: bucket records/laps/pause-spans by session time range.
        $sessions = [];
        foreach ($sessionMsgs as $sm) {
            $start = self::ts($sm->fields['start_time'] ?? null);
            $end   = $start + (int) self::secondsField($sm->fields['total_elapsed_time'] ?? null);
            $myRecords = array_values(array_filter(
                $records,
                static function (Record $r) use ($start, $end): bool {
                    $ts = $r->timestamp?->getTimestamp();
                    return $ts !== null && $ts >= $start && $ts <= $end;
                },
            ));
            $mySpans = self::spansInRange($pausedSpans, $start, $end);
            $myLapMsgs = array_values(array_filter(
                $lapMsgs,
                static function (Message $lm) use ($start, $end): bool {
                    $ls = self::ts($lm->fields['start_time'] ?? null);
                    return $ls >= $start && $ls <= $end;
                },
            ));
            $myLaps = array_map(
                static fn (Message $lm) => Lap::fromMessage($lm, self::recordsInRange($myRecords, $lm->fields), self::lapSpans($mySpans, $lm->fields)),
                $myLapMsgs,
            );
            $sessions[] = Session::build($sm, $myLaps, $myRecords, $mySpans, self::timeInZoneFor($timeInZones, $sm->fields, count($sessionMsgs)));
        }
        return $sessions;
    }

    /**
     * The time_in_zone message belonging to one session. A file writes one per
     * lap plus one per session, told apart by `reference_mesg`; the session ones
     * are then paired by `reference_index` against the session's `message_index`.
     * Single-session files that omit the pairing fall back to the only candidate.
     *
     * @param array<int, array<string|int, mixed>> $timeInZones
     * @param array<string|int, mixed>             $sessionFields
     * @return array<string|int, mixed>|null
     */
    private static function timeInZoneFor(array $timeInZones, array $sessionFields, int $sessionCount): ?array
    {
        $scoped = array_values(array_filter(
            $timeInZones,
            static fn (array $f): bool => ($f['reference_mesg'] ?? null) === 'session',
        ));
        if ($scoped === []) {
            return null;
        }
        $index = $sessionFields['message_index'] ?? null;
        if (is_int($index)) {
            foreach ($scoped as $fields) {
                if (($fields['reference_index'] ?? null) === $index) {
                    return $fields;
                }
            }
        }
        return ($sessionCount === 1 && count($scoped) === 1) ? $scoped[0] : null;
    }

    /**
     * @param Record[]                $records
     * @param array<string|int,mixed> $lapFields
     * @return list<Record>
     */
    private static function recordsInRange(array $records, array $lapFields): array
    {
        $start = self::ts($lapFields['start_time'] ?? null);
        if ($start === 0) {
            return [];
        }
        $duration = (int) self::secondsField($lapFields['total_elapsed_time'] ?? null);
        $end = $start + max($duration, 1);
        return array_values(array_filter(
            $records,
            static function (Record $r) use ($start, $end): bool {
                $ts = $r->timestamp?->getTimestamp();
                return $ts !== null && $ts >= $start && $ts <= $end;
            },
        ));
    }

    /**
     * Pair `timer` stop/stop_all → start events into half-open [stopSec, startSec]
     * paused spans. Consecutive stops collapse to the first; an unmatched trailing
     * stop (the activity-end stop) is dropped.
     *
     * @param array<int, array<string|int, mixed>> $events
     * @return list<array{int, int}>
     */
    private static function pausedSpansFromEvents(array $events): array
    {
        $timer = array_values(array_filter(
            $events,
            static fn (array $e): bool => ($e['event'] ?? null) === 'timer',
        ));
        usort(
            $timer,
            static fn (array $a, array $b): int => self::ts($a['timestamp'] ?? null) <=> self::ts($b['timestamp'] ?? null),
        );

        $spans = [];
        $pauseStart = null;
        foreach ($timer as $e) {
            $type = $e['event_type'] ?? null;
            $when = self::ts($e['timestamp'] ?? null);
            if ($when === 0) {
                continue;
            }
            if ($type === 'stop' || $type === 'stop_all') {
                $pauseStart ??= $when;
            } elseif ($type === 'start') {
                if ($pauseStart !== null && $when > $pauseStart) {
                    $spans[] = [$pauseStart, $when];
                }
                $pauseStart = null;
            }
        }
        return $spans;
    }

    /**
     * The paused spans overlapping the half-open second range [$start, $end).
     *
     * @param list<array{int, int}> $spans
     * @return list<array{int, int}>
     */
    private static function spansInRange(array $spans, int $start, int $end): array
    {
        return array_values(array_filter(
            $spans,
            static fn (array $s): bool => $s[0] < $end && $s[1] > $start,
        ));
    }

    /**
     * The paused spans overlapping a lap's time range (start_time +
     * total_elapsed_time), mirroring {@see recordsInRange()}'s range math.
     *
     * @param list<array{int, int}>   $spans
     * @param array<string|int,mixed> $lapFields
     * @return list<array{int, int}>
     */
    private static function lapSpans(array $spans, array $lapFields): array
    {
        $start = self::ts($lapFields['start_time'] ?? null);
        if ($start === 0) {
            return [];
        }
        $duration = (int) self::secondsField($lapFields['total_elapsed_time'] ?? null);
        $end = $start + max($duration, 1);
        return self::spansInRange($spans, $start, $end);
    }

    private static function ts(mixed $v): int
    {
        return $v instanceof \DateTimeImmutable ? $v->getTimestamp() : 0;
    }

    private static function secondsField(mixed $v): float
    {
        if (is_float($v) || is_int($v)) return (float) $v;
        return 0.0;
    }
}
