<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Util;

use Emontis\FitReader\FitReader;
use Emontis\FitReader\Util\SyntheticFit\Writer;
use PHPUnit\Framework\TestCase;

/** The fixtures are only worth something if they say what the scenarios mean. */
final class SyntheticFitWriterTest extends TestCase
{
    /** FIT has 16 local message types, so the 17th message shape redefines the first one. */
    public function testMoreShapesThanLocalTypesRoundTrip(): void
    {
        $shapes = [
            'heart_rate', 'cadence', 'power', 'distance', 'speed', 'temperature', 'grade', 'resistance', 'calories',
            'gps_accuracy', 'stance_time', 'vertical_ratio', 'step_length', 'zone', 'cycles', 'respiration_rate',
            'altitude', 'depth',
        ];
        $written = [];
        foreach ([...$shapes, ...$shapes, 'heart_rate', 'depth'] as $i => $field) {
            $written[] = [$field => $i + 1];
        }

        self::assertEquals($written, self::roundTrip($written));
    }

    /** In floating point 0.29 × 100 is a little less than 29. */
    public function testScaledValuesAreRounded(): void
    {
        $written = [];
        for ($cm = 0; $cm < 1000; $cm++) {
            $written[] = ['distance' => $cm / 100];
        }

        self::assertEquals($written, self::roundTrip($written));
    }

    /**
     * @param list<array<string, int|float>> $records
     * @return list<array<string|int, mixed>>
     */
    private static function roundTrip(array $records): array
    {
        $w = new Writer();
        foreach ($records as $fields) {
            $w->add('record', $fields);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'fit');
        try {
            $w->writeTo($path);
            $read = [];
            foreach (FitReader::messages($path) as $m) {
                $read[] = $m->fields;
            }
            return $read;
        } finally {
            @unlink($path);
        }
    }
}
