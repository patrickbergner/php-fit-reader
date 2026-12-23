<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Geo;

use Emontis\FitReader\Geo\BoundingBox;
use PHPUnit\Framework\TestCase;

final class BoundingBoxTest extends TestCase
{
    public function testFromPointsComputesMinAndMax(): void
    {
        $box = BoundingBox::fromPoints([
            [52.50, 13.40],
            [52.52, 13.35],
            [52.48, 13.38],
        ]);

        self::assertNotNull($box);
        self::assertSame(52.48, $box->minLat);
        self::assertSame(52.52, $box->maxLat);
        self::assertSame(13.35, $box->minLng);
        self::assertSame(13.40, $box->maxLng);
    }

    public function testCenterIsTheMidpoint(): void
    {
        $box    = BoundingBox::fromPoints([[52.0, 13.0], [54.0, 15.0]]);
        $center = $box?->center();

        self::assertNotNull($center);
        self::assertSame(53.0, $center->lat);
        self::assertSame(14.0, $center->lng);
    }

    public function testEmptyPointsReturnNull(): void
    {
        self::assertNull(BoundingBox::fromPoints([]));
    }

    public function testSinglePointIsADegenerateBox(): void
    {
        $box = BoundingBox::fromPoints([[52.5, 13.37]]);

        self::assertNotNull($box);
        self::assertSame($box->minLat, $box->maxLat);
        self::assertSame($box->minLng, $box->maxLng);
        self::assertEquals(52.5, $box->center()->lat);
        self::assertEquals(13.37, $box->center()->lng);
    }

    public function testTrackAcrossThe180thMeridianGetsANarrowBox(): void
    {
        $box = BoundingBox::fromPoints([[-17.0, 179.5], [-16.9, -180.0], [-16.8, -179.0]]);

        self::assertNotNull($box);
        self::assertSame(179.5, $box->minLng);
        self::assertSame(181.0, $box->maxLng, 'east of the meridian, longitudes go on counting');
        self::assertSame(-179.75, $box->center()->lng, 'the center is an ordinary longitude again');
        self::assertEqualsWithDelta(-16.9, $box->center()->lat, 1e-9);
    }

    /** Only the shorter way around the globe counts, even for tracks far from the meridian. */
    public function testBoxTakesTheShorterWayAroundTheGlobe(): void
    {
        $pacific = BoundingBox::fromPoints([[35.7, 139.7], [21.3, -157.9], [37.8, -122.4]]);
        self::assertNotNull($pacific);
        self::assertSame(139.7, $pacific->minLng);
        self::assertEqualsWithDelta(237.6, $pacific->maxLng, 1e-9);

        $atlantic = BoundingBox::fromPoints([[37.8, -122.4], [51.5, -0.1]]);
        self::assertNotNull($atlantic);
        self::assertSame(-122.4, $atlantic->minLng);
        self::assertSame(-0.1, $atlantic->maxLng);
    }
}
