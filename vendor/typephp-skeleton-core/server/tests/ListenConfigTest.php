<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\ListenConfig;

final class ListenConfigTest extends TestCase
{
    private function config(int $port = 8080, int $maxConn = 8192, int $graceful = 10, bool $reusePort = false): ListenConfig
    {
        return new ListenConfig(
            host: '0.0.0.0',
            port: $port,
            maxConn: $maxConn,
            backlog: 2048,
            maxIdleTime: 60,
            maxCoroutine: 200000,
            gracefulTimeout: $graceful,
            reusePort: $reusePort,
        );
    }

    public function testFromConfigMatchesAppConfig(): void
    {
        $config = ListenConfig::fromConfig();

        self::assertSame(\Config\Server::LISTEN_HOST, $config->host);
        self::assertSame((int) \Config\Server::LISTEN_PORT, $config->port);
        self::assertSame((int) \Config\Server::MAX_CONN, $config->maxConn);
        self::assertSame((int) \Config\Server::GRACEFUL_TIMEOUT, $config->gracefulTimeout);
        self::assertTrue($config->isValid());
    }

    public function testAddressFormat(): void
    {
        self::assertSame('0.0.0.0:8080', $this->config()->address());
    }

    public function testServerSettingsContainSwooleKeys(): void
    {
        $settings = $this->config()->toServerSettings();

        self::assertSame(8192, $settings['max_conn']);
        self::assertSame(2048, $settings['backlog']);
        self::assertTrue($settings['open_tcp_nodelay']);
        self::assertSame(60, $settings['max_idle_time']);
    }

    public function testReusePortFollowsConfig(): void
    {
        self::assertFalse($this->config()->reusePort);
        self::assertTrue($this->config(reusePort: true)->reusePort);
        self::assertSame((bool) \Config\Server::REUSE_PORT, ListenConfig::fromConfig()->reusePort);
    }

    public function testInvalidPortRejected(): void
    {
        self::assertFalse($this->config(port: 0)->isValid());
        self::assertFalse($this->config(port: 70000)->isValid());
    }

    public function testInvalidCapacityRejected(): void
    {
        self::assertFalse($this->config(maxConn: 0)->isValid());
        self::assertFalse($this->config(graceful: -1)->isValid());
    }
}
