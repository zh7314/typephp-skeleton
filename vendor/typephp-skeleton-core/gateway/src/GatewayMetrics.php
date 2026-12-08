<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

/**
 * 单个 gateway worker 的运行指标（进程内累加，定时刷到 Redis）。
 *
 * 这里刻意不引入 Prometheus 客户端：网关是长连接热点，指标累加必须是
 * 「几个整数自增」这种零分配操作；需要聚合时读 Redis 哈希即可。
 */
final class GatewayMetrics
{
    private int $commands = 0;

    private int $rateLimited = 0;

    private int $pushes = 0;

    private int $errors = 0;

    public function command(): void
    {
        $this->commands++;
    }

    public function rateLimited(): void
    {
        $this->rateLimited++;
    }

    /** @param int $count 本地实际投递的连接数 */
    public function pushed(int $count): void
    {
        if ($count > 0) {
            $this->pushes += $count;
        }
    }

    public function error(): void
    {
        $this->errors++;
    }

    /**
     * @return array<string, int> 可直接写进 Redis 哈希的扁平结构
     */
    public function snapshot(int $connections): array
    {
        return [
            'connections' => $connections,
            'commands' => $this->commands,
            'rate_limited' => $this->rateLimited,
            'pushes' => $this->pushes,
            'errors' => $this->errors,
            'updated_at' => time(),
        ];
    }
}
