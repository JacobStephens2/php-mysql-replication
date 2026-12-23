<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\JsonBinaryDecoder;

use InvalidArgumentException;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderFormatter;
use MySQLReplication\JsonBinaryDecoder\JsonBinaryDecoderService;
use PHPUnit\Framework\TestCase;

class JsonBinaryDecoderServiceTest extends TestCase
{
    public function testUsesSuppliedFormatterAndCurrentReaderStateAcrossCalls(): void
    {
        // One byte to skip, then the small object {"a":2} and a standalone INT16 9.
        $reader = new BinaryDataReader("\xff\x00\x01\x00\x0c\x00\x0b\x00\x01\x00\x05\x02\x00a\x05\x09\x00");
        $formatter = new class ($reader) extends JsonBinaryDecoderFormatter {
            public function __construct(private readonly BinaryDataReader $reader)
            {
            }

            public function formatBeginObject(): void
            {
                $this->jsonString .= '@' . $this->reader->getReadBytes();
                parent::formatBeginObject();
            }

            public function formatName(string $name): void
            {
                parent::formatName(strtoupper($name));
            }

            public function formatValueNumeric(int|string|null|float|bool $val): void
            {
                parent::formatValueNumeric($val);
                $this->jsonString .= '!';
            }

            public function getJsonString(): string
            {
                return parent::getJsonString() . '|';
            }
        };
        $formatter->jsonString = 'prefix:';
        $decoder = new JsonBinaryDecoderService(binaryDataReader: $reader, jsonBinaryDecoderFormatter: $formatter);
        $reader->advance(1);

        self::assertSame('prefix:@14{"A":2!}|', $decoder->parseToString());
        self::assertSame("\x05\x09\x00", $reader->getBinaryData());
        self::assertSame('prefix:@14{"A":2!}9!|', $decoder->parseToString());
        self::assertSame('', $reader->getBinaryData());
        self::assertSame('null', $decoder->parseToString());
        self::assertSame('prefix:@14{"A":2!}9!', $formatter->jsonString);
    }

    public function testRootLiteralLeavesTheNextDocumentUnread(): void
    {
        $nextDocument = "\x05\x07\x00"; // Standalone INT16 7.
        $reader = new BinaryDataReader("\x04\x00" . $nextDocument);
        $decoder = new JsonBinaryDecoderService($reader, new JsonBinaryDecoderFormatter());

        self::assertSame('null', $decoder->parseToString());
        self::assertSame($nextDocument, $reader->getBinaryData());
    }

    public function testContainerValidationUsesLengthAtConstruction(): void
    {
        $payload = "\x02\x00\x00\x04\x00"; // Empty small array.
        $reader = new BinaryDataReader($payload);
        $reader->advance(strlen($payload));
        $decoder = new JsonBinaryDecoderService($reader, new JsonBinaryDecoderFormatter());
        $reader->unread($payload);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Document is not long enough to contain the two length fields');

        $decoder->parseToString();
    }
}
