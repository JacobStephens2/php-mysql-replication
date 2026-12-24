<?php

declare(strict_types=1);

namespace MySQLReplication\Gtid;

use MySQLReplication\BinaryDataReader\BinaryDataReader;

class Gtid
{
    private const SID_LENGTH = 16;
    private const INTERVAL_LENGTH = 2 * BinaryDataReader::UNSIGNED_INT64_LENGTH;

    private array $intervals = [];
    private string $sid;

    public function __construct(string $gtid)
    {
        if ((bool)preg_match(
            '/^([0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12})((?::[0-9-]+)+)$/',
            $gtid,
            $matches
        ) === false) {
            throw new GtidException(GtidException::INCORRECT_GTID_MESSAGE, GtidException::INCORRECT_GTID_CODE);
        }

        $this->sid = $matches[1];
        $ranges = [];
        foreach (explode(':', substr($matches[2], 1)) as $range) {
            $bounds = explode('-', $range);
            $ranges[] = [(int)$bounds[0], (int)($bounds[1] ?? $bounds[0])];
        }
        $this->mergeIntervals($ranges);
    }

    public function __toString(): string
    {
        $gtid = $this->sid;
        foreach ($this->intervals as [$start, $end]) {
            $gtid .= ':' . ($start === $end ? $start : $start . '-' . $end);
        }

        return $gtid;
    }

    public function mergeIfSameSource(self $gtid): bool
    {
        if (strcasecmp($this->sid, $gtid->sid) !== 0) {
            return false;
        }

        $this->mergeIntervals($gtid->intervals);
        return true;
    }

    public function getEncoded(): string
    {
        $buffer = pack('H*', str_replace('-', '', $this->sid));
        $buffer .= BinaryDataReader::pack64bit(count($this->intervals));

        foreach ($this->intervals as [$start, $end]) {
            $buffer .= BinaryDataReader::pack64bit($start);
            // The wire interval excludes its upper bound. Keep the high bit in integer form.
            $buffer .= BinaryDataReader::pack64bit($end === PHP_INT_MAX ? PHP_INT_MIN : $end + 1);
        }

        return $buffer;
    }

    public function getEncodedLength(): int
    {
        return self::SID_LENGTH
            + BinaryDataReader::UNSIGNED_INT64_LENGTH
            + self::INTERVAL_LENGTH * count($this->intervals);
    }

    private function mergeIntervals(array $ranges): void
    {
        $last = count($this->intervals) - 1;
        if ($last >= 0 && $ranges[0][0] < $this->intervals[$last][0]) {
            $ranges = array_merge($this->intervals, $ranges);
            $this->intervals = [];
        }
        if (count($ranges) > 1) {
            sort($ranges);
        }
        foreach ($ranges as [$start, $end]) {
            $last = count($this->intervals) - 1;
            if ($last >= 0 && $start - 1 <= $this->intervals[$last][1]) {
                $this->intervals[$last][1] = max($end, $this->intervals[$last][1]);
            } else {
                $this->intervals[] = [$start, $end];
            }
        }
    }
}
