<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Tools\Wire\WireGenerator;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 装配代码生成器的行为测试：生成出来的东西必须「显式、拓扑有序、共享依赖只构造一次」，
 * 而生成阶段必须把错误挡下来（缺依赖、成环、标量参数、重复提供）——这些错误在运行时容器里
 * 只会表现为某个请求 500 或一个难读的 ArgumentCountError。
 */
final class WireGeneratorTest extends TestCase
{
    private string $output = '';

    protected function setUp(): void
    {
        $this->output = sys_get_temp_dir() . '/typephp-wire-' . bin2hex(random_bytes(4)) . '/Wire.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->output);
        @rmdir(dirname($this->output));
    }

    private function generator(string $providers, string $routes): WireGenerator
    {
        return new WireGenerator(
            providersClass: $providers,
            routeConfigClass: $routes,
            outputFile: $this->output,
            outputNamespace: 'App\\Generated',
        );
    }

    public function testGeneratesExplicitConstructionInDependencyOrder(): void
    {
        $code = $this->generator(GoodProviders::class, GoodRoutes::class)->generate();

        self::assertStringContainsString('namespace App\Generated;', $code);
        self::assertStringContainsString('final class Wire', $code);
        self::assertStringContainsString('$leaf = new \\' . Leaf::class . '();', $code);
        self::assertStringContainsString('$middle = \\' . GoodProviders::class . '::middle($leaf);', $code);
        self::assertStringContainsString('$injectedController = \\' . GoodProviders::class . '::injected($middle);', $code);

        // 拓扑序：依赖必须先赋值，才能被引用
        $leaf = strpos($code, '$leaf = ');
        $middle = strpos($code, '$middle = ');
        $injected = strpos($code, '$injectedController = ');
        self::assertTrue($leaf < $middle && $middle < $injected, '生成顺序不是拓扑序');

        // 控制器表：无依赖的走 new，有依赖的走 provider
        self::assertStringContainsString('\\' . PlainController::class . '::class => $plainController,', $code);
        self::assertStringContainsString('\\' . InjectedController::class . '::class => $injectedController,', $code);
    }

    public function testSharedDependencyIsConstructedOnce(): void
    {
        $code = $this->generator(SharedProviders::class, SharedRoutes::class)->generate();

        self::assertSame(1, substr_count($code, 'new \\' . Leaf::class . '()'), '同一个依赖被构造了多次');
        self::assertSame(3, substr_count($code, '$leaf'), '两个消费者应引用同一个 $leaf 变量');
    }

    public function testMissingDependencyFailsAtGenerateTime(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('没有 provider 提供它');

        $this->generator(EmptyProviders::class, MissingRoutes::class)->generate();
    }

    public function testCycleFailsAtGenerateTime(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('依赖成环');

        $this->generator(CyclicProviders::class, CycleRoutes::class)->generate();
    }

    public function testScalarParameterIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('内置类型 int');

        $this->generator(ScalarProviders::class, ScalarRoutes::class)->generate();
    }

    public function testDefaultParameterIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('带默认值');

        $this->generator(DefaultValueProviders::class, ScalarRoutes::class)->generate();
    }

    public function testDuplicateProviderIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('重复提供');

        $this->generator(DuplicateProviders::class, PlainRoutes::class)->generate();
    }

    public function testWriteAndUpToDate(): void
    {
        $generator = $this->generator(GoodProviders::class, GoodRoutes::class);
        self::assertFalse($generator->isUpToDate());

        $generator->write();
        self::assertFileExists($this->output);
        self::assertTrue($generator->isUpToDate());

        // 路由表变了（多一个控制器）→ 生成代码过期
        $changed = new WireGenerator(
            providersClass: GoodProviders::class,
            routeConfigClass: PlainRoutes::class,
            outputFile: $this->output,
        );
        self::assertFalse($changed->isUpToDate());
    }
}

final class Leaf
{
}

final class Middle
{
    public function __construct(public readonly Leaf $leaf)
    {
    }
}

final class Consumer
{
    public function __construct(public readonly Leaf $leaf)
    {
    }
}

/** 构造器要求一个没有任何 provider 能提供的类 */
final class Missing
{
    public function __construct(public readonly string $host)
    {
    }
}

final class CycleA
{
    public function __construct(public readonly CycleB $b)
    {
    }
}

final class CycleB
{
    public function __construct(public readonly CycleA $a)
    {
    }
}

final class PlainController
{
    public function index(): string
    {
        return 'plain';
    }
}

final class InjectedController
{
    public function __construct(public readonly Middle $middle)
    {
    }

    public function index(): string
    {
        return 'injected';
    }
}

final class MissingController
{
    public function __construct(public readonly Missing $missing)
    {
    }

    public function index(): string
    {
        return 'missing';
    }
}

final class CycleController
{
    public function __construct(public readonly CycleA $a)
    {
    }

    public function index(): string
    {
        return 'cycle';
    }
}

final class ScalarController
{
    public function index(): string
    {
        return 'scalar';
    }
}

final class GoodProviders
{
    public static function middle(Leaf $leaf): Middle
    {
        return new Middle($leaf);
    }

    public static function injected(Middle $middle): InjectedController
    {
        return new InjectedController($middle);
    }
}

final class SharedProviders
{
    public static function first(Leaf $leaf): PlainController
    {
        return new PlainController();
    }

    public static function second(Leaf $leaf): ScalarController
    {
        return new ScalarController();
    }
}

final class EmptyProviders
{
}

final class CyclicProviders
{
    public static function a(CycleB $b): CycleA
    {
        return new CycleA($b);
    }

    public static function b(CycleA $a): CycleB
    {
        return new CycleB($a);
    }

    public static function cycleController(CycleA $a): CycleController
    {
        return new CycleController($a);
    }
}

final class ScalarProviders
{
    public static function leaf(int $port): Leaf
    {
        return new Leaf();
    }
}

final class DefaultValueProviders
{
    public static function leaf(Leaf $leaf = new Leaf()): Leaf
    {
        return $leaf;
    }
}

final class DuplicateProviders
{
    public static function leaf(): Leaf
    {
        return new Leaf();
    }

    public static function leafAgain(): Leaf
    {
        return new Leaf();
    }
}

final class GoodRoutes
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/plain', [PlainController::class, 'index']);
        $routes->get('/injected', [InjectedController::class, 'index']);
    }
}

final class SharedRoutes
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/plain', [PlainController::class, 'index']);
        $routes->get('/scalar', [ScalarController::class, 'index']);
    }
}

final class MissingRoutes
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/missing', [MissingController::class, 'index']);
    }
}

final class CycleRoutes
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/cycle', [CycleController::class, 'index']);
    }
}

final class ScalarRoutes
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/scalar', [ScalarController::class, 'index']);
    }
}

final class PlainRoutes
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/plain', [PlainController::class, 'index']);
    }
}
