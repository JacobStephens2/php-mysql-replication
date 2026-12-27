<?php

declare(strict_types=1);

namespace MySQLReplication\Gtid;

use MySQLReplication\BinLog\BinLogCurrent;
use MySQLReplication\Definitions\ConstEventType;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\GTIDLogDTO;
use MySQLReplication\Event\DTO\MariaDbGtidLogDTO;
use MySQLReplication\Event\DTO\QueryDTO;
use MySQLReplication\Event\DTO\XidDTO;

final class GtidProgress
{
    private const MARIADB_STANDALONE = 1;

    private GTIDLogDTO|MariaDbGtidLogDTO|null $pending = null;
    private bool $inTransaction = false;
    private ?GtidCollection $executed = null;
    private ?MariaDbPosition $mariaDbPosition = null;

    public function __construct(
        private readonly BinLogCurrent $current
    ) {
    }

    /**
     * @internal
     * @param callable(): ?EventDTO $readBody
     */
    public function readAndObserve(int $type, bool $allowed, callable $readBody): ?EventDTO
    {
        $startsGroup = $type === ConstEventType::GTID_LOG_EVENT->value
            || $type === ConstEventType::MARIA_GTID_EVENT->value;
        $event = $allowed || $startsGroup || $this->needsEvent($type) ? $readBody() : null;
        $this->observe($type, $event);

        return $event;
    }

    public function needsEvent(int $type): bool
    {
        return $this->pending !== null && in_array($type, [
            ConstEventType::XID_EVENT->value,
            ConstEventType::QUERY_EVENT->value,
        ], true);
    }

    public function observe(int $type, ?EventDTO $event): void
    {
        if ($event instanceof GTIDLogDTO || $event instanceof MariaDbGtidLogDTO) {
            $this->pending = $event;
            // MariaDB's GTID event replaces BEGIN for transactional groups.
            $this->inTransaction = $event instanceof MariaDbGtidLogDTO
                && ($event->flag & self::MARIADB_STANDALONE) === 0;
        } elseif ($event instanceof XidDTO || $type === ConstEventType::XA_PREPARE_LOG_EVENT->value) {
            $this->commit();
        } elseif ($event instanceof QueryDTO && $this->pending !== null) {
            $this->observeQuery($event->query);
        }
    }

    private function observeQuery(string $query): void
    {
        // Ignore comment-only dummy events, but keep statements following a comment.
        $query = trim($query, " \t\r\n;");
        while (str_starts_with($query, '#')) {
            $query = ltrim(strstr($query, "\n") ?: '');
        }
        if ($query === '') {
            return;
        }
        $query = strtoupper($query);
        if ($query === 'BEGIN' || $query === 'START TRANSACTION'
            || str_starts_with($query, 'XA START ') || str_starts_with($query, 'XA BEGIN ')) {
            $this->inTransaction = true;
        } elseif ($query === 'ROLLBACK') {
            $this->pending = null;
        } elseif ($query === 'COMMIT' || !$this->inTransaction) {
            $this->commit();
        }
    }

    private function commit(): void
    {
        if ($this->pending instanceof GTIDLogDTO) {
            $this->executed ??= GtidCollection::makeCollectionFromString($this->current->getGtid());
            $this->executed->merge(new Gtid($this->pending->gtid));
            $this->current->setGtid((string)$this->executed);
        } elseif ($this->pending instanceof MariaDbGtidLogDTO) {
            $this->mariaDbPosition ??= new MariaDbPosition($this->current->getMariaDbGtid());
            $info = $this->pending->getEventInfo();
            $this->mariaDbPosition->advance($this->pending->domainId, $info->serverId, $this->pending->mariaDbGtid);
            $this->current->setMariaDbGtid((string)$this->mariaDbPosition);
        }
        $this->pending = null;
    }
}
