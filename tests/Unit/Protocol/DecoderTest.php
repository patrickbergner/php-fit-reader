<?php

declare(strict_types=1);

namespace Emontis\FitReader\Tests\Unit\Protocol;

use Emontis\FitReader\Exception\CrcMismatchException;
use Emontis\FitReader\Exception\InvalidFileException;
use Emontis\FitReader\FitReader;
use Emontis\FitReader\Message\Message;
use Emontis\FitReader\Util\SyntheticFit\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecoderTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    // --- Values ----------------------------------------------------------------

    /** The profile names bit 7 "right" and the other bits "mask"; neither is a label for the whole byte. */
    #[DataProvider('balances')]
    public function testLeftRightBalanceIsAlwaysANumber(int $raw): void
    {
        $record = $this->messages(new Writer()->add('record', ['left_right_balance' => $raw]))[0];

        self::assertSame($raw, $record->get('left_right_balance'));
    }

    /** @return iterable<string, array{int}> */
    public static function balances(): iterable
    {
        yield 'below both named values' => [50];
        yield 'the "mask" value'        => [127];
        yield 'the "right" value'       => [128];
        yield 'above both'              => [178];
    }

    public function testMessageIndexStaysANumberWhileEnumsBecomeLabels(): void
    {
        $lap = $this->messages(new Writer()->add('lap', ['message_index' => 4095, 'sport' => 1]))[0];

        self::assertSame(4095, $lap->get('message_index')); // named "mask" in the profile
        self::assertSame('running', $lap->get('sport'));
    }

    public function testBoolFieldsAreKnownAndDecodeToBooleans(): void
    {
        $settings = $this->messages(new Writer()->add('device_settings', [
            'activity_tracker_enabled'  => true,
            'move_alert_enabled'        => false,
            'ble_auto_upload_enabled'   => null,
        ]))[0];

        self::assertTrue($settings->get('activity_tracker_enabled'));
        self::assertFalse($settings->get('move_alert_enabled'));
        self::assertNull($settings->get('ble_auto_upload_enabled'));
        self::assertArrayHasKey('ble_auto_upload_enabled', $settings->fields);
    }

    // --- File CRC ----------------------------------------------------------------

    public function testMissingCrcIsAcceptedWhenItIsNotVerified(): void
    {
        $bytes = substr(self::file(1)->toBytes(), 0, -2);

        self::assertCount(2, $this->read($bytes, verifyCrc: false));

        $this->expectException(InvalidFileException::class);
        $this->read($bytes);
    }

    // --- Chained files -------------------------------------------------------------

    public function testMessagesRunThroughAllChainedFiles(): void
    {
        // The files use their local message types for different things.
        $first  = self::file(1)->toBytes();
        $second = new Writer()->add('record', ['heart_rate' => 2, 'cadence' => 80])->toBytes();

        $rates = [];
        foreach ($this->read($first . $second . $first) as $i => $m) {
            if ($m->name === 'record') {
                $rates[$i] = $m->get('heart_rate');
            }
        }
        self::assertSame([1 => 1, 2 => 2, 4 => 1], $rates);
    }

    /** Padding after a file is no reason to reject it. */
    public function testTrailingBytesThatAreNoFitFileAreIgnored(): void
    {
        self::assertCount(2, $this->read(self::file(1)->toBytes() . str_repeat("\0", 64)));
        self::assertCount(2, $this->read(self::file(1)->toBytes() . "\n"));
    }

    public function testEveryChainedFileIsChecked(): void
    {
        $second = self::file(2)->toBytes();
        $second = substr($second, 0, -1) . chr(ord($second[-1]) ^ 0xFF);

        $this->expectException(CrcMismatchException::class);
        $this->read(self::file(1)->toBytes() . $second);
    }

    // --- Helpers ---------------------------------------------------------------

    private static function file(int $heartRate): Writer
    {
        return new Writer()->add('file_id', ['type' => 'activity'])->add('record', ['heart_rate' => $heartRate]);
    }

    /** @return list<Message> */
    private function messages(Writer $w): array
    {
        return $this->read($w->toBytes());
    }

    /** @return list<Message> */
    private function read(string $bytes, bool $verifyCrc = true): array
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'fit');
        try {
            file_put_contents($this->path, $bytes);
            return iterator_to_array(FitReader::messages($this->path, verifyCrc: $verifyCrc), false);
        } finally {
            @unlink($this->path);
        }
    }
}
