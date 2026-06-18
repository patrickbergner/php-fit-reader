<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\FitReader;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end pause handling: the committed synthetic fixtures carry `timer`
 * stop/start events, so decoding them must surface paused spans on the session
 * and the normalizer must collapse each pause rather than forward-fill it.
 */
final class PauseHandlingTest extends TestCase
{
    private const SAMPLE_DIR = __DIR__ . '/../../../resources/samples/default';

    private static function fixture(string $name): string
    {
        $path = self::SAMPLE_DIR . '/' . $name;
        if (!is_file($path)) {
            self::markTestSkipped("Fixture not found: {$path} (run bin/generate-default-samples)");
        }
        return $path;
    }

    /**
     * paused-long-gap: 600 s riding, an 1800 s timer pause, then more riding.
     * The normalized timeline must drop the pause (one row per recorded second)
     * instead of bridging it (which would roughly double the row count), and the
     * timer span must be honored.
     */
    public function testLongTimerPauseIsCollapsed(): void
    {
        $session = FitReader::activity(self::fixture('paused-long-gap.fit'))->sessions[0];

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
        $session = FitReader::activity(self::fixture('commute-with-autopause.fit'))->sessions[0];

        self::assertCount(3, $session->pausedSpans);
        self::assertSame(count($session->records), count($session->recordsNormalized()));
    }
}
