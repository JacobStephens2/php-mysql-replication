<?php

declare(strict_types=1);

namespace MySQLReplication\BinLog;

use MySQLReplication\BinaryDataReader\BinaryDataReader;
use MySQLReplication\Config\Config;
use MySQLReplication\Repository\RepositoryInterface;
use MySQLReplication\Socket\SocketInterface;
use Psr\Log\LoggerInterface;

class BinLogSocketConnect
{
    private const AUTH_SWITCH_PACKET = 254;
    private const AUTH_MAX_PACKET_SIZE = 0xffffff;
    private const CLIENT_SSL = 1 << 11;
    private const HANDSHAKE_CHARSET = 33;
    private const HANDSHAKE_FILLER_LENGTH = 23;

    private readonly BinLogPacketStream $packetStream;
    private bool $checkSum = false;
    private BinLogCurrent $binLogCurrent;
    private BinLogServerInfo $binLogServerInfo;

    public function __construct(
        RepositoryInterface $repository,
        private readonly SocketInterface $socket,
        private readonly LoggerInterface $logger,
        private readonly Config $config
    ) {
        $this->binLogCurrent = new BinLogCurrent();
        $this->packetStream = new BinLogPacketStream($socket);

        $socket->connectToStream($config->host, $config->port);

        $this->logger->debug('Connected to ' . $config->host . ':' . $config->port);

        $this->binLogServerInfo = BinLogServerInfo::make($this->getResponse(false), $repository->getVersion());

        $this->logger->debug(
            'Server version name: ' . $this->binLogServerInfo->versionName . ', revision: ' . $this->binLogServerInfo->versionRevision
        );


        $this->authenticate($this->binLogServerInfo->authPlugin);
        $this->checkSum = $repository->isCheckSum();

        (new BinLogStreamInitializer(
            $config,
            $repository,
            $logger,
            $this->exchangeCommand(...)
        ))->start($this->checkSum, $this->binLogCurrent);
    }

    public function getBinLogServerInfo(): BinLogServerInfo
    {
        return $this->binLogServerInfo;
    }

    public function getResponse(bool $checkResponse = true): string
    {
        return $this->packetStream->readResponse($checkResponse);
    }

    public function getBinLogCurrent(): BinLogCurrent
    {
        return $this->binLogCurrent;
    }

    public function getCheckSum(): bool
    {
        return $this->checkSum;
    }

    private function exchangeCommand(string $payload): void
    {
        $this->packetStream->writePayload($payload);
        $this->getResponse();
    }

    private function authenticate(BinLogAuthPluginMode $authPlugin): void
    {
        $this->logger->debug(
            'Trying to authenticate user: ' . $this->config->user . ' using ' . $authPlugin->value . ' default plugin'
        );

        $sequenceId = 1;
        $this->upgradeToVerifiedTls($sequenceId);
        ++$sequenceId;

        $data = $this->handshakePreface(self::getCapabilities());
        $data .= $this->config->user . chr(0);
        $auth = $this->getAuthData($authPlugin, $this->binLogServerInfo->salt);
        $data .= chr(strlen($auth)) . $auth;
        $data .= $authPlugin->value . chr(0);

        $this->packetStream->writePayload($data, $sequenceId);
        $response = $this->getResponse();

        // Check for AUTH_SWITCH_PACKET
        if (isset($response[0]) && ord($response[0]) === self::AUTH_SWITCH_PACKET) {
            $this->switchAuth($response, $sequenceId + 2);
        }

        $this->logger->debug('User authenticated');
    }

    private function getAuthData(?BinLogAuthPluginMode $authPlugin, string $salt): string
    {
        if ($authPlugin === BinLogAuthPluginMode::MysqlNativePassword) {
            return $this->authenticateMysqlNativePasswordPlugin($salt);
        }

        if ($authPlugin === BinLogAuthPluginMode::CachingSha2Password) {
            return $this->authenticateCachingSha2PasswordPlugin($salt);
        }

        return '';
    }

    private function authenticateCachingSha2PasswordPlugin(string $salt): string
    {
        $hash1 = hash('sha256', $this->config->password, true);
        $hash2 = hash('sha256', $hash1, true);
        $hash3 = hash('sha256', $hash2 . $salt, true);
        return $hash1 ^ $hash3;
    }

    private function authenticateMysqlNativePasswordPlugin(string $salt): string
    {
        $hash1 = sha1($this->config->password, true);
        $hash2 = sha1($salt . sha1(sha1($this->config->password, true), true), true);
        return $hash1 ^ $hash2;
    }

    /**
     * Capability flags, max packet size, character set, and the reserved filler.
     * Credentials are appended only on the client authentication handshake.
     */
    private function handshakePreface(int $capabilities): string
    {
        $data = pack('L', $capabilities);
        $data .= pack('L', self::AUTH_MAX_PACKET_SIZE);
        $data .= chr(self::HANDSHAKE_CHARSET);
        $data .= str_repeat(chr(0), self::HANDSHAKE_FILLER_LENGTH);

        return $data;
    }

    /**
     * https://dev.mysql.com/doc/dev/mysql-server/latest/group__group__cs__capabilities__flags.html
     * https://github.com/siddontang/mixer/blob/master/doc/protocol.txt
     */
    private static function getCapabilities(): int
    {
        $noSchema = 1 << 4;
        $longPassword = 1;
        $longFlag = 1 << 2;
        $transactions = 1 << 13;
        $secureConnection = 1 << 15;
        $protocol41 = 1 << 9;
        $authPlugin = 1 << 19;

        return $longPassword | $longFlag | $transactions | $protocol41 | $secureConnection | $noSchema | $authPlugin;
    }

    /**
     * Protocol::SSLRequest. Credentials are written only after the certificate check succeeds.
     */
    private function upgradeToVerifiedTls(int $sequenceId): void
    {
        if (($this->binLogServerInfo->capabilityFlags & self::CLIENT_SSL) === 0) {
            throw new BinLogException(
                BinLogException::TLS_NOT_OFFERED_MESSAGE,
                BinLogException::TLS_NOT_OFFERED_CODE
            );
        }

        $data = $this->handshakePreface(self::getCapabilities() | self::CLIENT_SSL);
        $this->packetStream->writePayload($data, $sequenceId);
        $this->socket->enableTls(
            $this->config->host,
            $this->config->trustAnchorFile,
            $this->config->trustAnchorDirectory
        );
    }

    private function switchAuth(string $response, int $sequenceId): void
    {
        // skip AUTH_SWITCH_PACKET byte
        $offset = 1;
        $authPluginSwitched = BinLogAuthPluginMode::make(BinaryDataReader::decodeNullLength($response, $offset));
        $salt = BinaryDataReader::decodeNullLength($response, $offset);
        $auth = $this->getAuthData($authPluginSwitched, $salt);

        $this->logger->debug('Auth switch packet received, switching to ' . $authPluginSwitched->value);

        $this->packetStream->writePayload($auth, $sequenceId);
    }
}
