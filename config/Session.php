<?php

declare(strict_types=1);

namespace Config;

/**
 * 会话配置（C3）。
 *
 * 与 `Config\Database` / `Config\Redis` / `Config\Cache` 同一套写法：类常量，编译期折叠。
 * 默认 `file`（开发机不用起 Redis），容器里 `TYPEPHP_SKELETON_SESSION_STORE=redis` 切多实例共享。
 *
 * `SECURE=false` 只适用于本机 HTTP 调试；上线 HTTPS 环境必须打开（JS 读不到 + 只走加密通道）。
 */
final class Session
{
    /** 存储：file / redis */
    public const STORE = 'file';

    /** cookie 名 */
    public const COOKIE_NAME = 'typephp_session';

    /** 会话有效期（秒），同时是 cookie 的 Max-Age 与 Redis 键 TTL */
    public const LIFETIME = 7200;

    public const PATH = '/';

    /** 空串 = 不写 Domain（同站 cookie） */
    public const DOMAIN = '';

    public const SECURE = false;

    public const HTTP_ONLY = true;

    /** Lax / Strict / None（None 必须同时 SECURE=true，否则浏览器拒收） */
    public const SAME_SITE = 'Lax';

    /** 文件存储目录（相对运行根） */
    public const FILE_PATH = 'runtime/sessions';

    /** Redis 键前缀（与 cache 的 `cache:` 区分开，便于按类型清理） */
    public const REDIS_PREFIX = 'session:';
}
