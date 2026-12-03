<?php

declare(strict_types=1);

namespace Tools\Wire;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * google/wire 的 PHP 对应物：构建期把「谁依赖谁」算清楚，生成显式 `new` 的装配代码。
 *
 * 与运行时容器（Laravel/Hyperf 的 bind+make、Go 的 fx/dig）只差一件事，但那件事决定了
 * 运行期成本：
 * - 容器把解析放在运行期（每次 make / 首次 make），要么反射、要么查工厂表与实例表；
 * - wire 把解析放在**构建期**：图是静态的，缺依赖/成环在生成阶段就失败，运行期只剩 `new`。
 *
 * 生成器自己可以用反射（它是构建期工具，不在 `project.yml` 的 sources 里，不会进 AOT 二进制）；
 * 生成出来的代码一个反射都没有——这正是它存在的意义。
 *
 * 用法见 `tools/wire/generate.php`；约定见 `docs/typephp-latency-best-practices.md` §13。
 */
final class WireGenerator
{
    /** @var array<string, array{kind: string, class: string, method: string, params: array<int, string>}> 类型 => 构造方案 */
    private array $plans = [];

    /** @var array<string, string> 类型 => 已生成的变量表达式（同一类型只构造一次） */
    private array $vars = [];

    /** @var array<int, string> 按拓扑序排好的赋值语句 */
    private array $assignments = [];

    /**
     * @param string $providersClass   `Providers::xxx()` 所在类
     * @param string $routeConfigClass 提供 `routes(RouteCollector)` 的路由配置类（控制器从路由表来）
     * @param string $outputFile       生成文件路径
     */
    public function __construct(
        private readonly string $providersClass,
        private readonly string $routeConfigClass,
        private readonly string $outputFile,
        private readonly string $outputNamespace = 'App\\Generated',
        private readonly string $outputClassName = 'Wire',
    ) {
    }

    /**
     * 生成代码（不落盘）。
     *
     * @throws \RuntimeException 依赖缺失、成环、重复提供、provider 签名不合法
     */
    public function generate(): string
    {
        $this->plans = [];
        $this->vars = [];
        $this->assignments = [];

        $this->collectProviders();
        $controllers = $this->collectControllers();

        $entries = [];
        foreach ($controllers as $class) {
            $expr = $this->resolve($class, []);
            $entries[] = '            \\' . $class . '::class => ' . $expr . ',';
        }

        $body = $this->assignments === [] ? [] : array_merge($this->assignments, ['']);
        $body = array_merge($body, ['        return [']);
        $body = array_merge($body, $entries);
        $body[] = '        ];';

        return $this->render($body, count($controllers));
    }

    public function write(): void
    {
        $code = $this->generate();
        $dir = dirname($this->outputFile);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建生成目录：' . $dir);
        }
        if (file_put_contents($this->outputFile, $code) === false) {
            throw new \RuntimeException('无法写入生成文件：' . $this->outputFile);
        }
    }

    /** 生成结果与磁盘文件是否一致（门禁用：生成代码必须跟得上 Providers/路由） */
    public function isUpToDate(): bool
    {
        if (!is_file($this->outputFile)) {
            return false;
        }
        return file_get_contents($this->outputFile) === $this->generate();
    }

    /** @param array<int, string> $body */
    private function render(array $body, int $count): string
    {
        $class = $this->outputClassName;
        $providerCount = count($this->plans);

        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $this->outputNamespace . ';',
            '',
            '/**',
            ' * 由 `php tools/wire/generate.php` 生成，请勿手改。',
            ' *',
            ' * 控制器依赖在这里按拓扑序显式构造：没有容器、没有工厂表、没有反射。',
            ' * 依赖写错（缺失或成环）会在生成阶段报错，而不是等到某个请求才 500。',
            ' * 输入：' . $this->providersClass . '（provider）+ ' . $this->routeConfigClass . '（路由表）',
            ' * 规模：' . $count . ' 个控制器，' . $providerCount . ' 个 provider。',
            ' */',
            'final class ' . $class,
            '{',
            '    /**',
            '     * 进程级控制器表：`类名 => 实例`，每个 worker 构造一次，请求期只读。',
            '     *',
            '     * @return array<string, object>',
            '     */',
            '    public static function controllers(): array',
            '    {',
        ];

        return implode("\n", array_merge($lines, $body, ['    }', '}', '']));
    }

    private function collectProviders(): void
    {
        $class = $this->providersClass;
        if (!class_exists($class)) {
            throw new \RuntimeException('provider 类不存在：' . $class);
        }

        $reflection = new ReflectionClass($class);
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            $where = $class . '::' . $method->getName() . '()';
            $type = $this->className($method->getReturnType(), $where . ' 的返回类型');

            if (isset($this->plans[$type])) {
                throw new \RuntimeException(sprintf(
                    '%s 被多个 provider 重复提供：%s 与 %s',
                    $type,
                    $this->plans[$type]['class'] . '::' . $this->plans[$type]['method'] . '()',
                    $where,
                ));
            }

            $params = [];
            foreach ($method->getParameters() as $parameter) {
                $params[] = $this->dependencyOf($parameter, $where);
            }

            $this->plans[$type] = [
                'kind' => 'provider',
                'class' => $class,
                'method' => $method->getName(),
                'params' => $params,
            ];
        }
    }

    /** @return array<int, string> 控制器类名（路由表顺序，去重） */
    private function collectControllers(): array
    {
        $class = $this->routeConfigClass;
        if (!class_exists($class)) {
            throw new \RuntimeException('路由配置类不存在：' . $class);
        }

        $collector = new RouteCollector();
        $class::routes($collector);

        $routes = $collector->getRoutes();
        $fallback = $collector->fallbackRoute();
        if ($fallback !== null) {
            $routes[] = $fallback;
        }

        $controllers = [];
        foreach ($routes as $route) {
            $handler = $route->handler;
            $controller = is_array($handler) ? (string) ($handler[0] ?? '') : '';
            if ($controller === '') {
                throw new \RuntimeException('路由 ' . $route->path . ' 的 handler 不是 [控制器类, 方法]：无法生成装配代码');
            }
            if (!class_exists($controller)) {
                throw new \RuntimeException('路由 ' . $route->path . ' 指向的控制器不存在：' . $controller);
            }
            $controllers[$controller] = true;
        }

        return array_keys($controllers);
    }

    /** @param array<int, string> $stack */
    private function resolve(string $type, array $stack): string
    {
        if (isset($this->vars[$type])) {
            return $this->vars[$type];
        }
        if (in_array($type, $stack, true)) {
            throw new \RuntimeException('依赖成环：' . implode(' -> ', array_merge($stack, [$type])));
        }

        $plan = $this->plans[$type] ?? $this->implicitPlan($type);
        if ($plan === null) {
            throw new \RuntimeException(sprintf(
                '没有 provider 能提供 %s。' . "\n" .
                '  在 %s 里加一个返回 %s 的 public static 方法，再跑 php tools/wire/generate.php。',
                $type,
                $this->providersClass,
                $type,
            ));
        }

        $stack[] = $type;
        $args = [];
        foreach ($plan['params'] as $dependency) {
            $args[] = $this->resolve($dependency, $stack);
        }

        $expr = $plan['kind'] === 'provider'
            ? '\\' . $plan['class'] . '::' . $plan['method'] . '(' . implode(', ', $args) . ')'
            : 'new \\' . $type . '(' . implode(', ', $args) . ')';

        $var = '$' . $this->variableName($type);
        $this->assignments[] = '        ' . $var . ' = ' . $expr . ';';
        $this->vars[$type] = $var;

        return $var;
    }

    /** @return array{kind: string, class: string, method: string, params: array<int, string>}|null */
    private function implicitPlan(string $type): ?array
    {
        if (!class_exists($type)) {
            return null;
        }

        $constructor = (new ReflectionClass($type))->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            $parameter = $constructor->getParameters()[0];
            throw new \RuntimeException(sprintf(
                '无法构造 %s：构造器参数 $%s 需要 %s，但没有 provider 提供它。' . "\n" .
                '  在 %s 里加一个返回 %s 的 public static 方法，再跑 php tools/wire/generate.php。',
                $type,
                $parameter->getName(),
                $this->describeType($parameter->getType()),
                $this->providersClass,
                $this->describeType($parameter->getType()),
            ));
        }

        return ['kind' => 'inline', 'class' => $type, 'method' => '', 'params' => []];
    }

    private function dependencyOf(ReflectionParameter $parameter, string $where): string
    {
        if ($parameter->isVariadic()) {
            throw new \RuntimeException($where . ' 的参数 $' . $parameter->getName() . ' 是可变参数：provider 只接受固定依赖');
        }
        if ($parameter->isDefaultValueAvailable()) {
            throw new \RuntimeException(
                $where . ' 的参数 $' . $parameter->getName() . ' 带默认值：provider 只声明「必须有」的依赖，可选依赖请拆成另一个 provider'
            );
        }

        return $this->className($parameter->getType(), $where . ' 的参数 $' . $parameter->getName());
    }

    private function className(?ReflectionType $type, string $where): string
    {
        if (!$type instanceof ReflectionNamedType) {
            throw new \RuntimeException($where . ' 必须是单一类类型（不支持 union / intersection / 无类型）');
        }
        if ($type->isBuiltin()) {
            throw new \RuntimeException(
                $where . ' 是内置类型 ' . $type->getName() . '：标量配置请在 provider 方法体里自己读 Repository::get()'
            );
        }

        $name = $type->getName();
        if (!class_exists($name) && !interface_exists($name)) {
            throw new \RuntimeException($where . ' 指向的类型不存在：' . $name);
        }

        return $name;
    }

    private function describeType(?ReflectionType $type): string
    {
        return $type instanceof ReflectionNamedType ? $type->getName() : '未知类型';
    }

    /** 变量名：短类名首字母小写（`AdminRepository` → `$adminRepository`），冲突时加序号 */
    private function variableName(string $type): string
    {
        $pos = strrpos($type, '\\');
        $short = $pos === false ? $type : substr($type, $pos + 1);
        $base = lcfirst($short);
        $name = $base;
        $used = array_map(static fn (string $expr): string => ltrim($expr, '$'), array_values($this->vars));
        $i = 2;
        while (in_array($name, $used, true)) {
            $name = $base . $i;
            $i++;
        }

        return $name;
    }
}
