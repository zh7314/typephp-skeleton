<?php

declare(strict_types=1);

namespace Config;

/**
 * 常驻服务配置（bin 模式骨架）。
 */
final class Server
{
    public const LISTEN_HOST = '0.0.0.0';
    public const LISTEN_PORT = 8080;

    /**
     * 进程模型：
     * - `master`（默认）：Swoole\Http\Server + worker_num，master 只 accept，业务在 N 个 worker 里并行；
     * - `coroutine`：Co\run + Coroutine\Http\Server，一进程一事件循环，保留为回滚/A-B 压测形态。
     *
     * 运行时用环境变量 `TYPEPHP_SERVER_MODE` 覆盖（容器里也用它），本常量只是默认值。
     * `thread` 是 Swoole 6 线程模式实验入口，AOT 产物会崩（见 docs/Swoole多核与进程模型.md §十五），不要用。
     */
    public const MODE = 'master';

    /**
     * worker 数（仅 master 模式）：`TYPEPHP_MASTER_WORKER_NUM` 显式值优先，`auto`/缺省时
     * 取 `min(nproc, TYPEPHP_SERVER_WORKERS_MAX)`。协程模式下副本数仍由容器 entrypoint 决定
     * （`TYPEPHP_SERVER_WORKERS`，默认 auto = min(nproc, 上限)）。
     *
     * 这里**故意不放** worker_count 常量：PHP 进程启动时 worker/副本数已经定了，进程内再放一个
     * 配置只会变成「设了不生效」的死开关（2026-12-02 核对时删掉的原 `WORKER_COUNT` 就是这个问题）。
     */

    /**
     * 是否用 SO_REUSEPORT 监听。
     *
     * master 模式下只有一个监听 socket（worker 由 Swoole fork），开着也无害；
     * 协程模式的多副本必需，entrypoint 在 `TYPEPHP_SERVER_WORKERS>1` 时会自动打开。
     */
    public const REUSE_PORT = false;

    /** 静态资源目录（相对运行根；dist 便携包由启动器 cd 到包目录后即 ./public） */
    public const PUBLIC_PATH = 'public';

    /** 运行期可写目录（上传落盘、日志、session 等） */
    public const RUNTIME_PATH = 'runtime';

    /** 是否对文本类响应启用 gzip（客户端支持时） */
    public const HTTP_COMPRESSION = true;

    /**
     * 协程与连接容量（压测前调大；A3 起由 server 包的 ListenConfig 接管）
     * - MAX_COROUTINE：协程上限，单进程事件循环能同时挂起的协程数
     * - MAX_CONN：同时保持的 TCP 连接上限（keep-alive 场景 = 客户端并发数）
     * - BACKLOG：listen backlog
     * - MAX_IDLE_TIME：空闲连接保持秒数
     */
    public const MAX_COROUTINE = 200000;
    public const MAX_CONN = 8192;
    public const BACKLOG = 2048;
    public const MAX_IDLE_TIME = 60;

    /**
     * 单个请求的最大字节数（Swoole `package_max_length`，默认只有 2MB）。
     *
     * 这是**连接层**上限，不是业务层的 413：超了 Swoole 直接断连接，业务代码看不到请求。
     * 上传类接口放开到多少，这里就得跟到多少；调后端/网关的上传限制也要同步，
     * 否则三层里最短的那块板决定实际能力。
     */
    public const PACKAGE_MAX_LENGTH = 8388608;

    /**
     * 单次响应写出缓冲上限（Swoole `buffer_output_size`，默认 2MB）。
     *
     * 超过它的大响应会走临时文件/分片，多一次落盘 IO。静态文件走 sendfile 之后
     * 这个值主要影响 JSON 列表接口，8MB 已经远超合理响应体。
     */
    public const BUFFER_OUTPUT_SIZE = 8388608;

    /**
     * 单副本处理多少个请求后主动优雅重启（0 = 关闭）。
     *
     * 常驻进程的 PHP 堆只会涨不会还：长跑之后碎片化、被 `gc` 漏掉的循环引用、
     * 第三方库的静态缓存都在累积。`max_request` 是唯一能真正把内存打回初始水位的手段，
     * 思路与 php-fpm 的 `pm.max_requests`、Swoole 的 `max_request` 一致。
     *
     * 取值口径：正常流量下一天重启 1–2 次即可，默认 200000；压测时想观察重启路径可临时调小。
     * 重启走的是**优雅停机**（等在途请求排空 → 关长连接 → shutdown），
     * 由 entrypoint 识别 rc=0 后补位，不计入崩溃预算。
     */
    public const MAX_REQUEST = 200000;

    /** 优雅停机：收到 SIGTERM 后等待在途请求排空的上限（秒），超时强制退出 */
    public const GRACEFUL_TIMEOUT = 10;

    /**
     * master 模式的停机等待上限（Swoole `max_wait_time`，秒）。
     *
     * 为什么和 GRACEFUL_TIMEOUT 分开：AOT 二进制拿不到信号回调，worker 里的常驻协程
     * （定时器、Redis 中继订阅）没法在停机前主动收掉，Swoole 只能等满这个值再强制结束。
     * 也就是说这个值直接等于「docker stop / compose recreate 的耗时」。
     * 默认 3s：普通 API 足够排空；有慢请求时再调大（代价是每次停机更久）。
     */
    public const MASTER_MAX_WAIT_TIME = 3;

    /**
     * 排水标记文件（相对运行目录）。entrypoint 捕获 SIGTERM 后 touch 它，
     * 服务端 50ms 轮询到即开始 drain（AOT 下信号回调不可用，只能走这条通道）。
     */
    public const DRAIN_FLAG_FILE = 'runtime/drain.flag';

    /**
     * WebSocket 升级路径（与 HTTP 共用同一端口，SP3：同监听器按路径分流）。
     * 置空字符串可关闭 WS。
     */
    public const WEBSOCKET_PATH = '/ws';

    /**
     * WS 心跳间隔（秒）：`recv()` 以它为超时，空闲满一个间隔就发 ping 探活。
     * 与 SSE 的 HEARTBEAT_SECONDS 同语义（都走 `Server\Heartbeat`），两边调参口径一致。
     */
    public const WEBSOCKET_HEARTBEAT_SECONDS = 15.0;

    /**
     * WS 跨副本中继（对标 SSE 的 D5.1）：开启后 `sendToUid()` / `broadcastAll()`
     * 会额外发布到 Redis pub/sub，各副本订阅后转发给本地连接。
     * Redis 不可用时自动降级为「只投本副本」，不影响主流程。
     */
    public const WEBSOCKET_RELAY_ENABLED = true;

    /** WS 中继频道名（会再拼 `Config\Redis::KEY_PREFIX`；与 SSE 的 `sse:relay` 分开，互不串扰） */
    public const WEBSOCKET_RELAY_CHANNEL = 'ws:relay';
}
