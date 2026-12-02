<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Exception;

/**
 * 报文还不完整（内部流程控制用，不会穿到调用方）。
 *
 * TCP 是流：一次 `recv` 可能只拿到半个数组 / 半个 bulk 字符串。
 * 解析器遇到这种情况抛本异常，连接层继续读 socket 并重新解析，
 * 直到解析器认为「一条回复完整了」为止。
 */
final class IncompleteReply extends \Exception
{
}
