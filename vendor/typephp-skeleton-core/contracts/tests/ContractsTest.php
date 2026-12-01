<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\CacheInterface;
use TypePhpSkeleton\Contracts\EventDispatcherInterface;
use TypePhpSkeleton\Contracts\LoggerInterface;
use TypePhpSkeleton\Contracts\SessionHandlerInterface;

/**
 * 契约存在性与方法签名守卫：接口一旦被改动，这里先红，避免跨包悄悄破约。
 */
final class ContractsTest extends TestCase
{
    public function testSessionHandlerSignature(): void
    {
        self::assertTrue(interface_exists(SessionHandlerInterface::class));
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(SessionHandlerInterface::class))->getMethods()
        );
        sort($methods);
        self::assertSame(['destroy', 'gc', 'read', 'write'], $methods);
    }

    public function testLoggerHasPsr3Methods(): void
    {
        $required = [
            'emergency', 'alert', 'critical', 'error',
            'warning', 'notice', 'info', 'debug', 'log',
        ];
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(LoggerInterface::class))->getMethods()
        );
        sort($methods);
        sort($required);
        self::assertSame($required, $methods);
    }

    public function testCacheSignature(): void
    {
        $required = ['clear', 'delete', 'get', 'has', 'increment', 'set'];
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(CacheInterface::class))->getMethods()
        );
        sort($methods);
        sort($required);
        self::assertSame($required, $methods);
    }

    public function testEventDispatcherDispatchTakesAndReturnsObject(): void
    {
        $method = new \ReflectionMethod(EventDispatcherInterface::class, 'dispatch');
        $params = $method->getParameters();

        self::assertCount(1, $params);
        self::assertSame('object', (string) $params[0]->getType());
        self::assertSame('object', (string) $method->getReturnType());
    }
}
