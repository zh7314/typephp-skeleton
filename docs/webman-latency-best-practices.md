# webman + Swoole 协程驱动：接口延迟优化最佳实践

> 目标架构：**phpswoole/swoole 官方 Docker 镜像 + Swoole 协程事件循环**替代默认 Select 循环。
> 适用版本：webman 2.2+ / workerman 5.x / Swoole 5.x / PHP 8.4+
> 原则：**先测量，再优化；先删调用，再谈缓存；先热路径，再边缘路径。**

---

## 0. 换 Swoole 驱动解决什么、不解决什么

协程化改变的是"IO 等待期间的 CPU 利用方式"，对延迟的直接影响：

| 变化 | 效果 |
|---|---|
| IO 等待可重叠（协程调度） | 单进程并发能力 ↑，同吞吐下进程数可砍半以上 |
| 连接池真正生效 | 省去频繁建连/断连开销，DB/Redis 连接复用 |
| 阻塞函数自动 hook | **存量同步代码不改即受益**（PDO/phpredis/curl/file 自动协程化） |
| epoll 事件循环 | 替代 Select 的 1024 fd 限制与 O(n) 扫描，P99 毛刺 ↓ |

**协程做不到的**：让串行的 10 次 SQL 变快、让重复查询消失、让日志写库移出响应路径。所以第 5 章的代码热路径优化**依然是最大头**，驱动切换解决的是吞吐与长尾，两者互补。

```
接口延迟构成（Swoole 化之后）：
  网络传输 ──────────────── 第 8 章（nginx / 同机房）
  PHP 执行 ──────────────── 第 1 章（opcache/JIT）
  串行阻塞调用次数 ──────── 第 5 章 ★★ 每请求延迟的大头，协程救不了
  IO 等待是否重叠 ───────── 第 3、5 章 ★ 协程发挥处
```

---

## 1. 镜像层：phpswoole/swoole 官方镜像

### 1.1 镜像选择

```dockerfile
# phpswoole/swoole 官方镜像，Alpine 变体，固定小版本避免浮动 tag 拉取卡死
FROM phpswoole/swoole:5.1.5-php8.4-alpine
```

- tag 规则：`phpswoole/swoole:<swoole版本>-php<php版本>-alpine`；另有 Debian 变体（去掉 `-alpine`），遇到 musl 相关扩展兼容问题时可回退 Debian 版。
- 镜像已内置 Swoole 扩展与 composer；phpredis、gd、zip 等以 `php -m` 实测为准，Dockerfile 中显式补装最稳。

### 1.2 完整 Dockerfile（替换现有 [Dockerfile](../Dockerfile)）

```dockerfile
FROM phpswoole/swoole:5.1.5-php8.4-alpine

# 国内加速（如不需要可删除）
RUN sed -i 's/dl-cdn.alpinelinux.org/mirrors.aliyun.com/g' /etc/apk/repositories

# 编译期依赖
RUN apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS libpng-dev libjpeg-turbo-dev freetype-dev libzip-dev oniguruma-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_mysql pcntl gd mbstring zip bcmath opcache \
    && pecl install redis \
    && docker-php-ext-enable opcache pcntl redis \
    && apk del .build-deps && rm -rf /var/cache/apk/* /tmp/pear

RUN apk add --no-cache libpng libjpeg-turbo freetype libzip unzip git

# 业务依赖（镜像无 composer 时，从 composer:2 镜像 COPY）
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-cms.ini"
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /app
EXPOSE 8787
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php", "start.php", "start"]
```

要点：
- **`pcntl` 必须保留**——workerman 的 master/worker 进程管理仍依赖 pcntl fork，Swoole 只接管 IO 事件循环。
- **不再需要 `pecl install event`**——Swoole 自带 epoll 循环，libevent 系扩展彻底退场。
- `redis` 扩展（phpredis）安装后，配合 `REDIS_CLIENT=phpredis`（见 5.4）。

### 1.3 php.ini（Swoole 相关新增项）

```ini
; Swoole：关闭短别名，避免与业务函数名冲突（webman 官方建议）
swoole.use_shortname = Off

; opcache + JIT（常驻进程必开）
opcache.enable = 1
opcache.enable_cli = 1                 ; webman 以 CLI 运行，此项必须为 1
opcache.memory_consumption = 192
opcache.interned_strings_buffer = 32
opcache.max_accelerated_files = 30000
opcache.validate_timestamps = 0        ; 生产；改代码后 php start.php reload
opcache.jit = tracing
opcache.jit_buffer_size = 128M

memory_limit = 512M
```

> 注意：当前 [docker/php.ini](../docker/php.ini) 里 `opcache.enable_cli = 0`，**在常驻 CLI 架构下等于没开 opcache**，务必改为 1。

---

## 2. 驱动层：启用 Swoole 事件循环 ★ 关键一步

### 2.1 必须显式指定，自动选择不会认 Swoole

workerman 5 的事件循环自动选择逻辑（`Worker.php`）只有两档：

```php
extension_loaded('event') ? Event::class : Select::class
```

**装了 Swoole 也只会用 Select**。必须显式配置，两处任选其一：

```php
// 方式一（全局）：config/server.php
'event_loop' => \Workerman\Events\Swoole::class,

// 方式二（按进程）：config/process.php 的 webman 进程
'eventLoop' => \Workerman\Events\Swoole::class,
```

### 2.2 Windows 本地开发的降级写法

Swoole 不支持 Windows（当前本机 phpstudy 环境）。写条件判断，本地自动回退 Select：

```php
// config/server.php
'event_loop' => extension_loaded('swoole')
    ? \Workerman\Events\Swoole::class
    : '',   // 空 = 走 workerman 默认选择逻辑
```

### 2.3 存量代码自动协程化（最重要的机制）

workerman 的 Swoole 事件循环构造函数已自动执行：

```php
Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);
```

效果：**PDO、phpredis、curl、stream、file 等 PHP 阻塞函数在协程内自动变为非阻塞**，每个请求回调天然运行在独立协程里。业务代码一行不改，IO 等待期间 CPU 即可让给其他请求。

同时框架侧（`webman/database`、`webman/redis`）的连接获取已全部走 `Workerman\Coroutine\Pool` + 协程级 `Context`——驱动切到 Swoole 后，连接池自动激活。

### 2.4 验证驱动已切换

```bash
php start.php status
# 输出表中 event-loop 列应显示 swoole 而非 select
```

---

## 3. 进程与连接池层

### 3.1 进程数：大幅下调

协程化后单进程可并发处理大量 IO 等待中的请求，进程数只需对齐 CPU 核数：

```php
// config/process.php
'count' => (int)(getenv('SERVER_COUNT') ?: cpu_count()),   // 从 cpu*4 下调
'reusePort' => true,   // Linux 必开，消除 accept 惊群
```

- 起步值 `cpu_count()`，压测在 `cpu_count()` ~ `cpu_count()*2` 间定档。
- IO 型业务（远端 DB、第三方 HTTP 多）协程已消化等待，**不需要**靠堆进程数换吞吐。

### 3.2 连接池参数：现在才真正生效

[config/database.php](../config/database.php) 与 [config/redis.php](../config/redis.php) 中已有的 `pool` 段在 Select 循环下形同虚设，切 Swoole 后开始工作，需要按公式调参：

```php
'pool' => [
    'max_connections' => 16,    // 单进程上限
    'min_connections' => 2,     // 启动预热，避免冷启动尖峰
    'wait_timeout' => 3,        // 池耗尽时的排队等待，超时抛异常
    'idle_timeout' => 60,
    'heartbeat_interval' => 50,
],
```

**容量公式**：`进程数 × max_connections ≤ MySQL max_connections × 0.8`（余量留给后台任务/人工连接）。

例：8 核 8 进程 × 16 = 128 连接，MySQL `max_connections` 至少 160。
Redis 池同理。`wait_timeout` 耗尽报错比无限阻塞好——排队 3 秒已说明容量不足，宁可失败暴露问题。

### 3.3 生产关闭文件监控

```php
// monitor 进程 options
'enable_file_monitor' => false,   // 生产；配合 validate_timestamps=0，发版走 reload
```

---

## 4. 框架配置层

```php
// config/app.php
'controller_reuse' => true,   // 每请求省一次容器实例化 + 反射
'debug' => false,             // 生产
```

- `controller_reuse` 前提：控制器不持有请求级成员状态（现有 controller 均符合）。
- Session：token 鉴权的 API 链路确保不触碰 session；多节点部署换 redis handler。
- 静态资源一律 nginx 直出，PHP 只收动态请求。
- `Route::disableDefaultRoute()` 保持；中间件层数精简，controller 级注解按需挂载。

---

## 5. 代码热路径层 ★ 最大收益章节（与驱动无关，依然必做）

### 5.1 铁律

请求路径上：不写库、不发第三方 HTTP、不做重活。审查每个中间件三连问：
1. 有没有同步 DB / Redis / HTTP？
2. 是否每个请求都必须现在做？
3. 结果能否缓存/复用？

### 5.2 消除重复查询（本项目最大单点收益）

现状：同一 admin 行每请求最多被查 4 次（AdminCheck → permissionCheck → getCurrentAdminPermission → AdminLog）。

```php
// AdminCheck 中间件：加载一次，挂到 request 全链路复用
$admin = Admin::where('token', $token)->first();
$request->admin = $admin;
CommonService::permissionCheck($admin);   // 改为接收对象，内部不再查
```

### 5.3 缓存三板斧

**① 进程内静态缓存**（进程常驻，读延迟≈0；协程下依然安全，因为是只读共享数据）：

```php
class PermissionCache
{
    private static array $cache = [];
    private static array $expireAt = [];
    private const TTL = 60;

    public static function get(string $key, callable $loader): mixed
    {
        if ((self::$expireAt[$key] ?? 0) > microtime(true)) {
            return self::$cache[$key];
        }
        self::$cache[$key] = $loader();
        self::$expireAt[$key] = microtime(true) + self::TTL;
        return self::$cache[$key];
    }

    public static function flush(string $key = null): void
    {
        if ($key === null) { self::$cache = self::$expireAt = []; }
        else { unset(self::$cache[$key], self::$expireAt[$key]); }
    }
}
```

- 适合权限表、path→name 映射、站点配置等"读极多、极少变、总量小"的数据。
- **协程化新增警告**：静态变量是**进程级共享**，只放只读/只增数据；任何"当前请求状态"放进静态变量都会在并发下变成概率性串号 bug，请求级状态一律走 `$request` 对象或 `Workerman\Coroutine\Context`。

**② Redis 缓存**：跨进程共享、容忍秒级不一致的数据；pipeline 批量取。

**③ 启动快照**：超热点极低频变更数据，onWorkerStart 全量加载，写操作时 flush。

### 5.4 Redis 客户端：phpredis（Swoole 下更必要）

- phpredis 是 C 扩展，被 `SWOOLE_HOOK_REDIS` 原生钩住，**协程安全且快 2~5 倍**。
- predis 是纯 PHP stream 实现，协程 hook 下行为存疑、性能差，Swoole 架构下必须换：

```php
// config/redis.php
'client' => getenv('REDIS_CLIENT') ?: 'phpredis',
```

### 5.5 日志埋点异步化

请求日志"先 INSERT 拿 id，响应后 UPDATE"是响应路径上的双重写库。三级改法：

**一级：合并单写**（响应后一次 INSERT 写全字段，消灭 UPDATE 往返）：

```php
public function process(Request $request, callable $next): Response
{
    $response = $next($request);
    RequestLog::create([
        'method' => $request->method(),
        'ip'     => $request->getRealIp(),
        'url'    => $request->path(),
        'params' => json_encode($request->all(), JSON_UNESCAPED_UNICODE),
        'data'   => $response->rawBody(),
        'return_at' => date('Y-m-d H:i:s'),
    ]);
    return $response;
}
```

**二级（推荐）：出请求路径**。中间件里只做一次 `lpush` 到 Redis list（<0.1ms），`config/process.php` 加一个常驻 `log-consumer` 进程，Timer 批量 `lpop` 后多值 INSERT 落库。

**三级：换存储**。访问日志本质是流数据，写文件 + Filebeat/Loki 采集，DB 只存结构化业务记录。

### 5.6 协程并行 IO：把串行变并行（Swoole 后新增的能力）

单请求内多次**互不依赖**的外部调用，可用框架无关的协程工具并行化（自动适配 Swoole/Fiber 驱动）：

```php
use Workerman\Coroutine\Parallel;

// 串行 3 × 10ms = 30ms → 并行 ≈ 10ms（取最慢者）
$parallel = new Parallel();
$parallel->add(fn () => $bannerList = BannerService::getHomeBanners());
$parallel->add(fn () => $newsList   = NewsService::getLatest(10));
$parallel->add(fn () => $config     = ConfigService::getSiteConfig());
$results = $parallel->wait();
```

使用约束：
- 只并行**无依赖**的调用；后者依赖前者结果的保持串行。
- 并行度受连接池约束：并行任务数 > `max_connections` 时会排队等待，并行反而无益。
- 首选仍是**减少调用次数**（合并 SQL、缓存），并行是兜底手段。

### 5.7 外部 HTTP 与响应体

- 第三方 HTTP（短信/快递）出请求路径走队列；保留在路径上的严格超时 connect 1s / total 2s（curl 已被 hook，协程安全）。
- 大响应体压缩交给 nginx；JSON 一次编码（`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`）；列表接口显式 `->select()` 只取所需列。

---

## 6. Swoole 协程避坑清单 ★ 迁移前必读

| # | 坑 | 说明 |
|---|---|---|
| 1 | `exit()` / `die()` | 协程内抛 `Swoole\ExitException` 中断进程。检查业务代码与调试助手（如 `pp()` 用了 `die`，调试后禁止出现在请求路径） |
| 2 | 请求级状态放静态变量 | 静态 = 进程级共享，并发下串号。只用 `$request` / `Context` 传请求状态 |
| 3 | 业务代码调用 `pcntl_*` | 信号已由 `Swoole\Process::signal` 接管（workerman 内部处理），业务层禁止 `pcntl_signal/pcntl_fork` |
| 4 | 未 hook 的阻塞调用 | `exec/system/shell_exec/proc_open` 不会协程化，会卡住整个进程的循环。业务代码避免；Monitor 进程独立无碍 |
| 5 | 长耗时纯 CPU 计算 | 协程只解决 IO 等待，CPU 密集函数仍独占进程；超大计算挪队列进程 |
| 6 | 内存泄漏 | 进程常驻 + 协程，静态缓存无界增长会 OOM。只缓存有界数据集，靠 `php start.php status` 观察 RSS |
| 7 | 全局 Composer 依赖兼容性 | 个别包内部用 `exit`/`fork`/信号的要逐一验证（本项目依赖较干净：illuminate 系 + guzzle 均协程友好） |
| 8 | reload 语义 | `validate_timestamps=0` 时改码必须 `php start.php reload`；reload 会重建 worker，进程内静态缓存随之清空（正好天然失效，无需额外处理） |

---

## 7. 数据库层

1. **索引**：`EXPLAIN` 覆盖热路径查询，鉴权列（`admin.token`）必须有索引。
2. **N+1**：列表接口 `whereIn` 一次取关联；协程化后 N+1 依然慢 N 次（每次往返是真实延迟）。
3. **只取所需列**：`first(['id', 'name'])`。
4. **连接复用**：池化后禁用 `DB::disconnect()`；禁止 `PDO::ATTR_PERSISTENT`（与池语义冲突）。
5. **大表治理**：日志/流水表按月分区归档；"先 INSERT 再 UPDATE"合并为单 INSERT。
6. **慢查询**：`long_query_time = 0.05` 跑一周按频次治理。
7. **读写分离**：报表类查询走只读连接。

---

## 8. 网络与部署层

### 8.1 nginx 前置

```nginx
upstream webman_backend {
    server 127.0.0.1:8787;
    keepalive 64;              # upstream 长连接，省每请求握手
}

server {
    listen 80;

    location ~* \.(js|css|png|jpg|jpeg|gif|svg|woff2?)$ {
        root /path/to/public;
        expires 30d;
        add_header Cache-Control "public, immutable";
    }

    location / {
        proxy_pass http://webman_backend;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        gzip on;
        gzip_types application/json text/css application/javascript;
        gzip_min_length 1k;
    }
}
```

- HTTPS 终止在 nginx；webman 的 keep-alive 能力配合 upstream keepalive，每请求省 0.5~2ms。
- 内核参数：`net.core.somaxconn=65535`、`net.ipv4.tcp_max_syn_backlog=65535`、`net.ipv4.tcp_tw_reuse=1`。
- DB / Redis 与应用同机房/同宿主机。

---

## 9. 监控与验证层

**没有测量就没有优化。每项改动前后用同一压测口径对比。**

```bash
# 1. 驱动确认：event-loop 列 = swoole
php start.php status

# 2. 单接口基准（-c 对齐生产并发，warmup 后取稳定值）
wrk -t4 -c64 -d30s --latency http://127.0.0.1:8787/api/xxx
# 关注 P50/P99（不是平均值）、错误数、RSS 是否持续增长

# 3. 每请求 SQL 计数（健康标准：动态接口 ≤ 3 条）
DB::listen(function ($q) { /* 请求结束输出条数与总耗时 */ });

# 4. 慢查询：long_query_time = 0.05
# 5. 火焰图：PHP 层 excimer/Blackfire；系统层 perf record -F 99 -p <pid> -g
```

---

## 10. 落地优先级清单

| # | 措施 | 改动量 | 预期收益 | 优先级 |
|---|------|--------|----------|--------|
| 1 | 切换 Swoole 驱动（显式 event_loop 配置） | 1 行 | epoll 循环 + 自动 hook + 池生效 | P0 |
| 2 | 消除中间件重复查询（复用 admin 对象） | 小 | 每请求 -4 次 DB 往返 | P0 |
| 3 | 请求日志合并单写 / 队列异步化 | 小/中 | 响应路径 DB 写归零 | P0 |
| 4 | 鉴权与权限表进程内/Redis 缓存 | 中 | 每请求 -3~5 次查询 | P0 |
| 5 | `controller_reuse => true` + `debug => false` | 2 行 | 每请求 -0.1~0.5ms | P0 |
| 6 | opcache `enable_cli=1` + `validate_timestamps=0` + JIT | 配置 | CPU 路径 -5~15% | P0 |
| 7 | 连接池调参（按容量公式） | 配置 | 建连开销归零，防 DB 连接风暴 | P1 |
| 8 | predis → phpredis | 配置 | Redis 快 2~5 倍，协程安全 | P1 |
| 9 | `count` 下调至 cpu_count() + `reusePort` | 2 行 | 上下文切换↓、抖动↓ | P1 |
| 10 | nginx upstream keepalive + 静态接管 | 配置 | 每请求 -0.5~2ms | P1 |
| 11 | 无依赖调用协程并行化（Parallel） | 中 | 多源聚合接口 -50%+ 延迟 | P2 |
| 12 | 慢查询治理 + 索引 + 大表分区 | 中 | 视查询而定 | P2 |

**验证闭环**：基线压测 → 逐项上线 → 压测对比 → 回归 → 文档归档，避免多项同时上线无法归因。

---

## 附：本项目（marketinghub / webman-2.2.3）迁移步骤

1. **镜像**：用 1.2 节 Dockerfile 替换现有 [Dockerfile](../Dockerfile)（php:8.4-cli-alpine → phpswoole/swoole；删 event 扩展，加 redis 扩展）。
2. **驱动**：[config/server.php](../config/server.php) `event_loop` 改为 2.2 节条件写法（兼顾 Windows 本地开发）。
3. **opcache**：[docker/php.ini](../docker/php.ini) 补 `opcache.enable_cli = 1`（当前为 0，等于没开）、JIT、生产 `validate_timestamps=0`、`swoole.use_shortname = Off`。
4. **进程**：[config/process.php](../config/process.php) `count` 下调 + `reusePort => true` + 生产关文件监控。
5. **池参数**：[config/database.php](../config/database.php) / [config/redis.php](../config/redis.php) 的 `pool.max_connections` 按第 3 章公式核算（现有值 5 偏小）。
6. **Redis 客户端**：`REDIS_CLIENT=phpredis`。
7. **代码级 P0**（与驱动无关，照做）：[AdminCheck.php](../app/middleware/AdminCheck.php) 复用 admin 对象、[ApiLog.php](../app/middleware/ApiLog.php) 单写/异步化、[AdminLog.php](../app/middleware/AdminLog.php) 权限映射进缓存、`controller_reuse=true`。
8. **回归排查**：全局搜 `exit(`、`die(`、`pcntl_`、`exec(` 确认不在请求路径（[app/functions.php](../app/functions.php) 的 `pp()` 含 die，仅限调试）。
9. **验收**：`php start.php status` 确认 event-loop=swoole → wrk 基线对比 → 观察压测中 RSS 与 DB 连接数（应稳定在池上限内）。
