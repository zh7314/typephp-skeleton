<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

use TypePhpSkeleton\Redis\Exception\IncompleteReply;
use TypePhpSkeleton\Redis\Exception\RedisException;

/**
 * 一条 Redis 物理连接（RESP2，请求-响应，无 pipeline）。
 *
 * 传输层两套实现，按运行环境自动选：
 * - **协程内**（AOT 运行时 / Swoole 扩展在场且有协程）：`Swoole\Coroutine\Client`，
 *   阻塞等待会让出协程，不会把 worker 卡死；
 * - **非协程**（PHPUnit、手工 CLI、CLI 脚本）：`stream_socket_client` 阻塞 socket。
 *   没有这条分支，本机（PHP 8.4 NTS，没装 swoole）连单测都跑不了。
 *
 * 注意：`SWOOLE_SOCK_TCP` 常量在编译期不一定可见，这里直接写 1（其数值），
 * 并保留注释——与 `ConnectionPool` 里判断 `extension_loaded` 的做法一致。
 *
 * 不实现 pipeline / 订阅 / 事务状态跟踪：C1 只做「一问一答」的协议客户端，
 * 需要事务语义的包（cache / rate-limiter）自己用 `command()` 拼 MULTI/EXEC。
 */
final class RedisConnection
{
    private const SWOOLE_SOCK_TCP = 1;

    private mixed $stream = null;

    private ?\Swoole\Coroutine\Client $client = null;

    private string $buffer = '';

    private bool $connected = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $password,
        private readonly int $database,
        private readonly float $timeout,
    ) {
    }

    public function connect(): void
    {
        if ($this->connected) {
            return;
        }

        if (self::inCoroutine()) {
            $client = new \Swoole\Coroutine\Client(self::SWOOLE_SOCK_TCP);
            $client->set(['timeout' => $this->timeout]);
            if (!$client->connect($this->host, $this->port, $this->timeout)) {
                throw new RedisException(sprintf(
                    'redis connect failed: %s:%d, errCode=%d',
                    $this->host,
                    $this->port,
                    $client->errCode
                ));
            }
            $this->client = $client;
        } else {
            $errno = 0;
            $errstr = '';
            $stream = @stream_socket_client(
                'tcp://' . $this->host . ':' . $this->port,
                $errno,
                $errstr,
                $this->timeout
            );
            if ($stream === false) {
                throw new RedisException(sprintf(
                    'redis connect failed: %s:%d (%d %s)',
                    $this->host,
                    $this->port,
                    $errno,
                    $errstr
                ));
            }
            stream_set_timeout($stream, (int) $this->timeout);
            $this->stream = $stream;
        }

        $this->connected = true;

        if ($this->password !== '') {
            $this->command('auth', [$this->password]);
        }
        if ($this->database > 0) {
            $this->command('select', [$this->database]);
        }
    }

    /**
     * 通用入口：`command('set', ['k', 'v'])`。
     *
     * @param list<string|int|float> $args
     * @return mixed string|int|array|null —— 错误回复统一抛 RedisException
     */
    public function command(string $name, array $args = []): mixed
    {
        $this->connect();
        $this->write(Resp::encode(array_merge([$name], $args)));

        $reply = $this->readReply();
        if ($reply instanceof RespError) {
            throw new RedisException($reply->message);
        }

        return $reply;
    }

    public function ping(): bool
    {
        return $this->command('ping') === 'PONG';
    }

    public function close(): void
    {
        if ($this->client !== null) {
            $this->client->close();
            $this->client = null;
        }
        if ($this->stream !== null) {
            @fclose($this->stream);
            $this->stream = null;
        }
        $this->buffer = '';
        $this->connected = false;
    }

    /** 连接是否还能用：池里取出的连接先 ping 一次，避免拿到被服务端踢掉的死连接 */
    public function isAlive(): bool
    {
        try {
            return $this->ping();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function bufferEmpty(): bool
    {
        return $this->buffer === '';
    }

    private function write(string $payload): void
    {
        if ($this->client !== null) {
            $written = $this->client->send($payload);
            if ($written !== strlen($payload)) {
                throw new RedisException('redis send failed: 写入字节数不符');
            }

            return;
        }

        $total = 0;
        $length = strlen($payload);
        while ($total < $length) {
            $chunk = @fwrite($this->stream, substr($payload, $total));
            if ($chunk === false || $chunk === 0) {
                throw new RedisException('redis send failed: 连接已断开');
            }
            $total += $chunk;
        }
    }

    private function readReply(): mixed
    {
        while (true) {
            if ($this->buffer !== '') {
                $reader = new RespReader($this->buffer);
                try {
                    $value = $reader->read();
                    // 消费掉已解析的部分，剩余字节留给下一条回复（虽然当前是一问一答）
                    $this->buffer = substr($this->buffer, $reader->consumed());
                    return $value;
                } catch (IncompleteReply $e) {
                    // 继续读
                }
            }

            $this->buffer .= $this->readSome();
        }
    }

    private function readSome(): string
    {
        if ($this->client !== null) {
            $chunk = $this->client->recv($this->timeout);
            if ($chunk === false || $chunk === '') {
                throw new RedisException(sprintf(
                    'redis recv failed: errCode=%d',
                    $this->client->errCode
                ));
            }

            return $chunk;
        }

        $chunk = @fread($this->stream, 8192);
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($this->stream);
            $reason = !empty($meta['timed_out']) ? 'timeout' : 'connection closed';
            throw new RedisException('redis recv failed: ' . $reason);
        }

        return $chunk;
    }

    private static function inCoroutine(): bool
    {
        if (!\extension_loaded('swoole')) {
            return false;
        }

        return \Swoole\Coroutine::getCid() > 0;
    }
}
