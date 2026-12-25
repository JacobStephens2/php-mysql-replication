<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit;

use example\BinLogBootstrap;
use example\MyEventSubscribers;
use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\Config\Config;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\DTO\XidDTO;
use MySQLReplication\Event\EventInfo;
use MySQLReplication\Event\RowEvent\ColumnDTOCollection;
use MySQLReplication\Event\RowEvent\TableMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../example/resuming.php';

final class ResumingExampleTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/resume-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->path = $directory . '/position.json';
        ob_start();
    }

    protected function tearDown(): void
    {
        ob_end_clean();
        if (is_file($this->path)) {
            unlink($this->path);
        }
        rmdir(dirname($this->path));
    }

    public function testTableMapKeepsTheLastCommitForRestart(): void
    {
        $subscriber = new MyEventSubscribers($this->path);
        $current = new BinLogCurrent();
        $current->setBinFileName('mysql-bin.000001');
        $subscriber->onXID(new XidDTO(
            new EventInfo(0, ConstEventType::XID_EVENT->value, 1, 27, '100', 0, false, $current),
            '1'
        ));
        $map = new TableMap('demo', 'items', '1', 1, new ColumnDTOCollection());
        $subscriber->onTableMap(new TableMapDTO(
            new EventInfo(0, ConstEventType::TABLE_MAP_EVENT->value, 1, 40, '140', 0, false, $current),
            $map
        ));

        $restart = $this->restartConfig();
        self::assertSame('100', $restart->binLogPosition);
        self::assertSame('mysql-bin.000001', $restart->binLogFileName);
        self::assertJsonStringEqualsJsonFile($this->path, '{"file":"mysql-bin.000001","position":"100"}');
        self::assertSame(0600, fileperms($this->path) & 0777);

        $subscriber->onWrite(new WriteRowsDTO(
            new EventInfo(0, ConstEventType::WRITE_ROWS_EVENT_V2->value, 1, 40, '180', 0, false, $current),
            $map,
            1,
            [[
                'id' => 1,
            ]]
        ));
        self::assertSame('100', $this->restartConfig()->binLogPosition);

        $subscriber->onXID(new XidDTO(
            new EventInfo(0, ConstEventType::XID_EVENT->value, 1, 27, '207', 0, false, $current),
            '2'
        ));
        self::assertSame('207', $this->restartConfig()->binLogPosition);
    }

    public function testStartingPositionIsAvailableBeforeTheFirstCommit(): void
    {
        BinLogBootstrap::save($this->path, 'sales+west-bin.000001', '257');

        $restart = $this->restartConfig();
        self::assertSame('sales+west-bin.000001', $restart->binLogFileName);
        self::assertSame('257', $restart->binLogPosition);
    }

    public function testUnusableStartingPointStopsBeforeConsumingRows(): void
    {
        $this->expectException(\RuntimeException::class);
        BinLogBootstrap::save($this->path, '', '0');
    }

    #[DataProvider('unusablePositions')]
    public function testFreshStartExplainsWhyThereIsNoPosition(?string $contents, string $reason): void
    {
        if ($contents !== null) {
            file_put_contents($this->path, $contents);
        }

        $config = $this->restartConfig();

        self::assertSame('', $config->binLogFileName);
        self::assertSame('', $config->binLogPosition);
        self::assertStringContainsString($reason, (string)ob_get_contents());
        self::assertStringContainsString('starting fresh', (string)ob_get_contents());
    }

    public static function unusablePositions(): iterable
    {
        yield 'missing' => [null, 'missing'];
        yield 'truncated' => ['{', 'invalid'];
        yield 'no position' => ['{"file":"mysql-bin.000001"}', 'invalid'];
        yield 'empty filename' => ['{"file":"","position":"100"}', 'invalid'];
        yield 'path' => ['{"file":"../other","position":"100"}', 'invalid'];
        yield 'wrong type' => ['{"file":"mysql-bin.000001","position":true}', 'invalid'];
        yield 'fraction' => ['{"file":"mysql-bin.000001","position":"4.5"}', 'invalid'];
        yield 'before header' => ['{"file":"mysql-bin.000001","position":"3"}', 'invalid'];
        yield 'inside first event header' => ['{"file":"mysql-bin.000001","position":"5"}', 'invalid'];
        yield 'overflow' => ['{"file":"mysql-bin.000001","position":"4294967296"}', 'invalid'];
    }

    private function restartConfig(): Config
    {
        return BinLogBootstrap::startFromPosition(new ConfigBuilder(), $this->path)->build();
    }
}
