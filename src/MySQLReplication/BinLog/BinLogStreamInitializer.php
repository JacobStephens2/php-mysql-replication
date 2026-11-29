<?php

declare(strict_types=1);

namespace MySQLReplication\BinLog;

use Closure;
use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Config\Config;
use MySQLReplication\Gtid\GtidCollection;
use MySQLReplication\Repository\RepositoryInterface;
use Psr\Log\LoggerInterface;

/** @internal */
final class BinLogStreamInitializer
{
    private const COM_QUERY = 0x03;
    private const COM_BINLOG_DUMP = 0x12;
    private const COM_REGISTER_SLAVE = 0x15;
    private const COM_BINLOG_DUMP_GTID = 0x1e;

    /** @param Closure(string): void $exchange Writes a command payload and checks its response synchronously. */
    public function __construct(
        private readonly Config $config,
        private readonly RepositoryInterface $repository,
        private readonly LoggerInterface $logger,
        private readonly Closure $exchange
    ) {
    }

    public function start(bool $checkSum, BinLogCurrent $progress): void
    {
        if ($checkSum) {
            $this->executeSql('SET @master_binlog_checksum = @@global.binlog_checksum');
        }

        if ($this->config->heartbeatPeriod > 0.00) {
            $heartbeatVariable = version_compare($this->repository->getVersion(), '8.4.0') >= 0
                ? 'source_heartbeat_period'
                : 'master_heartbeat_period';
            $this->executeSql('SET @' . $heartbeatVariable . ' = ' . $this->config->heartbeatPeriod * 1000000000);

            $this->logger->debug('Heartbeat period set to ' . $this->config->heartbeatPeriod . ' seconds');
        }

        if ($this->config->slaveUuid !== '') {
            $this->executeSql(
                'SET @slave_uuid = \'' . $this->config->slaveUuid . '\', @replica_uuid = \'' . $this->config->slaveUuid . '\''
            );

            $this->logger->debug('Salve uuid set to ' . $this->config->slaveUuid);
        }

        $this->registerSlave();

        if ($this->config->mariaDbGtid !== '') {
            $this->configureMariaDbGtid($progress);
        }
        if ($this->config->gtid !== '') {
            $this->dumpFromGtid($progress);
        } else {
            $this->dumpFromFilePosition($progress);
        }
    }

    private function executeSql(string $sql): void
    {
        ($this->exchange)(chr(self::COM_QUERY) . $sql);
    }

    /**
     * @see https://dev.mysql.com/doc/internals/en/com-register-slave.html
     */
    private function registerSlave(): void
    {
        $host = (string)gethostname();
        $hostLength = strlen($host);
        $userLength = strlen($this->config->user);

        $data = chr(self::COM_REGISTER_SLAVE);
        $data .= pack('V', $this->config->slaveId);
        $data .= pack('C', $hostLength);
        $data .= $host;
        $data .= pack('C', $userLength);
        $data .= $this->config->user;
        $data .= chr(0); // Registration does not need the authentication password.
        $data .= pack('v', $this->config->port);
        $data .= pack('V', 0);
        $data .= pack('V', 0);

        ($this->exchange)($data);

        $this->logger->debug('Slave registered with id ' . $this->config->slaveId);
    }

    private function configureMariaDbGtid(BinLogCurrent $progress): void
    {
        $this->executeSql('SET @mariadb_slave_capability = 4');
        $this->executeSql('SET @slave_connect_state = \'' . $this->config->mariaDbGtid . '\'');
        $this->executeSql('SET @slave_gtid_strict_mode = 0');
        $this->executeSql('SET @slave_gtid_ignore_duplicates = 0');

        $progress->setMariaDbGtid($this->config->mariaDbGtid);

        $this->logger->debug('Set Maria GTID to start from: ' . $this->config->mariaDbGtid);
    }

    private function dumpFromGtid(BinLogCurrent $progress): void
    {
        $encodedGtidSet = GtidCollection::makeCollectionFromString($this->config->gtid)->getEncoded();
        $encodedGtidSetLength = strlen($encodedGtidSet);

        $data = chr(self::COM_BINLOG_DUMP_GTID);
        $data .= pack('S', 0);
        $data .= pack('I', $this->config->slaveId);
        $data .= pack('I', 3);
        $data .= chr(0);
        $data .= chr(0);
        $data .= chr(0);
        $data .= BinaryDataReader::pack64bit(4);
        $data .= pack('V', $encodedGtidSetLength);
        $data .= $encodedGtidSet;

        ($this->exchange)($data);

        $progress->setGtid($this->config->gtid);

        $this->logger->debug('Set GTID to start from: ' . $this->config->gtid);
    }

    /**
     * 1              [12] COM_BINLOG_DUMP
     * 4              binlog-pos
     * 2              flags
     * 4              server-id
     * string[EOF]    binlog-filename
     */
    private function dumpFromFilePosition(BinLogCurrent $progress): void
    {
        $binFilePos = $this->config->binLogPosition;
        $binFileName = $this->config->binLogFileName;
        // if not set start from newest binlog
        if ($binFilePos === '' && $binFileName === '') {
            $masterStatusDTO = $this->repository->getMasterStatus();
            $binFilePos = $masterStatusDTO->position;
            $binFileName = $masterStatusDTO->file;
        }

        $data = chr(self::COM_BINLOG_DUMP);
        $data .= pack('I', $binFilePos);
        $data .= pack('v', 0);
        $data .= pack('I', $this->config->slaveId);
        $data .= $binFileName;

        ($this->exchange)($data);

        $progress->setBinLogPosition($binFilePos);
        $progress->setBinFileName($binFileName);

        $this->logger->debug('Set binlog to start from: ' . $binFileName . ':' . $binFilePos);
    }
}
