<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\BinLog;

use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\BinLog\BinLogException;
use MySQLReplication\BinLog\BinLogStreamInitializer;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Repository\MasterStatusDTO;
use MySQLReplication\Repository\RepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class BinLogStreamInitializerTest extends TestCase
{
    private const MYSQL_SID = '00112233-4455-6677-8899-aabbccddeeff';
    private const MARIADB_GTID = '0-1-42';
    private const MARIADB_SETTINGS = [
        "\x03SET @mariadb_slave_capability = 4",
        "\x03SET @slave_connect_state = '0-1-42'",
        "\x03SET @slave_gtid_strict_mode = 0",
        "\x03SET @slave_gtid_ignore_duplicates = 0",
    ];

    #[DataProvider('heartbeatVariables')]
    public function testStartsWithChecksumHeartbeatAndDefaultUuid(string $version, string $heartbeatVariable): void
    {
        $config = self::replicaConfig()
            ->withHeartbeatPeriod(0.5)
            ->withBinLogFileName('binlog.000001')
            ->withBinLogPosition('4')
            ->build();
        $progress = new BinLogCurrent();
        $transcript = [];
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects(self::once())->method('getVersion')
            ->willReturnCallback(static function () use ($version, &$transcript): string {
                $transcript[] = 'read server version';

                return $version;
            });
        $repository->expects(self::never())->method('isCheckSum');
        $repository->expects(self::never())->method('getMasterStatus');
        $initializer = new BinLogStreamInitializer(
            $config,
            $repository,
            new NullLogger(),
            static function (string $payload) use (&$transcript, $progress): void {
                self::assertSame([], $progress->jsonSerialize());
                $transcript[] = $payload;
            }
        );

        $initializer->start(true, $progress);

        self::assertSame([
            "\x03SET @master_binlog_checksum = @@global.binlog_checksum",
            'read server version',
            "\x03SET @" . $heartbeatVariable . ' = 500000000',
            "\x03SET @slave_uuid = '0015d2b6-8a06-4e5e-8c07-206ef3fbd274', @replica_uuid = '0015d2b6-8a06-4e5e-8c07-206ef3fbd274'",
            self::registration(),
            "\x12\x04\x00\x00\x00\x00\x00\x04\x03\x02\x01binlog.000001",
        ], $transcript);
        self::assertSame('4', $progress->getBinLogPosition());
        self::assertSame('binlog.000001', $progress->getBinFileName());
    }

    public static function heartbeatVariables(): iterable
    {
        yield 'before 8.4.0' => ['8.3.0', 'master_heartbeat_period'];
        yield 'from 8.4.0' => ['8.4.0', 'source_heartbeat_period'];
    }

    #[DataProvider('filePositions')]
    public function testResolvesFilePositionOnlyWhenBothFieldsAreEmpty(
        string $file,
        string $position,
        string $expectedFile,
        string $expectedPosition,
        string $dump,
        bool $readStatus
    ): void {
        $config = self::replicaConfig()
            ->withSlaveUuid('')
            ->withBinLogFileName($file)
            ->withBinLogPosition($position)
            ->build();
        $progress = new BinLogCurrent();
        $transcript = [];
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects(self::never())->method('getVersion');
        $repository->expects(self::exactly((int)$readStatus))->method('getMasterStatus')
            ->willReturnCallback(static function () use (&$transcript): MasterStatusDTO {
                $transcript[] = 'read server position';

                return new MasterStatusDTO('257', 'binlog.000009');
            });
        $initializer = new BinLogStreamInitializer(
            $config,
            $repository,
            new NullLogger(),
            static function (string $payload) use (&$transcript, $progress): void {
                self::assertSame([], $progress->jsonSerialize());
                $transcript[] = $payload;
            }
        );

        $initializer->start(false, $progress);

        self::assertSame(
            $readStatus ? [self::registration(), 'read server position', $dump] : [self::registration(), $dump],
            $transcript
        );
        self::assertSame($expectedPosition, $progress->getBinLogPosition());
        self::assertSame($expectedFile, $progress->getBinFileName());
    }

    public static function filePositions(): iterable
    {
        yield 'server position' => [
            '', '', 'binlog.000009', '257', "\x12\x01\x01\x00\x00\x00\x00\x04\x03\x02\x01binlog.000009", true,
        ];
        yield 'file only' => [
            'binlog.000002', '', 'binlog.000002', '', "\x12\x00\x00\x00\x00\x00\x00\x04\x03\x02\x01binlog.000002", false,
        ];
        yield 'position only' => ['', '513', '', '513', "\x12\x01\x02\x00\x00\x00\x00\x04\x03\x02\x01", false];
        yield 'zero position only' => ['', '0', '', '0', "\x12\x00\x00\x00\x00\x00\x00\x04\x03\x02\x01", false];
    }

    #[DataProvider('mysqlGtidSets')]
    public function testStartsMysqlGtidDumpAfterMariaDbSettings(string $gtid, string $dump): void
    {
        $config = self::replicaConfig()
            ->withSlaveUuid('')
            ->withMariaDbGtid(self::MARIADB_GTID)
            ->withGtid($gtid)
            ->build();
        $progress = new BinLogCurrent();
        $commands = [];
        $progressBeforeResponses = [];
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects(self::never())->method('getVersion');
        $repository->expects(self::never())->method('getMasterStatus');
        $initializer = new BinLogStreamInitializer(
            $config,
            $repository,
            new NullLogger(),
            static function (string $payload) use (&$commands, &$progressBeforeResponses, $progress): void {
                $commands[] = $payload;
                $progressBeforeResponses[] = $progress->jsonSerialize();
            }
        );

        $initializer->start(false, $progress);

        self::assertSame([self::registration(), ...self::MARIADB_SETTINGS, $dump], $commands);
        self::assertSame([[], [], [], [], [], [
            'mariaDbGtid' => self::MARIADB_GTID,
        ]], $progressBeforeResponses);
        self::assertSame([
            'gtid' => $gtid,
            'mariaDbGtid' => self::MARIADB_GTID,
        ], $progress->jsonSerialize());
    }

    public static function mysqlGtidSets(): array
    {
        // Command, flags, server ID, three-byte empty filename and position 4.
        $dumpHeader = '1e000004030201030000000000000400000000000000';
        $sid = '00112233445566778899aabbccddeeff';
        $firstInterval = '07000000000000000800000000000000';

        return [
            'one interval' => [
                self::MYSQL_SID . ':7',
                hex2bin($dumpHeader . '300000000100000000000000' . $sid . '0100000000000000' . $firstInterval),
            ],
            'multiple intervals' => [
                self::MYSQL_SID . ':7:11-15',
                hex2bin($dumpHeader . '400000000100000000000000' . $sid . '0200000000000000' . $firstInterval
                    . '0b000000000000000f00000000000000'),
            ],
        ];
    }

    #[DataProvider('failedCommands')]
    public function testStopsOnFailedCommandAndKeepsOnlyConfirmedProgress(string $gtid, ?string $dump): void
    {
        $config = self::replicaConfig()
            ->withSlaveUuid('')
            ->withMariaDbGtid(self::MARIADB_GTID)
            ->withGtid($gtid)
            ->withBinLogFileName('binlog.000001')
            ->withBinLogPosition('4')
            ->build();
        $expectedCommands = [self::registration(), ...self::MARIADB_SETTINGS];
        if ($dump !== null) {
            $expectedCommands[] = $dump;
        }
        $commands = [];
        $failure = new BinLogException('Command rejected', 1234);
        $progress = new BinLogCurrent();
        $repository = $this->createMock(RepositoryInterface::class);
        $repository->expects(self::never())->method('getMasterStatus');
        $initializer = new BinLogStreamInitializer(
            $config,
            $repository,
            new NullLogger(),
            static function (string $payload) use (&$commands, $expectedCommands, $failure): void {
                $commands[] = $payload;
                if (count($commands) === count($expectedCommands)) {
                    throw $failure;
                }
            }
        );

        try {
            $initializer->start(false, $progress);
            self::fail('The command exception must propagate.');
        } catch (BinLogException $actual) {
            self::assertSame($failure, $actual);
        }

        self::assertSame($expectedCommands, $commands);
        self::assertSame($dump === null ? [] : [
            'mariaDbGtid' => self::MARIADB_GTID,
        ], $progress->jsonSerialize());
    }

    public static function failedCommands(): iterable
    {
        yield 'last MariaDB setting' => ['', null];
        yield 'file dump after MariaDB setup' => ['', "\x12\x04\x00\x00\x00\x00\x00\x04\x03\x02\x01binlog.000001"];
        yield 'GTID dump after MariaDB setup' => self::mysqlGtidSets()['one interval'];
    }

    private static function replicaConfig(): ConfigBuilder
    {
        return (new ConfigBuilder())
            ->withUser('replica')
            ->withPassword('registration-secret')
            ->withPort(3307)
            ->withSlaveId(0x01020304);
    }

    private static function registration(): string
    {
        $host = (string)gethostname();

        return "\x15\x04\x03\x02\x01" . chr(strlen($host)) . $host
            . "\x07replica\x00\xeb\x0c\x00\x00\x00\x00\x00\x00\x00\x00";
    }
}
