<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Sensitive;

use TypePhpSkeleton\Config\Repository;

/**
 * 敏感词过滤：命中检测 + 等长掩码替换。
 *
 * 刻意保持最小：词表由配置注入，不做分词、不做拼音/变体归一化。
 * 词表按长度倒序处理，避免短词先替换后把长词切碎。
 */
final class SensitiveFilter
{
    /** @var list<string> */
    private array $words;

    /**
     * @param array<int, mixed> $words
     */
    public function __construct(array $words, private readonly string $replacement = '*')
    {
        $unique = [];
        foreach ($words as $word) {
            if (is_string($word) && $word !== '') {
                $unique[$word] = true;
            }
        }

        $list = array_keys($unique);
        usort($list, static function (string $a, string $b): int {
            return mb_strlen($b) <=> mb_strlen($a);
        });
        $this->words = $list;
    }

    public static function fromConfig(): SensitiveFilter
    {
        $words = Repository::get('sensitive.words', []);

        return new SensitiveFilter(
            is_array($words) ? $words : [],
            (string) Repository::get('sensitive.replacement', '*'),
        );
    }

    public function contains(string $text): bool
    {
        foreach ($this->words as $word) {
            if (mb_strpos($text, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * 命中词替换成等长掩码（`敏感词` → `***`），保留原文长度便于前端高亮。
     */
    public function replace(string $text): string
    {
        foreach ($this->words as $word) {
            $mask = str_repeat($this->replacement, mb_strlen($word));
            $text = str_replace($word, $mask, $text);
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    public function words(): array
    {
        return $this->words;
    }
}
