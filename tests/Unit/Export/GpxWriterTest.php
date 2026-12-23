<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Export;

use Emontis\FitReader\Activity\Activity;
use Emontis\FitReader\Activity\Record;
use Emontis\FitReader\Activity\Session;
use Emontis\FitReader\Export\GpxWriter;
use Emontis\FitReader\FitReader;
use Emontis\FitReader\Value\GeoPoint;
use PHPUnit\Framework\TestCase;

final class GpxWriterTest extends TestCase
{
    /** Whatever the normalizer derives ends up in the file, in our own namespace and under its own name. */
    public function testEveryDerivedFieldIsExported(): void
    {
        $xpath = self::xpath(FitReader::activityToGpxString(self::activity(), normalize: [
            'derive' => [
                'speed_mph'      => FitReader::milesPerHourFromGps(),
                'effort'         => static fn (?Record $prev, Record $curr): float => 0.0625,
                '1st half'       => static fn (?Record $prev, Record $curr): bool => $prev === null,
                'nothing to say' => static fn (?Record $prev, Record $curr): mixed => null,
            ],
        ]));

        $extensions = [];
        foreach ($xpath->query('(//g:trkpt)[1]/g:extensions/fitr:*') ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $extensions[$node->localName] = $node->textContent;
            }
        }
        self::assertEqualsWithDelta(11.18, (float) ($extensions['speed_mph'] ?? 0), 0.02); // 5 m/s
        unset($extensions['speed_mph']);
        self::assertSame([
            'effort'          => '0.0625',
            '_1st_half'       => 'true',
            'active_seconds'  => '0',
            'elapsed_seconds' => '0',
        ], $extensions);
    }

    /** 0 is a sensor without contact, and the TrackPointExtension schema starts at 1. */
    public function testZeroHeartRateIsLeftOut(): void
    {
        $xpath = self::xpath(new GpxWriter()->toString(self::activity([0, 0, 121, 122])));

        self::assertSame('121 122', self::values($xpath, '//tpx:hr'));
        self::assertSame(4, (int) $xpath->evaluate('count(//g:trkpt)'));
        self::assertSame(2, (int) $xpath->evaluate('count(//g:extensions)'), 'no empty extensions either');
    }

    private static function values(\DOMXPath $xpath, string $query): string
    {
        $values = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            $values[] = $node instanceof \DOMNode ? $node->textContent : '';
        }
        return implode(' ', $values);
    }

    private static function xpath(string $xml): \DOMXPath
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml), 'GPX output must be well-formed XML');
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('g', GpxWriter::NS_GPX);
        $xpath->registerNamespace('tpx', GpxWriter::NS_GPX_TPX);
        $xpath->registerNamespace('fitr', GpxWriter::NS_FITR);
        return $xpath;
    }

    /** @param list<int> $heartRates one record per second, moving north at 5 m/s */
    private static function activity(array $heartRates = [120, 121, 122, 123]): Activity
    {
        $t0      = new \DateTimeImmutable('2026-06-04T08:00:00Z');
        $records = [];
        foreach ($heartRates as $i => $hr) {
            $records[] = new Record([
                'timestamp'  => $t0->modify("+{$i} seconds"),
                'position'   => new GeoPoint(52.51 + $i * 5 / 111195, 13.35),
                'heart_rate' => $hr,
            ]);
        }
        return new Activity([], null, [new Session(['sport' => 'running', 'start_time' => $t0], [], $records)], [], [], null);
    }
}
