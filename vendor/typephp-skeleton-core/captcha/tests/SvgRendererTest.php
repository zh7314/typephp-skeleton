<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Captcha\Glyphs;
use TypePhpSkeleton\Captcha\SvgRenderer;

final class SvgRendererTest extends TestCase
{
    public function testRendersVectorGlyphsWithoutTextNodes(): void
    {
        $svg = (new SvgRenderer())->render('AB34');

        self::assertStringStartsWith('<svg', $svg);
        self::assertStringContainsString('viewBox="0 0 120 40"', $svg);
        self::assertStringNotContainsString('<text', $svg);
        // 4 个字符 × 每字约 12–20 个亮格，远多于 40 个 rect
        self::assertGreaterThan(40, substr_count($svg, '<rect'));
    }

    public function testNoiseAndBackgroundArePresent(): void
    {
        $svg = (new SvgRenderer())->render('AB');

        self::assertGreaterThanOrEqual(2, substr_count($svg, '<line'));
        self::assertGreaterThanOrEqual(30, substr_count($svg, '<circle'));
        self::assertStringContainsString('fill="#f8fafc"', $svg);
    }

    public function testUnknownCharactersAreSkipped(): void
    {
        $renderer = new SvgRenderer(120, 40, static fn (int $min, int $max): int => $min);

        self::assertSame($renderer->render('AB'), $renderer->render('A@B'));
    }

    public function testFixedRandomSourceProducesStableOutput(): void
    {
        $renderer = new SvgRenderer(120, 40, static fn (int $min, int $max): int => $min);

        self::assertSame($renderer->render('AB34'), $renderer->render('AB34'));
    }

    public function testDataUri(): void
    {
        $renderer = new SvgRenderer();
        $uri = $renderer->dataUri($renderer->render('AB'));

        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        self::assertStringContainsString('<svg', base64_decode(substr($uri, 26), true) ?: '');
    }

    public function testGlyphTableCoversArithmeticMarks(): void
    {
        self::assertTrue(Glyphs::supports('+'));
        self::assertTrue(Glyphs::supports('-'));
        self::assertTrue(Glyphs::supports('='));
        self::assertTrue(Glyphs::supports('?'));
        self::assertFalse(Glyphs::supports('@'));
        self::assertNull(Glyphs::rows('@'));
        self::assertCount(7, (array) Glyphs::rows('A'));
    }
}
