<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Event\Dispatcher;
use TypePhpSkeleton\Event\Exception\InvalidListener;
use TypePhpSkeleton\Event\Tests\Fixtures\CounterListener;
use TypePhpSkeleton\Event\Tests\Fixtures\FirstListener;
use TypePhpSkeleton\Event\Tests\Fixtures\NotAListener;
use TypePhpSkeleton\Event\Tests\Fixtures\SecondListener;
use TypePhpSkeleton\Event\Tests\Fixtures\StopListener;
use TypePhpSkeleton\Event\Tests\Fixtures\TestEvent;

/**
 * 事件分发器（C5）：顺序、停止传播、注册幂等、实例缓存、非法监听器。
 */
final class DispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        CounterListener::$calls = 0;
    }

    public function testDispatchRunsListenersInRegistrationOrder(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->listen(TestEvent::class, FirstListener::class);
        $dispatcher->listen(TestEvent::class, SecondListener::class);

        $event = new TestEvent(7);
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame(['first', 'second'], $event->log);
        self::assertSame(7, $event->id);
    }

    public function testStopPropagationSkipsRemainingListeners(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->listen(TestEvent::class, FirstListener::class);
        $dispatcher->listen(TestEvent::class, StopListener::class);
        $dispatcher->listen(TestEvent::class, SecondListener::class);

        $event = new TestEvent();
        $dispatcher->dispatch($event);

        self::assertSame(['first', 'stop'], $event->log);
        self::assertTrue($event->isPropagationStopped());
    }

    public function testStopListenRemovesOnlyThatListener(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->listen(TestEvent::class, FirstListener::class);
        $dispatcher->listen(TestEvent::class, SecondListener::class);
        $dispatcher->stopListen(TestEvent::class, FirstListener::class);

        $event = new TestEvent();
        $dispatcher->dispatch($event);

        self::assertSame(['second'], $event->log);
        self::assertSame([SecondListener::class], $dispatcher->listenersFor(TestEvent::class));
    }

    public function testStopListenOnUnknownEventIsNoop(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->stopListen(TestEvent::class, FirstListener::class);

        self::assertFalse($dispatcher->hasListeners(TestEvent::class));
    }

    public function testDuplicateListenIsIdempotent(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->listen(TestEvent::class, FirstListener::class);
        $dispatcher->listen(TestEvent::class, FirstListener::class);

        $event = new TestEvent();
        $dispatcher->dispatch($event);

        self::assertSame(['first'], $event->log);
        self::assertCount(1, $dispatcher->listenersFor(TestEvent::class));
    }

    public function testInvalidListenerIsRejectedAtRegistration(): void
    {
        $this->expectException(InvalidListener::class);
        (new Dispatcher())->listen(TestEvent::class, NotAListener::class);
    }

    public function testUnknownEventPassesThroughUntouched(): void
    {
        $dispatcher = new Dispatcher();
        $event = new TestEvent(3);

        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame([], $event->log);
        self::assertFalse($dispatcher->hasListeners(TestEvent::class));
    }

    public function testListenerInstanceIsCachedPerClass(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->listen(TestEvent::class, CounterListener::class);

        $first = new TestEvent();
        $second = new TestEvent();
        $dispatcher->dispatch($first);
        $dispatcher->dispatch($second);

        self::assertSame(1, CounterListener::$calls, '监听器只应构造一次');
        self::assertSame(['counter#1'], $first->log);
        self::assertSame(['counter#1'], $second->log);
    }

    public function testConstructorMapWiresAllListeners(): void
    {
        $dispatcher = new Dispatcher([
            TestEvent::class => [FirstListener::class, SecondListener::class],
        ]);

        $event = new TestEvent();
        $dispatcher->dispatch($event);

        self::assertSame(['first', 'second'], $event->log);
    }

    public function testResetClearsListenersAndInstances(): void
    {
        $dispatcher = new Dispatcher([TestEvent::class => [CounterListener::class]]);
        $dispatcher->dispatch(new TestEvent());
        $dispatcher->reset();

        self::assertFalse($dispatcher->hasListeners(TestEvent::class));
        $dispatcher->listen(TestEvent::class, CounterListener::class);
        $dispatcher->dispatch(new TestEvent());

        self::assertSame(2, CounterListener::$calls, 'reset 后应重新实例化监听器');
    }

    public function testEventDefaultIsNotStopped(): void
    {
        self::assertFalse((new TestEvent())->isPropagationStopped());
    }
}
