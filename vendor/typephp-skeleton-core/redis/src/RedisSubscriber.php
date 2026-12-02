<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

use TypePhpSkeleton\Redis\Exception\IncompleteReply;
use TypePhpSkeleton\Redis\Exception\RedisException;

/**
 * Redis 订阅端（D5.1）：一条独占连接、`SUBSCRIBE` 之后持续收推送。
 *
 * 为什么不复用 `RedisConnection`：池里的连接是「一问一答」的，一旦进了订阅模式就不能再发普通命令
 * （Redis 会把后续回复都变成 push 消息），所以订阅必须自己开一条连接、自己读、自己关。
 *
 * 解析拆成 `feed()`：它只吃字节、吐完整回复，不碰 socket，单测可以直接喂半包/多包验证。
 */
final class RedisSubscriber
{
    private const SWOOLE_SOCK_TCP = 1;

    private ?\Swoole\Coroutine\Client $client = null;

    private string $buffer = '';

    private bool $running = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $password = '',
        private readonly int $database = 0,
        private readonly float $readTimeout = 1.0,
    ) {
    }

    /**
     * 阻塞式订阅循环：断线自动重连（1s 退避），直到 `stop()` 或 `$shouldStop` 返回 true。
     *
     * @param list<string> $channels
     * @param callable(string, string): void $onMessage (channel, payload)
     * @param (callable(): bool)|null $shouldStop
     * @param (callable(\Throwable): void)|null $onError
     */
    public function subscribe(array $channels, callable $onMessage, ?callable $shouldStop = null, ?callable $onError = null): void
    {
        $this->running = true;
        while ($this->running && ($shouldStop === null || !$shouldStop())) {
            try {
                $this->connect($channels);
                $this->loop($onMessage);
            } catch (\Throwable $e) {
                if ($onError !== null) {
                    $onError($e);
                }
            } finally {
                $this->close();
            }
            if (!$this->running || ($shouldStop !== null && $shouldStop())) {
                break;
            }
            \Swoole\Coroutine::sleep(1.0);
        }
    }

    public function stop(): void
    {
        $this->running = false;
        $this->close();
    }

    /**
     * 吃掉一段字节，把其中**完整**的回复逐条交给回调，残余留在缓冲区等下一次。
     *
     * @param callable(string, string): void $onMessage 仅 `message` 类型会触发
     */
    public function feed(string $chunk, callable $onMessage): void
    {
        $this->buffer .= $chunk;

        while ($this->buffer !== '') {
            $reader = new RespReader($this->buffer);
            try {
                $reply = $reader->read();
            } catch (IncompleteReply) {
                return;
            }
            $this->buffer = substr($this->buffer, $reader->consumed());

            if ($reply instanceof RespError) {
                throw new RedisException('redis subscribe error: ' . $reply->message);
            }
            if (!is_array($reply) || ($reply[0] ?? null) !== 'message') {
                continue; // subscribe/unsubscribe 确认包，或 pong
            }
            $onMessage((string) ($reply[1] ?? ''), (string) ($reply[2] ?? ''));
        }
    }

    /** @param list<string> $channels */
    private function connect(array $channels): void
    {
        if (!self::inCoroutine()) {
            throw new RedisException('RedisSubscriber 只能在协程内使用（需要 Swoole 协程客户端）');
        }
        $client = new \Swoole\Coroutine\Client(self::SWOOLE_SOCK_TCP);
        $client->set(['timeout' => $this->readTimeout]);
        if (!$client->connect($this->host, $this->port, $this->readTimeout)) {
            throw new RedisException(sprintf('redis subscribe connect failed: %s:%d', $this->host, $this->port));
        }
        $this->client = $client;

        if ($this->password !== '') {
            $client->send(Resp::encode(['auth', $this->password]));
            $this->readOne();
        }
        if ($this->database > 0) {
            $client->send(Resp::encode(['select', $this->database]));
            $this->readOne();
        }
        $client->send(Resp::encode(array_merge(['subscribe'], $channels)));
    }

    /** @param callable(string, string): void $onMessage */
    private function loop(callable $onMessage): void
    {
        while ($this->running && $this->client !== null) {
            $chunk = $this->client->recv($this->readTimeout);
            if ($chunk === false) {
                if (!$this->running) {
                    return; // stop() 从别的协程 close 了连接（errCode 常见 125 ECANCELED），不是故障
                }
                // 读超时 Swoole 返回 false + ETIMEDOUT(110)；EAGAIN(11)/EINTR(4) 同理，都只是「暂时没数据」
                $err = $this->client->errCode;
                if (in_array($err, [110, 11, 4], true)) {
                    continue;
                }
                throw new RedisException('redis subscribe recv failed: ' . $err);
            }
            if ($chunk === '') {
                continue; // 读超时：回到外层判断 running
            }
            $this->feed((string) $chunk, $onMessage);
        }
    }

    private function readOne(): void
    {
        $chunk = $this->client?->recv($this->readTimeout);
        if (!is_string($chunk) || $chunk === '') {
            throw new RedisException('redis subscribe handshake timeout');
        }
        $this->feed($chunk, static function (): void {
        });
    }

    private function close(): void
    {
        $this->client?->close();
        $this->client = null;
        $this->buffer = '';
    }

    private static function inCoroutine(): bool
    {
        return extension_loaded('swoole') && \Swoole\Coroutine::getCid() > 0;
    }
}
