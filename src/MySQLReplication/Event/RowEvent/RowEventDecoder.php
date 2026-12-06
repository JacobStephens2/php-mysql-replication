<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Cache\ArrayCache;
use MySQLReplication\Config\Config;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Definitions\ConstFieldType;
use MySQLReplication\Event\DTO\DeleteRowsDTO;
use MySQLReplication\Event\DTO\RowsDTO;
use MySQLReplication\Event\DTO\TableMapDTO;
use MySQLReplication\Event\DTO\UpdateRowsDTO;
use MySQLReplication\Event\DTO\WriteRowsDTO;
use MySQLReplication\Event\EventInfo;
use MySQLReplication\Exception\MySQLReplicationException;
use MySQLReplication\Repository\FieldDTO;
use MySQLReplication\Repository\FieldDTOCollection;
use MySQLReplication\Repository\RepositoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;

readonly class RowEventDecoder
{
    private const BIT_COUNT_IN_BYTE = [
        0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4,
        1, 2, 2, 3, 2, 3, 3, 4, 2, 3, 3, 4, 3, 4, 4, 5,
        1, 2, 2, 3, 2, 3, 3, 4, 2, 3, 3, 4, 3, 4, 4, 5,
        2, 3, 3, 4, 3, 4, 4, 5, 3, 4, 4, 5, 4, 5, 5, 6,
        1, 2, 2, 3, 2, 3, 3, 4, 2, 3, 3, 4, 3, 4, 4, 5,
        2, 3, 3, 4, 3, 4, 4, 5, 3, 4, 4, 5, 4, 5, 5, 6,
        2, 3, 3, 4, 3, 4, 4, 5, 3, 4, 4, 5, 4, 5, 5, 6,
        3, 4, 4, 5, 4, 5, 5, 6, 4, 5, 5, 6, 5, 6, 6, 7,
        1, 2, 2, 3, 2, 3, 3, 4, 2, 3, 3, 4, 3, 4, 4, 5,
        2, 3, 3, 4, 3, 4, 4, 5, 3, 4, 4, 5, 4, 5, 5, 6,
        2, 3, 3, 4, 3, 4, 4, 5, 3, 4, 4, 5, 4, 5, 5, 6,
        3, 4, 4, 5, 4, 5, 5, 6, 4, 5, 5, 6, 5, 6, 6, 7,
        2, 3, 3, 4, 3, 4, 4, 5, 3, 4, 4, 5, 4, 5, 5, 6,
        3, 4, 4, 5, 4, 5, 5, 6, 4, 5, 5, 6, 5, 6, 6, 7,
        3, 4, 4, 5, 4, 5, 5, 6, 4, 5, 5, 6, 5, 6, 6, 7,
        4, 5, 5, 6, 5, 6, 6, 7, 5, 6, 6, 7, 6, 7, 7, 8,
    ];

    private CacheInterface $cache;
    private Config $config;

    public function __construct(
        private RepositoryInterface $repository,
        ?CacheInterface $cache = null,
        ?Config $config = null,
        private LoggerInterface $logger = new NullLogger()
    ) {
        $this->config = $config ?? (new ConfigBuilder())->build();
        $this->cache = $cache ?? new ArrayCache($this->config->tableCacheSize);
    }

    public function decode(EventInfo $eventInfo, BinaryDataReader $binaryDataReader): TableMapDTO|RowsDTO|null
    {
        $bodyEndBytes = $binaryDataReader->getReadBytes() + $eventInfo->getSizeNoHeader();

        return match ($eventInfo->type) {
            ConstEventType::TABLE_MAP_EVENT->value => $this->decodeTableMap($eventInfo, $binaryDataReader),
            ConstEventType::WRITE_ROWS_EVENT_V1->value,
            ConstEventType::WRITE_ROWS_EVENT_V2->value => $this->decodeRowChange(
                $eventInfo,
                $binaryDataReader,
                $bodyEndBytes,
                false,
                $eventInfo->type === ConstEventType::WRITE_ROWS_EVENT_V2->value,
                static fn (TableMap $tableMap, array $values): WriteRowsDTO => new WriteRowsDTO(
                    $eventInfo,
                    $tableMap,
                    count($values),
                    $values
                )
            ),
            ConstEventType::DELETE_ROWS_EVENT_V1->value,
            ConstEventType::DELETE_ROWS_EVENT_V2->value => $this->decodeRowChange(
                $eventInfo,
                $binaryDataReader,
                $bodyEndBytes,
                false,
                $eventInfo->type === ConstEventType::DELETE_ROWS_EVENT_V2->value,
                static fn (TableMap $tableMap, array $values): DeleteRowsDTO => new DeleteRowsDTO(
                    $eventInfo,
                    $tableMap,
                    count($values),
                    $values
                )
            ),
            ConstEventType::UPDATE_ROWS_EVENT_V1->value,
            ConstEventType::UPDATE_ROWS_EVENT_V2->value => $this->decodeRowChange(
                $eventInfo,
                $binaryDataReader,
                $bodyEndBytes,
                true,
                $eventInfo->type === ConstEventType::UPDATE_ROWS_EVENT_V2->value,
                static fn (TableMap $tableMap, array $values): UpdateRowsDTO => new UpdateRowsDTO(
                    $eventInfo,
                    $tableMap,
                    count($values),
                    $values
                )
            ),
            default => throw new MySQLReplicationException('Unsupported row event type: ' . $eventInfo->type),
        };
    }

    public function clearTableMaps(): void
    {
        $this->cache->clear();
    }

    private function decodeTableMap(EventInfo $eventInfo, BinaryDataReader $binaryDataReader): ?TableMapDTO
    {
        $tableId = $binaryDataReader->readTableId();
        $binaryDataReader->advance(2);
        $schemaLength = $binaryDataReader->readUInt8();
        $schemaName = $binaryDataReader->read($schemaLength);

        if ($this->config->checkDataBasesOnly($schemaName)) {
            return null;
        }

        $binaryDataReader->advance(1);
        $tableLength = $binaryDataReader->readUInt8();
        $tableName = $binaryDataReader->read($tableLength);

        if ($this->config->checkTablesOnly($tableName)) {
            return null;
        }

        $binaryDataReader->advance(1);
        $columnsAmount = (int)$binaryDataReader->readCodedBinary();
        $columnTypes = $binaryDataReader->read($columnsAmount);

        $cachedTableMap = $this->getCachedTableMap($tableId);
        if ($cachedTableMap !== null) {
            return new TableMapDTO($eventInfo, $cachedTableMap);
        }

        $binaryDataReader->readCodedBinary();

        $fieldDTOCollection = $this->repository->getFields($schemaName, $tableName);
        $columnDTOCollection = $this->buildColumnCollection($fieldDTOCollection, $columnTypes, $binaryDataReader);

        $tableMap = new TableMap(
            $schemaName,
            $tableName,
            $tableId,
            $columnsAmount,
            $columnDTOCollection
        );

        $this->cache->set($tableId, $tableMap);

        return new TableMapDTO($eventInfo, $tableMap);
    }

    private function buildColumnCollection(
        FieldDTOCollection $fieldDTOCollection,
        string $columnTypes,
        BinaryDataReader $binaryDataReader
    ): ColumnDTOCollection {
        $columnDTOCollection = new ColumnDTOCollection();
        // if you drop tables and parse of logs you will get empty scheme
        if ($fieldDTOCollection->isEmpty()) {
            return $columnDTOCollection;
        }

        $columnLength = strlen($columnTypes);
        for ($offset = 0; $offset < $columnLength; ++$offset) {
            // this a dirty hack to prevent row events containing columns which have been dropped
            if ($fieldDTOCollection->offsetExists($offset)) {
                $type = ord($columnTypes[$offset]);
                $fieldDTO = $fieldDTOCollection->offsetGet($offset);
            } else {
                $type = ConstFieldType::IGNORE;
                $fieldDTO = FieldDTO::makeDummy($offset);
                $fieldDTOCollection->offsetSet($offset, $fieldDTO);
            }

            if ($fieldDTO) {
                $columnDTOCollection->set($offset, ColumnDecoder::decodeMetadata($type, $fieldDTO, $binaryDataReader));
            }
        }

        return $columnDTOCollection;
    }

    private function getCachedTableMap(string $tableId): ?TableMap
    {
        $tableMap = $this->cache->get($tableId);

        return $tableMap instanceof TableMap ? $tableMap : null;
    }

    /**
     * @template T of RowsDTO
     * @param callable(TableMap, array): T $makeDto
     * @return T|null
     */
    private function decodeRowChange(
        EventInfo $eventInfo,
        BinaryDataReader $binaryDataReader,
        int $bodyEndBytes,
        bool $isUpdate,
        bool $isV2,
        callable $makeDto
    ): ?RowsDTO {
        $tableMap = $this->findTableMap($binaryDataReader, $isV2);
        if ($tableMap === null) {
            return null;
        }

        if ($tableMap->columnDTOCollection->isEmpty()) {
            return $makeDto($tableMap, []);
        }

        $columnsBinarySize = $this->getColumnsBinarySize($tableMap->columnsAmount);
        if ($isUpdate) {
            $beforeBinaryData = $binaryDataReader->read($columnsBinarySize);
            $afterBinaryData = $binaryDataReader->read($columnsBinarySize);

            return $makeDto($tableMap, $this->decodeRows(
                $binaryDataReader,
                $bodyEndBytes,
                fn (): array => [
                    'before' => $this->getColumnData($tableMap, $beforeBinaryData, $binaryDataReader),
                    'after' => $this->getColumnData($tableMap, $afterBinaryData, $binaryDataReader),
                ]
            ));
        }

        $colsBitmap = $binaryDataReader->read($columnsBinarySize);

        return $makeDto($tableMap, $this->decodeRows(
            $binaryDataReader,
            $bodyEndBytes,
            fn (): array => $this->getColumnData($tableMap, $colsBitmap, $binaryDataReader)
        ));
    }

    /**
     * @param callable(): array $readRow
     * @return array<int, array>
     */
    private function decodeRows(BinaryDataReader $binaryDataReader, int $bodyEndBytes, callable $readRow): array
    {
        $values = [];
        while ($binaryDataReader->getReadBytes() < $bodyEndBytes) {
            $readBytesBeforeRow = $binaryDataReader->getReadBytes();
            $row = $readRow();
            if ($binaryDataReader->getReadBytes() <= $readBytesBeforeRow) {
                break;
            }

            $values[] = $row;
        }

        return $values;
    }

    private function getColumnsBinarySize(int $columnsAmount): int
    {
        return (int)(($columnsAmount + 7) / 8);
    }

    private function getColumnData(
        TableMap $tableMap,
        string $colsBitmap,
        BinaryDataReader $binaryDataReader
    ): array {
        $values = [];

        // null bitmap length = (bits set in 'columns-present-bitmap'+7)/8
        // see http://dev.mysql.com/doc/internals/en/rows-event.html
        $nullBitmap = $binaryDataReader->read($this->getColumnsBinarySize($this->bitCount($colsBitmap)));
        $nullBitmapIndex = 0;

        foreach ($tableMap->columnDTOCollection as $i => $columnDTO) {
            $name = $columnDTO->getName();

            if (!$this->isBitSet($colsBitmap, $i)) {
                $values[$name] = null;
                continue;
            }

            if ($this->isBitSet($nullBitmap, $nullBitmapIndex)) {
                $values[$name] = null;
            } else {
                $values[$name] = ColumnDecoder::decodeValue($columnDTO, $binaryDataReader);
            }

            ++$nullBitmapIndex;
        }

        return $values;
    }

    private function bitCount(string $bitmap): int
    {
        $n = 0;
        $bitmapLength = strlen($bitmap);
        for ($i = 0; $i < $bitmapLength; ++$i) {
            $n += self::BIT_COUNT_IN_BYTE[ord($bitmap[$i])];
        }

        return $n;
    }

    private function isBitSet(string $bitmap, int $position): bool
    {
        return 0 !== (ord($bitmap[(int)($position / 8)]) & (1 << ($position & 7)));
    }

    private function findTableMap(BinaryDataReader $binaryDataReader, bool $isV2): ?TableMap
    {
        $tableId = $binaryDataReader->readTableId();
        $binaryDataReader->advance(2);

        if ($isV2) {
            $binaryDataReader->read((int)($binaryDataReader->readUInt16() / 8));
        }

        $binaryDataReader->readCodedBinary();

        $tableMap = $this->getCachedTableMap($tableId);
        if ($tableMap !== null) {
            return $tableMap;
        }

        $this->logger->debug('No table map found for table ID: ' . $tableId);

        return null;
    }
}
