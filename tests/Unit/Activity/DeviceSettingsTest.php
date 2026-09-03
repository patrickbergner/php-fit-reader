<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Activity;

use Emontis\FitReader\Activity\ActivityReader;
use Emontis\FitReader\Message\Message;
use PHPUnit\Framework\TestCase;

/**
 * The athlete settings a file was recorded against: `zones_target` in the
 * header region, and one `time_in_zone` per lap plus one per session written
 * after the record block. Devices keep the latter current while leaving
 * `zones_target` stale or blank, so both have to survive the read.
 */
final class DeviceSettingsTest extends TestCase
{
    public function testZonesTargetAndSessionTimeInZoneAreCollected(): void
    {
        $activity = ActivityReader::buildFrom($this->messages());

        self::assertSame(241, $activity->deviceSettings['functional_threshold_power'] ?? null);

        $session = $activity->sessions[0];
        self::assertNotNull($session->timeInZone);
        self::assertSame(186, $session->timeInZone['max_heart_rate']);
        self::assertSame(163, $session->timeInZone['threshold_heart_rate']);
        self::assertSame(65, $session->timeInZone['resting_heart_rate']);
        self::assertSame(332, $session->timeInZone['functional_threshold_power']);
    }

    public function testLapScopedTimeInZoneIsNotMistakenForTheSessionOne(): void
    {
        $messages = $this->messages();
        // Only the lap-scoped message survives: there is nothing to pair with
        // the session, and guessing would attach a single lap's zones to it.
        $messages = array_values(array_filter(
            $messages,
            static fn (Message $m): bool => $m->name !== 'time_in_zone'
                || ($m->fields['reference_mesg'] ?? null) === 'lap',
        ));

        self::assertNull(ActivityReader::buildFrom($messages)->sessions[0]->timeInZone);
    }

    public function testFileWithoutDeviceSettingsReadsCleanly(): void
    {
        $messages = array_values(array_filter(
            $this->messages(),
            static fn (Message $m): bool => !in_array($m->name, ['zones_target', 'time_in_zone'], true),
        ));

        $activity = ActivityReader::buildFrom($messages);
        self::assertNull($activity->deviceSettings);
        self::assertNull($activity->sessions[0]->timeInZone);
    }

    /** @return list<Message> */
    private function messages(): array
    {
        $start = $this->at(0);

        return [
            new Message(0, 'file_id', ['type' => 'activity', 'manufacturer' => 'garmin']),
            new Message(7, 'zones_target', [
                'functional_threshold_power' => 241,
                'threshold_heart_rate'       => 0,
            ]),
            new Message(20, 'record', ['timestamp' => $start, 'distance' => 0.0, 'enhanced_speed' => 2.5]),
            new Message(20, 'record', ['timestamp' => $this->at(60), 'distance' => 150.0, 'enhanced_speed' => 2.5]),
            new Message(19, 'lap', [
                'message_index'      => 0,
                'start_time'         => $start,
                'total_elapsed_time' => 60.0,
                'total_timer_time'   => 60.0,
            ]),
            new Message(18, 'session', [
                'message_index'      => 0,
                'start_time'         => $start,
                'total_elapsed_time' => 60.0,
                'total_timer_time'   => 60.0,
                'sport'              => 'running',
            ]),
            new Message(216, 'time_in_zone', [
                'reference_mesg'  => 'lap',
                'reference_index' => 0,
                'max_heart_rate'  => 999,
            ]),
            new Message(216, 'time_in_zone', [
                'reference_mesg'             => 'session',
                'reference_index'            => 0,
                'max_heart_rate'             => 186,
                'threshold_heart_rate'       => 163,
                'resting_heart_rate'         => 65,
                'functional_threshold_power' => 332,
            ]),
            new Message(34, 'activity', ['num_sessions' => 1, 'total_timer_time' => 60.0]),
        ];
    }

    private function at(int $offsetSeconds): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . (1700000000 + $offsetSeconds));
    }
}
