<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Timer;

/**
 * 进程内定时任务：tick（周期）/ after（一次性）、命名取消、异常隔离。
 *
 * 为什么不用 `Swoole\Timer::tick`：AOT 下实测会让进程静默退出（exit 255），
 * 所以这里用「一个调度协程 + 50ms 轮询」自己算到期时间。
 *
 * 调度精度是 `sweep` 级别（默认 50ms），适合心跳、指标上报、缓存清理这类任务；
 * 不要拿它做毫秒级精确定时（那是事件循环该干的事）。
 *
 * 纯逻辑与驱动分离：`runDue()` 可直接喂时间戳单测，不需要起协程。
 */
final class TimerService
{
    /** @var array<string, array{interval: float, next: float, repeat: bool, callback: \Closure}> */
    private array $tasks = [];

    private bool $running = false;

    private int $runs = 0;

    private int $errors = 0;

    private float $lastRunAt = 0.0;

    private readonly \Closure $clock;

    /** @param (\Closure(): float)|null $clock 注入时钟（单测用假时间）；默认 microtime(true) */
    public function __construct(
        private readonly float $sweep = 0.05,
        ?\Closure $clock = null,
        private readonly ?\Closure $errorHandler = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** 周期任务；同名重复注册按覆盖处理（先 cancel 语义） */
    public function tick(string $name, float $intervalSeconds, \Closure $callback): void
    {
        $this->register($name, $intervalSeconds, $callback, true);
    }

    /** 一次性任务：触发后自动摘除 */
    public function after(string $name, float $delaySeconds, \Closure $callback): void
    {
        $this->register($name, $delaySeconds, $callback, false);
    }

    public function cancel(string $name): bool
    {
        if (!isset($this->tasks[$name])) {
            return false;
        }
        unset($this->tasks[$name]);

        return true;
    }

    public function has(string $name): bool
    {
        return isset($this->tasks[$name]);
    }

    public function count(): int
    {
        return count($this->tasks);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->tasks);
    }

    /**
     * 跑所有到期任务，返回本次触发条数。
     *
     * 顺序纪律：先把 next 推到下一次（或摘除一次性任务）再执行回调，
     * 这样回调里抛异常、重入或耗时过长都不会造成「同一周期连触发」。
     */
    public function runDue(?float $now = null): int
    {
        $now ??= ($this->clock)();
        $this->lastRunAt = $now;
        $fired = 0;

        foreach (array_keys($this->tasks) as $name) {
            $task = $this->tasks[$name] ?? null;
            if ($task === null || $task['next'] > $now) {
                continue;
            }
            if ($task['repeat']) {
                // 用 next+interval 累加，避免按 now 计算导致的漂移
                $task['next'] += $task['interval'];
                if ($task['next'] <= $now) {
                    // 任务被阻塞太久：直接跳到下一个未来时刻，不补跑积压周期
                    $task['next'] = $now + $task['interval'];
                }
                $this->tasks[$name] = $task;
            } else {
                unset($this->tasks[$name]);
            }

            $fired++;
            $this->runs++;
            $callback = $task['callback'];
            try {
                $callback();
            } catch (\Throwable $e) {
                $this->errors++;
                if ($this->errorHandler !== null) {
                    ($this->errorHandler)($name, $e);
                } else {
                    echo 'timer: task failed name=' . $name . ' ' . $e->getMessage() . "\n";
                }
            }
        }

        return $fired;
    }

    /** 起调度协程（必须在协程容器内调用） */
    public function start(): void
    {
        if ($this->running) {
            return;
        }
        if (!extension_loaded('swoole')) {
            throw new \RuntimeException('TimerService 需要 swoole 扩展');
        }
        $this->running = true;
        $self = $this;
        \Swoole\Coroutine::create(static function () use ($self): void {
            while ($self->isRunning()) {
                $self->runDue();
                \Swoole\Coroutine::sleep($self->sweepSeconds());
            }
        });
    }

    public function stop(): void
    {
        $this->running = false;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function sweepSeconds(): float
    {
        return $this->sweep;
    }

    /** @return array{tasks: int, runs: int, errors: int, last_run_at: float, running: bool} */
    public function stats(): array
    {
        return [
            'tasks' => count($this->tasks),
            'runs' => $this->runs,
            'errors' => $this->errors,
            'last_run_at' => $this->lastRunAt,
            'running' => $this->running,
        ];
    }

    private function register(string $name, float $intervalSeconds, \Closure $callback, bool $repeat): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException('定时任务必须有名字');
        }
        if ($intervalSeconds <= 0) {
            throw new \InvalidArgumentException('间隔必须大于 0：' . $name);
        }
        $this->tasks[$name] = [
            'interval' => $intervalSeconds,
            'next' => ($this->clock)() + $intervalSeconds,
            'repeat' => $repeat,
            'callback' => $callback,
        ];
    }
}
