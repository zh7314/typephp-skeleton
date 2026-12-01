<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Http\MimeTypes;

final class MimeTypesTest extends TestCase
{
    public function testGetIsCaseInsensitiveAndIgnoresLeadingDot(): void
    {
        self::assertSame('text/html', MimeTypes::get('HTML'));
        self::assertSame('text/html', MimeTypes::get('.html'));
        self::assertSame('application/json', MimeTypes::get('json'));
    }

    public function testUnknownExtensionFallsBack(): void
    {
        self::assertSame(MimeTypes::DEFAULT_MIME, MimeTypes::get('unknownext'));
        self::assertSame('custom/type', MimeTypes::get('unknownext', 'custom/type'));
    }

    public function testGuessFromFilename(): void
    {
        self::assertSame('image/png', MimeTypes::guess('logo.PNG'));
        self::assertSame('text/css', MimeTypes::guess('assets/app.css'));
        self::assertSame(MimeTypes::DEFAULT_MIME, MimeTypes::guess('Makefile'));
    }

    public function testWithCharsetOnlyForTextLike(): void
    {
        self::assertSame('text/html; charset=utf-8', MimeTypes::withCharset('text/html'));
        self::assertSame('application/json; charset=utf-8', MimeTypes::withCharset('application/json'));
        self::assertSame('image/png', MimeTypes::withCharset('image/png'));
    }

    public function testCompressibleWhitelist(): void
    {
        self::assertTrue(MimeTypes::isCompressible('text/html'));
        self::assertTrue(MimeTypes::isCompressible('application/json'));
        self::assertTrue(MimeTypes::isCompressible('image/svg+xml'));
        self::assertFalse(MimeTypes::isCompressible('image/png'));
        self::assertFalse(MimeTypes::isCompressible('application/zip'));
    }
}
