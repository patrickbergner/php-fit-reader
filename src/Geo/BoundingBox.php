<?php

declare(strict_types=1);

namespace Emontis\FitReader\Geo;

use Emontis\FitReader\Value\GeoPoint;

/**
 * Axis-aligned geographic bounding box of a set of points — the minimal
 * `lat`/`lng` rectangle that contains them all.
 *
 * `minLng` is always the western and `maxLng` the eastern edge. A box that
 * crosses the 180° meridian has a `maxLng` above 180 (179.9 … 180.1 rather than
 * -179.9 … 179.9), the form `fitBounds` takes for it.
 *
 * This is the framing primitive map providers ask for: a static-image API
 * needs it to pick a center and zoom, a web map (Leaflet/MapLibre/OpenLayers)
 * passes it straight to `fitBounds`. Build it from a track with
 * {@see fromPoints()} (or {@see \Emontis\FitReader\FitReader::trackBounds()}).
 */
final readonly class BoundingBox
{
    public function __construct(
        public float $minLat,
        public float $minLng,
        public float $maxLat,
        public float $maxLng,
    ) {
    }

    /**
     * @param list<array{0: float, 1: float}> $points  lat,lng pairs.
     * @return self|null  Null when $points is empty (no box to compute).
     */
    public static function fromPoints(array $points): ?self
    {
        if ($points === []) {
            return null;
        }

        [$minLat, $minLng] = $points[0];
        $maxLat = $minLat;
        $maxLng = $minLng;
        foreach ($points as [$lat, $lng]) {
            if ($lat < $minLat) $minLat = $lat;
            if ($lat > $maxLat) $maxLat = $lat;
            if ($lng < $minLng) $minLng = $lng;
            if ($lng > $maxLng) $maxLng = $lng;
        }
        if ($maxLng - $minLng > 180.0) {
            [$minLng, $maxLng] = self::narrowestLngRange(array_column($points, 1));
        }

        return new self($minLat, $minLng, $maxLat, $maxLng);
    }

    /** Geometric center of the box, with its longitude always within ±180°. */
    public function center(): GeoPoint
    {
        $lng = ($this->minLng + $this->maxLng) / 2.0;
        return new GeoPoint(
            ($this->minLat + $this->maxLat) / 2.0,
            $lng > 180.0 ? $lng - 360.0 : $lng,
        );
    }

    /**
     * The smallest west → east range around the globe that holds every
     * longitude: all of it but the widest empty stretch between two neighbors.
     *
     * @param non-empty-list<float> $lngs
     * @return array{0: float, 1: float}
     */
    private static function narrowestLngRange(array $lngs): array
    {
        sort($lngs);
        $last = count($lngs) - 1;
        // The stretch that spans the 180° meridian, from the easternmost point
        // on to the westernmost one; leaving it out gives the ordinary box.
        $widest = $lngs[0] + 360.0 - $lngs[$last];
        $range  = [$lngs[0], $lngs[$last]];
        for ($i = 1; $i <= $last; $i++) {
            if ($lngs[$i] - $lngs[$i - 1] > $widest) {
                $widest = $lngs[$i] - $lngs[$i - 1];
                $range  = [$lngs[$i], $lngs[$i - 1] + 360.0];
            }
        }
        return $range;
    }
}
