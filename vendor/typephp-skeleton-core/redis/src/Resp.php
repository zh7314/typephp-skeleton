<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

use InvalidArgumentException;

/**
 * RESP2 编码（客户端 → 服务器方向）。
 *
 * Redis 协议只有这一种客户端报文形态：**数组 + 批量字符串**（inline command 不用），
 * 所以编码器只有十几行——但必须严格：长度按**字节**算（中文键名会翻倍），
 * 参数里的 `\r\n` 也不会破坏报文（长度前缀保证）。
 *
 * 对应的解码在 `RespReader`；两者都写成纯函数/纯对象，单测不需要真 Redis。
 */
final class Resp
{
    /**
     * @param list<string|int|float> $args 至少一个元素（命令名），全部按字符串下发
     */
    public static function encode(array $args): string
    {
        if ($args === []) {
            throw new InvalidArgumentException('RESP 至少需要一个参数（命令名）');
        }

        $out = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $value = (string) $arg;
            // 长度必须是字节数：strlen 是字节，mb_strlen 会把中文算成 1 个导致协议错位
            $out .= '$' . strlen($value) . "\r\n" . $value . "\r\n";
        }

        return $out;
    }
}
