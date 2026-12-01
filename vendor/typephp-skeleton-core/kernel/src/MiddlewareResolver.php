<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\MiddlewareInterface;

/**
 * 中间件实例解析器：类名 → 实例，进程内缓存（常驻服务下同一中间件只 new 一次）。
 *
 * webman 允许字面量 `['Class']` 与 `['Class', ['param' => 1]]` 两种写法；本项目只支持前者，
 * 需要参数的中间件请用构造器默认值或容器（A7 config 包之后）。
 */
final class MiddlewareResolver
{
    /** @var array<string, MiddlewareInterface> */
    private array $instances = [];

    /**
     * @param array<int, string> $classNames
     * @return array<int, MiddlewareInterface>
     */
    public function resolve(array $classNames): array
    {
        $resolved = [];
        foreach ($classNames as $className) {
            $name = (string) $className;
            if ($name === '') {
                continue;
            }
            if (!isset($this->instances[$name])) {
                $instance = new $name();
                if (!$instance instanceof MiddlewareInterface) {
                    throw new \InvalidArgumentException('middleware must implement MiddlewareInterface: ' . $name);
                }
                $this->instances[$name] = $instance;
            }
            $resolved[] = $this->instances[$name];
        }
        return $resolved;
    }

    public function count(): int
    {
        return count($this->instances);
    }
}
