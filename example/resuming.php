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

class BinLogBootstrap
{
    public static function save(string $path, string $file, string $position): void
    {
        if (!self::validPosition($file, $position)) {
            echo 'Skipping invalid binlog position.' . PHP_EOL;
            return;
        }
        $json = json_encode([
            'file' => $file,
            'position' => $position,
        ], JSON_THROW_ON_ERROR);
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

        $json = file_get_contents($path, length: 1025);
        $checkpoint = $json === false || strlen($json) > 1024 ? null : json_decode($json, true);
        $checkpoint = is_array($checkpoint) ? $checkpoint : [];
        $file = $checkpoint['file'] ?? null;
        $position = $checkpoint['position'] ?? null;
        if (!is_string($file) || !is_string($position) || !self::validPosition($file, $position)) {
            echo 'Checkpoint invalid, starting fresh at the current binlog position.' . PHP_EOL;
            return $builder;
        }

        echo 'Resuming from ' . $file . ':' . $position . PHP_EOL;
        return $builder
            ->withBinLogFileName($file)
            ->withBinLogPosition($position);
    }

    private static function validPosition(string $file, string $position): bool
    {
        // A binlog starts with a four-byte magic header. COM_BINLOG_DUMP uses a uint32 offset.
        return strlen($file) <= 255
            && preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9_.-]*\.[0-9]+\z/', $file) === 1
            && preg_match('/\A[1-9][0-9]{0,9}\z/', $position) === 1
            && $position >= 4 && $position <= 4294967295;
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
