<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tcp;

/**
 * 拆帧器（D3）：把 socket 上零散的字节拼成完整业务帧。
 *
 * 两种协议：
 * - `line`：`\n` 分隔，`\r\n` 兼容；空行是合法帧（长度 0）但会被上层忽略；
 * - `length_prefix`：4 字节大端无符号长度 + 负载（不含长度头）。
 *
 * 半包留在缓冲区等下一次 `feed()`；超过 `maxFrame` 直接抛 `FrameTooLargeException`（调用方应断连）。
 */
final class FrameDecoder
{
    public const PROTOCOL_LINE = 'line';
    public const PROTOCOL_LENGTH_PREFIX = 'length_prefix';

    public const HEADER_BYTES = 4;

    private string $buffer = '';

    public function __construct(
        private readonly string $protocol = self::PROTOCOL_LINE,
        private readonly int $maxFrame = 65536,
    ) {
        if (!in_array($protocol, [self::PROTOCOL_LINE, self::PROTOCOL_LENGTH_PREFIX], true)) {
            throw new \InvalidArgumentException('未知的拆帧协议：' . $protocol);
        }
    }

    /** 尚未凑成完整帧的残余字节数（排查粘包用） */
    public function pending(): int
    {
        return strlen($this->buffer);
    }

    /**
     * 吃一段字节，返回本次能切出的全部完整帧。
     *
     * @return list<string>
     *
     * @throws FrameTooLargeException
     */
    public function feed(string $chunk): array
    {
        if ($chunk !== '') {
            $this->buffer .= $chunk;
            if (strlen($this->buffer) > $this->maxFrame + self::HEADER_BYTES) {
                // 还没切出帧就先超限：长度头解出来也一定超，直接拒绝，避免缓冲被撑爆
                throw new FrameTooLargeException('帧缓冲超过上限：' . strlen($this->buffer));
            }
        }

        return $this->protocol === self::PROTOCOL_LINE ? $this->drainLine() : $this->drainLengthPrefix();
    }

    /** @return list<string> */
    private function drainLine(): array
    {
        $frames = [];
        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $frame = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 1);
            if ($frame !== '' && str_ends_with($frame, "\r")) {
                $frame = substr($frame, 0, -1);
            }
            if (strlen($frame) > $this->maxFrame) {
                throw new FrameTooLargeException('单帧超过上限：' . strlen($frame));
            }
            $frames[] = $frame;
        }

        return $frames;
    }

    /** @return list<string> */
    private function drainLengthPrefix(): array
    {
        $frames = [];
        while (strlen($this->buffer) >= self::HEADER_BYTES) {
            $header = unpack('N', substr($this->buffer, 0, self::HEADER_BYTES));
            $length = (int) ($header[1] ?? 0);
            if ($length > $this->maxFrame) {
                throw new FrameTooLargeException('长度头声明超过上限：' . $length);
            }
            if (strlen($this->buffer) < self::HEADER_BYTES + $length) {
                break; // 负载未收全
            }
            $frames[] = substr($this->buffer, self::HEADER_BYTES, $length);
            $this->buffer = substr($this->buffer, self::HEADER_BYTES + $length);
        }

        return $frames;
    }

    /** 按同一协议编码一个待发负载（含长度头 / 换行） */
    public function encode(string $payload): string
    {
        if (strlen($payload) > $this->maxFrame) {
            throw new FrameTooLargeException('回包超过上限：' . strlen($payload));
        }

        return $this->protocol === self::PROTOCOL_LINE
            ? $payload . "\n"
            : pack('N', strlen($payload)) . $payload;
    }
}
