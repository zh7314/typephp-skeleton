<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket\Protocol;

/**
 * socket 协议帧：`{cmd, req_id, code, data, msg}`。
 *
 * 客户端 → 服务端只需 `cmd` + 可选 `req_id` / `data`；服务端 → 客户端复用同一结构，
 * `code=0` 表示成功。所有字段都做类型收敛，脏帧在入口即被拒绝，不把 mixed 带进业务。
 */
final class Frame
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $cmd,
        public readonly string $reqId = '',
        public readonly int $code = 0,
        public readonly array $data = [],
        public readonly string $msg = '',
    ) {
    }

    /**
     * 解析客户端原始文本；不是合法 JSON 或缺少 cmd 时返回 null。
     */
    public static function decode(string $raw): ?Frame
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $cmd = $decoded['cmd'] ?? null;
        if (!is_string($cmd) || $cmd === '') {
            return null;
        }

        $data = $decoded['data'] ?? [];

        return new Frame(
            $cmd,
            self::stringField($decoded, 'req_id'),
            self::intField($decoded, 'code'),
            is_array($data) ? $data : [],
            self::stringField($decoded, 'msg'),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function reply(string $cmd, string $reqId, array $data = [], int $code = 0, string $msg = ''): Frame
    {
        return new Frame($cmd, $reqId, $code, $data, $msg);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function error(string $reqId, int $code, string $msg, array $data = []): Frame
    {
        return new Frame(Command::ERROR, $reqId, $code, $data, $msg);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cmd' => $this->cmd,
            'req_id' => $this->reqId,
            'code' => $this->code,
            'data' => $this->data,
            'msg' => $this->msg,
        ];
    }

    public function encode(): string
    {
        $json = json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '{"cmd":"error","code":50010,"msg":"encode failed"}';
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private static function stringField(array $decoded, string $key): string
    {
        $value = $decoded[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private static function intField(array $decoded, string $key): int
    {
        $value = $decoded[$key] ?? null;

        return is_int($value) ? $value : 0;
    }
}
