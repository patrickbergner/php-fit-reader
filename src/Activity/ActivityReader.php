<?php

declare(strict_types=1);

namespace Emontis\FitReader\Activity;

use Emontis\FitReader\Exception\InvalidFileException;
use Emontis\FitReader\Io\BinaryStream;
use Emontis\FitReader\Message\Message;
use Emontis\FitReader\Message\MessageKind;
use Emontis\FitReader\Protocol\Decoder;

/**
 * Builds an Activity aggregate from a decoded message stream.
 *
 * Different writers order messages differently — Garmin devices interleave
 * record/lap/session as data arrives, while Strava (and some other tools)
 * write the session/lap summaries up front before the records. To handle
 * both, we gather messages by type in a single pass, then split records
 * and laps across sessions by start_time / total_elapsed_time range.
 *
 * A file without a session message (from a recording that was never finished,
 * say) still yields one session holding all of its records.
 */
final class ActivityReader
{
    /**
     * Read an activity file. If several FIT files are chained in it, the
     * activity has the sessions, devices and events of all the activity files
     * among them; everything else describes the first one.
     */
    public static function read(string $path, bool $verifyCrc = true): Activity
    {
        $stream  = BinaryStream::fromPath($path);
        $decoder = new Decoder($stream, verifyCrc: $verifyCrc);
        try {
            $files    = $decoder->files();
            $activity = self::buildFrom($files->current());
            for ($files->next(); $files->valid(); $files->next()) {
                // The first message of a file is its file_id. Other kinds of
                // files in the chain are no part of the activity.
                $messages = $files->current();
                if ($messages->valid() && $messages->current()->get('type') === 'activity') {
                    $activity = self::append($activity, self::buildFrom($messages));
                }
            }
            return $activity;
        } finally {
            $stream->close();
        }
    }

    private static function append(Activity $activity, Activity $next): Activity
    {
        return new Activity(
            fileId:      $activity->fileId,
            fileCreator: $activity->fileCreator,
            sessions:    [...$activity->sessions, ...$next->sessions],
            deviceInfos: [...$activity->deviceInfos, ...$next->deviceInfos],
            events:      [...$activity->events, ...$next->events],
            summary:     $activity->summary,
            deviceSettings: $activity->deviceSettings,
        );
    }

    /** @param iterable<Message> $messages the messages of one FIT file */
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
        $sport        = null;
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
                case 'sport':
                    $sport ??= $m->fields;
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

        if ($sessionMessages === [] && $records !== []) {
            $sessionMessages[] = self::sessionFromRecords($records, $sport ?? $lapMessages[0]->fields ?? []);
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
     * Stand-in for a missing session message, with the few fields the records
     * can vouch for: start, end and the distance covered. The sport comes from
     * $sport, the `sport` message or a lap.
     *
     * @param non-empty-array<Record>  $records
     * @param array<string|int, mixed> $sport
     */
    private static function sessionFromRecords(array $records, array $sport): Message
    {
        $start = $end = $distance = null;
        foreach ($records as $r) {
            $time = $r->timestamp;
            if ($time !== null) {
                $start = $start === null ? $time : min($start, $time);
                $end   = $end === null ? $time : max($end, $time);
            }
            $distance = $r->distance ?? $distance;
        }
        $fields = [
            'start_time'         => $start,
            'timestamp'          => $end,
            'total_elapsed_time' => $start !== null ? (float) ($end->getTimestamp() - $start->getTimestamp()) : null,
            'total_distance'     => $distance,
            'sport'              => $sport['sport'] ?? null,
            'sub_sport'          => $sport['sub_sport'] ?? null,
        ];
        return new Message(
            MessageKind::Session->value,
            'session',
            array_filter($fields, static fn (mixed $v): bool => $v !== null),
            MessageKind::Session,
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
            $laps = self::buildLaps($lapMsgs, $records, $pausedSpans);
            return [Session::build($sm, $laps, $records, $pausedSpans, self::timeInZoneFor($timeInZones, $sm->fields, 1))];
        }

        // Multi-session: bucket records/laps/pause-spans by session time range.
        $sessions = [];
        $ranges   = TimeRange::ofSummaries(array_map(static fn (Message $m): array => $m->fields, $sessionMsgs));
        foreach ($sessionMsgs as $i => $sm) {
            $range     = $ranges[$i];
            $myRecords = $range?->recordsOf($records) ?? [];
            $mySpans   = $range?->spansOf($pausedSpans) ?? [];
            $myLapMsgs = array_values(array_filter(
                $lapMsgs,
                static function (Message $lm) use ($range): bool {
                    $start = $lm->fields['start_time'] ?? null;
                    return $start instanceof \DateTimeImmutable && $range !== null && $range->contains($start);
                },
            ));
            $myLaps     = self::buildLaps($myLapMsgs, $myRecords, $mySpans);
            $sessions[] = Session::build($sm, $myLaps, $myRecords, $mySpans, self::timeInZoneFor($timeInZones, $sm->fields, count($sessionMsgs)));
        }
        return $sessions;
    }

    /**
     * @param list<Message>         $lapMsgs in start order
     * @param Record[]              $records
     * @param list<array{int, int}> $pausedSpans
     * @return list<Lap>
     */
    private static function buildLaps(array $lapMsgs, array $records, array $pausedSpans): array
    {
        $laps   = [];
        $ranges = TimeRange::ofSummaries(array_map(static fn (Message $m): array => $m->fields, $lapMsgs));
        foreach ($lapMsgs as $i => $lm) {
            $range  = $ranges[$i];
            $laps[] = Lap::fromMessage($lm, $range?->recordsOf($records) ?? [], $range?->spansOf($pausedSpans) ?? []);
        }
        return $laps;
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
     * Pair `timer` stop → start events into half-open [stopSec, startSec] paused
     * spans; all four kinds of stop count. Consecutive stops collapse to the
     * first; an unmatched trailing stop (the activity-end stop) is dropped.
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
            if (in_array($type, ['stop', 'stop_all', 'stop_disable', 'stop_disable_all'], true)) {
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

    private static function ts(mixed $v): int
    {
        return $v instanceof \DateTimeImmutable ? $v->getTimestamp() : 0;
    }
}
