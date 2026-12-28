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
        $directory = dirname($this->path);
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                foreach (scandir($path) ?: [] as $child) {
                    if ($child !== '.' && $child !== '..') {
                        unlink($path . '/' . $child);
                    }
                }
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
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

    public function testSymlinkCheckpointIsNotFollowed(): void
    {
        $target = dirname($this->path) . '/target.json';
        file_put_contents($target, '{"file":"mysql-bin.000001","position":"100"}');
        chmod($target, 0600);
        symlink($target, $this->path);

        $config = $this->restartConfig();

        self::assertSame('', $config->binLogFileName);
        self::assertSame('', $config->binLogPosition);
        self::assertStringContainsString('invalid', (string)ob_get_contents());
    }

    #[DataProvider('nonPrivateModes')]
    public function testCheckpointAccessibleToOthersIsRejected(int $mode): void
    {
        file_put_contents($this->path, '{"file":"mysql-bin.000001","position":"100"}');
        chmod($this->path, $mode);

        $config = $this->restartConfig();

        self::assertSame('', $config->binLogFileName);
        self::assertSame('', $config->binLogPosition);
        self::assertStringContainsString('invalid', (string)ob_get_contents());
    }

    public static function nonPrivateModes(): iterable
    {
        yield 'group and world readable' => [0644];
        yield 'group readable' => [0640];
        yield 'world writable' => [0666];
    }

    public function testCheckpointInSharedDirectoryIsRejected(): void
    {
        file_put_contents($this->path, '{"file":"mysql-bin.000001","position":"100"}');
        chmod($this->path, 0600);
        chmod(dirname($this->path), 0777);

        $config = $this->restartConfig();

        self::assertSame('', $config->binLogFileName);
        self::assertSame('', $config->binLogPosition);
        self::assertStringContainsString('invalid', (string)ob_get_contents());
    }

    public function testSaveRefusesASharedDirectory(): void
    {
        chmod(dirname($this->path), 0777);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private');
        try {
            BinLogBootstrap::save($this->path, 'mysql-bin.000001', '100');
        } finally {
            self::assertFileDoesNotExist($this->path);
        }
    }

    public function testSaveAndLoadRefuseASymlinkedDirectory(): void
    {
        $real = dirname($this->path) . '/real';
        mkdir($real, 0700);
        file_put_contents($real . '/position.json', '{"file":"mysql-bin.000001","position":"100"}');
        chmod($real . '/position.json', 0600);
        symlink($real, dirname($this->path) . '/linked');
        $linkedPath = dirname($this->path) . '/linked/position.json';

        $config = BinLogBootstrap::startFromPosition(new ConfigBuilder(), $linkedPath)->build();
        self::assertSame('', $config->binLogFileName);
        self::assertSame('', $config->binLogPosition);

        $this->expectException(\RuntimeException::class);
        BinLogBootstrap::save($linkedPath, 'mysql-bin.000001', '200');
    }

    public function testSaveReplacesASymlinkInsteadOfFollowingIt(): void
    {
        $target = dirname($this->path) . '/target.json';
        file_put_contents($target, 'do not touch');
        chmod($target, 0600);
        symlink($target, $this->path);

        BinLogBootstrap::save($this->path, 'mysql-bin.000001', '100');

        self::assertSame('do not touch', file_get_contents($target));
        self::assertFalse(is_link($this->path));
        self::assertSame('100', $this->restartConfig()->binLogPosition);
    }

    public function testSaveCreatesAPrivateCheckpointDirectory(): void
    {
        $nested = dirname($this->path) . '/nested/position.json';

        BinLogBootstrap::save($nested, 'mysql-bin.000001', '100');

        self::assertSame(0700, fileperms(dirname($nested)) & 0777);
        self::assertSame(0600, fileperms($nested) & 0777);
        $config = BinLogBootstrap::startFromPosition(new ConfigBuilder(), $nested)->build();
        self::assertSame('100', $config->binLogPosition);
    }

    public function testNonRegularCheckpointIsRejectedWithoutOpeningIt(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('posix_mkfifo is not available.');
        }
        posix_mkfifo($this->path, 0600);

        $config = $this->restartConfig();

        self::assertSame('', $config->binLogFileName);
        self::assertStringContainsString('invalid', (string)ob_get_contents());
    }

    #[DataProvider('unusablePositions')]
    public function testFreshStartExplainsWhyThereIsNoPosition(?string $contents, string $reason): void
    {
        if ($contents !== null) {
            file_put_contents($this->path, $contents);
            chmod($this->path, 0600);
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
        yield 'serialized payload' => ['O:8:"stdClass":0:{}', 'invalid'];
        yield 'extra field' => ['{"file":"mysql-bin.000001","position":"100","gtid":"x"}', 'invalid'];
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
