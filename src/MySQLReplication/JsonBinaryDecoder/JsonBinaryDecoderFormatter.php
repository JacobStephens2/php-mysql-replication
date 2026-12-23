<?php

declare(strict_types=1);

namespace MySQLReplication\JsonBinaryDecoder;

class JsonBinaryDecoderFormatter
{
    public string $jsonString = '';

    public function formatValueBool(bool $bool): void
    {
        $this->jsonString .= var_export($bool, true);
    }

    public function formatValueNumeric(int|string|null|float|bool $val): void
    {
        $this->jsonString .= is_float($val) ? self::encodeDouble($val) : $val;
    }

    public function formatValue(int|string|null|float|bool $val): void
    {
        $this->jsonString .= '"' . self::escapeJsonString($val) . '"';
    }

    public function formatEndObject(): void
    {
        $this->jsonString .= '}';
    }

    public function formatBeginArray(): void
    {
        $this->jsonString .= '[';
    }

    public function formatEndArray(): void
    {
        $this->jsonString .= ']';
    }

    public function formatBeginObject(): void
    {
        $this->jsonString .= '{';
    }

    public function formatNextEntry(): void
    {
        $this->jsonString .= ',';
    }

    public function formatName(string $name): void
    {
        $this->jsonString .= '"' . self::escapeJsonString($name) . '":';
    }

    public function formatValueNull(): void
    {
        $this->jsonString .= 'null';
    }

    public function getJsonString(): string
    {
        return $this->jsonString;
    }

    private static function encodeDouble(float $value): string
    {
        $json = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        if ((float)$json === $value) {
            return $json;
        }

        // A custom serialize_precision can round the value. Use 17 locale-independent digits for a round trip.
        $number = sprintf('%.17h', $value);

        return strpbrk($number, '.e') === false ? $number . '.0' : $number;
    }

    /**
     * Some characters need to be escaped
     * @see http://www.json.org/
     * @see https://stackoverflow.com/questions/1048487/phps-json-encode-does-not-escape-all-json-control-characters
     */
    private static function escapeJsonString(int|string|null|float|bool $value): string
    {
        return str_replace(
            ['\\', '/', '"', "\n", "\r", "\t", "\x08", "\x0c"],
            ['\\\\', '\\/', '\\"', '\\n', '\\r', '\\t', '\\b', '\\f'],
            (string)$value
        );
    }
}
