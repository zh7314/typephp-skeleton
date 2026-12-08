<?php

declare(strict_types=1);

namespace Config;

/**
 * Snowflake ID 配置。
 *
 * `EPOCH_MS` 是自定义纪元（默认 2024-01-01 UTC），决定 41 位时间戳的起点；
 * 一旦上线不要再改，否则同一 worker 会发出与历史重复的 ID。
 */
final class Snowflake
{
    /** 2024-01-01T00:00:00Z，单位毫秒 */
    public const EPOCH_MS = 1704067200000;

    /**
     * 基础 worker 位（0..1023）。运行时会与 hostname/pid 哈希，
     * 因此多进程/多容器不需要手工分配不同值。
     */
    public const WORKER_ID = 0;
}
