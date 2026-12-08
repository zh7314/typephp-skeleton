<?php

declare(strict_types=1);

namespace Config;

/**
 * 敏感词配置（demo 词表，生产请替换成自己的词库或外置服务）。
 */
final class Sensitive
{
    /** @var list<string> */
    public const WORDS = ['敏感词', 'badword'];

    /** 掩码字符，按命中词长度重复 */
    public const REPLACEMENT = '*';
}
