<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Kernel\Container;

/** 容器用例：单例语义、工厂依赖链、无参兜底、错误信息可读。 */
final class ContainerTest extends TestCase
{
    public function testBindIsSingletonAndFactoryRunsOnce(): void
    {
        $container = new Container();
        $calls = 0;
        $container->bind(PlainService::class, static function () use (&$calls): PlainService {
            $calls++;

            return new PlainService();
        });

        $first = $container->get(PlainService::class);
        $second = $container->get(PlainService::class);

        self::assertSame($first, $second);
        self::assertSame(1, $calls);
    }

    public function testFactoryReceivesContainerForChainedDependencies(): void
    {
        $container = new Container();
        $container->bind(Consumer::class, static fn (Container $c): Consumer => new Consumer($c->get(PlainService::class)));

        $consumer = $container->get(Consumer::class);

        self::assertInstanceOf(Consumer::class, $consumer);
        // 依赖也走容器 → 与直接 get 拿到的是同一个实例（单例链）
        self::assertSame($container->get(PlainService::class), $consumer->service);
    }

    public function testUnboundClassWithNoArgsConstructorIsConstructed(): void
    {
        $container = new Container();

        $first = $container->get(PlainService::class);
        $second = $container->get(PlainService::class);

        self::assertInstanceOf(PlainService::class, $first);
        // 兜底构造出来的也算单例，不会每次 get 都 new
        self::assertSame($first, $second);
    }

    public function testUnboundClassWithRequiredConstructorThrowsReadableError(): void
    {
        $container = new Container();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires constructor arguments');

        $container->get(NeedsArgument::class);
    }

    public function testUnknownClassThrows(): void
    {
        $container = new Container();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('container entry not bound');

        $container->get('App\\Controller\\NoSuchController');
    }

    public function testFactoryMustReturnObject(): void
    {
        $container = new Container();
        $container->bind('bad', static fn (): string => 'nope');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must return object');

        $container->get('bad');
    }

    public function testInstancePresetWinsOverFactory(): void
    {
        $container = new Container();
        $preset = new PlainService();
        $container->bind(PlainService::class, static fn (): PlainService => new PlainService());
        $container->instance(PlainService::class, $preset);

        self::assertSame($preset, $container->get(PlainService::class));
    }

    public function testForgetRebuildsAndResetKeepsFactories(): void
    {
        $container = new Container();
        $calls = 0;
        $container->bind(PlainService::class, static function () use (&$calls): PlainService {
            $calls++;

            return new PlainService();
        });

        $container->get(PlainService::class);
        $container->forget(PlainService::class);
        $container->get(PlainService::class);
        self::assertSame(2, $calls);

        $container->reset();
        $container->get(PlainService::class);
        self::assertSame(3, $calls, 'reset() 只清实例，注册的工厂要保留');
    }

    public function testHasAndIds(): void
    {
        $container = new Container();
        $container->bind(PlainService::class, static fn (): PlainService => new PlainService());

        self::assertTrue($container->has(PlainService::class));
        self::assertTrue($container->has(NeedsArgument::class), '已存在的类算可见（有兜底构造）');
        self::assertFalse($container->has('App\\Controller\\NoSuchController'));
        self::assertSame([PlainService::class], $container->ids());
    }
}

/** @internal */
final class PlainService
{
}

/** @internal */
final class Consumer
{
    public function __construct(public readonly PlainService $service)
    {
    }
}

/** @internal */
final class NeedsArgument
{
    public function __construct(public readonly string $value)
    {
    }
}
