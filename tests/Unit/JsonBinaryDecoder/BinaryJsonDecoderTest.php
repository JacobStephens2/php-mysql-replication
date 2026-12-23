<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\JsonBinaryDecoder;

use MySQLReplication\JsonBinaryDecoder\BinaryJsonDecoder;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BinaryJsonDecoderTest extends TestCase
{
    public function testDecodesNestedContainerWithInlineAndOffsetNumbers(): void
    {
        // A small array points to another small array containing INT16 7 and an offset to INT32 32768.
        $payload = hex2bin('020100150002070002000e00050700070a0000800000');
        self::assertIsString($payload);

        self::assertSame('[[7,32768]]', BinaryJsonDecoder::decode($payload));
    }

    #[DataProvider('documents')]
    public function testDecodesDocument(string $hex, string $expected): void
    {
        $payload = hex2bin($hex);
        self::assertIsString($payload);

        self::assertSame($expected, BinaryJsonDecoder::decode($payload));
    }

    public static function documents(): iterable
    {
        yield 'empty input' => ['', 'null'];
        yield 'root JSON null' => ['0400', 'null'];
        yield 'root true' => ['0401', 'true'];
        yield 'root false' => ['0402', 'false'];
        yield 'signed root integer' => ['05ffff', '-1'];
        yield 'root numeric string' => ['0c0135', '"5"'];
        yield 'root double' => ['0b1f85eb51b81e0940', '3.14'];
        yield 'whole root double' => ['0b0000000000001440', '5.0'];
        yield 'root double with full precision' => ['0bfb598c42cac0f33f', '1.2345678901234567'];
        yield 'maximum unsigned 32-bit integer' => ['08ffffffff', '4294967295'];
        yield 'maximum unsigned 64-bit integer' => ['0affffffffffffffff', '18446744073709551615'];
        yield 'empty small object' => ['0000000400', '{}'];
        yield 'empty large object' => ['010000000008000000', '{}'];
        yield 'empty small array' => ['0200000400', '[]'];
        yield 'empty large array' => ['030000000008000000', '[]'];

        // The keys are in wire order: "z" (inline null), then "a" (inline INT16 7).
        yield 'object key order and inline null' => ['000200140012000100130001000400000507007a61', '{"z":null,"a":7}'];

        // The double, numeric string and UINT32 follow the keys in the small object.
        yield 'small object with offset scalars' => [
            '0004003200200001002100010022000100230001000b24000400000c2c00082e00646e73751f85eb51b81e09400135ffffffff',
            '{"d":3.14,"n":null,"s":"5","u":4294967295}',
        ];

        // A large array stores the UINT32 directly in its four-byte value slot.
        yield 'large array with inline unsigned 32-bit integer' => ['03010000000d00000008ffffffff', '[4294967295]'];

        // Inline literals and INT16 values are padded to four bytes in a large array.
        yield 'large array with literals and an integer' => [
            '03040000001c0000000400000000050500000004010000000402000000',
            '[null,5,true,false]',
        ];

        // The key and string value both contain quote, slash, backslash, newline, carriage return, tab, backspace and form feed.
        yield 'escaped key and string' => [
            '0001001c000b0008000c1400222f5c0a0d09080c08222f5c0a0d09080c',
            '{"\\"\\/\\\\\\n\\r\\t\\b\\f":"\\"\\/\\\\\\n\\r\\t\\b\\f"}',
        ];
        yield 'form feed key' => ['0001000d000b0001000401000c', '{"\\f":true}'];
        yield 'backspace key' => ['0001000d000b00010004010008', '{"\\b":true}'];
    }

    public function testDecodes64BitIntegersWithNonzeroBcMathScale(): void
    {
        $scale = bcscale(2);
        try {
            self::assertSame('-9223372036854775808', BinaryJsonDecoder::decode("\x09\x00\x00\x00\x00\x00\x00\x00\x80"));
            self::assertSame('18446744073709551615', BinaryJsonDecoder::decode("\x0a\xff\xff\xff\xff\xff\xff\xff\xff"));
        } finally {
            bcscale($scale);
        }
    }

    public function testDecodesDoublesWhenPhpSerializationRoundsThem(): void
    {
        $precision = ini_set('serialize_precision', '14');
        self::assertIsString($precision);
        try {
            self::assertSame('1.2345678901234567', BinaryJsonDecoder::decode("\x0b" . pack('e', 1.2345678901234567)));
            self::assertSame('9007199254740991.0', BinaryJsonDecoder::decode("\x0b" . pack('e', 9007199254740991.0)));
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testUnsupportedTagThrowsDecoderException(): void
    {
        $this->expectException(JsonBinaryDecoderException::class);
        $this->expectExceptionCode(300);
        $this->expectExceptionMessage('Unknown JSON type: 255');

        BinaryJsonDecoder::decode("\xff");
    }
}
