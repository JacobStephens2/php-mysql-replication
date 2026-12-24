<?php

declare(strict_types=1);

namespace MySQLReplication\Gtid;

use Doctrine\Common\Collections\ArrayCollection;
use MySQLReplication\BinaryDataReader\BinaryDataReader;

/**
 * @extends ArrayCollection<int, Gtid>
 */
class GtidCollection extends ArrayCollection
{
    public function __toString(): string
    {
        return implode(',', $this->toArray());
    }

    public static function makeCollectionFromString(string $gtids): self
    {
        $collection = new self();
        $sources = [];
        foreach (array_filter(explode(',', $gtids)) as $gtid) {
            $gtid = trim($gtid);
            $separator = strpos($gtid, ':');
            if ($separator === false) {
                throw new GtidException(GtidException::INCORRECT_GTID_MESSAGE, GtidException::INCORRECT_GTID_CODE);
            }
            $sid = substr($gtid, 0, $separator);
            $key = strtolower($sid);
            $sources[$key] = ($sources[$key] ?? $sid) . substr($gtid, $separator);
        }
        foreach ($sources as $gtid) {
            $collection->add(new Gtid($gtid));
        }

        return $collection;
    }

    public function getEncodedLength(): int
    {
        $l = 8;
        foreach ($this->toArray() as $gtid) {
            $l += $gtid->getEncodedLength();
        }

        return $l;
    }

    public function getEncoded(): string
    {
        $s = BinaryDataReader::pack64bit($this->count());
        foreach ($this->toArray() as $gtid) {
            $s .= $gtid->getEncoded();
        }

        return $s;
    }
}
