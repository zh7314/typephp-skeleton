<?php

declare(strict_types=1);

namespace Support;

/**
 * 副本运行状态（T2）：读 entrypoint 写的 `worker-status.json`，供 `/doctor` 暴露。
 *
 * 为什么要有这个文件：副本崩溃后由 entrypoint 补位，如果只看 HTTP，200 照常返回，
 * 「现在是 4/4 还是 3/4」在接口上完全看不出来。状态文件让降级变成可观测的事实，
 * 而不是要靠翻 docker logs 才发现。
 *
 * 文件由 shell 侧（docker/entrypoint.sh）原子写（先写 .tmp 再 mv），这里只读；
 * 缺失或损坏一律返回 null —— 单进程直跑、本机 CLI、以及绑定了但还没起容器时都会是 null，
 * 调用方（/doctor）要能接受这个值。
 */
final class WorkerStatus
{
    public const DEFAULT_PATH = 'runtime/worker-status.json';

    public static function path(): string
    {
        $path = getenv('TYPEPHP_WORKER_STATUS_FILE');
        if ($path === false || $path === '') {
            return self::DEFAULT_PATH;
        }

        return $path;
    }

    /**
     * @return array{workers: int, alive: int, restarts: int, recycles: int, last_exit_slot: int, last_exit_rc: int, updated_at: int, mode: string}|null
     */
    public static function read(?string $path = null): ?array
    {
        $file = $path ?? self::path();
        // 直接读、不做存在性预判：缺失与读取失败都退化为 null，语义不变，省一次 syscall。
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }

        return [
            'workers' => (int) ($data['workers'] ?? 0),
            'alive' => (int) ($data['alive'] ?? 0),
            'restarts' => (int) ($data['restarts'] ?? 0),
            // 主动回收次数（max_request 到点走优雅停机再补位），与崩溃计数分开，别混成一个数
            'recycles' => (int) ($data['recycles'] ?? 0),
            'last_exit_slot' => (int) ($data['last_exit_slot'] ?? 0),
            'last_exit_rc' => (int) ($data['last_exit_rc'] ?? 0),
            'updated_at' => (int) ($data['updated_at'] ?? 0),
            // 进程模型：replica=entrypoint supervisor（协程多副本），master=Swoole 原生 worker
            'mode' => (string) ($data['mode'] ?? 'replica'),
        ];
    }

    /**
     * master/worker 模式由 worker 0 周期性落盘（该模式没有 entrypoint supervisor 写这个文件）。
     *
     * 写失败一律返回 false：状态可见性不能反过来影响服务本身。
     * 原子替换（.tmp + rename）与 entrypoint 的写法保持一致，读端不会读到半个 JSON。
     */
    public static function write(
        int $workers,
        int $alive,
        int $restarts = 0,
        int $recycles = 0,
        string $mode = 'master',
    ): bool {
        $path = self::path();
        $dir = dirname($path);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return false;
        }

        $payload = json_encode([
            'workers' => $workers,
            'alive' => $alive,
            'restarts' => $restarts,
            'recycles' => $recycles,
            'last_exit_slot' => 0,
            'last_exit_rc' => 0,
            'updated_at' => time(),
            'mode' => $mode,
        ], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return false;
        }

        $tmp = $path . '.tmp';
        if (@file_put_contents($tmp, $payload) === false) {
            return false;
        }

        return @rename($tmp, $path);
    }
}
