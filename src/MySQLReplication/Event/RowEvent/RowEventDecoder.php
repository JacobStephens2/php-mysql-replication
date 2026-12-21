<?php

declare(strict_types=1);

namespace MySQLReplication\Event\RowEvent;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\BinaryDataReader\ReadPastEventBodyException;
use MySQLReplication\Cache\ArrayCache;
use MySQLReplication\Config\Config;
use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Definitions\ConstEventType;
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
    private const ROW_CHANGE_FORMATS = [
        ConstEventType::WRITE_ROWS_EVENT_V1->value => [
            'dtoClass' => WriteRowsDTO::class,
            'isV2' => false,
        ],
        ConstEventType::WRITE_ROWS_EVENT_V2->value => [
            'dtoClass' => WriteRowsDTO::class,
            'isV2' => true,
        ],
        ConstEventType::UPDATE_ROWS_EVENT_V1->value => [
            'dtoClass' => UpdateRowsDTO::class,
            'isV2' => false,
        ],
        ConstEventType::UPDATE_ROWS_EVENT_V2->value => [
            'dtoClass' => UpdateRowsDTO::class,
            'isV2' => true,
        ],
        ConstEventType::DELETE_ROWS_EVENT_V1->value => [
            'dtoClass' => DeleteRowsDTO::class,
            'isV2' => false,
        ],
        ConstEventType::DELETE_ROWS_EVENT_V2->value => [
            'dtoClass' => DeleteRowsDTO::class,
            'isV2' => true,
        ],
    ];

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
        $heldBodyBytes = $binaryDataReader->getBinaryDataLength();
        if ($eventInfo->checkSum) {
            // The CRC stays on the reader. A recorded size past the body must not parse it as a row.
            $heldBodyBytes = max(0, $heldBodyBytes - 4);
        }

        $bodyBytes = min($eventInfo->getSizeNoHeader(), $heldBodyBytes);
        $bodyEndBytes = $binaryDataReader->getReadBytes() + $bodyBytes;
        // A row that has already started must not finish itself from the CRC or past the buffer.
        $binaryDataReader->setReadEnd($bodyEndBytes);

        if ($eventInfo->type === ConstEventType::TABLE_MAP_EVENT->value) {
            return $this->decodeTableMap($eventInfo, $binaryDataReader);
        }

        $format = self::ROW_CHANGE_FORMATS[$eventInfo->type]
            ?? throw new MySQLReplicationException('Unsupported row event type: ' . $eventInfo->type);

        return $this->decodeRowChange(
            $eventInfo,
            $binaryDataReader,
            $bodyEndBytes,
            $format['dtoClass'],
            $format['isV2']
        );
    }

    /** @internal */
    public function decodeRowChangeIfSupported(
        EventInfo $eventInfo,
        BinaryDataReader $binaryDataReader
    ): TableMapDTO|RowsDTO|null {
        return isset(self::ROW_CHANGE_FORMATS[$eventInfo->type])
            ? $this->decode($eventInfo, $binaryDataReader)
            : null;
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
            // A column can leave the live schema and stay in this table map. Metadata and
            // the row image still follow the binlog type; the value is reported as null.
            $dropped = !$fieldDTOCollection->offsetExists($offset);
            $type = ord($columnTypes[$offset]);
            if ($dropped) {
                $fieldDTO = FieldDTO::makeDummy($offset);
                $fieldDTOCollection->offsetSet($offset, $fieldDTO);
            } else {
                $fieldDTO = $fieldDTOCollection->offsetGet($offset);
            }

            if ($fieldDTO) {
                $columnDTOCollection->set(
                    $offset,
                    ColumnDecoder::decodeMetadata($type, $fieldDTO, $binaryDataReader, $dropped)
                );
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
     * @param class-string<RowsDTO> $dtoClass
     */
    private function decodeRowChange(
        EventInfo $eventInfo,
        BinaryDataReader $binaryDataReader,
        int $bodyEndBytes,
        string $dtoClass,
        bool $isV2
    ): ?RowsDTO {
        $tableMap = $this->findTableMap($binaryDataReader, $isV2);
        if ($tableMap === null) {
            return null;
        }

        if ($tableMap->columnDTOCollection->isEmpty()) {
            return new $dtoClass($eventInfo, $tableMap, 0, []);
        }

        $columnsBinarySize = $this->getColumnsBinarySize($tableMap->columnsAmount);
        if ($dtoClass === UpdateRowsDTO::class) {
            $beforeBinaryData = $binaryDataReader->read($columnsBinarySize);
            $afterBinaryData = $binaryDataReader->read($columnsBinarySize);

            $values = $this->decodeRows(
                $binaryDataReader,
                $bodyEndBytes,
                fn (): array => [
                    'before' => $this->getColumnData($tableMap, $beforeBinaryData, $binaryDataReader),
                    'after' => $this->getColumnData($tableMap, $afterBinaryData, $binaryDataReader),
                ]
            );
        } else {
            $colsBitmap = $binaryDataReader->read($columnsBinarySize);
            $values = $this->decodeRows(
                $binaryDataReader,
                $bodyEndBytes,
                fn (): array => $this->getColumnData($tableMap, $colsBitmap, $binaryDataReader)
            );
        }

        return new $dtoClass($eventInfo, $tableMap, count($values), $values);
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
            try {
                $row = $readRow();
            } catch (ReadPastEventBodyException) {
                break;
            }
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
                $decoded = ColumnDecoder::decodeValue($columnDTO, $binaryDataReader);
                $values[$name] = $columnDTO->dropped ? null : $decoded;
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
