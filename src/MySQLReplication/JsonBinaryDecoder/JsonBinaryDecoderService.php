<?php

declare(strict_types=1);

namespace MySQLReplication\JsonBinaryDecoder;

use MySQLReplication\BinaryDataReader\BinaryDataReader;

readonly class JsonBinaryDecoderService
{
    public const SMALL_OBJECT = BinaryJsonDecoder::SMALL_OBJECT;

    public const LARGE_OBJECT = BinaryJsonDecoder::LARGE_OBJECT;

    public const SMALL_ARRAY = BinaryJsonDecoder::SMALL_ARRAY;

    public const LARGE_ARRAY = BinaryJsonDecoder::LARGE_ARRAY;

    public const LITERAL = BinaryJsonDecoder::LITERAL;

    public const INT16 = BinaryJsonDecoder::INT16;

    public const UINT16 = BinaryJsonDecoder::UINT16;

    public const INT32 = BinaryJsonDecoder::INT32;

    public const UINT32 = BinaryJsonDecoder::UINT32;

    public const INT64 = BinaryJsonDecoder::INT64;

    public const UINT64 = BinaryJsonDecoder::UINT64;

    public const DOUBLE = BinaryJsonDecoder::DOUBLE;

    public const STRING = BinaryJsonDecoder::STRING;

    public const LITERAL_NULL = BinaryJsonDecoder::LITERAL_NULL;

    public const LITERAL_TRUE = BinaryJsonDecoder::LITERAL_TRUE;

    public const LITERAL_FALSE = BinaryJsonDecoder::LITERAL_FALSE;

    public const SMALL_OFFSET_SIZE = BinaryJsonDecoder::SMALL_OFFSET_SIZE;

    public const LARGE_OFFSET_SIZE = BinaryJsonDecoder::LARGE_OFFSET_SIZE;

    public const KEY_ENTRY_SIZE_SMALL = BinaryJsonDecoder::KEY_ENTRY_SIZE_SMALL;

    public const KEY_ENTRY_SIZE_LARGE = BinaryJsonDecoder::KEY_ENTRY_SIZE_LARGE;

    public const VALUE_ENTRY_SIZE_SMALL = BinaryJsonDecoder::VALUE_ENTRY_SIZE_SMALL;

    public const VALUE_ENTRY_SIZE_LARGE = BinaryJsonDecoder::VALUE_ENTRY_SIZE_LARGE;

    public const OBJECT = 1;

    public const ARRAY = 2;

    public const SCALAR = 3;

    private BinaryJsonDecoder $decoder;

    public function __construct(
        BinaryDataReader $binaryDataReader,
        JsonBinaryDecoderFormatter $jsonBinaryDecoderFormatter
    ) {
        $this->decoder = new BinaryJsonDecoder($binaryDataReader, $jsonBinaryDecoderFormatter);
    }

    public static function makeJsonBinaryDecoder(string $data): self
    {
        return new self(new BinaryDataReader($data), new JsonBinaryDecoderFormatter());
    }

    public function parseToString(): string
    {
        return $this->decoder->decodeDocument();
    }
}
