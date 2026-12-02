<?php

declare(strict_types=1);

namespace Config;

/**
 * 事件配置（C5）：事件类 => 监听器类列表（**顺序即执行顺序**）。
 *
 * 写成类常量而非 `return [...]`：bin 模式下全局作用域不允许可执行语句；
 * 类名用 `::class` 字面量，编译期可解析，AOT 不需要动态字符串拼类名。
 *
 * 新增事件后：在 `App\Event\` 建类、在这里登记监听器、必要时在 `app/Listener/` 补监听器。
 */
final class Event
{
    /** @var array<class-string, array<int, class-string>> */
    public const LISTENERS = [
        \App\Event\UserRegistered::class => [
            \App\Listener\AssignDefaultRole::class,
            \App\Listener\SendWelcomeMail::class,
            \App\Listener\WriteAuditLog::class,
        ],
    ];
}
