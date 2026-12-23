<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Util;

use Emontis\FitReader\Protocol\BaseType;
use Emontis\FitReader\Util\Codegen\ProfileGenerator;
use PHPUnit\Framework\TestCase;

final class ProfileGeneratorTest extends TestCase
{
    /**
     * Profile.xlsx uses `bool` without defining it. A field type the generator
     * can't resolve is left out of the profile, and nobody would notice.
     */
    public function testBoolIsAKnownFieldType(): void
    {
        $generator = new ProfileGenerator('unused.xlsx');

        self::assertSame(BaseType::Enum, new \ReflectionMethod($generator, 'resolveBaseType')->invoke($generator, 'bool'));
        self::assertTrue(new \ReflectionMethod($generator, 'isNamedType')->invoke($generator, 'bool'));
    }
}
