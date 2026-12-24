<?php

declare(strict_types=1);

namespace MySQLReplication\Event;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\BinLog\BinLogServerInfo;
use MySQLReplication\Config\Config;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\FormatDescriptionEventDTO;
use MySQLReplication\Event\DTO\HeartbeatDTO;
use MySQLReplication\Event\DTO\QueryDTO;
use MySQLReplication\Event\DTO\RotateDTO;
use MySQLReplication\Event\RowEvent\RowEventDecoder;
use MySQLReplication\Gtid\GtidProgress;

readonly class EventDecoder
{
    private const MARIADB_DUMMY_QUERY = '# Dum';

    private const EOF_HEADER_VALUE = 254;

    private GtidProgress $gtidProgress;

    public function __construct(
        private RowEventDecoder $rowEventDecoder,
        private Config $config,
        private BinLogServerInfo $binLogServerInfo,
        private bool $checkSum,
        private BinLogCurrent $binLogCurrent
    ) {
        $this->gtidProgress = new GtidProgress($binLogCurrent);
    }

    public function decode(string $response): ?EventDTO
    {
        $binaryDataReader = new BinaryDataReader($response);

        // check EOF_Packet -> https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_eof_packet.html
        if ($binaryDataReader->readUInt8() === self::EOF_HEADER_VALUE) {
            return null;
        }

        $eventInfo = $this->createEventInfo($binaryDataReader);
        $eventDTO = match ($eventInfo->type) {
            ConstEventType::TABLE_MAP_EVENT->value => $this->rowEventDecoder->decode($eventInfo, $binaryDataReader),
            ConstEventType::ROTATE_EVENT->value => $this->decodeRotate($eventInfo, $binaryDataReader),
            ConstEventType::GTID_LOG_EVENT->value => (new GtidEvent(
                $eventInfo,
                $binaryDataReader,
                $this->binLogServerInfo
            ))->makeGTIDLogDTO(),
            ConstEventType::HEARTBEAT_LOG_EVENT->value => new HeartbeatDTO($eventInfo),
            ConstEventType::MARIA_GTID_EVENT->value => (new MariaDbGtidEvent(
                $eventInfo,
                $binaryDataReader,
                $this->binLogServerInfo
            ))->makeMariaDbGTIDLogDTO(),
            default => $this->decodeOrdinaryEvent($eventInfo, $binaryDataReader),
        };

        // A real statement can contain the dummy marker inside a string literal.
        $hasDummyMarker = $eventDTO instanceof QueryDTO && $this->binLogServerInfo->isMariaDb()
            && str_contains($eventDTO->query, self::MARIADB_DUMMY_QUERY);
        if ($hasDummyMarker && str_starts_with(ltrim($eventDTO->query), self::MARIADB_DUMMY_QUERY)) {
            return null;
        }
        $this->gtidProgress->observe($eventInfo->type, $eventDTO);

        if ($hasDummyMarker || $eventDTO === null || !$this->config->checkEvent($eventDTO->getEventInfo()->type)) {
            return null;
        }

        return $eventDTO;
    }

    private function decodeOrdinaryEvent(EventInfo $eventInfo, BinaryDataReader $binaryDataReader): ?EventDTO
    {
        if (!$this->config->checkEvent($eventInfo->type) && !$this->gtidProgress->needsEvent($eventInfo->type)) {
            return null;
        }

        return match ($eventInfo->type) {
            ConstEventType::XID_EVENT->value => (new XidEvent(
                $eventInfo,
                $binaryDataReader,
                $this->binLogServerInfo
            ))->makeXidDTO(),
            ConstEventType::QUERY_EVENT->value => (new QueryEvent(
                $eventInfo,
                $binaryDataReader,
                $this->binLogServerInfo
            ))->makeQueryDTO(),
            ConstEventType::ROWS_QUERY_LOG_EVENT->value => (new RowsQueryEvent(
                $eventInfo,
                $binaryDataReader,
                $this->binLogServerInfo
            ))->makeRowsQueryDTO(),
            ConstEventType::FORMAT_DESCRIPTION_EVENT->value => new FormatDescriptionEventDTO($eventInfo),
            default => $this->rowEventDecoder->decodeRowChangeIfSupported($eventInfo, $binaryDataReader),
        };
    }

    private function decodeRotate(EventInfo $eventInfo, BinaryDataReader $binaryDataReader): RotateDTO
    {
        $this->rowEventDecoder->clearTableMaps();
        return (new RotateEvent($eventInfo, $binaryDataReader, $this->binLogServerInfo))->makeRotateEventDTO();
    }

    /**
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_replication_binlog_event.html#sect_protocol_replication_binlog_event_header
     */
    private function createEventInfo(BinaryDataReader $binaryDataReader): EventInfo
    {
        return new EventInfo(
            $binaryDataReader->readInt32(),
            $binaryDataReader->readUInt8(),
            $binaryDataReader->readUInt32(),
            $binaryDataReader->readInt32(),
            (string)$binaryDataReader->readInt32(),
            $binaryDataReader->readUInt16(),
            $this->checkSum,
            $this->binLogCurrent
        );
    }
}
