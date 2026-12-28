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
    private const DIRECTORY_TYPE = 0040000;

    private const REGULAR_FILE_TYPE = 0100000;

    private const TYPE_MASK = 0170000;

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
        $json = self::readPrivateFile($path);
        $data = $json === null ? null : json_decode($json, true);
        if (!is_array($data) || array_diff(array_keys($data), ['file', 'position']) !== []) {
            return null;
        }
        return self::from($data['file'] ?? null, $data['position'] ?? null);
    }

    public function save(string $path): void
    {
        $json = json_encode($this, JSON_THROW_ON_ERROR);
        $directory = dirname($path);
        self::ensurePrivateDirectory($directory);
        if (!is_writable($directory)) {
            throw new RuntimeException('Checkpoint directory is not writable.');
        }
        // tempnam creates a 0600 file, but falls back to the shared system
        // directory when it cannot use the given one. Rename only a file
        // created in the private checkpoint directory, after the full write.
        $temporary = tempnam($directory, 'position-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath($directory)) {
            if ($temporary !== false && is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException('Cannot create a checkpoint file in the checkpoint directory.');
        }
        try {
            if (file_put_contents($temporary, $json) !== strlen($json)
                || !chmod($temporary, 0600) || !rename($temporary, $path)) {
                throw new RuntimeException('Cannot save the binlog position.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function readPrivateFile(string $path): ?string
    {
        if (!self::isPrivatePath(dirname($path), self::DIRECTORY_TYPE)
            || !self::hasSafeAncestors(dirname($path))) {
            return null;
        }
        clearstatcache(true, $path);
        // lstat inspects the checkpoint name itself, so a symlink, a FIFO or
        // any file another user can reach never reaches fopen.
        $pathStat = lstat($path);
        if ($pathStat === false || !self::isPrivateStat($pathStat, self::REGULAR_FILE_TYPE)
            || $pathStat['size'] > 1024) {
            return null;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            // The open handle must be the file lstat checked, so swapping the
            // name between the check and the open cannot substitute another.
            $handleStat = fstat($handle);
            if ($handleStat === false || $handleStat['dev'] !== $pathStat['dev']
                || $handleStat['ino'] !== $pathStat['ino']
                || !self::isPrivateStat($handleStat, self::REGULAR_FILE_TYPE)) {
                return null;
            }
            $json = stream_get_contents($handle, 1025);
            return $json === false || strlen($json) > 1024 ? null : $json;
        } finally {
            fclose($handle);
        }
    }

    private static function ensurePrivateDirectory(string $directory): void
    {
        clearstatcache(true, $directory);
        if (is_link($directory)) {
            throw new RuntimeException('Checkpoint directory must be a private directory, not a link.');
        }
        $created = false;
        if (!is_dir($directory)) {
            $created = mkdir($directory, 0700, true) && is_dir($directory);
            if (!$created && !is_dir($directory)) {
                throw new RuntimeException('Cannot create the checkpoint directory.');
            }
        }
        if ($created) {
            // mkdir honours the umask, so state the private mode explicitly.
            chmod($directory, 0700);
        }
        if (!self::isPrivatePath($directory, self::DIRECTORY_TYPE)) {
            throw new RuntimeException(
                'Checkpoint directory must be private: owned by the current user with no group or other access (0700).'
            );
        }
        if (!self::hasSafeAncestors($directory)) {
            throw new RuntimeException(
                'Checkpoint directory must not sit under a shared or other-owned directory.'
            );
        }
    }

    private static function hasSafeAncestors(string $directory): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }
        if (!str_starts_with($directory, '/')) {
            $cwd = getcwd();
            if ($cwd === false) {
                return false;
            }
            $directory = $cwd . '/' . $directory;
        }
        // Every ancestor above the private checkpoint directory must be a
        // directory the current user or root controls. A world-writable
        // ancestor is safe only with the sticky bit, as in /tmp, where only
        // an entry's owner can rename or remove it. A symlinked ancestor
        // must likewise be one the current user or root created.
        $ancestor = dirname($directory);
        while (true) {
            if (!self::isSafeAncestor($ancestor)) {
                return false;
            }
            if ($ancestor === dirname($ancestor)) {
                return true;
            }
            $ancestor = dirname($ancestor);
        }
    }

    private static function isSafeAncestor(string $path): bool
    {
        clearstatcache(true, $path);
        $linkStat = lstat($path);
        $stat = stat($path);
        if ($linkStat === false || $stat === false
            || ($stat['mode'] & self::TYPE_MASK) !== self::DIRECTORY_TYPE) {
            return false;
        }
        $worldWritable = ($stat['mode'] & 0002) !== 0;
        $sticky = ($stat['mode'] & 01000) !== 0;
        if ($worldWritable && !$sticky) {
            return false;
        }
        if (!function_exists('posix_geteuid')) {
            return true;
        }
        $owners = [0, posix_geteuid()];
        return in_array($stat['uid'], $owners, true) && in_array($linkStat['uid'], $owners, true);
    }

    private static function isPrivatePath(string $path, int $fileType): bool
    {
        clearstatcache(true, $path);
        $stat = lstat($path);
        return $stat !== false && self::isPrivateStat($stat, $fileType);
    }

    private static function isPrivateStat(array $stat, int $fileType): bool
    {
        // The type bits reject symlinks and non-regular files.
        if (($stat['mode'] & self::TYPE_MASK) !== $fileType) {
            return false;
        }
        // Windows does not report POSIX modes or owners through stat.
        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }
        if (($stat['mode'] & 0077) !== 0) {
            return false;
        }
        return !function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid();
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
        $checkpoint->save($path);
    }

    public static function startFromPosition(ConfigBuilder $builder, string $path): ConfigBuilder
    {
        clearstatcache(true, $path);
        // is_link covers a broken link, which file_exists reports as absent.
        if (!file_exists($path) && !is_link($path)) {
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
