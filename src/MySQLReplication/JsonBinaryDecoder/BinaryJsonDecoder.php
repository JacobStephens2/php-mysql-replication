<?php

declare(strict_types=1);

namespace MySQLReplication\JsonBinaryDecoder;

use InvalidArgumentException;
use LengthException;
use MySQLReplication\BinaryDataReader\BinaryDataReader;

/**
 * @internal
 * @see https://github.com/mysql/mysql-server/blob/5.7/sql/json_binary.cc
 * @see https://github.com/mysql/mysql-server/blob/8.0/sql/json_binary.cc
 * @see https://github.com/shyiko/mysql-binlog-connector-java/blob/master/src/main/java/com/github/shyiko/mysql/binlog/event/deserialization/json/JsonBinary.java
 */
final readonly class BinaryJsonDecoder
{
    public const SMALL_OBJECT = 0;

    public const LARGE_OBJECT = 1;

    public const SMALL_ARRAY = 2;

    public const LARGE_ARRAY = 3;

    public const LITERAL = 4;

    public const INT16 = 5;

    public const UINT16 = 6;

    public const INT32 = 7;

    public const UINT32 = 8;

    public const INT64 = 9;

    public const UINT64 = 10;

    public const DOUBLE = 11;

    public const STRING = 12;

    public const LITERAL_NULL = 0;

    public const LITERAL_TRUE = 1;

    public const LITERAL_FALSE = 2;

    public const SMALL_OFFSET_SIZE = 2;

    public const LARGE_OFFSET_SIZE = 4;

    public const KEY_ENTRY_SIZE_SMALL = 2 + self::SMALL_OFFSET_SIZE;

    public const KEY_ENTRY_SIZE_LARGE = 2 + self::LARGE_OFFSET_SIZE;

    public const VALUE_ENTRY_SIZE_SMALL = 1 + self::SMALL_OFFSET_SIZE;

    public const VALUE_ENTRY_SIZE_LARGE = 1 + self::LARGE_OFFSET_SIZE;

    private int $initialDataLength;

    public function __construct(
        private BinaryDataReader $reader,
        private JsonBinaryDecoderFormatter $formatter
    ) {
        $this->initialDataLength = $this->reader->getBinaryDataLength();
    }

    public static function decode(string $payload): string
    {
        return (new self(new BinaryDataReader($payload), new JsonBinaryDecoderFormatter()))->decodeDocument();
    }

    public function decodeDocument(): string
    {
        // Sometimes, we can insert a NULL JSON even we set the JSON field as NOT NULL.
        // If we meet this case, we can return a 'null' value.
        if ($this->reader->getBinaryDataLength() === 0) {
            return 'null';
        }
        $this->writeValue($this->reader->readUInt8());

        return $this->formatter->getJsonString();
    }

    private function writeValue(int $type): void
    {
        match ($type) {
            self::SMALL_OBJECT => $this->writeContainer(true, self::SMALL_OFFSET_SIZE),
            self::LARGE_OBJECT => $this->writeContainer(true, self::LARGE_OFFSET_SIZE),
            self::SMALL_ARRAY => $this->writeContainer(false, self::SMALL_OFFSET_SIZE),
            self::LARGE_ARRAY => $this->writeContainer(false, self::LARGE_OFFSET_SIZE),
            default => $this->writeScalar($type, $this->readScalar($type)),
        };
    }

    private function writeContainer(bool $isObject, int $offsetSize): void
    {
        $large = $offsetSize === self::LARGE_OFFSET_SIZE;
        if ($this->initialDataLength < 2 * $offsetSize) {
            throw new InvalidArgumentException('Document is not long enough to contain the two length fields');
        }

        $elementCount = $this->reader->readUIntBySize($offsetSize);
        $bytes = $this->reader->readUIntBySize($offsetSize);

        if ($bytes > $this->initialDataLength) {
            throw new InvalidArgumentException(
                'The value can\'t have more bytes than what\'s available in the data buffer.'
            );
        }

        $keyEntrySize = $large ? self::KEY_ENTRY_SIZE_LARGE : self::KEY_ENTRY_SIZE_SMALL;
        $valueEntrySize = $large ? self::VALUE_ENTRY_SIZE_LARGE : self::VALUE_ENTRY_SIZE_SMALL;

        $headerSize = 2 * $offsetSize;

        if ($isObject) {
            $headerSize += $elementCount * $keyEntrySize;
        }
        $headerSize += $elementCount * $valueEntrySize;

        if ($headerSize > $bytes) {
            throw new InvalidArgumentException('Header is larger than the full size of the value.');
        }

        $keyLengths = [];
        if ($isObject) {
            // Read each key-entry, consisting of the offset and length of each key ...
            for ($i = 0; $i !== $elementCount; ++$i) {
                $keyOffset = $this->reader->readUIntBySize($offsetSize);
                $keyLengths[$i] = $this->reader->readUInt16();
                if ($keyOffset < $headerSize) {
                    throw new InvalidArgumentException('Invalid key offset');
                }
            }
        }

        $entries = [];
        for ($i = 0; $i !== $elementCount; ++$i) {
            $entries[] = $this->readEntry($bytes, $offsetSize);
        }

        $keys = [];
        foreach ($keyLengths as $keyLength) {
            $keys[] = $this->reader->read($keyLength);
        }

        if ($isObject) {
            $this->formatter->formatBeginObject();
        } else {
            $this->formatter->formatBeginArray();
        }

        foreach ($entries as $index => $entry) {
            if ($index !== 0) {
                $this->formatter->formatNextEntry();
            }
            if ($isObject) {
                $this->formatter->formatName($keys[$index]);
            }
            if ($entry->isResolved) {
                /** @var bool|float|int|string|null $value */
                $value = $entry->value;
                $this->writeScalar($entry->type, $value);
            } else {
                $this->ensureOffset($entry->offset);
                $this->writeValue($entry->type);
            }
        }

        if ($isObject) {
            $this->formatter->formatEndObject();
        } else {
            $this->formatter->formatEndArray();
        }
    }

    private function readEntry(int $bytes, int $offsetSize): JsonBinaryDecoderValue
    {
        $type = $this->reader->readUInt8();

        if (self::isInlineType($type, $offsetSize)) {
            $entryEnd = $this->reader->getReadBytes() + $offsetSize;
            $value = $this->readScalar($type);
            $this->reader->advance($entryEnd - $this->reader->getReadBytes());

            return new JsonBinaryDecoderValue(true, $value, $type);
        }

        $offset = $this->reader->readUIntBySize($offsetSize);
        if ($offset > $bytes) {
            throw new LengthException(
                'The offset for the value in the JSON binary document is ' . $offset . ', which is larger than the binary form of the JSON document (' . $bytes . ' bytes)'
            );
        }

        return new JsonBinaryDecoderValue(false, null, $type, $offset);
    }

    private static function isInlineType(int $type, int $offsetSize): bool
    {
        return match ($type) {
            self::LITERAL, self::INT16, self::UINT16 => true,
            self::INT32, self::UINT32 => $offsetSize === self::LARGE_OFFSET_SIZE,
            default => false,
        };
    }

    private function readScalar(int $type): bool|float|int|string|null
    {
        return match ($type) {
            self::LITERAL => $this->readLiteral(),
            self::INT16 => $this->reader->readInt16(),
            self::INT32 => $this->reader->readInt32(),
            self::INT64 => $this->reader->readInt64(),
            self::UINT16 => $this->reader->readUInt16(),
            self::UINT32 => $this->reader->readUInt32(),
            self::UINT64 => $this->reader->readUInt64(),
            self::DOUBLE => $this->reader->readDouble(),
            self::STRING => $this->reader->read($this->readVariableInt()),
            default => throw new JsonBinaryDecoderException(
                JsonBinaryDecoderException::UNKNOWN_JSON_TYPE_MESSAGE . $type,
                JsonBinaryDecoderException::UNKNOWN_JSON_TYPE_CODE
            ),
        };
    }

    private function readLiteral(): ?bool
    {
        $literal = $this->reader->readUInt8();
        if ($literal === self::LITERAL_NULL) {
            return null;
        }
        if ($literal === self::LITERAL_TRUE) {
            return true;
        }
        if ($literal === self::LITERAL_FALSE) {
            return false;
        }

        return null;
    }

    private function readVariableInt(): int
    {
        $maxBytes = min($this->reader->getBinaryDataLength(), 5);
        $len = 0;
        for ($i = 0; $i < $maxBytes; ++$i) {
            $size = $this->reader->readUInt8();
            // Get the next 7 bits of the length.
            $len |= ($size & 0x7f) << (7 * $i);
            if (($size & 0x80) === 0) {
                // This was the last byte. Return successfully.
                return $len;
            }
        }

        return $len;
    }

    private function writeScalar(int $type, bool|float|int|string|null $value): void
    {
        if ($type === self::STRING) {
            $this->formatter->formatValue($value);
        } elseif (is_bool($value)) {
            $this->formatter->formatValueBool($value);
        } elseif ($value === null) {
            $this->formatter->formatValueNull();
        } else {
            // The 64-bit integer readers may append fractional zeros from the BCMath scale.
            $this->formatter->formatValueNumeric(is_string($value) ? explode('.', $value, 2)[0] : $value);
        }
    }

    private function ensureOffset(?int $offset): void
    {
        if ($offset === null) {
            return;
        }
        $position = $this->reader->getReadBytes();
        if ($offset > $position) {
            $this->reader->advance($offset + 1 - $position);
        }
    }
}
