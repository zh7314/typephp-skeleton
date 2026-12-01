<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Route\MissingRouteParameterException;
use TypePhpSkeleton\Route\RouteCollector;
use TypePhpSkeleton\Route\RouteNotFoundException;
use TypePhpSkeleton\Route\UrlGenerator;

final class UrlGeneratorTest extends TestCase
{
    private function generator(): UrlGenerator
    {
        $collector = new RouteCollector();
        $collector->get('/user/{id:\d+}', ['UserController', 'show'], 'user.show');
        $collector->get('/user[/{id}]', ['UserController', 'index'], 'user.index');
        $collector->get('/post/{slug}[/{page}]', ['PostController', 'show'], 'post.show');
        $collector->get('/user/{id:\d+}/edit', ['UserController', 'edit'], 'user.edit');
        return UrlGenerator::fromCollector($collector);
    }

    public function testGenerateWithRequiredParameter(): void
    {
        self::assertSame('/user/7', $this->generator()->route('user.show', ['id' => 7]));
    }

    public function testGenerateOmitsOptionalSegmentWhenMissing(): void
    {
        self::assertSame('/user', $this->generator()->route('user.index'));
        self::assertSame('/user/9', $this->generator()->route('user.index', ['id' => '9']));
    }

    public function testGenerateFillsOptionalSegment(): void
    {
        self::assertSame('/post/hello', $this->generator()->route('post.show', ['slug' => 'hello']));
        self::assertSame('/post/hello/2', $this->generator()->route('post.show', ['slug' => 'hello', 'page' => 2]));
    }

    public function testMissingRequiredParameterThrows(): void
    {
        $this->expectException(MissingRouteParameterException::class);
        $this->generator()->route('user.show');
    }

    public function testUnknownRouteNameThrows(): void
    {
        $this->expectException(RouteNotFoundException::class);
        $this->generator()->route('nope');
    }

    public function testParameterIsUrlEncoded(): void
    {
        self::assertSame('/post/a%20b%2Fc', $this->generator()->route('post.show', ['slug' => 'a b/c']));
    }

    public function testHas(): void
    {
        $generator = $this->generator();
        self::assertTrue($generator->has('user.show'));
        self::assertFalse($generator->has('user.none'));
    }

    public function testGenerateIsSymmetricWithCompiledRegex(): void
    {
        $collector = new RouteCollector();
        $collector->get('/a[/{b}[/{c}]]', ['A', 'm'], 'nested');
        $generator = UrlGenerator::fromCollector($collector);

        self::assertSame('/a', $generator->route('nested'));
        self::assertSame('/a/1', $generator->route('nested', ['b' => '1']));
        self::assertSame('/a/1/2', $generator->route('nested', ['b' => '1', 'c' => '2']));

        $route = $collector->routeByName('nested');
        self::assertNotNull($route);
        self::assertSame(1, preg_match($route->regex, $generator->route('nested', ['b' => '1', 'c' => '2'])));
    }
}
