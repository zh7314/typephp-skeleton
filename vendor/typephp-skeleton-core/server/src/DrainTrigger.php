<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

/**
 * 停机触发：轮询「排水标记文件」，出现即触发 drain。
 *
 * 为什么用文件而不是信号：TypePHP AOT 二进制里
 *   - `Swoole\Process::signal()` 返回 true 但回调永不执行；
 *   - `pcntl` 只是静态编进了 builder 的 PHP，dist 里没有 `pcntl.so`，运行期不可用。
 * 所以由容器 entrypoint（shell 能正常捕获 SIGTERM）落一个标记文件，服务端 50ms 轮询接管。
 */
final class DrainTrigger
{
    private bool $fired = false;

    public function __construct(
        private readonly string $flagFile,
        private readonly int $intervalMs = 50,
    ) {
    }

    /**
     * 起一个协程轮询（不用 Swoole\Timer：实测 Timer::tick 在 AOT 里会让进程静默退出 255）
     *
     * @param callable(): void $onDrain
     */
    public function start(callable $onDrain): void
    {
        if ($this->flagFile === '' || !extension_loaded('swoole')) {
            return;
        }
        $self = $this;
        \Swoole\Coroutine::create(static function () use ($self, $onDrain): void {
            while (!$self->isFired()) {
                $self->poll($onDrain);
                \Swoole\Coroutine::sleep($self->intervalSeconds());
            }
        });
    }

    public function intervalSeconds(): float
    {
        return (float) $this->intervalMs / 1000.0;
    }

    /**
     * 单次检查（单测直接调这个方法，不需要事件循环）。
     *
     * @param callable(): void $onDrain
     */
    public function poll(callable $onDrain): bool
    {
        if ($this->fired || $this->flagFile === '') {
            return false;
        }
        if (!is_file($this->flagFile)) {
            return false;
        }
        $this->fired = true;
        // ⚠️ 不能删标记文件：多副本时所有进程共用同一个 flag，
        // 先醒来的副本删掉它，其余副本就永远看不到停机信号（实测 4 副本只有 1 个退出，靠 SIGKILL 兜底）。
        // 清理交给 entrypoint：它在启动时会 rm -f。
        $onDrain();
        return true;
    }

    public function isFired(): bool
    {
        return $this->fired;
    }
}
