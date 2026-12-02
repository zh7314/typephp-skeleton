<?php

declare(strict_types=1);

namespace App\Event;

use TypePhpSkeleton\Event\Event;

/**
 * 用户注册成功（C5 示例事件）。
 *
 * 事件对象对监听器**可写**（`handledBy` 用于演示链路），业务字段 readonly，
 * 避免监听器偷改 id / email 造成下游逻辑错乱。
 */
final class UserRegistered extends Event
{
    /** @var array<int, string> 已执行的监听器（演示 / 验收用） */
    public array $handledBy = [];

    public function __construct(
        public readonly int $userId,
        public readonly string $email,
    ) {
    }
}
