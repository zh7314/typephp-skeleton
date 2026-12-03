<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Route\DispatchResult;

/**
 * App 管道（组合根）：把 3.1 的 ①–⑩ 串起来。
 *
 * ```
 * ① 静态文件（public/ 命中直出）
 * ② 路由前中间件（CORS 预检在这里短路，早于 405/404）
 * ③ 路由匹配（未命中 → fallback / 404，方法不符 → 405）
 * ⑤ 控制器中间件 → ⑥ 路由中间件 → ⑦ 方法中间件（同层洋葱；全局中间件也在这里的最外层）
 * ⑧ ControllerInvoker（Request + 路由参数按序注入）→ ⑨ 返回值归一化
 * ⑩ 任何抛出都交给 ExceptionHandler
 * ```
 *
 * 顺序是「全局 → 控制器 → 路由 → 方法」（与 webman 手册一致，控制器在路由之前）；
 * 404 默认**不走**中间件，注册了 fallback 才走 fallback 自己的中间件。
 */
final class App
{
    /**
     * 中间件链缓存：`类::方法|路由中间件签名` → 已解析实例列表。
     *
     * 链的构成只取决于「handler + 各层中间件类名」，与请求无关；进程常驻时每请求重建
     * 那几个数组纯属浪费（还要走一遍 `isset` 拼装 + resolver 查表）。
     * 键里不含路由参数，所以缓存条目数 = 路由数，不会随流量无界增长。
     *
     * @var array<string, array<int, MiddlewareInterface>>
     */
    private array $chains = [];

    /** 链缓存上限：超过就整体清空（正常项目远到不了，防的是动态注册路由的极端场景） */
    private const CHAIN_CACHE_MAX = 512;

    /**
     * @param array<int, string> $globalMiddleware 全局中间件类名
     * @param array<string, array<int, string>> $controllerMiddleware 控制器类名 => 中间件类名
     * @param array<string, array<int, string>> $methodMiddleware `类::方法` => 中间件类名
     * @param array<int, string> $preRoutingMiddleware 路由前中间件：在路由匹配之前执行，可短路 405/404（CORS 预检用）
     */
    public function __construct(
        private readonly Router $router,
        private readonly MiddlewareResolver $resolver,
        private readonly ControllerInvoker $invoker,
        private readonly StaticFile $static,
        private readonly ExceptionHandler $exceptions,
        private readonly array $globalMiddleware = [],
        private readonly array $controllerMiddleware = [],
        private readonly array $methodMiddleware = [],
        private readonly array $preRoutingMiddleware = [],
    ) {
    }

    /** 按 `Config\*` 装配（配置类都是静态方法，AOT 下可静态解析） */
    public static function create(): self
    {
        // 经 config 包读取：拿到的是「常量 + TYPEPHP_SKELETON_* 环境变量覆盖」后的终值
        $publicPath = (string) \TypePhpSkeleton\Config\Repository::get('server.public_path', 'public');
        $debug = (bool) \TypePhpSkeleton\Config\Repository::get('app.debug', false);

        $container = self::container();

        return new self(
            router: Router::make(),
            resolver: new MiddlewareResolver(),
            invoker: new ControllerInvoker($container),
            static: new StaticFile($publicPath),
            exceptions: new ExceptionHandler($debug),
            globalMiddleware: \Config\Middleware::global(),
            controllerMiddleware: \Config\Middleware::controllers(),
            methodMiddleware: \Config\Middleware::methods(),
            preRoutingMiddleware: \Config\Middleware::preRouting(),
        );
    }

    /**
     * 进程级容器（A7）：零反射，只登记服务，不放连接。
     *
     * 现在是空表 + 无参构造兜底——控制器的构造器基本无依赖，够用。
     * 业务项目在启动时往这里 `bind()` 自己的 Service 即可（工厂闭包，形参是容器）。
     */
    private static function container(): Container
    {
        $container = new Container();
        $container->instance(Container::class, $container);

        return $container;
    }

    /** 容器（`/doctor`、测试、业务装配用） */
    public function services(): Container
    {
        return $this->invoker->container();
    }

    public function handle(Request $request): Response
    {
        try {
            $static = $this->static->handle($request);
            if ($static !== null) {
                return $static;
            }

            // 路由前阶段：预检、限流之类的「必须早于路由」的判断放这里。
            // 没有这类中间件时不建链，避免给常规请求增加分配。
            if ($this->preRoutingMiddleware !== []) {
                $instances = $this->chain('__pre', $this->preRoutingMiddleware);

                return MiddlewareChain::run($instances, $request, new RoutingCore($this));
            }

            return $this->route($request);
        } catch (\Throwable $exception) {
            return $this->exceptions->handle($exception, $request);
        }
    }

    /**
     * 路由阶段（③–⑦）：匹配 → 405/404/fallback → 控制器中间件链。
     *
     * 单独成方法是为了给「路由前中间件」当末环（见 RoutingCore）：`MiddlewareChain` 需要 callable。
     * 注意 405/404 在这里**直接返回**，不经过全局中间件——这是 A5 定下的行为；
     * 需要给 404/405 补头（如 CORS）的中间件必须放在路由前阶段。
     */
    public function route(Request $request): Response
    {
        $result = $this->router->resolve($request);

        if ($result->isMethodNotAllowed()) {
            return Response::error(
                'method not allowed: ' . $request->method . ' ' . $request->path,
                DispatchResult::STATUS_METHOD_NOT_ALLOWED,
            )->withHeader('Allow', implode(', ', $result->allowed));
        }

        if ($result->isNotFound()) {
            if ($result->route === null) {
                return Response::error('not found: ' . $request->path, DispatchResult::STATUS_NOT_FOUND);
            }
            // fallback：走它自己的中间件，最终状态仍是 404
            return $this->runRoute($result->route->handler, $result->route->middleware, $request, $result->params, 404);
        }

        $route = $result->route;
        if ($route === null) {
            return Response::error('not found: ' . $request->path, DispatchResult::STATUS_NOT_FOUND);
        }

        return $this->runRoute($route->handler, $route->middleware, $request, $result->params, 0);
    }

    /**
     * 组装中间件链并调用控制器。
     *
     * @param array<int, mixed> $handler
     * @param array<int, string> $routeMiddleware
     * @param array<string, string> $params
     */
    private function runRoute(
        array $handler,
        array $routeMiddleware,
        Request $request,
        array $params,
        int $forceStatus,
    ): Response {
        $class = (string) ($handler[0] ?? '');
        $method = (string) ($handler[1] ?? '');

        $middleware = [];
        foreach ($this->globalMiddleware as $name) {
            $middleware[] = $name;
        }
        if (isset($this->controllerMiddleware[$class])) {
            foreach ($this->controllerMiddleware[$class] as $name) {
                $middleware[] = $name;
            }
        }
        foreach ($routeMiddleware as $name) {
            $middleware[] = $name;
        }
        $methodKey = $class . '::' . $method;
        if (isset($this->methodMiddleware[$methodKey])) {
            foreach ($this->methodMiddleware[$methodKey] as $name) {
                $middleware[] = $name;
            }
        }

        $core = new ControllerCore($this->invoker, $handler, $params, $forceStatus);
        return MiddlewareChain::run($this->chain($methodKey, $middleware), $request, $core);
    }

    /**
     * 取（或建）一条中间件链的实例列表。
     *
     * @param array<int, string> $classNames
     * @return array<int, MiddlewareInterface>
     */
    private function chain(string $methodKey, array $classNames): array
    {
        $key = $classNames === [] ? $methodKey : $methodKey . '|' . implode(',', $classNames);
        $cached = $this->chains[$key] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $instances = $this->resolver->resolve($classNames);
        if (count($this->chains) >= self::CHAIN_CACHE_MAX) {
            $this->chains = [];
        }
        return $this->chains[$key] = $instances;
    }
}
