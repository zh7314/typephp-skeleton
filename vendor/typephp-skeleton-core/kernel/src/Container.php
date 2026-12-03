<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

/**
 * 进程级服务容器（A7）：**零反射**，只有「闭包工厂 + 实例表」两样东西。
 *
 * 为什么不做 Laravel / Hyperf 那种自动装配：
 * - AOT 已经把「运行时靠反射读构造参数」这条路砍掉了——编译期看不到的类名与注解，
 *   运行期也不该指望它。反射容器在 AOT 下要么编译不过，要么退回 Zend 解释执行；
 * - 实测一次解析的成本：`new` 0.033 µs、闭包工厂 0.046 µs、单例数组命中 0.006 µs。
 *   一个请求解析 20 个服务也只有 1 µs 上下，**容器从来不是性能问题**，
 *   它买的是「依赖从哪来」这件事的可读性与可替换性。
 *
 * 三个约定（踩过才知道）：
 * 1. **只放无状态服务与池，不放连接**。`PDO` / `RedisConnection` 是单条物理连接，
 *    被单例长期持有就会在协程之间串线，还会和连接池的探活/收缩打架——连接只能从池里借；
 * 2. **请求级数据不进容器**，走形参 `Request`。容器是进程级单例表，塞请求态就是内存泄漏；
 * 3. **未注册的类走无参构造兜底**（`new $class()`）。控制器这类零依赖类因此不用逐个登记，
 *    需要依赖的类必须显式 `bind()`，工厂里自己决定传什么。
 */
final class Container
{
    /** @var array<string, \Closure(self): object> id => 工厂 */
    private array $factories = [];

    /** @var array<string, object> id => 实例（单例语义） */
    private array $instances = [];

    /** 实例上限：正常项目几十个；超了整体清空，防动态类名把内存吃穿（与控制器缓存同一策略） */
    private const MAX_INSTANCES = 512;

    /**
     * 注册一个单例：工厂只在首次 `get()` 时执行一次。
     *
     * 工厂形参是容器本身，用来声明依赖（`fn (Container $c) => new Foo($c->get(Bar::class))`）。
     * 不用 `use ($container)` 闭包捕获，是为了让「这个服务依赖谁」写在签名里、能被一眼看出。
     *
     * @param \Closure(self): object $factory
     */
    public function bind(string $id, \Closure $factory): void
    {
        unset($this->instances[$id]);
        $this->factories[$id] = $factory;
    }

    /** 预置一个已建好的实例（配置对象、容器自身、测试替身走这条路） */
    public function instance(string $id, object $instance): void
    {
        unset($this->factories[$id]);
        $this->instances[$id] = $instance;
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]) || class_exists($id);
    }

    /**
     * 取实例：命中实例表 → 走工厂 → 未注册则无参构造兜底。
     *
     * @throws \RuntimeException 未注册、类不存在、或无参构造不可用
     */
    public function get(string $id): object
    {
        $instance = $this->instances[$id] ?? null;
        if ($instance !== null) {
            return $instance;
        }

        $factory = $this->factories[$id] ?? null;
        if ($factory === null) {
            if (!class_exists($id)) {
                throw new \RuntimeException('container entry not bound: ' . $id);
            }
            $instance = $this->make($id);
        } else {
            $instance = $factory($this);
            if (!is_object($instance)) {
                throw new \RuntimeException('container factory must return object: ' . $id);
            }
        }

        if (count($this->instances) >= self::MAX_INSTANCES) {
            $this->instances = [];
        }

        return $this->instances[$id] = $instance;
    }

    /** 丢弃某个实例（下次 `get()` 重建；工厂保留） */
    public function forget(string $id): void
    {
        unset($this->instances[$id]);
    }

    /** 清空实例，保留注册（`max_request` 回收前、测试之间用） */
    public function reset(): void
    {
        $this->instances = [];
    }

    /** @return list<string> 已注册的 id（`/doctor` 之类展示用，不含兜底类名） */
    public function ids(): array
    {
        $ids = array_keys($this->factories);
        foreach (array_keys($this->instances) as $id) {
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * 无参构造兜底（真·零反射：直接 `new`）。
     *
     * 构造函数有必填参数时 PHP 抛 `ArgumentCountError`，这里转成可读错误——
     * 「忘了 bind」是最常见的接入错误，不该让调用方去猜 `ArgumentCountError` 是什么意思。
     * `try` 在正常路径上不产生开销，比为了写错误信息去反射一遍便宜。
     */
    private function make(string $id): object
    {
        try {
            return new $id();
        } catch (\ArgumentCountError $e) {
            throw new \RuntimeException(
                'container entry not bound and ' . $id . ' requires constructor arguments; bind it explicitly',
                0,
                $e
            );
        }
    }
}
