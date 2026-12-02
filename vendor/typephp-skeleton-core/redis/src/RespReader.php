<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

use TypePhpSkeleton\Redis\Exception\IncompleteReply;
use TypePhpSkeleton\Redis\Exception\RedisException;

/**
 * RESP2 解码（服务器 → 客户端方向），支持增量解析。
 *
 * 五种前缀：
 *   `+` 简单字符串   `-` 错误   `:` 整数   `$` 批量字符串   `*` 数组
 * `$-1` / `*-1` 表示 nil。
 *
 * **增量**是这里的核心：调用方把已收到的字节塞进构造器，解析不完整就抛 `IncompleteReply`，
 * 继续 recv 后**重新构造**一个 reader 从头解析（回复都很短，重复解析的代价可以忽略）。
 * 之所以不做"记住解析位置"，是因为忽略位置后逻辑简单得多，也就不会有半解析状态泄漏。
 */
final class RespReader
{
    private int $offset = 0;

    public function __construct(private readonly string $buffer)
    {
    }

    /**
     * 解析一条完整回复。
     *
     * @throws IncompleteReply 报文不完整（调用方应继续读 socket）
     * @throws RedisException 协议无法识别
     */
    public function read(): mixed
    {
        $this->offset = 0;

        return $this->parseValue();
    }

    /** 本条回复占用的字节数（成功解析后即「已消费长度」） */
    public function consumed(): int
    {
        return $this->offset;
    }

    private function parseValue(): mixed
    {
        $line = $this->readLine();
        if ($line === '') {
            throw new RedisException('RESP 回复为空');
        }

        $type = $line[0];
        $payload = substr($line, 1);

        return match ($type) {
            '+' => $payload,
            '-' => new RespError($payload),
            ':' => (int) $payload,
            '$' => $this->parseBulk((int) $payload),
            '*' => $this->parseArray((int) $payload),
            default => throw new RedisException('未知的 RESP 类型前缀：' . $type),
        };
    }

    private function parseBulk(int $length): ?string
    {
        if ($length === -1) {
            return null; // nil
        }
        if ($length < 0) {
            throw new RedisException('RESP 批量字符串长度非法：' . $length);
        }
        // 需要 length 字节 + 结尾 CRLF，不足就是还没收全
        if ($this->offset + $length + 2 > strlen($this->buffer)) {
            throw new IncompleteReply('bulk 未收全');
        }
        $value = substr($this->buffer, $this->offset, $length);
        $this->offset += $length + 2;

        return $value;
    }

    /** @return list<mixed>|null */
    private function parseArray(int $count): ?array
    {
        if ($count === -1) {
            return null; // nil 数组
        }
        if ($count < 0) {
            throw new RedisException('RESP 数组长度非法：' . $count);
        }

        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = $this->parseValue();
        }

        return $items;
    }

    private function readLine(): string
    {
        $pos = strpos($this->buffer, "\r\n", $this->offset);
        if ($pos === false) {
            throw new IncompleteReply('行未收全');
        }

        $line = substr($this->buffer, $this->offset, $pos - $this->offset);
        $this->offset = $pos + 2;

        return $line;
    }
}
