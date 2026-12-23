<?php

declare(strict_types=1);

namespace Emontis\FitReader\Profile;

/**
 * Lazy-loading registry of profile data. Generated files live under
 * src/Profile/Generated/. If they're absent the library still functions —
 * messages are surfaced with numeric keys.
 */
final class Profile
{
    /** @var array<int, MessageDef>|null */
    private static ?array $messages = null;

    /** @var array<string, array<int, string>>|null  typeName => value => label */
    private static ?array $types = null;

    /** @var array<int, array<string, mixed>>  global number => native field names, as keys */
    private static array $fieldNames = [];

    public static function message(int $globalNum): ?MessageDef
    {
        return self::messages()[$globalNum] ?? null;
    }

    public static function field(int $globalNum, int $fieldDefNum): ?FieldDef
    {
        return self::messages()[$globalNum]->fields[$fieldDefNum] ?? null;
    }

    /**
     * Does the message have a native field of this name? That includes the
     * `position` the decoder adds to messages with a position_lat/position_long
     * pair, and numbers, the keys of native fields the profile doesn't know.
     */
    public static function isNativeField(int $globalNum, string $name): bool
    {
        if (!isset(self::$fieldNames[$globalNum])) {
            $names = array_column(self::message($globalNum)->fields ?? [], null, 'name');
            if (isset($names['position_lat'], $names['position_long'])) {
                $names['position'] = true;
            }
            self::$fieldNames[$globalNum] = $names;
        }
        return isset(self::$fieldNames[$globalNum][$name]) || ctype_digit($name);
    }

    public static function enumLabel(string $typeName, int $value): ?string
    {
        return self::types()[$typeName][$value] ?? null;
    }

    /** Reverse of {@see enumLabel()} — resolve a label back to its raw value. */
    public static function enumValue(string $typeName, string $label): ?int
    {
        $map = self::types()[$typeName] ?? null;
        if ($map === null) {
            return null;
        }
        $found = array_search($label, $map, strict: true);
        return $found === false ? null : $found;
    }

    /** @return array<int, MessageDef> */
    private static function messages(): array
    {
        if (self::$messages === null) {
            $path = __DIR__ . '/Generated/MessageDefinitions.php';
            /** @var array<int, MessageDef> $loaded */
            $loaded = is_file($path) ? require $path : [];
            self::$messages = $loaded;
        }
        return self::$messages;
    }

    /** @return array<string, array<int, string>> */
    private static function types(): array
    {
        if (self::$types === null) {
            $path = __DIR__ . '/Generated/Types.php';
            /** @var array<string, array<int, string>> $loaded */
            $loaded = is_file($path) ? require $path : [];
            self::$types = $loaded;
        }
        return self::$types;
    }

    /** Test/internal: force-reload generated data. */
    public static function reset(): void
    {
        self::$messages   = null;
        self::$types      = null;
        self::$fieldNames = [];
    }
}
