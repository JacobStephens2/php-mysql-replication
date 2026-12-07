<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Event\RowEvent;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Event\RowEvent\ColumnDecoder;
use MySQLReplication\Event\RowEvent\ColumnDTO;
use MySQLReplication\Repository\FieldDTO;
use PHPUnit\Framework\TestCase;

class ColumnDecoderTest extends TestCase
{
    public function testDecodeJsonColumnEscapesObjectKeysLikeStringValues(): void
    {
        // Small object whose key and string value are the same eight bytes:
        // quote, slash, backslash, newline, carriage return, tab, backspace, form feed.
        // type 0, count 1, size 28, key offset 11, key length 8, STRING at offset 20.
        $jsonBinary = hex2bin('0001001c000b0008000c1400222f5c0a0d09080c08222f5c0a0d09080c');
        self::assertIsString($jsonBinary);

        $decoded = $this->decodeJsonColumn($jsonBinary);

        self::assertSame('{"\\"\\/\\\\\\n\\r\\t\\b\\f":"\\"\\/\\\\\\n\\r\\t\\b\\f"}', $decoded);
    }

    public function testFormFeedObjectKeyIsNotReserializedAsBackspace(): void
    {
        // Small object, one key, inline literal true. The key is a single form feed (U+000C).
        $jsonBinary = hex2bin('0001000d000b0001000401000c');
        self::assertIsString($jsonBinary);

        $decoded = $this->decodeJsonColumn($jsonBinary);
        self::assertIsString($decoded);

        $parsed = json_decode($decoded);
        $observedBackspace = is_object($parsed)
            && array_key_exists("\x08", get_object_vars($parsed));
        self::assertFalse($observedBackspace);
    }

    public function testBackspaceObjectKeyIsNotReserializedAsFormFeed(): void
    {
        // Same document shape. The key is a single backspace (U+0008).
        $jsonBinary = hex2bin('0001000d000b00010004010008');
        self::assertIsString($jsonBinary);

        $decoded = $this->decodeJsonColumn($jsonBinary);
        self::assertIsString($decoded);

        $parsed = json_decode($decoded);
        $observedFormFeed = is_object($parsed)
            && array_key_exists("\x0c", get_object_vars($parsed));
        self::assertFalse($observedFormFeed);
    }

    private function decodeJsonColumn(string $jsonBinary): mixed
    {
        $column = new ColumnDTO(
            new FieldDTO('js', null, null, '', 'json', ''),
            ConstFieldType::JSON,
            0,
            0,
            0,
            4,
            0,
            0,
            0,
            0
        );

        return ColumnDecoder::decodeValue(
            $column,
            new BinaryDataReader(pack('V', strlen($jsonBinary)) . $jsonBinary)
        );
    }
}
