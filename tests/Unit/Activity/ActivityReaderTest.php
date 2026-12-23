<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\Activity;
use Emontis\FitReader\Activity\ActivityReader;
use Emontis\FitReader\Activity\Lap;
use Emontis\FitReader\Activity\Record;
use Emontis\FitReader\Activity\Session;
use Emontis\FitReader\FitReader;
use Emontis\FitReader\Message\Message;
use Emontis\FitReader\Util\SyntheticFit\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How the reader deals records, laps and pauses out to sessions and laps. Every
 * record belongs to exactly one of them, and none may get lost on the way.
 */
final class ActivityReaderTest extends TestCase
{
    private const T0 = 1_700_000_000;

    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    // --- Several sessions ----------------------------------------------------

    /** Multisport devices start the next session in the very second the last one ends. */
    public function testBackToBackSessionsShareNoRecordsAndNoLaps(): void
    {
        $activity = self::activity(
            self::records(0, 300),
            self::lap(0, 100.0),
            self::session(0, 100.0, 'swimming'),
            self::lap(100, 50.0),
            self::session(100, 50.0, 'transition'),
            self::lap(150, 150.0),
            self::session(150, 150.0, 'cycling'),
        );

        self::assertSame(['swimming', 'transition', 'cycling'], array_map(static fn (Session $s): ?string => $s->sport, $activity->sessions));
        self::assertSame([[0, 99], [100, 149], [150, 300]], array_map(self::span(...), $activity->sessions));
        self::assertSame([1, 1, 1], array_map(static fn (Session $s): int => count($s->laps), $activity->sessions));
        self::assertSame(3, substr_count(FitReader::activityToTcxString($activity), '<Lap '));
    }

    /** start_time is a whole second, so a session of 99.9 s ends in second 100. */
    public function testFractionalElapsedTimeKeepsTheLastRecordOfASession(): void
    {
        $activity = self::activity(
            self::records(0, 100),
            self::records(200, 300),
            self::session(0, 99.9, 'running'),
            self::session(200, 99.9, 'cycling'),
        );

        self::assertSame([[0, 100], [200, 300]], array_map(self::span(...), $activity->sessions));
    }

    public function testSessionWithoutElapsedTimeStillGetsItsRecords(): void
    {
        $activity = self::activity(
            self::records(0, 100),
            self::records(200, 300),
            new Message(18, 'session', ['start_time' => self::at(0), 'timestamp' => self::at(100), 'sport' => 'running']),
            self::session(200, 100.0, 'cycling'),
        );

        self::assertSame([[0, 100], [200, 300]], array_map(self::span(...), $activity->sessions));
    }

    // --- Laps ----------------------------------------------------------------

    public function testRecordOnALapBoundaryBelongsToTheLapThatStartsThere(): void
    {
        $laps = self::activity(
            self::records(0, 300),
            self::lap(0, 100.0),
            self::lap(100, 100.0),
            self::lap(200, 100.0),
            self::session(0, 300.0, 'running'),
        )->sessions[0]->laps;

        self::assertSame([[0, 99], [100, 199], [200, 300]], array_map(self::span(...), $laps));
    }

    public function testFractionalElapsedTimeKeepsTheLastRecordOfALap(): void
    {
        $laps = self::activity(
            self::records(0, 300),
            self::lap(0, 150.4),
            self::lap(150, 149.9),
            self::session(0, 300.3, 'running'),
        )->sessions[0]->laps;

        self::assertSame([[0, 149], [150, 300]], array_map(self::span(...), $laps));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function lapEndsWithoutElapsedTime(): iterable
    {
        yield 'message timestamp'                => [['timestamp' => self::at(100)]];
        yield 'nothing, so up to the next lap'   => [[]];
        yield 'summaries written before records' => [['timestamp' => self::at(0)]];
    }

    /** @param array<string, mixed> $end */
    #[DataProvider('lapEndsWithoutElapsedTime')]
    public function testLapWithoutElapsedTimeStillGetsItsRecords(array $end): void
    {
        $laps = self::activity(
            self::records(0, 200),
            new Message(19, 'lap', ['start_time' => self::at(0)] + $end),
            self::lap(101, 99.0),
            self::session(0, 200.0, 'running'),
        )->sessions[0]->laps;

        self::assertSame([[0, 100], [101, 200]], array_map(self::span(...), $laps));
    }

    // --- Pauses --------------------------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function stopEvents(): iterable
    {
        yield 'stop'             => ['stop'];
        yield 'stop_all'         => ['stop_all'];
        yield 'stop_disable'     => ['stop_disable'];
        yield 'stop_disable_all' => ['stop_disable_all'];
    }

    #[DataProvider('stopEvents')]
    public function testEveryKindOfTimerStopBeginsAPause(string $stop): void
    {
        $session = self::activity(
            self::records(0, 100),
            self::records(120, 200),
            new Message(21, 'event', ['timestamp' => self::at(100), 'event' => 'timer', 'event_type' => $stop]),
            new Message(21, 'event', ['timestamp' => self::at(120), 'event' => 'timer', 'event_type' => 'start']),
            self::session(0, 200.0, 'running'),
        )->sessions[0];

        self::assertSame([[self::T0 + 100, self::T0 + 120]], $session->pausedSpans);
    }

    // --- Incomplete and chained files ----------------------------------------

    /** Devices write laps and sessions as they end, so an unfinished recording may lack them. */
    public function testFileWithoutASessionMessageKeepsItsRecords(): void
    {
        $activity = self::activity(
            new Message(12, 'sport', ['sport' => 'cycling', 'sub_sport' => 'road']),
            self::records(10, 110),
        );

        self::assertCount(1, $activity->sessions);
        $session = $activity->sessions[0];
        self::assertSame([10, 110], self::span($session));
        self::assertSame('cycling', $session->sport);
        self::assertSame('road', $session->subSport);
        self::assertEquals(self::at(10), $session->startTime);
        self::assertSame(100.0, $session->totalElapsedTime);
        self::assertSame(110.0, $session->totalDistance);
        self::assertSame(100.0, $session->movingTime());
    }

    public function testNoRecordsAndNoSessionMessageMeansNoSession(): void
    {
        self::assertSame([], self::activity()->sessions);
    }

    public function testChainedActivityFilesAreAllRead(): void
    {
        $first  = self::fitFile('activity', 0, 'running');
        $second = self::fitFile('activity', 1000, 'cycling');
        $other  = self::fitFile('course', 2000, 'walking');

        $activity = FitReader::activity($this->writeTemp($first . $other . $second));

        self::assertSame(['running', 'cycling'], array_map(static fn (Session $s): ?string => $s->sport, $activity->sessions));
        self::assertSame([[0, 9], [1000, 1009]], array_map(self::span(...), $activity->sessions));
        // What describes the file as a whole comes from the first one.
        self::assertEquals(self::at(0), $activity->timeCreated);
    }

    // --- Helpers -------------------------------------------------------------

    private static function at(int $offset): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . (self::T0 + $offset));
    }

    /** @param Message|list<Message> ...$messages */
    private static function activity(Message|array ...$messages): Activity
    {
        $all = [new Message(0, 'file_id', ['type' => 'activity'])];
        foreach ($messages as $m) {
            array_push($all, ...(is_array($m) ? $m : [$m]));
        }
        return ActivityReader::buildFrom($all);
    }

    /** @return list<Message> one record per second, 1 m apart */
    private static function records(int $from, int $to): array
    {
        return array_map(
            static fn (int $t): Message => new Message(20, 'record', ['timestamp' => self::at($t), 'distance' => (float) $t]),
            range($from, $to),
        );
    }

    private static function lap(int $start, float $elapsed): Message
    {
        return new Message(19, 'lap', ['start_time' => self::at($start), 'total_elapsed_time' => $elapsed]);
    }

    private static function session(int $start, float $elapsed, string $sport): Message
    {
        return new Message(18, 'session', ['start_time' => self::at($start), 'total_elapsed_time' => $elapsed, 'sport' => $sport]);
    }

    /** @return array{int, int} first and last recorded second, with all the seconds in between */
    private static function span(Session|Lap $part): array
    {
        $times = array_map(static fn (Record $r): int => (int) $r->timestamp?->getTimestamp() - self::T0, $part->records);
        if ($times === []) {
            self::fail('no records');
        }
        $span = [min($times), max($times)];
        self::assertSame(range(...$span), $times, 'every second exactly once');
        return $span;
    }

    private static function fitFile(string $type, int $start, string $sport): string
    {
        $w = new Writer()->add('file_id', ['type' => $type, 'manufacturer' => 'garmin', 'time_created' => self::at($start)]);
        for ($i = 0; $i < 10; $i++) {
            $w->add('record', ['timestamp' => self::at($start + $i), 'heart_rate' => 120]);
        }
        return $w->add('session', ['start_time' => self::at($start), 'total_elapsed_time' => 9.5, 'sport' => $sport])->toBytes();
    }

    private function writeTemp(string $bytes): string
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'fit');
        file_put_contents($this->path, $bytes);
        return $this->path;
    }
}
