<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Gtid;

use MySQLReplication\Gtid\Gtid;
use MySQLReplication\Gtid\GtidCollection;
use PHPUnit\Framework\TestCase;

class GtidCollectionTest extends TestCase
{
    private GtidCollection $gtidCollection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gtidCollection = new GtidCollection();

        $this->gtidCollection->add(new Gtid('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-177592'));
        $this->gtidCollection->add(new Gtid('BBBBBBBB-CCCC-FFFF-DDDD-AAAAAAAAAAAA:1'));
    }

    public function testCombinesOutOfOrderIntervalsForRepeatedSources(): void
    {
        $sid = '00112233-4455-6677-8899-aabbccddeeff';
        $set = GtidCollection::makeCollectionFromString($sid . ':7-9,' . strtoupper($sid) . ':10:1-3');

        self::assertSame($sid . ':1-3:7-10', (string)$set);
    }

    public function testShouldGetEncodedLength(): void
    {
        self::assertSame(88, $this->gtidCollection->getEncodedLength());
    }

    public function testEncodedLengthMatchesSerializedSetWithMultipleIntervals(): void
    {
        $set = GtidCollection::makeCollectionFromString('00112233-4455-6677-8899-aabbccddeeff:7:11-15');

        self::assertSame(strlen($set->getEncoded()), $set->getEncodedLength());
    }

    public function testEncodedLengthRemainsAvailableForSingletonAtIntegerLimit(): void
    {
        $set = GtidCollection::makeCollectionFromString('00112233-4455-6677-8899-aabbccddeeff:' . PHP_INT_MAX);

        self::assertSame(48, $set->getEncodedLength());
        self::assertSame('0000000000000080', bin2hex(substr($set->getEncoded(), -8)));
    }

    public function testShouldGetEncoded(): void
    {
        self::assertSame(
            '02000000000000009b1c8d182a7611e5a26b000c2976f3f301000000000000000100000000000000b9b5020000000000bbbbbbbbccccffffddddaaaaaaaaaaaa010000000000000001000000000000000200000000000000',
            bin2hex($this->gtidCollection->getEncoded())
        );
    }

    public function testShouldCreateCollection(): void
    {
        self::assertCount(1, GtidCollection::makeCollectionFromString('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-177592'));
    }
}
