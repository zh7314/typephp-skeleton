<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session;

use TypePhpSkeleton\Contracts\SessionHandlerInterface;
use TypePhpSkeleton\Session\Exception\SessionException;

/**
 * 一次请求内的会话对象（C3）。
 *
 * 语义对齐 webman/ThinkPHP 的 `Session`：
 * - **惰性读取**：构造时不碰存储，第一次读才 `start()`；只写不读的请求少一次 IO。
 * - **`save()` 整体覆盖、按需写入**：会话只有几 KB，增量写要维护脏字段不值；但只在「脏」或「新建」时写，
 *   纯读请求不产生写放大。
 * - **`regenerate()` 先毁旧再发新**：固定会话攻击的防线是「登录成功后换 ID」，旧 ID 必须立刻失效。
 * - 数据用 JSON 存：与 cache 同一个理由——AOT 下对象模型不能跨进程还原，会话只收标量与数组。
 */
final class Session
{
    /** 生成的会话 ID：32 位十六进制（16 字节随机） */
    private const ID_PATTERN = '/^[a-f0-9]{32}$/';

    /** @var array<string, mixed> */
    private array $data = [];

    private string $id;

    private bool $started = false;

    private bool $dirty = false;

    private bool $fresh;

    public function __construct(
        private readonly SessionHandlerInterface $handler,
        string $id,
        private readonly int $lifetime,
        bool $fresh = false,
    ) {
        $this->id = $id;
        $this->fresh = $fresh;
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    public function id(): string
    {
        return $this->id;
    }

    /** 新建（或刚 regenerate 过）——调用方必须回写 Set-Cookie */
    public function isFresh(): bool
    {
        return $this->fresh;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function lifetime(): int
    {
        return $this->lifetime;
    }

    /**
     * 读存储并把 JSON 还原成数组；数据损坏时按空会话处理，不让脏数据把请求打挂。
     */
    public function start(): void
    {
        if ($this->started) {
            return;
        }
        $this->started = true;

        $raw = $this->handler->read($this->id);
        if ($raw === '') {
            return;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            /** @var array<string, mixed> $decoded */
            $this->data = $decoded;
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();

        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function has(string $key): bool
    {
        $this->start();

        return array_key_exists($key, $this->data);
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    /** @param array<string, mixed> $values */
    public function put(array $values): void
    {
        $this->start();
        foreach ($values as $key => $value) {
            $this->data[$key] = $value;
        }
        $this->dirty = true;
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    public function forget(string $key): void
    {
        $this->start();
        if (!array_key_exists($key, $this->data)) {
            return;
        }
        unset($this->data[$key]);
        $this->dirty = true;
    }

    public function flush(): void
    {
        $this->start();
        $this->data = [];
        $this->dirty = true;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $this->start();

        return $this->data;
    }

    /**
     * 换发会话 ID：旧 ID 立即从存储删除，数据保留，标记 fresh 以便调用方回写 cookie。
     *
     * @return string 新的会话 ID
     */
    public function regenerate(): string
    {
        $this->start();
        $this->handler->destroy($this->id);

        $this->id = self::newId();
        $this->fresh = true;
        $this->dirty = true;

        return $this->id;
    }

    /**
     * 落盘：仅当「脏」或「新建」时写，避免纯读请求产生写放大。
     */
    public function save(): bool
    {
        $this->start();
        if (!$this->dirty && !$this->fresh) {
            return true;
        }

        $encoded = json_encode($this->data, JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            throw new SessionException('session data is not JSON encodable');
        }

        $ok = $this->handler->write($this->id, $encoded);
        if ($ok) {
            $this->dirty = false;
            $this->fresh = false;
        }

        return $ok;
    }

    public function destroy(): bool
    {
        $this->start();
        $this->data = [];
        $this->dirty = false;
        $this->fresh = false;

        return $this->handler->destroy($this->id);
    }
}
