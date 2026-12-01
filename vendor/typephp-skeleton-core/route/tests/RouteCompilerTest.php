<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Route\RouteCompiler;

final class RouteCompilerTest extends TestCase
{
    public function testStaticPathIsMarkedStatic(): void
    {
        $compiled = RouteCompiler::compile('/user/list');
        self::assertSame('#^/user/list$#', $compiled['regex']);
        self::assertSame([], $compiled['variables']);
        self::assertTrue($compiled['static']);
    }

    public function testRootPath(): void
    {
        $compiled = RouteCompiler::compile('/');
        self::assertSame('#^/$#', $compiled['regex']);
        self::assertTrue($compiled['static']);
    }

    public function testRequiredParameter(): void
    {
        $compiled = RouteCompiler::compile('/user/{id}');
        self::assertSame('#^/user/([^/]+)$#', $compiled['regex']);
        self::assertSame(['id'], $compiled['variables']);
        self::assertFalse($compiled['static']);
    }

    public function testParameterWithConstraint(): void
    {
        $compiled = RouteCompiler::compile('/user/{id:\d+}');
        self::assertSame('#^/user/(\d+)$#', $compiled['regex']);
        self::assertSame(['id'], $compiled['variables']);
    }

    public function testOptionalSegment(): void
    {
        $compiled = RouteCompiler::compile('/user[/{id}]');
        self::assertSame('#^/user(?:/([^/]+))?$#', $compiled['regex']);
        self::assertSame(['id'], $compiled['variables']);
    }

    public function testOptionalSegmentWithConstraint(): void
    {
        $compiled = RouteCompiler::compile('/user/{id}[/{tab:edit|view}]');
        self::assertSame('#^/user/([^/]+)(?:/(edit|view))?$#', $compiled['regex']);
        self::assertSame(['id', 'tab'], $compiled['variables']);
    }

    public function testNestedOptionalSegments(): void
    {
        $compiled = RouteCompiler::compile('/a[/{b}[/{c}]]');
        self::assertSame('#^/a(?:/([^/]+)(?:/([^/]+))?)?$#', $compiled['regex']);
        self::assertSame(['b', 'c'], $compiled['variables']);
    }

    public function testRegexMetacharactersInPathAreEscaped(): void
    {
        $compiled = RouteCompiler::compile('/file.json');
        self::assertSame('#^/file\.json$#', $compiled['regex']);
        self::assertTrue($compiled['static']);
    }

    public function testDelimiterInsideConstraintIsEscaped(): void
    {
        $compiled = RouteCompiler::compile('/tag/{name:a#b}');
        self::assertSame(1, preg_match($compiled['regex'], '/tag/a#b'));
        self::assertSame(0, preg_match($compiled['regex'], '/tag/ab'));
    }

    public function testEmptyConstraintFallsBackToDefault(): void
    {
        $compiled = RouteCompiler::compile('/user/{id:}');
        self::assertSame('#^/user/([^/]+)$#', $compiled['regex']);
    }
}
