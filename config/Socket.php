<?php

declare(strict_types=1);

namespace Config;

/**
 * Socket 长连接网关配置（独立 gateway 进程 + 推送链路）。
 *
 * 这些键全部由组件包通过 `Config\Repository` 读取（包内不允许依赖 `Config\*`），
 * 因此每个常量都必须在 `TypePhpSkeleton\Config\Registry` 登记，否则会静默吃默认值。
 *
 * 生产务必用环境变量覆盖密钥类配置：
 *   TYPEPHP_SKELETON_SOCKET_TICKET_SECRET
 *   TYPEPHP_SKELETON_SOCKET_TICKET_ISSUE_TOKEN
 *   TYPEPHP_SKELETON_SOCKET_INTERNAL_TOKEN
 */
final class Socket
{
    /** 是否启用 socket 能力（关闭后 gateway 命令直接返回，app 侧不暴露推送接口） */
    public const ENABLED = true;

    /** 网关监听地址 */
    public const HOST = '0.0.0.0';

    /** 网关监听端口（与 app 的 HTTP 端口分开） */
    public const PORT = 9503;

    /** WebSocket 升级路径；置空字符串时按 `/` 处理 */
    public const PATH = '/socket';

    /** 网关 worker 数（每个 worker 一个独立 nodeId，各自订阅自己的推送频道） */
    public const WORKER_NUM = 1;

    /** 单帧上限（字节），超限直接断连 */
    public const MAX_FRAME = 1048576;

    /** 心跳间隔（秒），客户端超过该时间无消息会被网关断开 */
    public const HEARTBEAT_SECONDS = 15.0;

    /** 建连后等待 auth.login 的秒数，超时断开 */
    public const AUTH_TIMEOUT = 10.0;

    /** 一次性票据的签名密钥（HS256） */
    public const TICKET_SECRET = 'typephp-skeleton-dev-secret';

    /** 票据有效期（秒） */
    public const TICKET_TTL = 60;

    /**
     * 发券接口令牌（`X-Ticket-Token`）。
     *
     * 空字符串 = 不校验，方便本地 demo 直接取票；非空时 `POST /api/socket/ticket`
     * 必须带同值请求头，否则 401/403。真实项目应改造成自己的登录态校验。
     */
    public const TICKET_ISSUE_TOKEN = '';

    /** 节点 ID 前缀；留空时由 `hostname#workerId` 自动生成 */
    public const NODE_ID = '';

    /** 网关回调 app worker 的内部接口地址（逗号分隔可配多个） */
    public const INTERNAL_URLS = ['http://127.0.0.1:9501'];

    /** 内部接口共享令牌（`X-Internal-Token`） */
    public const INTERNAL_TOKEN = 'typephp-skeleton-dev-token';

    /** 内部接口单次超时（秒） */
    public const INTERNAL_TIMEOUT = 1.0;

    /** 在线状态 TTL（秒），需大于心跳间隔，避免抖动误判离线 */
    public const PRESENCE_TTL = 90;

    /** 单用户离线消息队列条数上限 */
    public const OFFLINE_QUEUE_MAX = 100;

    /** 离线消息队列 TTL（秒），默认 7 天 */
    public const OFFLINE_QUEUE_TTL = 604800;

    /** 单连接限流：每个窗口允许的业务帧数（不含 ping），0 表示关闭 */
    public const RATE_LIMIT = 60;

    /** 限流窗口（秒） */
    public const RATE_WINDOW = 10.0;
}
