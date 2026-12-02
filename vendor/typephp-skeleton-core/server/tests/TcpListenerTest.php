<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\TcpHandlerInterface;
use TypePhpSkeleton\Server\Tcp\TcpConfig;
use TypePhpSkeleton\Server\Tcp\TcpListener;

/**
 * TCP 监听器的连接生命周期（D3 回归）。
 *
 * 2026-12-02 线上踩到：Swoole 6.x 里对端正常关闭时 `Connection::recv()` 返回 `''` 而不是 `false`，
 * 旧代码把 `''` 当「读到空包」`continue`，于是 while 空转 —— 一个客户端断开就打满一个副本的 CPU，
 * 而且日志里只有 `tcp: open` 没有 `tcp: close`。
 */
final class TcpListenerTest extends TestCase
{
    public function testClientCloseEndsConnectionCoroutine(): void
    {
        \Swoole\Coroutine\run(static function (): void {
            $listener = null;
            $port = 0;
            // 端口可能被占，换几个再放弃（只影响测试，不影响被测逻辑）
            for ($try = 0; $try < 8; $try++) {
                $port = random_int(20000, 45000);
                $listener = new TcpListener(
                    new TcpConfig(host: '127.0.0.1', port: $port),
                    new class () implements TcpHandlerInterface {
                        public function handle(string $frame, string $connectionId): ?string
                        {
                            return $frame === 'ping' ? 'pong' : null;
                        }
                    }
                );
                $server = \Swoole\Coroutine::create(static function () use ($listener): void {
                    $listener->start();
                });
                \Swoole\Coroutine::sleep(0.15);

                $client = new \Swoole\Coroutine\Client(SWOOLE_SOCK_TCP);
                if ($client->connect('127.0.0.1', $port, 1)) {
                    break;
                }
                $listener->stop();
                \Swoole\Coroutine::sleep(0.05);
                $listener = null;
            }

            self::assertNotNull($listener, '没有可用端口');
            $client = new \Swoole\Coroutine\Client(SWOOLE_SOCK_TCP);
            self::assertTrue($client->connect('127.0.0.1', $port, 1));
            $client->send("ping\n");
            self::assertSame("pong\n", $client->recv(1));
            self::assertSame(1, $listener->count(), '连接应被跟踪');

            $client->close();

            // 旧实现会永久停在 count()=1；给 2s 足够调度余量
            for ($i = 0; $i < 100 && $listener->count() > 0; $i++) {
                \Swoole\Coroutine::sleep(0.02);
            }
            self::assertSame(0, $listener->count(), '客户端断开后连接协程必须退出（否则副本空转）');

            $listener->stop();
            \Swoole\Coroutine::sleep(0.05);
        });
    }
}
