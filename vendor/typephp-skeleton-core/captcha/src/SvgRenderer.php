<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha;

/**
 * SVG 验证码渲染器（C7）：纯 PHP 拼字符串，不依赖 GD / 字体文件。
 *
 * 每个字符按 `Glyphs` 的 5×7 位图画成一串 `<rect>`，整体加随机旋转与抖动；
 * 再叠几条干扰线和噪点。输出不含任何 `<text>`，机器拿不到明文。
 *
 * 随机源可注入（`$randomInt`），测试里传固定序列即可拿到稳定快照；
 * 生产不传，走 `random_int()`。
 */
final class SvgRenderer
{
    /** @var list<string> */
    private const COLORS = ['#1f2937', '#334155', '#0f172a', '#3b0764', '#7c2d12'];

    /** @var \Closure(int, int): int */
    private readonly \Closure $randomInt;

    public function __construct(
        private readonly int $width = 120,
        private readonly int $height = 40,
        ?\Closure $randomInt = null,
    ) {
        $this->randomInt = $randomInt ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * 渲染一段 ASCII 文本为 SVG 文档。
     *
     * 只支持 `Glyphs` 表里的字符；表外字符跳过（不算错，宽高按实际字形数重算）。
     */
    public function render(string $text): string
    {
        $chars = $this->supportedChars($text);
        $count = count($chars);

        $pad = 3;
        $gap = 1;
        $cells = $count > 0 ? $count * Glyphs::WIDTH + ($count - 1) * $gap : 0;
        $cell = $cells > 0
            ? min(
                intdiv(max(1, $this->width - 2 * $pad), $cells),
                intdiv(max(1, $this->height - 2 * $pad), Glyphs::HEIGHT)
            )
            : 1;
        $cell = max(1, $cell);

        $totalWidth = $cells * $cell;
        $offsetX = intdiv($this->width - $totalWidth, 2);
        $offsetY = intdiv($this->height - Glyphs::HEIGHT * $cell, 2);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $this->width . '" height="' . $this->height
            . '" viewBox="0 0 ' . $this->width . ' ' . $this->height . '" role="img" aria-label="captcha">';
        $svg .= '<rect width="' . $this->width . '" height="' . $this->height . '" fill="#f8fafc"/>';
        $svg .= $this->noise();

        foreach ($chars as $index => $char) {
            $rows = Glyphs::rows($char);
            if ($rows === null) {
                continue;
            }
            $x = $offsetX + $index * (Glyphs::WIDTH + $gap) * $cell;
            $angle = ($this->randomInt)(-12, 12);
            $color = self::COLORS[($this->randomInt)(0, count(self::COLORS) - 1)];
            $svg .= '<g transform="translate(' . $x . ' ' . $offsetY . ') rotate(' . $angle . ' '
                . intdiv(Glyphs::WIDTH * $cell, 2) . ' ' . intdiv(Glyphs::HEIGHT * $cell, 2) . ')" fill="'
                . $color . '">';

            foreach ($rows as $row => $bits) {
                for ($col = 0; $col < Glyphs::WIDTH; $col++) {
                    if (($bits[$col] ?? '0') !== '1') {
                        continue;
                    }
                    $svg .= '<rect x="' . ($col * $cell) . '" y="' . ($row * $cell) . '" width="'
                        . $cell . '" height="' . $cell . '" rx="0.3"/>';
                }
            }
            $svg .= '</g>';
        }

        return $svg . '</svg>';
    }

    /** `data:image/svg+xml;base64,...`，可直接塞进 `<img src>` */
    public function dataUri(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    /**
     * @return list<string>
     */
    private function supportedChars(string $text): array
    {
        $chars = [];
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if (Glyphs::supports($char)) {
                $chars[] = $char;
            }
        }

        return $chars;
    }

    private function noise(): string
    {
        $lines = '';
        for ($i = 0; $i < 2; $i++) {
            $lines .= '<line x1="' . ($this->randomInt)(0, $this->width) . '" y1="' . ($this->randomInt)(0, $this->height)
                . '" x2="' . ($this->randomInt)(0, $this->width) . '" y2="' . ($this->randomInt)(0, $this->height)
                . '" stroke="#94a3b8" stroke-width="0.6" opacity="0.55"/>';
        }

        $dots = '';
        for ($i = 0; $i < 30; $i++) {
            $dots .= '<circle cx="' . ($this->randomInt)(0, $this->width) . '" cy="' . ($this->randomInt)(0, $this->height)
                . '" r="0.6" fill="#cbd5e1" opacity="0.7"/>';
        }

        return $lines . $dots;
    }
}
