<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use DateTime;
use Exception;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderService;
use MySQLReplication\Repository\FieldDTO;

/**
 * @internal
 */
final class ColumnDecoder
{
    public static function decodeMetadata(int $columnType, FieldDTO $fieldDTO, BinaryDataReader $binaryDataReader): ColumnDTO
    {
        $maxLength = 0;
        $size = 0;
        $fsp = 0;
        $lengthSize = 0;
        $precision = 0;
        $decimals = 0;
        $bits = 0;
        $bytes = 0;

        if ($columnType === ConstFieldType::VARCHAR) {
            $maxLength = $binaryDataReader->readUInt16();
        } elseif ($columnType === ConstFieldType::DOUBLE) {
            $size = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::FLOAT) {
            $size = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::TIMESTAMP2) {
            $fsp = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::DATETIME2) {
            $fsp = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::TIME2) {
            $fsp = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::VAR_STRING || $columnType === ConstFieldType::STRING) {
            $metadata = ($binaryDataReader->readUInt8() << 8) + $binaryDataReader->readUInt8();
            $realType = $metadata >> 8;
            if ($realType === ConstFieldType::SET || $realType === ConstFieldType::ENUM) {
                $columnType = $realType;
                $size = $metadata & 0x00ff;
            } else {
                $maxLength = ((($metadata >> 4) & 0x300) ^ 0x300) + ($metadata & 0x00ff);
            }
        } elseif ($columnType === ConstFieldType::BLOB || $columnType === ConstFieldType::IGNORE) {
            $lengthSize = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::GEOMETRY) {
            $lengthSize = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::JSON) {
            $lengthSize = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::NEWDECIMAL) {
            $precision = $binaryDataReader->readUInt8();
            $decimals = $binaryDataReader->readUInt8();
        } elseif ($columnType === ConstFieldType::BIT) {
            $bits = $binaryDataReader->readUInt8();
            $bytes = $binaryDataReader->readUInt8();

            $bits = ($bytes * 8) + $bits;
            $bytes = (int)(($bits + 7) / 8);
        }

        return new ColumnDTO(
            $fieldDTO,
            $columnType,
            $maxLength,
            $size,
            $fsp,
            $lengthSize,
            $precision,
            $decimals,
            $bits,
            $bytes
        );
    }

    public static function decodeValue(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): mixed
    {
        return match ($columnDTO->type) {
            ConstFieldType::IGNORE => self::skipIgnoredColumn($columnDTO, $binaryDataReader),
            ConstFieldType::TINY => $columnDTO->isUnsigned()
                ? $binaryDataReader->readUInt8()
                : $binaryDataReader->readInt8(),
            ConstFieldType::SHORT => $columnDTO->isUnsigned()
                ? $binaryDataReader->readUInt16()
                : $binaryDataReader->readInt16(),
            ConstFieldType::LONG => $columnDTO->isUnsigned()
                ? $binaryDataReader->readUInt32()
                : $binaryDataReader->readInt32(),
            ConstFieldType::LONGLONG => $columnDTO->isUnsigned()
                ? $binaryDataReader->readUInt64()
                : $binaryDataReader->readInt64(),
            ConstFieldType::INT24 => $columnDTO->isUnsigned()
                ? $binaryDataReader->readUInt24()
                : $binaryDataReader->readInt24(),
            ConstFieldType::FLOAT => round($binaryDataReader->readFloat(), 4),
            ConstFieldType::DOUBLE => $binaryDataReader->readDouble(),
            ConstFieldType::VARCHAR,
            ConstFieldType::STRING => $binaryDataReader->readLengthString(
                $columnDTO->maxLength > 255 ? 2 : 1
            ),
            ConstFieldType::NEWDECIMAL => self::getDecimal($columnDTO, $binaryDataReader),
            ConstFieldType::BLOB,
            ConstFieldType::GEOMETRY => $binaryDataReader->readLengthString($columnDTO->lengthSize),
            ConstFieldType::DATETIME => self::getDatetime($binaryDataReader),
            ConstFieldType::DATETIME2 => self::getDatetime2($columnDTO, $binaryDataReader),
            ConstFieldType::TIMESTAMP => date('Y-m-d H:i:s', $binaryDataReader->readUInt32()),
            ConstFieldType::TIME => self::getTime($binaryDataReader),
            ConstFieldType::TIME2 => self::getTime2($columnDTO, $binaryDataReader),
            ConstFieldType::TIMESTAMP2 => self::getTimestamp2($columnDTO, $binaryDataReader),
            ConstFieldType::DATE => self::getDate($binaryDataReader),
            ConstFieldType::YEAR => self::getYear($binaryDataReader),
            ConstFieldType::ENUM => self::getEnum($columnDTO, $binaryDataReader),
            ConstFieldType::SET => self::getSet($columnDTO, $binaryDataReader),
            ConstFieldType::BIT => self::getBit($columnDTO, $binaryDataReader),
            ConstFieldType::JSON => JsonBinaryDecoderService::makeJsonBinaryDecoder(
                $binaryDataReader->readLengthString($columnDTO->lengthSize)
            )->parseToString(),
            default => throw new MySQLReplicationException('Unknown row type: ' . $columnDTO->type),
        };
    }

    private static function skipIgnoredColumn(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): mixed
    {
        $binaryDataReader->advance($columnDTO->lengthSize);

        return null;
    }

    /**
     * Read MySQL's new decimal format introduced in MySQL 5
     * https://dev.mysql.com/doc/refman/5.6/en/precision-math-decimal-characteristics.html
     */
    private static function getDecimal(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): string
    {
        $digitsPerInteger = 9;
        $compressedBytes = [0, 1, 1, 2, 2, 3, 3, 4, 4, 4];
        $integral = $columnDTO->precision - $columnDTO->decimals;
        $unCompIntegral = (int)($integral / $digitsPerInteger);
        $unCompFractional = (int)($columnDTO->decimals / $digitsPerInteger);
        $compIntegral = $integral - ($unCompIntegral * $digitsPerInteger);
        $compFractional = $columnDTO->decimals - ($unCompFractional * $digitsPerInteger);

        $value = $binaryDataReader->readUInt8();
        if (0 !== ($value & 0x80)) {
            $mask = 0;
            $res = '';
        } else {
            $mask = -1;
            $res = '-';
        }
        $binaryDataReader->unread(pack('C', $value ^ 0x80));

        $size = $compressedBytes[$compIntegral];
        if ($size > 0) {
            $value = $binaryDataReader->readIntBeBySize($size) ^ $mask;
            $res .= $value;
        }

        for ($i = 0; $i < $unCompIntegral; ++$i) {
            $value = $binaryDataReader->readInt32Be() ^ $mask;
            $res .= sprintf('%09d', $value);
        }

        $res .= '.';

        for ($i = 0; $i < $unCompFractional; ++$i) {
            $value = $binaryDataReader->readInt32Be() ^ $mask;
            $res .= sprintf('%09d', $value);
        }

        $size = $compressedBytes[$compFractional];
        if ($size > 0) {
            $value = $binaryDataReader->readIntBeBySize($size) ^ $mask;
            $res .= sprintf('%0' . $compFractional . 'd', $value);
        }

        return bcmul($res, '1', $columnDTO->decimals);
    }

    private static function getDatetime(BinaryDataReader $binaryDataReader): ?string
    {
        $value = $binaryDataReader->readUInt64();
        // nasty mysql 0000-00-00 dates
        if ($value === '0') {
            return null;
        }

        return self::dateFormatter($value);
    }

    /**
     * Date Time
     * 1 bit  sign           (1= non-negative, 0= negative)
     * 17 bits year*13+month  (year 0-9999, month 0-12)
     * 5 bits day            (0-31)
     * 5 bits hour           (0-23)
     * 6 bits minute         (0-59)
     * 6 bits second         (0-59)
     * ---------------------------
     * 40 bits = 5 bytes
     *
     * @link https://dev.mysql.com/doc/internals/en/date-and-time-data-type-representation.html
     */
    private static function getDatetime2(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): ?string
    {
        $data = $binaryDataReader->readIntBeBySize(5);

        $yearMonth = $binaryDataReader->getBinarySlice($data, 1, 17, 40);

        $year = (int)($yearMonth / 13);
        $month = $yearMonth % 13;
        $day = $binaryDataReader->getBinarySlice($data, 18, 5, 40);
        $hour = $binaryDataReader->getBinarySlice($data, 23, 5, 40);
        $minute = $binaryDataReader->getBinarySlice($data, 28, 6, 40);
        $second = $binaryDataReader->getBinarySlice($data, 34, 6, 40);
        $fsp = self::getFSP($columnDTO, $binaryDataReader);

        $formattedDate = self::dateFormatter(
            $year . '-' . $month . '-' . $day . ' ' . $hour . ':' . $minute . ':' . $second
        );
        if ($formattedDate !== null) {
            if ((int)$fsp > 0) {
                return vsprintf('%s.%06u', [$formattedDate, $fsp]);
            }

            return $formattedDate;
        }

        return null;
    }

    private static function dateFormatter(string $date): ?string
    {
        try {
            $dateTime = new DateTime($date);
        } catch (Exception) {
            $dateTime = DateTime::createFromFormat('YmdHis', $date);
            if ($dateTime === false) {
                return null;
            }
        }

        $formattedDate = $dateTime->format('Y-m-d H:i:s');
        if (DateTime::getLastErrors() !== false) {
            return null;
        }

        return $formattedDate;
    }

    /**
     * @link https://dev.mysql.com/doc/internals/en/date-and-time-data-type-representation.html
     */
    private static function getFSP(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): string
    {
        $read = 0;
        $time = '';
        $fsp = $columnDTO->fsp;
        if ($fsp === 1 || $fsp === 2) {
            $read = 1;
        } elseif ($fsp === 3 || $fsp === 4) {
            $read = 2;
        } elseif ($fsp === 5 || $fsp === 6) {
            $read = 3;
        }
        if ($read > 0) {
            $microsecond = $binaryDataReader->readIntBeBySize($read);
            if ($fsp % 2) {
                $microsecond = (int)($microsecond / 10);
            }
            $time = $microsecond * (10 ** (6 - $fsp));
        }

        return (string)$time;
    }

    private static function getTime(BinaryDataReader $binaryDataReader): string
    {
        $data = $binaryDataReader->readUInt24();
        if ($data === 0) {
            return '00:00:00';
        }

        return sprintf('%s%02d:%02d:%02d', $data < 0 ? '-' : '', $data / 10000, ($data % 10000) / 100, $data % 100);
    }

    /**
     * TIME encoding for non-fractional part:
     * 1 bit sign    (1= non-negative, 0= negative)
     * 1 bit unused  (reserved for future extensions)
     * 10 bits hour   (0-838)
     * 6 bits minute (0-59)
     * 6 bits second (0-59)
     * ---------------------
     * 24 bits = 3 bytes
     */
    private static function getTime2(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): string
    {
        $data = $binaryDataReader->readInt24Be();

        $hour = $binaryDataReader->getBinarySlice($data, 2, 10, 24);
        $minute = $binaryDataReader->getBinarySlice($data, 12, 6, 24);
        $second = $binaryDataReader->getBinarySlice($data, 18, 6, 24);

        return (new DateTime())
            ->setTime($hour, $minute, $second)
            ->format('H:i:s') . self::getFSP($columnDTO, $binaryDataReader);
    }

    private static function getTimestamp2(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): string
    {
        $datetime = date('Y-m-d H:i:s', $binaryDataReader->readInt32Be());
        $fsp = self::getFSP($columnDTO, $binaryDataReader);
        if ($fsp !== '') {
            $datetime .= '.' . $fsp;
        }

        return $datetime;
    }

    private static function getDate(BinaryDataReader $binaryDataReader): ?string
    {
        $time = $binaryDataReader->readUInt24();
        if ($time === 0) {
            return null;
        }

        $year = ($time & ((1 << 15) - 1) << 9) >> 9;
        $month = ($time & ((1 << 4) - 1) << 5) >> 5;
        $day = ($time & ((1 << 5) - 1));
        if ($year === 0 || $month === 0 || $day === 0) {
            return null;
        }

        return (new DateTime())->setDate($year, $month, $day)
            ->format('Y-m-d');
    }

    private static function getYear(BinaryDataReader $binaryDataReader): ?int
    {
        // https://dev.mysql.com/doc/refman/5.7/en/year.html
        $year = $binaryDataReader->readUInt8();

        return $year === 0 ? null : 1900 + $year;
    }

    private static function getEnum(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): string
    {
        $value = $binaryDataReader->readUIntBySize($columnDTO->size) - 1;
        $enumValues = $columnDTO->getEnumValues();

        // check if given value exists in enums, if there not existing enum mysql returns empty string.
        if (array_key_exists($value, $enumValues)) {
            return $enumValues[$value];
        }

        return '';
    }

    private static function getSet(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): array
    {
        // we read set columns as a bitmap telling us which options are enabled
        $bitMask = $binaryDataReader->readUIntBySize($columnDTO->size);
        $sets = [];
        foreach ($columnDTO->getSetValues() as $k => $item) {
            if ($bitMask & (2 ** $k)) {
                $sets[] = $item;
            }
        }

        return $sets;
    }

    private static function getBit(ColumnDTO $columnDTO, BinaryDataReader $binaryDataReader): string
    {
        $res = '';
        for ($byte = 0; $byte < $columnDTO->bytes; ++$byte) {
            $currentByte = '';
            $data = $binaryDataReader->readUInt8();
            if ($byte === 0) {
                if ($columnDTO->bytes === 1) {
                    $end = $columnDTO->bits;
                } else {
                    $end = $columnDTO->bits % 8;
                    if ($end === 0) {
                        $end = 8;
                    }
                }
            } else {
                $end = 8;
            }

            for ($bit = 0; $bit < $end; ++$bit) {
                if ($data & (1 << $bit)) {
                    $currentByte .= '1';
                } else {
                    $currentByte .= '0';
                }
            }
            $res .= strrev($currentByte);
        }

        return $res;
    }
}
