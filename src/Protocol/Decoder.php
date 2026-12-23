<?php

declare(strict_types=1);

namespace Emontis\FitReader\Protocol;

use Emontis\FitReader\Exception\CrcMismatchException;
use Emontis\FitReader\Exception\InvalidFileException;
use Emontis\FitReader\Io\BinaryStream;
use Emontis\FitReader\Message\Message;
use Emontis\FitReader\Message\MessageKind;
use Emontis\FitReader\Profile\FieldDef;
use Emontis\FitReader\Profile\Profile;
use Emontis\FitReader\Value\FitTimestamp;
use Emontis\FitReader\Value\GeoPoint;
use Emontis\FitReader\Value\Semicircles;
use Emontis\FitReader\Value\ValueDecoder;

/**
 * Streaming FIT decoder. Public API:
 *
 *     foreach (new Decoder($stream)->messages() as $message) { … }
 *
 * Yields profile-resolved Message objects. Verifies header and file CRC. FIT
 * files may be chained back to back in one stream: messages() runs through all
 * of them, files() keeps them apart.
 */
final class Decoder
{
    private const COMPRESSED_TIMESTAMP_FIELD_NUM = 253;
    private const FIELD_DESCRIPTION_GLOBAL_NUM   = 206;

    /**
     * Profile types whose named values are bits, masks, offsets or range limits
     * within a number, not labels for a whole one. A left_right_balance of 128
     * is "0 %, right side", not the word "right" — so these stay integers.
     */
    private const FLAG_TYPES = [
        'activity_class', 'ant_channel_id', 'attitude_validity', 'auto_activity_detect',
        'connectivity_capabilities', 'course_capabilities', 'file_flags',
        'language_bits_0', 'language_bits_1', 'language_bits_2', 'language_bits_3', 'language_bits_4',
        'left_right_balance', 'left_right_balance_100', 'local_date_time', 'message_index',
        'sport_bits_0', 'sport_bits_1', 'sport_bits_2', 'sport_bits_3', 'sport_bits_4', 'sport_bits_5', 'sport_bits_6',
        'supported_exd_screen_layouts', 'user_local_id', 'workout_capabilities', 'workout_hr', 'workout_power',
    ];

    /**
     * Developer (Connect IQ) field descriptions seen so far in the current
     * file, keyed "developerDataIndex:fieldDefNumber".
     *
     * @var array<string, array{name: ?string, baseType: BaseType, scale: ?int, offset: ?int, units: ?string}>
     */
    private array $devFieldDescriptions = [];

    /**
     * Keys given to developer fields so far, per global message number and
     * "developerDataIndex:fieldDefNumber" — see {@see devFieldKey()}.
     *
     * @var array<int, array<string, string>>
     */
    private array $devFieldKeys = [];

    public function __construct(
        private readonly BinaryStream $stream,
        private readonly bool $verifyCrc = true,
        private readonly bool $strict = false,
    ) {
    }

    /**
     * Every message in the stream, file after file. Returns the header of the
     * first file.
     *
     * @return \Generator<int, Message, mixed, ?FileHeader>
     */
    public function messages(): \Generator
    {
        $header = null;
        foreach ($this->files() as $messages) {
            foreach ($messages as $message) {
                yield $message;
            }
            $header ??= $messages->getReturn();
        }
        return $header;
    }

    /**
     * The files chained in the stream, each as a generator of its messages.
     * Messages left unread are skipped when moving on to the next file.
     *
     * @return \Generator<int, \Generator<int, Message, mixed, FileHeader>>
     */
    public function files(): \Generator
    {
        do {
            $messages = $this->fileMessages();
            yield $messages;
            while ($messages->valid()) {
                $messages->next();
            }
            // Whatever follows a file is either the header of another one or
            // no FIT data at all (padding, say), which is ignored.
        } while (substr($this->stream->peek(12), 8) === '.FIT');
    }

    /** @return \Generator<int, Message, mixed, FileHeader> */
    private function fileMessages(): \Generator
    {
        // Nothing carries over from one file to the next.
        $this->stream->runningCrc()->reset();
        $this->devFieldDescriptions = [];
        $this->devFieldKeys         = [];

        $header   = FileHeader::readFrom($this->stream, $this->verifyCrc);
        $dataEnd  = $this->stream->position() + $header->dataSize;
        $defs     = []; // localType => MessageDefinition
        $lastTs   = null; // int|null — seconds since FIT epoch

        while ($this->stream->position() < $dataEnd) {
            $headerByte = $this->stream->u8();
            $rh         = RecordHeader::parse($headerByte);

            if ($rh->isDefinition) {
                $defs[$rh->localType] = $this->readDefinition($rh);
                continue;
            }

            if (!isset($defs[$rh->localType])) {
                throw new InvalidFileException(
                    "Data message with no prior definition for local type {$rh->localType} at byte {$this->stream->position()}"
                );
            }
            $def = $defs[$rh->localType];

            [$message, $newTs] = $this->readDataMessage($def, $rh, $lastTs);
            if ($newTs !== null) {
                $lastTs = $newTs;
            }
            if ($def->globalNum === self::FIELD_DESCRIPTION_GLOBAL_NUM) {
                $this->registerFieldDescription($message);
            }
            yield $message;
        }

        // Trailing 2-byte file CRC — read WITHOUT updating the running CRC.
        if ($this->verifyCrc) {
            $expected = $this->stream->runningCrc()->value();
            $crcBytes = $this->stream->readRaw(2);
            $actual   = ord($crcBytes[0]) | (ord($crcBytes[1]) << 8);
            if ($actual !== $expected) {
                throw new CrcMismatchException('file', $expected, $actual);
            }
        } else {
            // Nobody looks at it, so it may just as well be missing.
            $this->stream->readRaw(strlen($this->stream->peek(2)));
        }

        return $header;
    }

    private function readDefinition(RecordHeader $rh): MessageDefinition
    {
        $reserved = $this->stream->u8();
        $arch     = $this->stream->u8();
        $littleEndian = $arch === 0;
        $globalNum = $littleEndian ? $this->stream->u16Le() : $this->stream->u16Be();
        $numFields = $this->stream->u8();

        $fields = [];
        for ($i = 0; $i < $numFields; $i++) {
            $defNum = $this->stream->u8();
            $size   = $this->stream->u8();
            $type   = $this->stream->u8();
            $bt     = BaseType::tryFromByte($type);
            if ($bt === null) {
                if ($this->strict) {
                    throw new InvalidFileException("Unknown base type 0x" . dechex($type));
                }
                // Treat unknown types as opaque bytes so we can keep going.
                $bt = BaseType::Byte;
            }
            $fields[] = new FieldDefinition($defNum, $size, $bt);
        }

        $devFields = [];
        if ($rh->hasDeveloperData) {
            $numDev = $this->stream->u8();
            for ($i = 0; $i < $numDev; $i++) {
                $devFields[] = new DevFieldDefinition(
                    $this->stream->u8(),
                    $this->stream->u8(),
                    $this->stream->u8(),
                );
            }
        }

        return new MessageDefinition(
            localType: $rh->localType,
            littleEndian: $littleEndian,
            globalNum: $globalNum,
            fields: $fields,
            devFields: $devFields,
        );
    }

    /**
     * @return array{0: Message, 1: ?int}  message + new lastTs (if any)
     */
    private function readDataMessage(MessageDefinition $def, RecordHeader $rh, ?int $lastTs): array
    {
        $messageDef = Profile::message($def->globalNum);
        $fields     = [];
        $newTs      = null;

        // Inject compressed timestamp first (it represents field 253 of the message).
        if ($rh->compressedTimestamp) {
            if ($lastTs === null) {
                throw new InvalidFileException(
                    'Compressed-timestamp header before any full timestamp has been seen'
                );
            }
            $referenceLow = $lastTs & 0x1F;
            $offset       = $rh->timeOffset;
            $newTs        = $offset >= $referenceLow
                ? ($lastTs - $referenceLow + $offset)
                : ($lastTs - $referenceLow + $offset + 0x20);
            $this->writeField(
                $fields,
                $messageDef?->fields[self::COMPRESSED_TIMESTAMP_FIELD_NUM] ?? null,
                self::COMPRESSED_TIMESTAMP_FIELD_NUM,
                $newTs,
            );
        }

        foreach ($def->fields as $fdef) {
            $raw     = $this->stream->read($fdef->size);
            $decoded = ValueDecoder::decode($raw, $fdef->baseType, $def->littleEndian);

            $profileField = $messageDef?->fields[$fdef->fieldDefNum] ?? null;

            // Track full timestamps for subsequent compressed-timestamp messages.
            if ($fdef->fieldDefNum === self::COMPRESSED_TIMESTAMP_FIELD_NUM && is_int($decoded)) {
                $newTs = $decoded;
            }

            $this->writeField($fields, $profileField, $fdef->fieldDefNum, $decoded);
        }

        // Developer (Connect IQ) fields: resolve against any field_description
        // seen so far — name, base type, scale and offset; fall back to raw
        // bytes under dev_field_N when the field hasn't been described.
        foreach ($def->devFields as $dev) {
            $raw  = $this->stream->read($dev->size);
            $desc = $this->devFieldDescriptions["{$dev->devDataIndex}:{$dev->fieldNum}"] ?? null;
            $key  = $this->devFieldKey($def->globalNum, $dev, $desc['name'] ?? null);
            $fields[$key] = $desc === null ? $raw : $this->decodeDevField($raw, $desc, $def->littleEndian);
        }

        $this->collapsePosition($fields);

        $message = new Message(
            globalNum: $def->globalNum,
            name: $messageDef?->name,
            fields: $fields,
            kind: MessageKind::tryFromGlobal($def->globalNum),
        );
        return [$message, $newTs];
    }

    /**
     * The key of a developer field in {@see Message::$fields}: its declared
     * name, or `dev_field_N` if it has none. Native fields always keep their
     * names, so a developer field named like one becomes `dev_<name>`. Where
     * several developer fields of a message share a name, the first one gets it
     * and the others add their developer index: `dev_<index>_<name>`.
     */
    private function devFieldKey(int $globalNum, DevFieldDefinition $dev, ?string $name): string
    {
        $id = "{$dev->devDataIndex}:{$dev->fieldNum}";
        if (isset($this->devFieldKeys[$globalNum][$id])) {
            return $this->devFieldKeys[$globalNum][$id];
        }

        $label  = $name ?? "field_{$dev->fieldNum}";
        $native = $name === null || Profile::isNativeField($globalNum, $name);
        $taken  = $this->devFieldKeys[$globalNum] ?? [];
        $key    = $native ? "dev_{$label}" : $label;
        if (in_array($key, $taken, true)) {
            $key = "dev_{$dev->devDataIndex}_{$label}";
        }
        if (in_array($key, $taken, true)) {
            $key = "dev_{$dev->devDataIndex}_{$label}_{$dev->fieldNum}"; // one app, one name, two fields
        }
        return $this->devFieldKeys[$globalNum][$id] = $key;
    }

    /**
     * Record a developer `field_description` (global 206) so that later data
     * messages carrying that developer field can be decoded by name, base
     * type, scale and offset rather than left as raw bytes.
     */
    private function registerFieldDescription(Message $message): void
    {
        $devIdx   = $message->fields['developer_data_index'] ?? null;
        $fieldNum = $message->fields['field_definition_number'] ?? null;
        if (!is_int($devIdx) || !is_int($fieldNum)) {
            return;
        }

        $baseType = $this->resolveBaseType($message->fields['fit_base_type_id'] ?? null);
        if ($baseType === null) {
            return;
        }

        $name   = $message->fields['field_name'] ?? null;
        $name   = is_string($name) && $name !== '' ? $name : null;
        $scale  = $message->fields['scale'] ?? null;
        $offset = $message->fields['offset'] ?? null;
        $units  = $message->fields['units'] ?? null;

        // A new name needs a new key; a repeated description must keep the old one.
        $id = "{$devIdx}:{$fieldNum}";
        if (($this->devFieldDescriptions[$id]['name'] ?? null) !== $name) {
            foreach (array_keys($this->devFieldKeys) as $globalNum) {
                unset($this->devFieldKeys[$globalNum][$id]);
            }
        }
        $this->devFieldDescriptions[$id] = [
            'name'     => $name,
            'baseType' => $baseType,
            'scale'    => is_int($scale) ? $scale : null,
            'offset'   => is_int($offset) ? $offset : null,
            'units'    => is_string($units) ? $units : null,
        ];
    }

    /**
     * The `fit_base_type_id` reaches us either as an enum label (e.g. "uint16")
     * or, if unmapped, the raw byte. Resolve either to a {@see BaseType}.
     */
    private function resolveBaseType(mixed $fitBaseTypeId): ?BaseType
    {
        if (is_int($fitBaseTypeId)) {
            return BaseType::tryFromByte($fitBaseTypeId);
        }
        if (is_string($fitBaseTypeId)) {
            $byte = Profile::enumValue('fit_base_type', $fitBaseTypeId);
            return $byte !== null ? BaseType::tryFromByte($byte) : null;
        }
        return null;
    }

    /**
     * Decode one developer field's raw bytes using its description, applying
     * scale/offset to numeric values the way native profile fields are: each
     * element of an array on its own, and always as a float, whatever the value.
     *
     * @param array{name: ?string, baseType: BaseType, scale: ?int, offset: ?int, units: ?string} $desc
     */
    private function decodeDevField(string $raw, array $desc, bool $littleEndian): mixed
    {
        $value  = ValueDecoder::decode($raw, $desc['baseType'], $littleEndian);
        $scale  = (float) ($desc['scale'] ?? 1);
        $offset = (float) ($desc['offset'] ?? 0);
        if ($scale === 0.0) {
            $scale = 1.0;
        }
        if ($scale === 1.0 && $offset === 0.0) {
            return $value;
        }
        $apply = static fn (mixed $v): mixed => is_int($v) || is_float($v) ? $v / $scale - $offset : $v;
        return is_array($value) ? array_map($apply, $value) : $apply($value);
    }

    /**
     * @param array<string|int, mixed> $fields
     */
    private function writeField(array &$fields, ?FieldDef $profileField, int $fieldDefNum, mixed $decoded): void
    {
        if ($decoded === null) {
            // Still record the key as null so callers can distinguish
            // "declared but invalid" from "not declared". Use the resolved
            // name when available.
            $key          = $profileField !== null ? $profileField->name : $fieldDefNum;
            $fields[$key] = null;
            return;
        }

        if ($profileField === null) {
            $fields[$fieldDefNum] = $decoded;
            return;
        }

        $fields[$profileField->name] = $this->applyProfile($profileField, $decoded);
    }

    private function applyProfile(FieldDef $f, mixed $value): mixed
    {
        // Recurse into arrays element-wise.
        if (is_array($value)) {
            return array_map(fn ($v) => $v === null ? null : $this->applyProfile($f, $v), $value);
        }

        // FIT date_time → DateTimeImmutable (UTC).
        if ($f->typeName === 'date_time' && is_int($value)) {
            return new FitTimestamp($value)->toDateTimeImmutable();
        }

        // Semicircles → degrees.
        if ($f->units === 'semicircles' && is_int($value)) {
            return Semicircles::degreesOf($value);
        }

        if ($f->typeName === 'bool' && is_int($value)) {
            return $value !== 0;
        }

        // Enum mapping (string label) when the field type is a known FIT
        // type and the value is an integer.
        if ($f->typeName !== null && is_int($value) && !in_array($f->typeName, self::FLAG_TYPES, true)) {
            $label = Profile::enumLabel($f->typeName, $value);
            if ($label !== null) {
                return $label;
            }
        }

        // Scale + offset.
        if (is_int($value) || is_float($value)) {
            if ($f->scale !== 0.0 && ($f->scale !== 1.0 || $f->offset !== 0.0)) {
                return ($value / $f->scale) - $f->offset;
            }
        }

        return $value;
    }

    /**
     * If a record has both position_lat and position_long resolved as floats,
     * add a convenience `position` GeoPoint alongside the raw coords.
     *
     * @param array<string|int, mixed> $fields
     */
    private function collapsePosition(array &$fields): void
    {
        $lat = $fields['position_lat'] ?? null;
        $lng = $fields['position_long'] ?? null;
        if (is_float($lat) && is_float($lng)) {
            $fields['position'] = new GeoPoint($lat, $lng);
        }
    }
}
