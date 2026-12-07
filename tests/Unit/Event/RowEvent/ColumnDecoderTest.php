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

        $decoded = ColumnDecoder::decodeValue(
            $column,
            new BinaryDataReader(pack('V', strlen($jsonBinary)) . $jsonBinary)
        );

        self::assertSame('{"\\"\\/\\\\\\n\\r\\t\\f\\b":"\\"\\/\\\\\\n\\r\\t\\f\\b"}', $decoded);
    }
}
