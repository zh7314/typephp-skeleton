<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Schema;

/**
 * 服务端版本与能力矩阵（B6）。
 *
 * 为什么要有它：`information_schema` 的**列集合**随版本变化，`SELECT` 里多写一个不存在列
 * 就直接 `1054 Unknown column`：
 *
 * | 能力 | 起始版本 | 影响的列 |
 * |---|---|---|
 * | 索引可见性 | MySQL 8.0 | `STATISTICS.IS_VISIBLE` |
 * | 函数索引表达式 | MySQL 8.0.13 | `STATISTICS.EXPRESSION`（此时 `COLUMN_NAME` 为 NULL） |
 * | 列的空间参考系 | MySQL 8.0.13 | `COLUMNS.SRS_ID` |
 * | CHECK 约束（`信息schema.CHECK_CONSTRAINTS` 有内容） | MySQL 8.0.16 | 语义而非列 |
 *
 * MySQL 9.x 在元数据视图上与 8.x 保持同一套列（9.0 去掉的是 `mysql_native_password`
 * 认证插件，属于**连接**层差异，不是元数据差异），所以 9.x 直接复用 8.x 的能力位。
 * MariaDB 自 10.x 起与 MySQL 分叉，未实现 `IS_VISIBLE / EXPRESSION`，一律按「不支持」处理。
 */
final class ServerVersion
{
    public function __construct(
        public readonly string $raw,
        public readonly int $major,
        public readonly int $minor,
        public readonly int $patch,
        public readonly bool $mariaDb,
    ) {
    }

    /**
     * 解析任意 `VERSION()` 字符串：`8.0.36`、`5.7.44-log`、`8.0.36-0ubuntu0.22.04.1`、
     * `10.11.6-MariaDB-1:10.11.6+maria~ubu2204`、`5.5.5-10.4.28-MariaDB`（MariaDB 的伪装前缀）。
     */
    public static function parse(string $raw): self
    {
        $mariaDb = stripos($raw, 'mariadb') !== false;

        $matches = [];
        $count = (int) preg_match_all('/(\d+)\.(\d+)\.(\d+)/', $raw, $matches);
        if ($count === 0) {
            return new self($raw, 0, 0, 0, $mariaDb);
        }

        // 默认取**第一个**三段版本（发行版后缀 `-0ubuntu0.22.04.1` 里也有数字，取最后一个会取错）。
        // MariaDB 会在最前面加 `5.5.5-` 伪装成老 MySQL 骗客户端，这种情况下跳过它。
        $index = 0;
        if ($mariaDb && $count > 1 && (int) $matches[1][0] === 5 && (int) $matches[2][0] === 5 && (int) $matches[3][0] === 5) {
            $index = 1;
        }

        return new self(
            $raw,
            (int) $matches[1][$index],
            (int) $matches[2][$index],
            (int) $matches[3][$index],
            $mariaDb,
        );
    }

    /** 供 UI 显示与日志用的粗粒度家族名：`5.7` / `8.0` / `8.4` / `9.0` / `MariaDB` / `unknown` */
    public function family(): string
    {
        if ($this->mariaDb) {
            return 'MariaDB';
        }
        if ($this->major === 0) {
            return 'unknown';
        }

        return $this->major . '.' . $this->minor;
    }

    public function atLeast(int $major, int $minor = 0, int $patch = 0): bool
    {
        if ($this->major !== $major) {
            return $this->major > $major;
        }
        if ($this->minor !== $minor) {
            return $this->minor > $minor;
        }

        return $this->patch >= $patch;
    }

    /** `STATISTICS.IS_VISIBLE`（MySQL 8.0+） */
    public function supportsIndexVisibility(): bool
    {
        return !$this->mariaDb && $this->atLeast(8, 0, 0);
    }

    /** `STATISTICS.EXPRESSION`（MySQL 8.0.13+，函数索引） */
    public function supportsFunctionalIndex(): bool
    {
        return !$this->mariaDb && $this->atLeast(8, 0, 13);
    }

    /** `COLUMNS.SRS_ID`（MySQL 8.0.13+，空间列） */
    public function supportsColumnSrsId(): bool
    {
        return !$this->mariaDb && $this->atLeast(8, 0, 13);
    }

    /** CHECK 约束可用（MySQL 8.0.16+；5.7 解析但忽略） */
    public function supportsCheckConstraints(): bool
    {
        return !$this->mariaDb && $this->atLeast(8, 0, 16);
    }
}
