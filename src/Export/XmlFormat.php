<?php

declare(strict_types=1);

namespace Emontis\FitReader\Export;

/**
 * Value formatting shared by the XML exporters ({@see GpxWriter},
 * {@see KmlWriter}, {@see TcxWriter}).
 *
 * @internal
 */
final class XmlFormat
{
    /** A latitude or longitude; 8 decimals fully preserve the FIT semicircle resolution (~1 cm step). */
    public static function coord(float $degrees): string
    {
        return self::number($degrees, 8);
    }

    /** A number with at most $decimals decimals, always with a decimal point. */
    public static function number(float $v, int $decimals): string
    {
        // F, not f: the latter takes the decimal separator from the locale.
        $s = sprintf('%.' . $decimals . 'F', $v);
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s === '-0' ? '0' : $s;
    }

    /** A timestamp in UTC — the zone the trailing Z stands for — whatever its own time zone. */
    public static function time(\DateTimeInterface $t): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $t->getTimestamp());
    }

    /**
     * Text that can't break the document. FIT strings are fixed-size byte
     * fields: a name may end within a UTF-8 character or hold control
     * characters, and one such byte makes the whole file unreadable. Those
     * become U+FFFD; escaping markup is left to the XMLWriter.
     */
    public static function text(string $s): string
    {
        $flags = ENT_NOQUOTES | ENT_XML1;
        return htmlspecialchars_decode(
            htmlspecialchars($s, $flags | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8'),
            $flags,
        );
    }

    /** Any field value as element content; null when there is nothing to write. */
    public static function value(mixed $v): ?string
    {
        return match (true) {
            $v === null                      => null,
            is_string($v)                    => self::text($v),
            is_bool($v)                      => $v ? 'true' : 'false',
            is_int($v)                       => (string) $v,
            is_float($v)                     => is_finite($v) ? (string) $v : null,
            $v instanceof \DateTimeInterface => self::time($v),
            default                          => self::text((string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        };
    }

    /** A field name as an XML element name: `speed mph` → `speed_mph`. */
    public static function elementName(string $field): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $field);
        return preg_match('/^[A-Za-z_]/', $name) === 1 ? $name : '_' . $name;
    }
}
