<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Event\RowEvent;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Event\RowEvent\ColumnDTO;
use MySQLReplication\Repository\FieldDTO;
use PHPUnit\Framework\TestCase;

class ColumnDTOTest extends TestCase
{
    public function testMakeNormalizesStringMetadataToEnumAndLeavesTrailingByteUnread(): void
    {
        $field = new FieldDTO('status', null, null, '', "enum('open','closed')", '');
        $reader = new BinaryDataReader("\xf7\x02\xaa");

        $column = ColumnDTO::make(ConstFieldType::STRING, $field, $reader);

        self::assertSame([
            'fieldDTO' => $field,
            'type' => ConstFieldType::ENUM,
            'maxLength' => 0,
            'size' => 2,
            'fsp' => 0,
            'lengthSize' => 0,
            'precision' => 0,
            'decimals' => 0,
            'bits' => 0,
            'bytes' => 0,
            'dropped' => false,
        ], $column->jsonSerialize());
        self::assertSame(2, $reader->getReadBytes());
        self::assertSame("\xaa", $reader->read(1));
    }
}
