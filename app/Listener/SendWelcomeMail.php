<?php

declare(strict_types=1);

namespace App\Listener;

use App\Event\UserRegistered;
use TypePhpSkeleton\Contracts\EventListenerInterface;

/**
 * 发送欢迎邮件（C5 示例监听器）。
 *
 * 域名是 `@blocked.test` 时演示「停止传播」：后面的审计监听器不再执行，
 * 对应真实场景里「邮件服务判定为黑名单，直接终止后续副作用」。
 */
final class SendWelcomeMail implements EventListenerInterface
{
    public function handle(object $event): void
    {
        if (!$event instanceof UserRegistered) {
            return;
        }
        $event->handledBy[] = 'SendWelcomeMail';
        if (str_ends_with($event->email, '@blocked.test')) {
            $event->stopPropagation();
        }
    }
}
