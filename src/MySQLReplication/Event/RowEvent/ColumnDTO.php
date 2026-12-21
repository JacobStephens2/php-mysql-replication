<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use JsonSerializable;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Repository\FieldDTO;

readonly class ColumnDTO implements JsonSerializable
{
    public function __construct(
        public FieldDTO $fieldDTO,
        public int $type,
        public int $maxLength,
        public int $size,
        public int $fsp,
        public int $lengthSize,
        public int $precision,
        public int $decimals,
        public int $bits,
        public int $bytes,
        public bool $dropped = false
    ) {
    }

    public static function make(int $columnType, FieldDTO $fieldDTO, BinaryDataReader $binaryDataReader): self
    {
        return ColumnDecoder::decodeMetadata($columnType, $fieldDTO, $binaryDataReader);
    }

    public function getName(): string
    {
        return $this->fieldDTO->columnName;
    }

    public function getEnumValues(): array
    {
        if ($this->type === ConstFieldType::ENUM) {
            return explode(',', str_replace(['enum(', ')', '\''], '', $this->fieldDTO->columnType));
        }

        return [];
    }

    public function getSetValues(): array
    {
        if ($this->type === ConstFieldType::SET) {
            return explode(',', str_replace(['set(', ')', '\''], '', $this->fieldDTO->columnType));
        }

        return [];
    }

    public function isUnsigned(): bool
    {
        return !(stripos($this->fieldDTO->columnType, 'unsigned') === false);
    }

    public function isPrimary(): bool
    {
        return $this->fieldDTO->columnKey === 'PRI';
    }

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
