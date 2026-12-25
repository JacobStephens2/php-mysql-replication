<?php

declare(strict_types=1);

namespace example;

use MySQLReplication\Config\ConfigBuilder;
use MySQLReplication\Event\DTO\EventDTO;
use MySQLReplication\Event\DTO\XidDTO;
use MySQLReplication\Event\EventSubscribers;
use MySQLReplication\MySQLReplicationFactory;
use RuntimeException;

require_once __DIR__ . '/../vendor/autoload.php';

class MyEventSubscribers extends EventSubscribers
{
    public function __construct(
        private readonly string $path
    ) {
    }

    public function allEvents(EventDTO $event): void
    {
        echo $event;
        echo 'Memory usage ' . round(memory_get_usage() / 1048576, 2) . ' MB' . PHP_EOL;

        // Restart before the next table map, never between a table map and its rows.
        if ($event instanceof XidDTO) {
            $info = $event->getEventInfo();
            BinLogBootstrap::save($this->path, $info->binLogCurrent->getBinFileName(), $info->pos);
        }
    }
}

final readonly class BinLogCheckpoint
{
    private function __construct(
        public string $file,
        public string $position
    ) {
    }

    public static function from(mixed $file, mixed $position): ?self
    {
        if (!is_string($file) || strlen($file) > 255
            || preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9_+.-]*\.[0-9]+\z/', $file) !== 1) {
            return null;
        }
        // The first event starts at 4, followed by a 19-byte header. The dump offset is a uint32.
        if (!is_string($position) || preg_match('/\A[1-9][0-9]{0,9}\z/', $position) !== 1
            || ($position !== '4' && $position < 23) || $position > 4294967295) {
            return null;
        }

        return new self($file, $position);
    }

    public static function load(string $path): ?self
    {
        $json = file_get_contents($path, length: 1025);
        $data = $json === false || strlen($json) > 1024 ? null : json_decode($json, true);
        return is_array($data) ? self::from($data['file'] ?? null, $data['position'] ?? null) : null;
    }
}

class BinLogBootstrap
{
    public static function save(string $path, string $file, string $position): void
    {
        $checkpoint = BinLogCheckpoint::from($file, $position);
        if ($checkpoint === null) {
            throw new RuntimeException('Cannot checkpoint an invalid binlog position.');
        }
        $json = json_encode($checkpoint, JSON_THROW_ON_ERROR);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the checkpoint directory.');
        }
        // tempnam creates a 0600 file. Rename only after the complete write.
        $temporary = tempnam($directory, 'position-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a checkpoint file.');
        }
        try {
            if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) {
                throw new RuntimeException('Cannot save the binlog position.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function startFromPosition(ConfigBuilder $builder, string $path): ConfigBuilder
    {
        if (!is_file($path)) {
            echo 'Checkpoint missing, starting fresh at the current binlog position.' . PHP_EOL;
            return $builder;
        }

        $checkpoint = BinLogCheckpoint::load($path);
        if ($checkpoint === null) {
            echo 'Checkpoint invalid, starting fresh at the current binlog position.' . PHP_EOL;
            return $builder;
        }

        echo 'Resuming from ' . $checkpoint->file . ':' . $checkpoint->position . PHP_EOL;
        return $builder
            ->withBinLogFileName($checkpoint->file)
            ->withBinLogPosition($checkpoint->position);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

error_reporting(E_ALL);
date_default_timezone_set('UTC');

// Choose a private directory and a separate checkpoint for each stream.
$path = getenv('MYSQL_REPLICATION_POSITION_FILE');
if ($path === false || $path === '') {
    $home = getenv('HOME');
    if ($home === false || $home === '') {
        throw new RuntimeException('Set MYSQL_REPLICATION_POSITION_FILE to a private checkpoint path.');
    }
    $path = $home . '/.php-mysql-replication/position.json';
}

$config = BinLogBootstrap::startFromPosition(new ConfigBuilder(), $path)
    ->withUser('root')
    ->withHost('127.0.0.1')
    ->withPort(3306)
    ->withPassword('root')
    // The local server certificate names 127.0.0.1 and chains to this trust anchor.
    ->withTrustAnchorFile(__DIR__ . '/../.mysql-certs/ca.pem')
    ->build();

$binLogStream = new MySQLReplicationFactory($config);
if ($config->binLogFileName === '') {
    // Pin the server's starting point before reading rows, even if the first transaction is interrupted.
    $start = $binLogStream->getBinLogCurrent();
    BinLogBootstrap::save($path, $start->getBinFileName(), $start->getBinLogPosition());
}

$binLogStream->registerSubscriber(new MyEventSubscribers($path));

// start consuming events
$binLogStream->run();
