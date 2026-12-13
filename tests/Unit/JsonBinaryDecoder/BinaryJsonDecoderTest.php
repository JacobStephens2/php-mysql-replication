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

        self::assertSame('[[7,"32768"]]', BinaryJsonDecoder::decode($payload));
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
        yield 'root JSON null' => ['0400', '"null"'];
        yield 'root true' => ['0401', 'true'];
        yield 'root false' => ['0402', 'false'];
        yield 'signed root integer' => ['05ffff', '"-1"'];
        yield 'root double' => ['0b1f85eb51b81e0940', '"3.14"'];
        yield 'maximum unsigned 64-bit integer' => ['0affffffffffffffff', '"18446744073709551615"'];
        yield 'empty small object' => ['0000000400', '{}'];
        yield 'empty large object' => ['010000000008000000', '{}'];
        yield 'empty small array' => ['0200000400', '[]'];
        yield 'empty large array' => ['030000000008000000', '[]'];

        // The keys are in wire order: "z" (inline null), then "a" (inline INT16 7).
        yield 'object key order and inline null' => ['000200140012000100130001000400000507007a61', '{"z":null,"a":7}'];

        // The key and string value both contain quote, slash, backslash, newline, carriage return, tab, backspace and form feed.
        yield 'escaped key and string' => [
            '0001001c000b0008000c1400222f5c0a0d09080c08222f5c0a0d09080c',
            '{"\\"\\/\\\\\\n\\r\\t\\b\\f":"\\"\\/\\\\\\n\\r\\t\\b\\f"}',
        ];
        yield 'form feed key' => ['0001000d000b0001000401000c', '{"\\f":true}'];
        yield 'backspace key' => ['0001000d000b00010004010008', '{"\\b":true}'];
    }

    public function testUnsupportedTagThrowsDecoderException(): void
    {
        $this->expectException(JsonBinaryDecoderException::class);
        $this->expectExceptionCode(300);
        $this->expectExceptionMessage('Unknown JSON type: 8');

        BinaryJsonDecoder::decode("\x08\x01\x00\x00\x00");
    }
}
