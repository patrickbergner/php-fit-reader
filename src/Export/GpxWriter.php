<?php

declare(strict_types=1);

namespace Emontis\FitReader\Export;

use Emontis\FitReader\Activity\Activity;
use Emontis\FitReader\Activity\Record;
use Emontis\FitReader\Activity\Session;

/**
 * Converts an Activity into a GPX 1.1 document. One <trk> per session;
 * each session is a single <trkseg>. Sensor data is surfaced via the
 * standard Garmin `TrackPointExtension/v1` namespace (atemp, wtemp,
 * depth, hr, cad — emitted in schema order) plus a bare <power> element
 * which Strava / Garmin Connect / RideWithGPS all recognize. Derived fields
 * follow as sibling elements in our own `fitr` namespace, named after the
 * field: `speed_kmh`, `pace_min_per_km` and the normalizer's two counters
 * whenever the input records carry them, plus any passed to the constructor.
 *
 * The caller controls which records are written per session via the
 * `$resolveRecords` callback (`fn(Session): iterable<Record>`). Default
 * is the session's raw records — pass a {@see \Emontis\FitReader\Activity\ContinuousTimelineNormalizer}-backed
 * closure to get the historical behavior (1-second timeline with forward-
 * filled fields and GPS-derived `speed_kmh` / `pace_min_per_km`); see
 * {@see \Emontis\FitReader\FitReader::activityToGpx()} for the default recipe.
 */
final class GpxWriter
{
    public const NS_GPX     = 'http://www.topografix.com/GPX/1/1';
    public const NS_GPX_TPX = 'http://www.garmin.com/xmlschemas/TrackPointExtension/v1';
    /** Our own namespace for derived/custom fields that the GPX 1.1 XSD doesn't cover. */
    public const NS_FITR    = 'https://emontis.com/xmlschemas/fit-reader/v1';

    /** @var list<array{string, string}> record fields, each with the name of its `fitr` element */
    private array $derivedElements = [];

    /**
     * @param list<string> $derivedFields further record fields to write as `fitr` elements
     */
    public function __construct(array $derivedFields = [])
    {
        $fields = ['speed_kmh', 'pace_min_per_km', ...$derivedFields, 'active_seconds', 'elapsed_seconds'];
        foreach (array_unique($fields) as $field) {
            $this->derivedElements[] = [$field, XmlFormat::elementName($field)];
        }
    }

    /**
     * @param (callable(Session): iterable<Record>)|null $resolveRecords
     */
    public function toString(Activity $activity, ?string $name = null, ?callable $resolveRecords = null): string
    {
        $name = XmlFormat::text($name ?? $this->defaultName($activity));
        $resolveRecords ??= static fn (Session $s): array => $s->records;

        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('gpx');
        $xml->writeAttribute('version', '1.1');
        $xml->writeAttribute('creator', 'emontis/fit-reader');
        $xml->writeAttribute('xmlns', self::NS_GPX);
        $xml->writeAttribute('xmlns:gpxtpx', self::NS_GPX_TPX);
        $xml->writeAttribute('xmlns:fitr', self::NS_FITR);
        $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $xml->writeAttribute(
            'xsi:schemaLocation',
            self::NS_GPX . ' http://www.topografix.com/GPX/1/1/gpx.xsd ' .
            self::NS_GPX_TPX . ' http://www.garmin.com/xmlschemas/TrackPointExtensionv1.xsd',
        );

        $xml->startElement('metadata');
        $xml->writeElement('name', $name);
        $created = $activity->timeCreated;
        if ($created !== null) {
            $xml->writeElement('time', XmlFormat::time($created));
        }
        $xml->endElement();

        foreach ($activity->sessions as $i => $session) {
            $sport = $session->sport === null ? null : XmlFormat::text($session->sport);
            $xml->startElement('trk');
            $xml->writeElement(
                'name',
                sprintf('%s — session %d (%s)', $name, $i + 1, $sport ?? 'unknown'),
            );
            if ($sport !== null) {
                $xml->writeElement('type', $sport);
            }

            $xml->startElement('trkseg');
            foreach ($resolveRecords($session) as $record) {
                $pos = $record->position;
                if ($pos === null) {
                    continue;
                }
                $this->writeTrackPoint($xml, $record, $pos->lat, $pos->lng);
            }
            $xml->endElement(); // trkseg
            $xml->endElement(); // trk
        }

        $xml->endElement(); // gpx
        $xml->endDocument();
        return $xml->outputMemory();
    }

    /**
     * @param (callable(Session): iterable<Record>)|null $resolveRecords
     */
    public function writeFile(Activity $activity, string $path, ?string $name = null, ?callable $resolveRecords = null): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create GPX target directory: {$dir}");
        }
        $bytes = file_put_contents($path, $this->toString($activity, $name, $resolveRecords));
        if ($bytes === false) {
            throw new \RuntimeException("Cannot write GPX to: {$path}");
        }
    }

    private function writeTrackPoint(\XMLWriter $xml, Record $r, float $lat, float $lng): void
    {
        $xml->startElement('trkpt');
        $xml->writeAttribute('lat', XmlFormat::coord($lat));
        $xml->writeAttribute('lon', XmlFormat::coord($lng));

        $alt = $r->altitude;
        if ($alt !== null) {
            $xml->writeElement('ele', XmlFormat::number($alt, 2));
        }
        $ts = $r->timestamp;
        if ($ts !== null) {
            $xml->writeElement('time', XmlFormat::time($ts));
        }

        // TrackPointExtension v1 fields (atemp, wtemp, depth, hr, cad), then
        // <power> and the derived fields (speed, pace, the normalized-timeline
        // counters, …) as separate sibling extensions. wtemp isn't present in
        // the FIT record message so it's never emitted; the counters appear
        // only on normalized records. A heart rate of 0 means "no signal" and
        // isn't valid under the TrackPointExtension schema.
        $atemp   = $r->temperature;
        $depth   = $r->depth;
        $hr      = $r->heartRate > 0 ? $r->heartRate : null;
        $cad     = $r->cadence;
        $power   = $r->power;
        $derived = [];
        foreach ($this->derivedElements as [$field, $element]) {
            $value = XmlFormat::value($r->field($field));
            if ($value !== null) {
                $derived[] = [$element, $value];
            }
        }

        $hasTpx   = $atemp !== null || $depth !== null || $hr !== null || $cad !== null;
        $hasPower = $power !== null;
        if (!$hasTpx && !$hasPower && $derived === []) {
            $xml->endElement(); // trkpt
            return;
        }

        $xml->startElement('extensions');
        if ($hasTpx) {
            $xml->startElement('gpxtpx:TrackPointExtension');
            if ($atemp !== null) $xml->writeElement('gpxtpx:atemp', (string) $atemp);
            if ($depth !== null) $xml->writeElement('gpxtpx:depth', XmlFormat::number($depth, 2));
            if ($hr !== null)    $xml->writeElement('gpxtpx:hr',    (string) $hr);
            if ($cad !== null)   $xml->writeElement('gpxtpx:cad',   (string) $cad);
            $xml->endElement();
        }
        // Bare <power> intentionally lives in the default (GPX) namespace,
        // which technically violates the gpx.xsd extensions wildcard
        // (`namespace="##other"`). Strava, Garmin Connect, and RideWithGPS
        // all auto-import power from this exact element name + position,
        // so we accept the strict-validation warning in exchange for
        // interop. Our own derived fields go in NS_FITR — XSD-clean.
        if ($hasPower) {
            $xml->writeElement('power', (string) $power);
        }
        foreach ($derived as [$element, $value]) {
            $xml->writeElementNs('fitr', $element, null, $value);
        }
        $xml->endElement(); // extensions

        $xml->endElement(); // trkpt
    }

    private function defaultName(Activity $activity): string
    {
        $sport = isset($activity->sessions[0]) ? ($activity->sessions[0]->sport ?? 'activity') : 'activity';
        $when  = $activity->timeCreated?->format('Y-m-d H:i') ?? '';
        return trim(sprintf('%s %s', ucfirst($sport), $when));
    }
}
