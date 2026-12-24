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

    public function __construct(
        private readonly BinLogCurrent $current
    ) {
    }

    public function needsEvent(int $type): bool
    {
        return $this->pending !== null && in_array($type, [
            ConstEventType::XID_EVENT->value,
            ConstEventType::QUERY_EVENT->value,
        ], true);
    }

    public function observe(?EventDTO $event): void
    {
        if ($event instanceof GTIDLogDTO || $event instanceof MariaDbGtidLogDTO) {
            $this->pending = $event;
            // MariaDB's GTID event replaces BEGIN for transactional groups.
            $this->inTransaction = $event instanceof MariaDbGtidLogDTO
                && ($event->flag & self::MARIADB_STANDALONE) === 0;
        } elseif ($event instanceof XidDTO) {
            $this->commit();
        } elseif ($event instanceof QueryDTO && $this->pending !== null) {
            $this->observeQuery(strtoupper(trim($event->query, " \t\r\n;")));
        }
    }

    private function observeQuery(string $query): void
    {
        if ($query === 'BEGIN' || $query === 'START TRANSACTION') {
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
            $set = GtidCollection::makeCollectionFromString($this->current->getGtid() . ',' . $this->pending->gtid);
            $this->current->setGtid((string)$set);
        } elseif ($this->pending instanceof MariaDbGtidLogDTO) {
            $this->advanceMariaDb($this->pending);
        }
        $this->pending = null;
    }

    private function advanceMariaDb(MariaDbGtidLogDTO $event): void
    {
        $domains = [];
        foreach (array_filter(explode(',', $this->current->getMariaDbGtid())) as $position) {
            $position = trim($position);
            [$domain, , $sequence] = explode('-', $position);
            if ((int)$domain === $event->domainId && bccomp($sequence, $event->mariaDbGtid) >= 0) {
                return;
            }
            $domains[(int)$domain] = $position;
        }
        $info = $event->getEventInfo();
        $domains[$event->domainId] = $event->domainId . '-' . $info->serverId . '-' . $event->mariaDbGtid;
        $this->current->setMariaDbGtid(implode(',', $domains));
    }
}
