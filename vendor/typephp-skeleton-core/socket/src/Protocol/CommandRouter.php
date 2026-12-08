<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket\Protocol;

/**
 * 命令路由表：`cmd => callable`，由 app 注入（组件包不认识任何业务命令）。
 *
 * 不从类名/字符串反射实例化处理器——AOT 只认编译期可静态解析的类名，
 * 用 `new ('App\\...' . $name)` 拼出来的类编译器看不见，会直接漏编。
 */
final class CommandRouter
{
    /** @var array<string, callable> */
    private array $handlers = [];

    /**
     * @param array<string, callable> $handlers
     */
    public function __construct(array $handlers = [])
    {
        foreach ($handlers as $cmd => $handler) {
            if ($cmd !== '' && is_callable($handler)) {
                $this->handlers[$cmd] = $handler;
            }
        }
    }

    public function register(string $cmd, callable $handler): void
    {
        if ($cmd === '') {
            return;
        }
        $this->handlers[$cmd] = $handler;
    }

    public function has(string $cmd): bool
    {
        return isset($this->handlers[$cmd]);
    }

    /**
     * @return callable|null
     */
    public function resolve(string $cmd): ?callable
    {
        return $this->handlers[$cmd] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function commands(): array
    {
        return array_keys($this->handlers);
    }
}
