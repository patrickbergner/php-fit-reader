<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Protocol;

use Emontis\FitReader\FitReader;
use Emontis\FitReader\Protocol\BaseType;
use Emontis\FitReader\Util\SyntheticFit\Writer;
use PHPUnit\Framework\TestCase;

final class DeveloperFieldsTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    public function testDeveloperFieldsResolveByNameWithScale(): void
    {
        $t0 = new \DateTimeImmutable('2026-06-01T08:00:00+00:00');

        $bytes = new Writer()
            ->add('file_id', [
                'type'          => 'activity',
                'manufacturer'  => 'garmin',
                'product'       => 1,
                'serial_number' => 1,
                'time_created'  => $t0,
            ])
            // field_description messages must precede the data that uses them.
            ->add('field_description', [
                'developer_data_index'    => 0,
                'field_definition_number' => 0,
                'fit_base_type_id'        => 'uint16',
                'field_name'              => 'Stryd Power',
                'units'                   => 'Watts',
            ])
            ->add('field_description', [
                'developer_data_index'    => 0,
                'field_definition_number' => 1,
                'fit_base_type_id'        => 'uint16',
                'field_name'              => 'Leg Spring Stiffness',
                'scale'                   => 100,
                'units'                   => 'kN/m',
            ])
            ->addWithDeveloperFields(
                'record',
                ['timestamp' => $t0, 'heart_rate' => 150],
                [
                    ['fieldNum' => 0, 'devDataIndex' => 0, 'baseType' => BaseType::Uint16, 'value' => 285],
                    ['fieldNum' => 1, 'devDataIndex' => 0, 'baseType' => BaseType::Uint16, 'value' => 1050],
                ],
            )
            ->add('session', [
                'start_time'         => $t0,
                'total_elapsed_time' => 1.0,
                'sport'              => 'running',
            ])
            ->toBytes();

        $record = FitReader::activity($this->writeTemp($bytes))->sessions[0]->records[0];

        // Native field still decodes alongside.
        self::assertSame(150, $record->heartRate);
        // Developer fields resolve to their declared names…
        self::assertSame(285, $record->developerField('Stryd Power'));
        // …with the field_description scale applied (1050 / 100).
        self::assertSame(10.5, $record->developerField('Leg Spring Stiffness'));
        // Unknown developer field → default.
        self::assertNull($record->developerField('Nope'));
    }

    public function testUndescribedDeveloperFieldFallsBackToRawBytes(): void
    {
        $t0 = new \DateTimeImmutable('2026-06-01T08:00:00+00:00');

        $bytes = new Writer()
            ->add('file_id', [
                'type' => 'activity', 'manufacturer' => 'garmin',
                'product' => 1, 'serial_number' => 1, 'time_created' => $t0,
            ])
            ->addWithDeveloperFields(
                'record',
                ['timestamp' => $t0, 'heart_rate' => 140],
                [['fieldNum' => 7, 'devDataIndex' => 0, 'baseType' => BaseType::Uint16, 'value' => 42]],
            )
            ->add('session', ['start_time' => $t0, 'total_elapsed_time' => 1.0, 'sport' => 'running'])
            ->toBytes();

        $record = FitReader::activity($this->writeTemp($bytes))->sessions[0]->records[0];

        self::assertSame(140, $record->heartRate);
        // No field_description ⇒ the value stays as raw bytes under dev_field_N.
        self::assertNull($record->developerField('whatever'));
        self::assertIsString($record->field('dev_field_7'));
    }

    private function writeTemp(string $bytes): string
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'fit');
        file_put_contents($this->path, $bytes);
        return $this->path;
    }

    /**
     * Apps name their fields as they like, `heart_rate` and even `timestamp`
     * included. That must not touch the native fields.
     */
    public function testDeveloperFieldNamedLikeANativeOneLeavesTheNativeOneAlone(): void
    {
        $t0      = new \DateTimeImmutable('2026-06-01T08:00:00+00:00');
        $writer  = self::describedFields([[0, 0, 'heart_rate'], [0, 1, 'timestamp'], [0, 2, 'position']])
            ->addWithDeveloperFields(
                'record',
                ['timestamp' => $t0, 'heart_rate' => 150, 'position_lat' => 52.5, 'position_long' => 13.4],
                [self::devField(0, 0, 91), self::devField(0, 1, 7), self::devField(0, 2, 8)],
            )
            ->add('record', ['timestamp' => $t0->modify('+1 sec'), 'heart_rate' => 151]);
        $session = FitReader::activity($this->writeTemp(self::finished($writer, $t0)))->sessions[0];
        $record  = $session->records[0];

        self::assertSame(150, $record->heartRate);
        self::assertEquals($t0, $record->timestamp);
        self::assertEqualsWithDelta(52.5, $record->position->lat ?? 0.0, 1e-6);

        self::assertSame(91, $record->developerField('heart_rate'));
        self::assertSame(7, $record->developerField('timestamp'));
        self::assertSame(8, $record->developerField('position'));
        self::assertSame(91, $record->field('dev_heart_rate'));

        // A record without the developer field doesn't pass off the native one.
        self::assertSame(151, $session->records[1]->field('heart_rate'));
        self::assertNull($session->records[1]->developerField('heart_rate'));

        // Normalized records are searched the same way.
        self::assertSame(91, $session->recordsNormalized()[1]->developerField('heart_rate'));
        self::assertSame(151, $session->recordsNormalized()[1]->heartRate);
    }

    public function testFieldsOfSeveralAppsWithTheSameNameAreAllKept(): void
    {
        $t0     = new \DateTimeImmutable('2026-06-01T08:00:00+00:00');
        $writer = self::describedFields([[0, 0, 'Power'], [1, 0, 'Power'], [1, 5, 'Power']])
            ->addWithDeveloperFields('record', ['timestamp' => $t0], [
                self::devField(0, 0, 11),
                self::devField(1, 0, 22),
                self::devField(1, 5, 33),
                self::devField(0, 9, 44), // never described, and
                self::devField(1, 9, 55), // neither is the other app's number 9
            ]);
        $record = FitReader::activity($this->writeTemp(self::finished($writer, $t0)))->sessions[0]->records[0];

        self::assertSame(11, $record->developerField('Power'));
        self::assertSame(22, $record->developerField('dev_1_Power'));
        self::assertSame(33, $record->developerField('dev_1_Power_5'));
        self::assertSame(pack('v', 44), $record->developerField('dev_field_9'));
        self::assertSame(pack('v', 55), $record->developerField('dev_1_field_9'));
    }

    /** Sessions commonly repeat the name of a record field, under another number. That is no clash. */
    public function testSameNameInAnotherKindOfMessageIsNoClash(): void
    {
        $t0     = new \DateTimeImmutable('2026-06-01T08:00:00+00:00');
        $writer = self::describedFields([[0, 0, 'Form Power'], [0, 1, 'Form Power']])
            ->addWithDeveloperFields('record', ['timestamp' => $t0], [self::devField(0, 0, 70)])
            ->addWithDeveloperFields('session', ['start_time' => $t0, 'total_elapsed_time' => 1.0], [self::devField(0, 1, 72)]);
        $session = FitReader::activity($this->writeTemp($writer->toBytes()))->sessions[0];

        self::assertSame(70, $session->records[0]->developerField('Form Power'));
        self::assertSame(72, $session->field('Form Power'));
    }

    /** Scaled fields are floats, whole numbers and the elements of an array included. */
    public function testScaleAppliesToArraysAndWholeNumbers(): void
    {
        $t0     = new \DateTimeImmutable('2026-06-01T08:00:00+00:00');
        $writer = self::describedFields([[0, 0, 'Zones'], [0, 1, 'Stiffness']], scale: 10)
            ->addWithDeveloperFields('record', ['timestamp' => $t0], [
                self::devField(0, 0, [105, 220, 0xFFFF]),
                self::devField(0, 1, 100),
            ]);
        $record = FitReader::activity($this->writeTemp(self::finished($writer, $t0)))->sessions[0]->records[0];

        self::assertSame([10.5, 22.0, null], $record->developerField('Zones'));
        self::assertSame(10.0, $record->developerField('Stiffness'));
    }

    /**
     * A writer with the file_id and a field_description per developer field.
     *
     * @param list<array{int, int, string}> $fields developer index, field number, name
     */
    private static function describedFields(array $fields, ?int $scale = null): Writer
    {
        $w = new Writer()->add('file_id', ['type' => 'activity', 'manufacturer' => 'garmin']);
        foreach ($fields as [$app, $number, $name]) {
            $w->add('field_description', [
                'developer_data_index'    => $app,
                'field_definition_number' => $number,
                'fit_base_type_id'        => 'uint16',
                'field_name'              => $name,
                'scale'                   => $scale,
            ]);
        }
        return $w;
    }

    /**
     * @param int|list<int> $value
     * @return array{fieldNum: int, devDataIndex: int, baseType: BaseType, value: int|list<int>}
     */
    private static function devField(int $app, int $number, int|array $value): array
    {
        return ['fieldNum' => $number, 'devDataIndex' => $app, 'baseType' => BaseType::Uint16, 'value' => $value];
    }

    private static function finished(Writer $w, \DateTimeImmutable $t0): string
    {
        return $w->add('session', ['start_time' => $t0, 'total_elapsed_time' => 1.0, 'sport' => 'running'])->toBytes();
    }
}
