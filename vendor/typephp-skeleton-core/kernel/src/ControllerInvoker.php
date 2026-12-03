<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 控制器调用器（管道第 ⑧ 步）：`Request` + 路由参数按声明顺序注入，按静态签名做类型转换。
 *
 * 注入规则（与 webman 的 `$request->param()` 风格不同，这里走形参）：
 * - 形参类型是 `Contracts\Request` → 注入请求对象，位置随意；
 * - 形参名能在路由参数里找到同名值 → 注入并按形参类型转换（int/float/bool/string）；
 * - 找不到 → 用形参默认值；没有默认值 → 抛 `MissingRouteParameterException`（App 会转 400）；
 * - 形参类型是其它类 → 抛 `UnsupportedParameterException`（动作方法的依赖注入不做：服务走构造器注入）。
 *
 * ⚠️ 用 `ReflectionMethod` 读签名，并且**只在首次调用时读**（按 `类::方法` 缓存），
 *    AOT 下反射元数据来自编译期注册的 persistent class，不要每次请求都反射。
 *
 * 控制器实例来自**生成期装配表**（`App\Generated\Wire::controllers()`，由 `tools/wire/generate.php`
 * 按 provider 图生成）：路由是固定的，类不变，实例在 worker 内只构造一次。这里只剩一次数组读，
 * 没有容器、没有工厂闭包、没有 `new $class` 的兜底分支——忘登记就是启动即错，不会拖到某个请求才 500。
 * **代价是一条契约：控制器必须无状态**——不要在控制器属性里放请求级数据
 * （当前请求放在形参 `Request` 里，本来就该这么写）。有状态需求的（缓存、计数器）放 Service，
 * 在 `app/Wire/Providers.php` 里声明后按构造器注入。
 */
final class ControllerInvoker
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $signatures = [];

    /**
     * @param array<string, object> $controllers `类名 => 实例`，由生成代码提供
     */
    public function __construct(private readonly array $controllers = [])
    {
    }

    /**
     * @param array<int, mixed> $handler `[类名, 方法名]`
     * @param array<string, string> $params 路由参数
     */
    public function invoke(array $handler, Request $request, array $params = []): Response
    {
        $class = (string) ($handler[0] ?? '');
        $method = (string) ($handler[1] ?? '');
        if ($class === '' || $method === '') {
            throw new \InvalidArgumentException('invalid controller handler');
        }

        $controller = $this->controller($class);
        $signature = $this->signature($class, $method);

        // 快路径：签名只有 (Request) —— 绝大多数动作方法都是这样，跳过参数数组拼装
        if (count($signature) === 1 && self::isRequestType((string) $signature[0]['type'])) {
            return ResponseNormalizer::normalize($controller->{$method}($request));
        }

        $args = [];
        foreach ($signature as $parameter) {
            $name = (string) $parameter['name'];
            $type = (string) $parameter['type'];

            if ($type === Request::class || is_subclass_of($type, Request::class)) {
                $args[] = $request;
                continue;
            }
            if ($type !== '' && !self::isScalarType($type)) {
                throw new UnsupportedParameterException(
                    'unsupported controller parameter type: ' . $class . '::' . $method . '($' . $name . ': ' . $type . ')'
                );
            }

            $hasValue = isset($params[$name]);
            $raw = $hasValue ? $params[$name] : '';
            if (!$hasValue) {
                if ((bool) $parameter['default']) {
                    $args[] = $parameter['default_value'];
                    continue;
                }
                if ((bool) $parameter['nullable']) {
                    $args[] = null;
                    continue;
                }
                throw new \InvalidArgumentException(
                    'missing route parameter: $' . $name . ' for ' . $class . '::' . $method
                );
            }
            $args[] = self::cast($type, $raw);
        }

        $result = $controller->{$method}(...$args);
        return ResponseNormalizer::normalize($result);
    }

    /**
     * 取控制器实例：生成期装配表里的一次数组读。
     *
     * 表是 `App\Generated\Wire::controllers()` 的产物；没登记只有两种原因——
     * 路由指向了不存在的类，或加了控制器却没重新生成装配代码。
     */
    private function controller(string $class): object
    {
        $controller = $this->controllers[$class] ?? null;
        if ($controller === null) {
            throw new \RuntimeException(
                'controller not registered in generated wire: ' . $class
                . ' (run: php tools/wire/generate.php)'
            );
        }

        return $controller;
    }

    /**
     * 读并缓存方法签名。
     *
     * @return array<int, array<string, mixed>>
     */
    private function signature(string $class, string $method): array
    {
        $key = $class . '::' . $method;
        if (isset($this->signatures[$key])) {
            return $this->signatures[$key];
        }
        $reflection = new \ReflectionMethod($class, $method);
        $list = [];
        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = '';
            if ($type instanceof \ReflectionNamedType) {
                $typeName = $type->getName();
            }
            $list[] = [
                'name' => $parameter->getName(),
                'type' => $typeName,
                'nullable' => $parameter->allowsNull(),
                'default' => $parameter->isDefaultValueAvailable(),
                'default_value' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];
        }
        $this->signatures[$key] = $list;
        return $list;
    }

    private static function isRequestType(string $type): bool
    {
        if ($type === '') {
            return false;
        }
        return $type === Request::class || is_subclass_of($type, Request::class);
    }

    private static function isScalarType(string $type): bool
    {
        return $type === 'int' || $type === 'float' || $type === 'bool' || $type === 'string'
            || $type === 'mixed' || $type === 'array';
    }

    private static function cast(string $type, string $raw): mixed
    {
        if ($type === 'int') {
            return (int) $raw;
        }
        if ($type === 'float') {
            return (float) $raw;
        }
        if ($type === 'bool') {
            return $raw === '1' || $raw === 'true' || $raw === 'on';
        }
        if ($type === 'array') {
            return [$raw];
        }
        return $raw;
    }
}
