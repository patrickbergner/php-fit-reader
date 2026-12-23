<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Export;

use Emontis\FitReader\Activity\Activity;
use Emontis\FitReader\Activity\Record;
use Emontis\FitReader\Activity\Session;
use Emontis\FitReader\FitReader;
use Emontis\FitReader\Value\GeoPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the GPX, KML and TCX exporters have in common. */
final class XmlExportTest extends TestCase
{
    /** @return iterable<string, array{\Closure(Activity): string}> */
    public static function exporters(): iterable
    {
        yield 'GPX' => [static fn (Activity $a): string => FitReader::activityToGpxString($a)];
        yield 'KML' => [static fn (Activity $a): string => FitReader::activityToKmlString($a)];
        yield 'TCX' => [static fn (Activity $a): string => FitReader::activityToTcxString($a)];
    }

    /**
     * An application that runs under, say, a German locale still has to get
     * `lat="52.5163"`, not `lat="52,5163"`.
     *
     * @param \Closure(Activity): string $export
     */
    #[DataProvider('exporters')]
    public function testNumbersDoNotDependOnTheLocale(\Closure $export): void
    {
        $activity = self::sampleActivity();
        $expected = $export($activity);
        self::assertStringContainsString('52.5163', $expected);

        $before = setlocale(LC_NUMERIC, '0');
        self::assertIsString($before);
        try {
            setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE.utf8', 'de_DE', 'de-DE', 'fr_FR.UTF-8', 'fr_FR.utf8');
            if (localeconv()['decimal_point'] !== ',') {
                self::markTestSkipped('No locale with a decimal comma is installed.');
            }
            self::assertSame($expected, $export($activity));
        } finally {
            setlocale(LC_NUMERIC, $before);
        }
    }

    /**
     * The exports state times in UTC, so records in another time zone have to
     * be converted, not just labelled with a Z.
     *
     * @param \Closure(Activity): string $export
     */
    #[DataProvider('exporters')]
    public function testTimesAreConvertedToUtc(\Closure $export): void
    {
        $xml = $export(self::sampleActivity(timeZone: '+02:00'));

        self::assertStringContainsString('2026-06-04T08:00:00Z', $xml);
        self::assertStringNotContainsString('T10:00:00', $xml);
    }

    /** @return iterable<string, array{\Closure(Activity): string, string, string}> */
    public static function unprintableNames(): iterable
    {
        foreach (self::exporters() as $format => [$export]) {
            yield "{$format}, cut off within a character" => [$export, "Fenix M\xC3", "Fenix M\u{FFFD}"];
            yield "{$format}, not UTF-8"                  => [$export, "V\xE9lo", "V\u{FFFD}lo"];
            yield "{$format}, control character"          => [$export, "Edge\x01 530", "Edge\u{FFFD} 530"];
            yield "{$format}, markup"                     => [$export, 'A & B <1> &amp;', 'A & B <1> &amp;'];
        }
    }

    /**
     * Names come from fixed-size byte fields. One bad byte in them must not make
     * the document unreadable.
     *
     * @param \Closure(Activity): string $export
     */
    #[DataProvider('unprintableNames')]
    public function testAnyNameGivesAReadableDocument(\Closure $export, string $name, string $expected): void
    {
        // GPX and KML take their title from the sport, TCX the device name.
        $xml = $export(self::sampleActivity(name: $name));

        $doc = new \DOMDocument();
        self::assertTrue(@$doc->loadXML($xml), 'must be well-formed XML');
        self::assertStringContainsString($expected, $doc->textContent);
    }

    private static function sampleActivity(string $timeZone = 'UTC', string $name = 'running'): Activity
    {
        $t0      = new \DateTimeImmutable('2026-06-04T08:00:00Z')->setTimezone(new \DateTimeZone($timeZone));
        $records = [
            new Record(['timestamp' => $t0, 'position' => new GeoPoint(52.5163, 13.3777), 'altitude' => 34.5, 'distance' => 0.0]),
            new Record(['timestamp' => $t0->modify('+1 sec'), 'position' => new GeoPoint(52.51634, 13.37775), 'altitude' => 34.75, 'distance' => 3.25]),
        ];
        return new Activity(
            ['time_created' => $t0, 'product_name' => $name],
            null,
            [new Session(['sport' => $name, 'start_time' => $t0, 'total_distance' => 1234.56], [], $records)],
            [],
            [],
            null,
        );
    }
}
