<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\FitReader;
use Emontis\FitReader\Util\SyntheticFit\Scenarios;
use Emontis\FitReader\Util\SyntheticFit\Writer;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end pause handling: the synthetic scenarios carry `timer` stop/start
 * events, so decoding them must surface paused spans on the session and the
 * normalizer must collapse each pause rather than forward-fill it.
 *
 * The FIT is generated in memory from the same {@see Scenarios} that produce the
 * committed `samples/default` fixtures, so this stays a pure unit test with no
 * dependency on the (Git LFS-tracked) binary fixtures.
 */
final class PauseHandlingTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /** Decode a scenario's FIT bytes via a throwaway temp file. */
    private function fit(Writer $w): string
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'fit');
        file_put_contents($this->path, $w->toBytes());
        return $this->path;
    }

    /**
     * paused-long-gap: 600 s riding, an 1800 s timer pause, then more riding.
     * The normalized timeline must drop the pause (one row per recorded second)
     * instead of bridging it (which would roughly double the row count), and the
     * timer span must be honored.
     */
    public function testLongTimerPauseIsCollapsed(): void
    {
        $session = FitReader::activity($this->fit(Scenarios::pausedLongGap()))->sessions[0];

        self::assertCount(1, $session->pausedSpans, 'one timer stop/start span expected');

        $raw  = count($session->records);
        $norm = $session->recordsNormalized();
        self::assertSame($raw, count($norm), 'collapsed timeline keeps one row per recorded second');

        // A continuous fill would span the full wall clock (first..last second),
        // which is strictly longer than the collapsed timeline.
        $first = $session->records[0]->timestamp?->getTimestamp() ?? 0;
        $last  = $session->records[$raw - 1]->timestamp?->getTimestamp() ?? 0;
        self::assertLessThan($last - $first + 1, count($norm), 'pause is collapsed, not filled');

        // active_seconds is the contiguous row index; elapsed_seconds is real
        // wall-clock and therefore jumps ahead of it across the collapsed pause.
        $lastRow = $norm[count($norm) - 1];
        self::assertSame(count($norm) - 1, $lastRow->field('active_seconds'));
        self::assertGreaterThan($lastRow->field('active_seconds'), $lastRow->field('elapsed_seconds'));
    }

    /**
     * commute-with-autopause: four ride legs split by three 90 s stops, each
     * flagged with timer events. All three collapse, so the normalized row count
     * matches the recorded-second count rather than the wall-clock span.
     */
    public function testMultipleAutopausesAllCollapse(): void
    {
        $session = FitReader::activity($this->fit(Scenarios::commuteWithAutopause()))->sessions[0];

        self::assertCount(3, $session->pausedSpans);
        self::assertSame(count($session->records), count($session->recordsNormalized()));
    }
}
