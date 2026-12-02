<?php

declare(strict_types=1);

namespace Config;

/**
 * 跨域配置（`cors` 包读这张表，见 `CorsPolicy::fromConfig()`）。
 *
 * 默认值取向：**开发期放开、带凭据关闭**。
 * - `ORIGINS = ['*']` 让前端本地起 dev server 就能调，无需改配置；
 * - `CREDENTIALS = false`，因为 `*` 与凭据在规范里互斥，一旦打开就必须改成精确 origin 白名单；
 * - 生产环境务必把 `ORIGINS` 收成具体域名，并可用 `TYPEPHP_SKELETON_CORS_ORIGINS` 覆盖（JSON 数组）。
 */
final class Cors
{
    /** 总开关；关掉后中间件完全透传（预检也会落到路由层） */
    public const ENABLED = true;

    /**
     * 允许的 origin：
     * - `*`：任意站点（不带凭据时回 `*`）
     * - `https://admin.example.com`：精确匹配
     * - `*.example.com`：任意子域（协议不限）
     * - `https://*.example.com`：指定协议的子域
     *
     * @var array<int, string>
     */
    public const ORIGINS = ['*'];

    /** @var array<int, string> `Access-Control-Allow-Methods` */
    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** @var array<int, string> 允许的请求头；写 `['*']` 表示回显浏览器请求的头 */
    public const HEADERS = ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-Token', 'Accept', 'Origin', 'X-Token'];

    /** @var array<int, string> 允许前端读取的响应头 */
    public const EXPOSE_HEADERS = ['X-Request-Id', 'Content-Disposition'];

    /** 是否允许携带 Cookie / Authorization 凭据（打开后 `Allow-Origin` 必须回显具体 origin） */
    public const CREDENTIALS = false;

    /** 预检结果缓存秒数 */
    public const MAX_AGE = 86400;
}
