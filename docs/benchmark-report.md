# 六栈横向压测基线报告

- 采集时间：2026-12-05
- 机器：8 核 / 16 GB 内存（Docker Desktop on Windows，overlayfs）
- 数据库：单个 MySQL 8.0 实例（`testapi-mysql`，宿主 33200），`typephp_test.admin` 1000 行，`utf8mb4_general_ci`
- 三接口：`GET /api/test/{random,admin,static}`，六栈同名同语义

## 一、被测栈与部署形态

| 栈 | 运行形态 | 容器内端口 | 宿主端口 | 镜像体积 |
| --- | --- | --- | --- | --- |
| typephp | PHP 8.4 + Swoole 6.3，TypePHP 源码形态，8 worker | 9501 | 9501 | 893 MB |
| webman-event | PHP 8.4 + webman 2.2，workerman 事件循环用 `ext-event`(libevent)，8 worker | 9701 | 9701 | 213 MB |
| webman-swoole | 同一份 webman 代码，事件循环换成 `ext-swoole`(epoll)，8 worker | 9701 | 9702 | 308 MB |
| hyperf | Hyperf 3.2.5 + Swoole，`SWOOLE_BASE`，8 worker | 9501 | 9703 | 388 MB |
| laravel-rust | laravel-rust 0.1.4（axum/tokio/sqlx），release + LTO | 8000 | 9704 | 172 MB |
| laravel-go | go.laravel.com 0.1.1，静态二进制 | 8000 | 9705 | 178 MB |

编排：MySQL 一份独立 compose，五个 app 各一份独立 compose，统一挂在外部网络 `testapi-net`；typephp 通过 `docker-compose.bench.yml` override 接入同一网络，并用网络别名 `mysql80` 指向共享 MySQL（它的 `config/Database.php` 里 host 是硬编码的，零代码改动）。

### 1.1 typephp-skeleton（TypePHP + Swoole）

- **框架**：TypePHP 官方骨架，业务依赖 19 个自研组件包（`typephp-skeleton-core/*`：kernel、config、cache、session、validation、event、rate-limiter、captcha、cors、http、route、log、server、database、schema、orm、contracts、redis），全部以 `path` 仓库方式从 `vendor` 装入，不走 Packagist。
- **运行时**：PHP 8.4.27 + Swoole 6.3，基础镜像 `phpswoole/swoole:6.3-php8.4`。
- **进程模型**：`Swoole\Http\Server`，`MODE=master`——master 只负责 accept，业务全部跑在 8 个 worker 里（`TYPEPHP_SERVER_WORKERS_MAX=8`）。作者已明确删除"协程多副本"和"Swoole 6 线程模式"两条路，只留这一种，所以它是六栈里唯一没有 reload/monitor 类辅助进程的。
- **关键参数**：`MAX_COROUTINE=200000`、`MAX_CONN=8192`、`BACKLOG=2048`、`MAX_IDLE_TIME=60`、`PACKAGE_MAX_LENGTH=8MB`、`BUFFER_OUTPUT_SIZE=8MB`、`HTTP_COMPRESSION=on`（gzip）、`MAX_REQUEST=0`（不回收 worker）。
- **请求链路**：路由 → `app/Controller/TestController`，静态接口交给 Swoole 的 sendfile，`demo.html` 不经过 PHP 读写。
- **数据库**：自研 database/orm 包，PDO MySQL；`config/Database.php` 里 host 是硬编码的 `mysql80`，靠 compose 网络别名接入共享库。**它是唯一对 admin 响应再包一层 `{"code":0,"data":{...}}` 的栈**，body 比其他五栈多约 12 字节。
- **镜像 893 MB**：Swoole 基础镜像本身较大，且 AOT 工具链阶段（`tpc` 编译器、php-x/phpy 源码构建）与运行时同在一个镜像里，没有拆成独立构建阶段产物。

### 1.2 webman-event（webman + ext-event）

- **框架**：`workerman/webman-framework ^2.1`（webman 2.2 系），PHP 8.4-cli-alpine，进程管理用 workerman 5。
- **进程模型**：master + 8 个 Http worker，没有协程。`config/process.php` 里只保留 `webman` 这一个 HTTP 进程，文件监控进程被删掉——改代码重启容器，不做热加载，少一个常驻进程和一份轮询开销。
- **事件循环**：`\Workerman\Events\Event::class`，底层是 `ext-event`（libevent 的 epoll 封装），这是本栈与 webman-swoole 的核心差异。
- **监听方式**：`reusePort=true`，8 个 worker 各自持有一个 `SO_REUSEPORT` 监听 socket（`config/process.php` 决定，`config/server.php` 的同名项只是兜底默认，此前两处不一致导致实际一直是关闭的）。已在容器内核对：`/proc/net/tcp` 中 `0.0.0.0:9701` 有 **8 条 LISTEN** 记录，对应 8 个 worker 各自的 socket；关闭时只有 1 条。开与关的吞吐差异在三次测量中方向不一致，见第七节。
- **数据库**：`webman/database` 基于 `illuminate/database 13`。非协程模型下每个 worker 持有一条 PDO，配置里的 `pool.max_connections=100` 在这种模式下不生效，实际并发连接数就是 8。
- **路由**：`Route::disableDefaultRoute()` 关掉隐式 `/controller/action` 映射，只显式挂三条 `/api/test/*`，带 404 fallback。
- **镜像 213 MB**：alpine + 一个 event 扩展，是六栈里最轻的 PHP 栈。

### 1.3 webman-swoole（webman + ext-swoole）

- **与 1.2 是同一份业务代码**，只有三处不同：Dockerfile 的 `ARG EVENT_DRIVER`、`config/server.php` 的 `event_loop`、`config/process.php` 的 `eventLoop`。
- **事件循环**：`\Workerman\Events\Swoole::class`，底层换成 ext-swoole 的 epoll 封装；协程仍然是关闭的，走的是 Swoole 的纯事件循环，不是协程调度。
- **其余**：8 worker、`reusePort=true`（与 event 版一致）、同一套路由与数据库配置，镜像 308 MB（多出的 95 MB 全在 swoole 扩展）。
- **定位**：这组对照的意义是"同一框架只换事件循环"，能把差异完全归因到 event 与 swoole 两个扩展上。实测 swoole 版本三项全面落后 event 版本，见第三节。

### 1.4 hyperf-3.2.5（Hyperf + Swoole 协程）

- **框架**：Hyperf 3.2.5，基础镜像 `hyperf/hyperf:8.4-alpine-v3.22-swoole`，PHP 8.4。
- **进程模型**：`SWOOLE_BASE`（不是默认的 SWOOLE_PROCESS），8 worker，协程开启（`enable_coroutine=true`），`MAX_COROUTINE=100000`。
- **本轮修正**：`MAX_REQUEST` 从 100000 改为 **0**。原值意味着每个 worker 处理 10 万请求后优雅重启，80 万请求的压测里每个 worker 会重启约 1 次，重启瞬间会抬高 p99；这与 typephp 的 `MAX_REQUEST=0` 口径也统一了。
- **静态资源**：`enable_static_handler=true` + `document_root=public`，`demo.html` 由 Swoole 直接输出，不经过 Hyperf 的中间件与控制器。
- **数据库**：`hyperf/db-connection` 协程连接池，`min_connections=2`、`max_connections=100`、`wait_timeout=3s`，`PDO::ATTR_EMULATE_PREPARES=false`。
- **组件**：database、db-connection、http-server、redis、cache、guzzle、logger、process、filesystem 等，是 PHP 三栈里组件最全的。
- **镜像 388 MB**。

### 1.5 laravel-rust（laravel-rust / axum + tokio + sqlx）

- **框架**：`laravel-rust 0.1.4`，只启用 `database-mysql` feature，底层是 axum（HTTP）+ tokio（运行时）+ sqlx（MySQL 驱动），API 形态对齐 Laravel。
- **构建**：`opt-level=3` + `lto="thin"` + `codegen-units=1` + `strip=true`，全局分配器换成 `mimalloc`（高并发下比系统 malloc 少锁竞争）。
- **进程模型**：tokio 多线程运行时，worker 线程数默认等于核数（8），无进程 fork，单进程吃满多核。
- **路由与中间件**：`Application::configure().with_routing(|r| r.api(api_routes).health("/up"))`；全局中间件只留 `TrustHosts(["*"])`，CORS、TrimStrings、ConvertEmptyStringsToNull、SpoofMethods 全部去掉——这是本轮 R3 优化里唯一能量化出收益的改动。
- **数据库**：sqlx 连接池，`DB_MAX_CONNECTIONS=100`；`MAX(id)` 用 `AtomicI64` + 60s TTL 进程内缓存，避免每请求一次聚合查询。
- **容器**：`rust:1.100-slim` 构建 → `debian:trixie-slim` 运行，172 MB，监听 8000。是六栈里镜像最小的。

### 1.6 laravel-go（go.laravel.com / 静态二进制）

- **框架**：`go.laravel.com 0.1.1`，Go 1.27，路由用 `routing.Router`，响应用 `web.JSON` / `web.File`，API 形态同样对齐 Laravel。
- **进程模型**：单进程 + Go runtime 的 GMP 调度，goroutine 天然并发，无 worker 概念，`runtime.GOMAXPROCS` 默认等于核数。
- **中间件**：`m.Global = web.Stack{}` 直接清空全局中间件栈（Host 校验、CORS、TrimStrings、SpoofMethods 都不要），与 rust 侧保持同一口径。
- **数据库**：`database/sql` + `go-sql-driver/mysql`，走 `DATABASE_URL`；`MAX(id)` 用 `atomic.Int64` + 60s TTL，与 rust 侧实现一一对应。
- **容器**：`golang:1.27` 构建 → `debian:trixie-slim` 运行，178 MB，监听 8000；构建期配了阿里云 GOPROXY、`GOSUMDB=off`、`go mod download` 四次重试和 module/build cache mount。
- **与 rust 的对照价值**：同为"Laravel 风格的编译型重写"，一个 tokio 多线程、一个 goroutine 调度；实测 random 差 7%、static 差 36%（go 更强），admin 差 18%（rust 更强）。

### 1.7 六栈对齐口径

三条接口在六栈上是同一套语义：

| 接口 | 行为 | 测什么 |
| --- | --- | --- |
| `/api/test/random` | 生成 0–999999 随机数，返回 JSON | 框架自身 JSON 序列化 + 路由开销，不碰 DB/磁盘 |
| `/api/test/admin` | `MAX(id)` 进程内 60s 缓存 → 随机 id → `WHERE id >= ? ORDER BY id LIMIT 1` → 回尾兜底 | 连接池、SQL 往返、utf8mb4 解码 |
| `/api/test/static` | 读 `public/test/demo.html` 原样返回 | 静态文件路径（sendfile / 直出 / 框架读文件） |

DB 侧统一：单实例 MySQL 8.0，库 `typephp_test`，`admin` 表 1000 行、`AUTO_INCREMENT=1001`、`utf8mb4_general_ci`，六栈同一份数据、同一个账号。

### 1.8 构建方式

六栈都是"多阶段构建 + 运行镜像只留二进制/源码"的路子，PHP 栈额外把 `vendor/` 直接打进镜像，构建期不联网装依赖（只有 `apt`/`apk` 装扩展时需要网络）。镜像体积为 Docker Desktop 口径，Kiri 内因层共享显示更小，不可直接对比大小。

| 栈 | 基础镜像 | 阶段 | 关键编译/安装动作 | 运行形态 |
| --- | --- | --- | --- | --- |
| typephp | `phpswoole/swoole:6.3-php8.4`（digest 固定）→ `debian:trixie-slim` | toolchain / builder / runtime / runtime-aot | 固定 digest 的 Swoole 8.4 镜像打底，另起 toolchain 自编 PHP 8.4.27 + phpx/phpy + `tpc`（TypePHP 编译器）；默认走 `target: runtime` 的**源码形态**（`php docker/serve.php`），AOT 二进制链作为可选 profile | Swoole master/worker 常驻 |
| webman-event | `php:8.4-cli-alpine3.20` | 单阶段 | `apk` 装 `libevent-dev` 后 `docker-php-ext-install -j$(nproc) pdo_mysql sockets opcache pcntl`；`pecl install --configureoptions 'enable-event-sockets="no"' event`（sockets 支持关掉，避开 `event.so` 与 sockets 的 ini 加载顺序冲突） | `php start.php start` |
| webman-swoole | 同上，`ARG EVENT_DRIVER=swoole` | 单阶段 | 同一份 Dockerfile，只把 `pecl install` 分支换成 `swoole`（`enable-brotli="no"`，镜像默认开 brotli 会缺 `libbrotlienc`） | 同上 |
| hyperf | `hyperf/hyperf:8.4-alpine-v3.22-swoole` | 单阶段 | 基础镜像自带 PHP 8.4 + Swoole + Composer，只追加 ini 覆盖与目录权限；`SCAN_CACHEABLE=false` | `php bin/hyperf.php start` |
| laravel-rust | `rust:1.100-slim` → `debian:trixie-slim` | 两阶段 | `cargo build --release --locked`，release profile 见下；crates 走 rsproxy sparse 镜像；`--mount=type=cache,target=/build/target` 复用编译缓存 | 单文件静态二进制 |
| laravel-go | `golang:1.27` → `debian:trixie-slim` | 两阶段 | `CGO_ENABLED=0 go build -trimpath -ldflags="-s -w"`，`GOPROXY` 走阿里云 + `GOSUMDB=off` + 4 次重试；`/go/pkg/mod` 与 `go-build` 双 cache mount | 单文件静态二进制 |

编译期的四个关键决策：

1. **webman 两栈共用一份 Dockerfile，`EVENT_DRIVER` 是唯一变量**——保证"libevent vs swoole 事件循环"这一项可归因。代价是 event 栈要额外保留 `libevent`、`libstdc++`（+95 MB）。
2. **laravel-rust 的 release profile 是刻意的**：`opt-level = 3`、`lto = "thin"`、`codegen-units = 1`、`strip = true`。LTO + 单 codegen unit 让框架与业务代码跨 crate 内联，这是 release 与 debug 差出数倍的原因；`strip` 只影响体积不影响运行。
3. **laravel-go 用 `CGO_ENABLED=0`**，产物不依赖 glibc，运行镜像只需 `ca-certificates` 和 `tzdata`；`-s -w` 去掉符号表，体积从 ~20 MB 降到 12 MB 量级。
4. **typephp 默认不跑 AOT**。AOT 链（`tpc -O2` + phpslim）能编出原生二进制，但压测对比锁定的是"源码 + Swoole"这一默认形态，AOT 只作为可选项保留在 compose 的 `aot` profile 里。

### 1.9 运行时优化参数

| 参数 | typephp | webman-event | webman-swoole | hyperf | laravel-rust | laravel-go |
| --- | --- | --- | --- | --- | --- | --- |
| 进程模型 | Swoole master/worker | Workerman 多进程 | Workerman 多进程 | Swoole `SWOOLE_BASE` + 协程 | tokio 多线程 | Go runtime（GMP） |
| worker 数 | 8（`auto` = min(nproc, `WORKERS_MAX=8`)） | 8 | 8 | 8（`OPTION_WORKER_NUM`） | 按核 | 按核 |
| 事件循环 | Swoole epoll | **ext-event / libevent** | **ext-swoole / epoll** | epoll | epoll | netpoll |
| SO_REUSEPORT | `false`（master 单 socket 后 fork） | `true`（`server.php` + `process.php` 双处） | `true` | 不适用 | 不适用 | 不适用 |
| 按请求数回收 | `MAX_REQUEST = 0`（关） | 未配置，Workerman 默认 0 | 同 | 整行删除，取 Swoole 默认 0 | 不适用 | 不适用 |
| OPcache | `enable=1`、`enable_cli=1`、`validate_timestamps=0` | 同上 + `memory_consumption=128`、`interned_strings_buffer=16`、`max_accelerated_files=20000` | 同左 | `enable=1`、`enable_cli=1`、`validate_timestamps=0` | 不适用 | 不适用 |
| JIT | 未启用 | 已移除，运行时 `opcache.jit=disable` | 同左 | 同左 | 不适用 | 不适用 |
| 协程/连接上限 | `MAX_COROUTINE=200000`、`MAX_CONN=8192`、`package_max_length=8M`、`buffer_output_size=8M` | 默认 | 默认 | `MAX_COROUTINE=100000`、`socket_buffer_size=2M`、`buffer_output_size=2M`、`open_tcp_nodelay`、`open_http2` | 默认 | 默认 |
| DB 连接 | worker 内复用 PDO（8 条） | 每 worker 一条 PDO（8 条） | 同左 | 池 `min 2 / max 100`、`EMULATE_PREPARES=false`、`heartbeat=-1` | `DB_MAX_CONNECTIONS=100` | `database/sql` 默认，实测 11 条活跃 |
| 中间件 | 精简（仅路由链路） | 精简 | 精简 | 精简 | 只留 `TrustHosts(["*"])` | `m.Global = web.Stack{}`（清空） |
| 静态文件 | 框架读文件 | 框架读文件 | 框架读文件 | **Swoole `enable_static_handler` + `document_root` 直出** | 框架读文件 | 框架读文件 |
| 内存/日志 | `memory_limit=512M`、错误进 stderr、`assertions=-1` | 同左 | 同左 | 同左 | `LOG_LEVEL=warn`、`APP_DEBUG=false` | 同左 |

这些开关的取舍依据：

- **OPcache 常驻是 PHP 栈的必要项，不是可选项**。六个 PHP 栈全部 `validate_timestamps=0`——镜像内代码不会变，省掉每次请求的 `stat`；`memory_limit=512M` + `assertions=-1` 是为了让压测量的是框架开销而不是 GC 或断言。
- **JIT 是实测负优化，全部关闭**。第二轮把 webman-event 与三个 Swoole 栈打开 JIT 后全线下滑（hyperf random −22%、webman-event −17%），已回退并从 ini 里删掉。
- **`MAX_REQUEST` 一律为 0**。80 万请求下若按 10 万回收，每个 worker 会重启约 1 次，重启瞬间的 p99 尖峰比内存增长更值得避免；需要打回内存水位时用环境变量覆盖。
- **`reusePort` 保留但不算优化项**。webman 两栈在 `server.php` 和 `process.php` 都设了 `true`，容器内 `/proc/net/tcp` 可见 8 条 LISTEN；但三次测量的方向互相矛盾（同配置两次 `true` 之间差 13%/44%），差异被批次噪声覆盖。
- **编译型两栈没有"运行时调参"这回事**，可调的是编译期：rust 的 LTO/单 codegen unit 与 `mimalloc`（绕开 glibc malloc 在高并发小分配下的 arena 锁争用），go 的 `-trimpath -ldflags="-s -w"` 与 `GOMAXPROCS`（默认等于核数，未覆盖）。
- **hyperf 的静态文件走 Swoole 直出**（`OPTION_DOCUMENT_ROOT` + `OPTION_ENABLE_STATIC_HANDLER`），这是它 static 接口与其余 PHP 栈不同的一条路径——测出来的 static 数据包含这层差异，比较时要注意。

## 二、压测方法

- 客户端：`grafana/k6`（容器内跑，走 `testapi-net` 容器名直连，避开宿主端口转发）
- 参数：**200 VU / 30s**，keep-alive 默认复用连接，`--summary-trend-stats` 取 avg/p95/p99
- 纪律：串行执行，压测某栈时其余栈 `down`，保证同一份 DB、同一台机器、同一份资源
- 预热：15s 循环请求 `/api/test/admin`
- 失败率：六栈 18 组数据全部 `0.00%`

复现命令：

```powershell
pwsh -File .doubao\scripts\bench-k6.ps1 -Vus 200 -Duration 30s -WarmupSeconds 15
pwsh -File .doubao\scripts\bench-k6.ps1 -Stacks typephp -Vus 200 -Duration 30s
```

原始数据：`.doubao\logs\bench-k6-20261205-151839.csv`（五栈）、`bench-k6-20261205-153126.csv`（typephp）、`bench-k6-20261205-153548.csv`（swoole 复测），逐次 k6 全文在 `.doubao\logs\k6-*.txt`。

## 三、结果（rps / p95 / p99，单位 ms）

### random（纯计算，框架自身开销）

| 排名 | 栈 | rps | p95 | p99 |
| --- | --- | --- | --- | --- |
| 1 | webman-event | 76,394 | 6.68 | 12.05 |
| 2 | laravel-rust | 61,707 | 7.08 | 12.63 |
| 3 | typephp | 59,219 | 8.86 | 16.05 |
| 4 | laravel-go | 44,542 | 14.55 | 22.95 |
| 5 | hyperf | 37,638 | 14.10 | 28.50 |
| 6 | webman-swoole | 19,991 | 25.03 | 41.22 |

### admin（连接池 + 主键 id 点查，1000 行表）

| 排名 | 栈 | rps | p95 | p99 |
| --- | --- | --- | --- | --- |
| 1 | webman-event | 13,396 | 28.71 | 38.60 |
| 2 | typephp | 11,203 | 53.04 | 91.82 |
| 3 | laravel-rust | 10,435 | 34.97 | 58.81 |
| 4 | hyperf | 9,185 | 54.67 | 92.76 |
| 5 | laravel-go | 8,683 | 65.55 | 100.81 |
| 6 | webman-swoole | 6,362 | 71.17 | 110.09 |

### static（读 `public/test/demo.html` 原样返回）

| 排名 | 栈 | rps | p95 | p99 |
| --- | --- | --- | --- | --- |
| 1 | webman-event | 66,912 | 7.70 | 14.29 |
| 2 | typephp | 45,914 | 11.43 | 21.39 |
| 3 | laravel-go | 38,923 | 18.52 | 29.14 |
| 4 | laravel-rust | 32,954 | 13.12 | 20.48 |
| 5 | hyperf | 21,076 | 22.60 | 44.17 |
| 6 | webman-swoole | 20,631 | 23.82 | 44.05 |

## 四、结论

**1. 纯计算链路差距最大，Swoole 与 libevent 的适配层是分水岭。**
`random` 上 webman-event 76.4k 与 webman-swoole 20.0k 相差 3.8 倍，而两者是同一份业务代码、同一镜像基线、同一 worker 数（8），唯一差异是 `config/server.php` + `config/process.php` 的 `event_loop`。typephp（59.2k）和 hyperf（37.6k）同样跑在 Swoole 上却明显更快，说明瓶颈不在 Swoole 本身，而在 **workerman 的 Swoole 事件循环适配层**（每个连接的 fd 事件走 `Swoole\Event`，注册/回调整条路径比 libevent 重）。

**2. admin 是 DB 链路，六栈被拉到 2 倍以内。**
前端框架再快也压不过一条 MySQL 点查。六栈共用同一 SQL（`MAX(id)` 进程内 60s 缓存 + `id >= ?` 主键点查 + 回尾兜底）、同一连接池上限（100），rps 落在 6.4k–13.4k。webman-event 仍然第一（13.4k），webman-swoole 仍然垫底（6.4k）。

**3. static 受文件读取与响应写回影响，Go/Rust 的静态二进制优势体现出来。**
laravel-go（38.9k）反超 laravel-rust（33.0k），两者都高于 hyperf（21.1k）；PHP 侧只有 webman-event（66.9k）和 typephp（45.9k）守住了位置。

**4. Rust/Go 没跑出预期优势，需要区分「框架成本」和「客户端天花板」。**
laravel-rust 的 `random` 61.7k 只比 typephp 高 4%，远低于同语言的常见水平。两类原因叠加：一是 laravel-rust 的默认中间件栈（TrustHosts/CORS/TrimStrings 等）每请求都在跑；二是 **k6 单容器在大流量下可能先饱和**——webman-event 75k+ 时客户端 CPU 已接近打满，Rust/Go 的真实上限被客户端掩盖。要得出可信的 Rust/Go 上限，需要多客户端实例或宿主直连压测。

## 五、优化与三轮复测

第一轮基线之后做了一轮优化（JIT / reusePort / 中间件精简 / max_request 锁定），再用完全相同的参数（200 VU、30s、预热 15s）复测两轮：第二轮带 JIT，第三轮回退 JIT。本节数据全部用 k6；第七节改用宿主三工具后，对 `reusePort` 与 hyperf 的 `MAX_REQUEST` 做了补测与修正。

### 优化项与取舍

| 改动 | 作用栈 | 结果 |
| --- | --- | --- |
| `opcache.jit`（webman-event 用 tracing，Swoole 三栈用 1205） | webman-event / webman-swoole / hyperf | **负优化，已回退** |
| `reusePort => true`（8 worker 各自监听，消惊群） | webman-event / webman-swoole | 保留 true；多轮复测显示开/关差异被批次噪声覆盖，测不出稳定收益（见第七节） |
| 全局中间件精简（只留 Host 放行，去掉 CORS/TrimStrings/ConvertEmptyStringsToNull/SpoofMethods） | laravel-rust / laravel-go | 保留 |
| `TYPEPHP_SKELETON_SERVER_MAX_REQUEST=0`（不按请求数回收 worker） | typephp | 本来就是 off，现在显式锁死 |
| hyperf `MAX_REQUEST` 100000 → 0 | hyperf | 第七节补做，保留（快照无收益，长稳压测才有意义） |

### 三轮对比（rps）

| 栈 | 端点 | R1 基线 | R2（含 JIT） | R3（回退 JIT） |
| --- | --- | --- | --- | --- |
| typephp | random | 59,219 | — | 59,825 |
| typephp | admin | 11,203 | — | 12,055 |
| typephp | static | 45,914 | — | 48,646 |
| webman-event | random | 76,394 | 63,159 | 59,913 |
| webman-event | admin | 13,396 | 11,387 | 11,112 |
| webman-event | static | 66,912 | 56,812 | 53,398 |
| webman-swoole | random | 19,991 | 16,511 | 17,338 |
| webman-swoole | admin | 6,362 | 5,726 | 5,743 |
| webman-swoole | static | 20,631 | 19,805 | 18,534 |
| hyperf | random | 37,638 | 29,257 | 31,036 |
| hyperf | admin | 9,185 | 7,319 | 7,477 |
| hyperf | static | 21,076 | 17,438 | 17,813 |
| laravel-rust | random | 61,707 | 56,157 | 62,540 |
| laravel-rust | admin | 10,435 | 9,139 | 10,322 |
| laravel-rust | static | 32,954 | 30,776 | 33,907 |
| laravel-go | random | 44,542 | 41,366 | 46,946 |
| laravel-go | admin | 8,683 | 7,074 | 8,519 |
| laravel-go | static | 38,923 | 35,141 | 42,448 |

### 结论

**1. JIT 是负优化，三个 PHP 栈全线下滑。**
R2 打开 JIT 后 hyperf random 掉 22%、webman-event 掉 17%、webman-swoole 掉 17%；R3 关掉 JIT 后 Swoole 两栈立刻回升（hyperf +6%、webman-swoole +5%）。Swoole 的协程切换会让 JIT 代码频繁失效，workerman 常驻进程也没有得到收益，这条优化已从镜像里移除。

**2. 能确认的收益只有 Rust/Go 的中间件精简。**
laravel-rust R3 相对 R1：random +1.4%、static +2.9%；laravel-go：random +5.4%、static +9.1%，方向一致、幅度也在代码改动能解释的范围内。PHP 侧的 `reusePort` 第七节补测了三轮，开与关的差异被批次噪声覆盖，测不出稳定效果。

**3. 整机漂移约 ±15%，盖住了 10% 以下的改动。**
R1 的 webman-event 76.4k 与 hyperf 37.6k 更像是"机器最空时"的高点，R2/R3 的 60k / 30k 更接近稳态；typephp 三轮稳定在 59k 左右也印证了这一点。横向排序在三轮中基本保持不变，绝对值要按 ±15% 读。

**4. 想验证更小的改动，方法要换。**
单轮单次不足以判断 <10% 的差异，应采用 ABBA 交替（A/B/A/B 各 3 轮取中位数），并把 k6 客户端放到独立机器或限制 CPU 配额——60k 以上的栈已经开始被客户端上限截断。

## 六、已知偏差与下一步

- **k6 单客户端瓶颈**：75k rps 以上数据只能看相对关系，绝对值不可信。已在第七节改用宿主侧三工具复测；宿主端口映射本身也构成上限，见该节。
- **中间件不对等**：laravel-rust / laravel-go 保留了框架默认全局中间件（Host 校验、CORS、TrimStrings），PHP 侧是最小路由。为公平可再加一组"关掉默认中间件"的对照（R3 已精简，见第五节）。
- **typephp 响应多一层包装**：它的 admin 返回 `{"code":0,"data":{"admin":{...}}}`，其余五栈是 `{"admin":{...}}`，body 略大，影响可忽略但需记录。
- **Swoole 适配层待深挖**：`swoole.enable_coroutine=false`、`swoole 6.3.0`；下一步可对比 `Workerman\Events\Swoole` 与 `Swoole\Runtime::enableCoroutine` 组合，确认 3.8 倍差距的具体来源。
- **未纳管的干扰项**：Host 侧 Docker Desktop 自身开销、MySQL buffer pool 2G 固定、opcache 已常驻（`validate_timestamps=0`）。

## 七、宿主侧三工具复测（ab / oha / go-stress-testing）

按用户要求停用 wrk/k6，改用宿主机上的三个工具，串行压测：一次只起一个栈，其余六个容器全部 `stop`。脚本 `\.doubao\scripts\bench-host.ps1`，原始数据 `\.doubao\logs\bench-host-round1-20261205-162656.csv`，共 18 组 × 3 工具 = 54 个数据点，**全部 0 失败**。

### 工具与参数

| 工具 | 路径 | 参数 | 说明 |
| --- | --- | --- | --- |
| ab (ApacheBench 2.3) | `D:\phpstudy_pro\...\Apache2.4.43\bin\ab.exe` | `-k -c 50 -n 300000` | 单线程，实测 c>100 吞吐反降；`-t` 模式会按默认 50000 请求提前退出，故用固定请求数 |
| oha | `\.\oha-windows-amd64.exe` | `-z 30s -c 200 --worker-threads 8 --no-tui --output-format json` | tokio 多线程，`--worker-threads` 默认取物理核数，这里锁 8 |
| go-stress-testing | `\.\go-stress-testing-win.exe` | `-c 200 -n 4000 -cpuNumber 4 -k` | 4 核；`-n` 是单协程请求数，总请求 80 万，约 30s |

**oha "闪退"是双击运行的正常行为**——它在控制台打印 usage 后立即退出。命令行调用 `& .\oha-windows-amd64.exe --help` 正常输出，依赖完整，无需额外装运行库。

并发拐点实测（webman-event random）：ab 在 c=50 时 21.4k、c=200 时 18.5k、c=400 时 16.7k，说明它是客户端瓶颈；oha 在 c=100/200 都是 27k、c=400 降到 25.4k；gst 在 c=400 虽报 31.8k 但 p99 飙到 324ms（客户端过载）。故三者分别取 50 / 200 / 200。

### random（rps，p95/p99 单位 ms）

| 栈 | ab | oha | gst | gst p95 / p99 |
| --- | --- | --- | --- | --- |
| typephp | 14,775 | 23,569 | 26,347 | 13.4 / 20.1 |
| webman-event | 17,291 | 28,930 | 24,705 | 11.6 / 17.3 |
| webman-swoole | 12,426 | 18,434 | 17,861 | 21.4 / 31.3 |
| hyperf | 15,759 | 24,164 | 16,996 | 40.5 / 54.5 |
| laravel-rust | 14,984 | 25,279 | 26,959 | 12.4 / 16.5 |
| laravel-go | 14,302 | 23,763 | 25,128 | 14.7 / 19.8 |

### admin（rps，p95/p99 单位 ms）

| 栈 | ab | oha | gst | gst p95 / p99 |
| --- | --- | --- | --- | --- |
| typephp | 9,636 | 9,718 | 10,433 | 46.3 / 90.6 |
| webman-event | 12,164 | 12,364 | 12,183 | 29.1 / 40.5 |
| webman-swoole | 6,140 | 6,297 | 6,725 | 64.8 / 85.8 |
| hyperf | 8,078 | 7,591 | 8,457 | 48.0 / 62.1 |
| laravel-rust | 8,404 | 8,103 | 8,146 | 44.1 / 74.1 |
| laravel-go | 6,752 | 6,725 | 6,683 | 84.2 / 128.3 |

### static（rps，p95/p99 单位 ms）

| 栈 | ab | oha | gst | gst p95 / p99 |
| --- | --- | --- | --- | --- |
| typephp | 13,597 | 19,802 | 22,258 | 16.9 / 24.7 |
| webman-event | 16,501 | 27,633 | 23,881 | 12.2 / 17.8 |
| webman-swoole | 12,777 | 16,506 | 19,382 | 20.0 / 27.2 |
| hyperf | 13,281 | 15,402 | 15,024 | 31.3 / 44.6 |
| laravel-rust | 13,605 | 17,549 | 17,096 | 21.0 / 26.4 |
| laravel-go | 13,561 | 22,463 | 23,286 | 16.6 / 22.1 |

### 读数说明

**1. 三个工具互相印证。**
oha 与 gst 的 rps 差距基本在 10% 以内（同为多核、200 并发），ab 在 random/static 上低 20–40%——单线程 50 并发撑不到 2 万以上；但在 admin 这种 5k–12k 的接口上，ab 与另两个工具几乎重合，可以放心用。

**2. 绝对值和 k6 那三轮不可比。**
k6 走容器网络（`testapi-net` 内直连），本轮走宿主 `127.0.0.1:970x` 的端口映射，Windows Docker Desktop 的 NAT 转发在这里成了新的天花板：k6 里 laravel-rust random 62.5k，本轮三个工具都只有 25k–27k。跨轮只比排序，不要把 62k 和 27k 当成"性能下降"。

**3. 批次噪声已经大于多数改动的影响，排序开始不稳定。**
同一份代码、同一套参数，webman-event 的 random 在三轮里跑出 21.8k / 24.7k / 29.2k，webman-swoole 跑出 12.4k / 15.6k / 17.9k——同配置的批间差异达到 13–44%，比 `reusePort` 开关本身的影响还大。因此下表的数值只用于看**量级**，排序只能作参考，不能当作 5% 级别的判据。

**4. 量级上仍然成立的判断。**
- random：编译型两栈（rust ≈ 27k、go ≈ 25k）与 typephp（26k）同处第一梯队，webman-event 紧随（24.7k），hyperf（17k）与 webman-swoole（17.9k）明显低一档。
- admin：webman-event（12.2k）和 typephp（10.4k）领先，hyperf（8.5k）与 rust（8.1k）居中，go（6.7k）与 swoole（6.7k）垫底。
- static：event（23.9k）、go（23.3k）、typephp（22.3k）接近，swoole（19.4k）、rust（17.1k）、hyperf（15.0k）在后。
- p99 最能说明稳定性：rust random 16.5ms、event random 17.3ms 最稳；laravel-go admin 128ms、hyperf admin 62ms 抖动最大。

### 本轮三项配置调整的结论

**1. hyperf 删掉 `OPTION_MAX_REQUEST`：保留删除。**
原值是 100000，80 万请求下每个 worker 会重启约 1 次。现在整行删除，交给 Swoole 默认值 0（不限制），效果与显式写 0 等价，但不会留一个"写了也不生效"的死开关。复测 random 18,499 → 16,996、admin 7,236 → 8,457、static 13,915 → 15,024，方向不一致、幅度都在噪声里——符合预期，因为 Swoole 默认本来就是 0。价值不在快照数值，而在于去掉了一个长跑时会周期性抬高 p99 的机制。

**2. webman 两栈 `reusePort` 改为 `true`：按你的要求保留，但它不是可测量的优化。**
先确认它真的生效了：容器内 `/proc/net/tcp` 里 `0.0.0.0:9701` 有 8 条 LISTEN，对应 8 个 worker 各自的 socket（关闭时是 1 条）。机制上它把"master 建一个 socket、8 个 worker 抢 accept"换成了"每个 worker 自己 bind、内核按四元组哈希分发"。
但三次测量的吞吐互相矛盾：

| 栈 | 指标 | false (r3) | true (r2) | true (r4) |
| --- | --- | --- | --- | --- |
| webman-event | random (gst) | 29,188 | 21,826 | 24,705 |
| webman-event | admin (gst) | 10,888 | 9,847 | 12,183 |
| webman-event | static (gst) | 26,146 | 22,332 | 23,881 |
| webman-swoole | random (gst) | 15,550 | 12,383 | 17,861 |
| webman-swoole | admin (gst) | 5,744 | 5,541 | 6,725 |
| webman-swoole | static (gst) | 18,511 | 15,081 | 19,382 |

同一配置的两次 `true` 之间，random 差 13%（event）和 44%（swoole）；`true` 的第二次在 swoole 三项上全面高于 `false`，第一次则全面低于。**此前"reusePort 是 −24% 负优化"的判断是基于单次对比的误判**，现在更正为：在本场景（200 并发、keep-alive、8 worker）下，开与关的差异被批次噪声完全覆盖，测不出稳定效果。保留 `true` 无害，但要把它从"优化项"里划掉。

**3. 其他框架的优化项核对：改对了，没有遗漏。**
逐项核对了六栈所有"每请求回收 / 编译缓存 / 中间件 / 连接池"相关的开关：

| 项 | 栈 | 当前状态 | 判断 |
| --- | --- | --- | --- |
| 按请求数回收 worker | typephp | `Server::MAX_REQUEST=0`，compose 里 `TYPEPHP_SKELETON_SERVER_MAX_REQUEST=0` | 已关闭，双保险 |
| 按请求数回收 worker | hyperf | 本轮删除该键，走 Swoole 默认 0 | 已关闭 |
| 按请求数回收 worker | webman 两栈 | 从未配置，workerman 默认 0 | 无需改 |
| 按请求数回收 worker | laravel-rust / go | 无常驻 worker 概念 | 不适用 |
| SO_REUSEPORT | typephp | `REUSE_PORT=false` | 正确：Swoole master 模式由 master 单 socket fork，开它没有意义 |
| SO_REUSEPORT | webman 两栈 | `process.php` = true | 按你的要求开启，效果不可测 |
| opcache JIT | webman 两栈 / hyperf | 已从 ini 移除，运行时确认 `opcache.jit => disable` | 正确（实测负优化） |
| opcache 常驻 | webman 两栈 / hyperf | `opcache.enable=1`、`validate_timestamps=0`、`max_accelerated_files=20000` | 正确 |
| 全局中间件 | laravel-rust | 只保留 `TrustHosts(["*"])` | 正确 |
| 全局中间件 | laravel-go | `m.Global = web.Stack{}` 清空 | 正确 |
| 连接池 | laravel-rust | `DB_MAX_CONNECTIONS=100` | 正确 |
| 连接池 | hyperf | `min 2 / max 100`，`EMULATE_PREPARES=false` | 正确 |
| 连接池 | webman 两栈 | 非协程，每 worker 一条 PDO（共 8 条），`pool` 配置不生效 | 符合模型，配置可留作注释 |
| 连接池 | typephp | 自研 database 包，worker 内复用 PDO | 符合模型 |
| 连接池 | laravel-go | 走框架默认（`database/sql`） | **已实测：无频繁建连，池不是瓶颈**（见下） |

#### laravel-go 连接池探测（附实测）

此前怀疑它"`MaxIdleConns` 默认 2、200 并发下频繁建连"，用 `\.doubao\scripts\db-pool-probe.ps1` 实测后**这个猜测不成立**。方法：压 admin 的同时读 MySQL 全局计数器，用 `Connections` 增量除以请求数算建连率。

| 栈 | 请求数 | 建连增量 | 每请求建连率 | 新建线程 | 活跃连接 峰值/中位 | rps | p99 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| laravel-go | 192,733 | +20 | 0.01% | 0 | 11 / 11 | 6,423 | 133 ms |
| laravel-rust | 238,067 | +57 | 0.02% | 50 | 101 / 101 | 7,933 | 68 ms |
| typephp | 278,179 | +103 | 0.04% | 97 | 160 / 156 | 9,268 | 116 ms |

19 万请求只建立 20 条连接、MySQL 侧新建 0 个线程，说明 `database/sql` 在充分复用——`MaxIdleConns=2` 只限制**空闲**连接数，持续高并发下连接几乎不空闲，不会反复建连。

它的实际特征是**池小**：200 并发下只有 11 条连接在轮转（因为单次查询极快，同时占用连接的请求本来就少）。为验证这是否是瓶颈，把 `.env` 加上 `DB_MAX_CONNECTIONS=100` 强制重建后复测：

| 配置 | rps | 活跃连接 | p99 |
| --- | --- | --- | --- |
| 不设（默认） | 6,423 | 11 | 133 ms |
| `DB_MAX_CONNECTIONS=100` | 6,448 | 11 | 133 ms |

完全没变化，说明这个键对请求链路不生效，**也说明 DB 连接不是它的瓶颈**。laravel-go admin 的 p99 偏高（128–133 ms）来自整体吞吐与请求排队，而不是建连开销——瓶颈更可能在 JSON 序列化与响应封装这一层，不在数据库。该项从"待确认"关闭为"已排除"。

## 八、Kiri（WSL2）与 Docker Desktop（Docker VMM）对照

### 8.1 迁移方式

七镜像用 `docker save` 导出为 `.doubao\images\stacks-all.tar`（0.62 GB），停 Docker Desktop（`docker desktop stop`），启动 Kiri 宿主进程 `kiri-win.exe` → `kiri setup --use` 切换 docker context → `docker load` → 起 MySQL（空卷自动执行 `.doubao/sql` 初始化）→ 起六栈。全程未重新构建，镜像与容器定义与 Docker Desktop 轮完全相同，**唯一变量是虚拟化后端**。

第一轮在 Kiri 默认 8 GB 内存下起跑即中止：RAM 配额需在 Kiri 设置页改，`kiri engine restart` 不会重载配额（它只重启引擎），必须 `wsl --shutdown` 让 VM 重建才生效。执行后确认 8 核 / 15.62 GB，与 Docker Desktop 的 8 核 / 15.9 GB 对齐。

### 8.2 运行环境参数核对

| 项 | Docker Desktop（Docker VMM） | Kiri（WSL2） | 判断 |
| --- | --- | --- | --- |
| vCPU | 8 | 8 | 对齐 |
| 内存 | 15.9 GB | 15.62 GB | 对齐 |
| swap | 4 GB | 4 GB（`SwapFree` 4194304 kB） | 对齐 |
| 内核 | 6.18.33.1-microsoft-standard-WSL2 | 同 | 一致 |
| 存储驱动 | overlayfs | overlayfs | 一致 |
| cgroup | v2 | v2（cgroupfs 驱动） | 一致 |
| 宿主磁盘 | C: `vm-data` | D:\Kiri\ext4.vhdx | 同一块 FORESEE XP2000 SSD，无介质差异 |
| **引擎版本** | **29.10.1** | **27.5.1** | **差异项：跨两个大版本** |
| 容器资源限制 | 无（cpus=0 / mem=0） | 无 | 一致 |
| MySQL | buffer pool 2 G、max_connections 800、`log_bin=ON`、`sync_binlog=1`、`innodb_flush_log_at_trx_commit=1` | 同 | 一致 |
| 宿主内存余量 | 15.9 GB 配额 / 31.5 GB 物理 | 16 GB 配额，压测期宿主可用降至 13.6 GB | **风险项：配额逼近宿主余量** |

两侧的 CPU 与内存配额已一致，六个 compose、MySQL 参数、镜像层完全相同；严格意义上不是单变量对比的只有引擎版本（27.5.1 vs 29.10.1）与宿主内存压力。

### 8.3 结果对比（rps；Δ 为 Kiri 相对 Docker Desktop 的变化）

> **本节是 Kiri 的第一轮单次全量。** 其中 hyperf、webman-event 的若干点后来被证实受 VM 冷启动影响（见 8.6 定点复测），跨平台判据请以 8.6 为准，本节保留作为原始记录。

Docker Desktop 基准取各栈最后一次配置变更后的批次：typephp / laravel-rust / laravel-go 取 round1，webman 两栈与 hyperf 取 r4——与第七节三张表同源。

**random**

| 栈 | ab Kiri | ab DD | Δ | oha Kiri | oha DD | Δ | gst Kiri | gst DD | Δ |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| typephp | 16,739 | 14,775 | **13.3%** | 24,127 | 23,569 | **2.4%** | 25,611 | 26,347 | **-2.8%** |
| webman-event | 17,168 | 17,291 | **-0.7%** | 28,199 | 28,930 | **-2.5%** | 26,838 | 24,705 | **8.6%** |
| webman-swoole | 11,864 | 12,426 | **-4.5%** | 19,958 | 18,434 | **8.3%** | 16,541 | 17,861 | **-7.4%** |
| hyperf | 12,868 | 15,759 | **-18.3%** | 14,541 | 24,164 | **-39.8%** | 16,273 | 16,996 | **-4.3%** |
| laravel-rust | 15,094 | 14,984 | **0.7%** | 28,603 | 25,279 | **13.1%** | 23,053 | 26,959 | **-14.5%** |
| laravel-go | 14,595 | 14,302 | **2.1%** | 28,532 | 23,763 | **20.1%** | 22,621 | 25,128 | **-10%** |

**admin**

| 栈 | ab Kiri | ab DD | Δ | oha Kiri | oha DD | Δ | gst Kiri | gst DD | Δ |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| typephp | 9,556 | 9,636 | **-0.8%** | 9,288 | 9,718 | **-4.4%** | 10,115 | 10,433 | **-3%** |
| webman-event | 9,824 | 12,164 | **-19.2%** | 8,964 | 12,364 | **-27.5%** | 9,117 | 12,183 | **-25.2%** |
| webman-swoole | 8,105 | 6,140 | **32%** | 7,578 | 6,297 | **20.3%** | 7,756 | 6,725 | **15.3%** |
| hyperf | 7,524 | 8,078 | **-6.9%** | 6,393 | 7,591 | **-15.8%** | 7,357 | 8,456 | **-13%** |
| laravel-rust | 9,996 | 8,404 | **19%** | 9,456 | 8,103 | **16.7%** | 9,288 | 8,146 | **14%** |
| laravel-go | 8,504 | 6,752 | **25.9%** | 8,743 | 6,725 | **30%** | 8,963 | 6,683 | **34.1%** |

**static**

| 栈 | ab Kiri | ab DD | Δ | oha Kiri | oha DD | Δ | gst Kiri | gst DD | Δ |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| typephp | 14,505 | 13,597 | **6.7%** | 16,925 | 19,802 | **-14.5%** | 27,577 | 22,258 | **23.9%** |
| webman-event | 15,495 | 16,501 | **-6.1%** | 19,486 | 27,633 | **-29.5%** | 14,806 | 23,881 | **-38%** |
| webman-swoole | 13,556 | 12,777 | **6.1%** | 14,750 | 16,506 | **-10.6%** | 14,022 | 19,382 | **-27.7%** |
| hyperf | 12,638 | 13,281 | **-4.8%** | 12,006 | 15,402 | **-22%** | 12,375 | 15,024 | **-17.6%** |
| laravel-rust | 14,218 | 13,605 | **4.5%** | 22,720 | 17,549 | **29.5%** | 19,033 | 17,096 | **11.3%** |
| laravel-go | 14,723 | 13,561 | **8.6%** | 27,008 | 22,463 | **20.2%** | 22,112 | 23,286 | **-5%** |

**admin 的 p99（Kiri / Docker Desktop，单位 ms）**

| 栈 | ab | oha | gst |
| --- | --- | --- | --- |
| typephp | 18 / 17 | **165 / 111** | **119 / 91** |
| webman-event | 16 / 12 | 52 / 40 | 51 / 40 |
| webman-swoole | 21 / 22 | 104 / 85 | 102 / 86 |
| hyperf | 32 / 21 | **133 / 107** | **108 / 62** |
| laravel-rust | 23 / 17 | 83 / 71 | 85 / 74 |
| laravel-go | 20 / 25 | 99 / 127 | 97 / 128 |

**综合汇总（每栈 3 接口 × 3 工具 = 9 个数据点的均值）**

| 栈 | 九项总均 Kiri | 九项总均 Docker Desktop | Δ | admin p99 中位 Kiri / DD |
| --- | --- | --- | --- | --- |
| typephp | 17,160 | 16,681 | **+2.9%** | 100.6 / 72.8 ms |
| webman-event | 16,655 | 19,517 | **−14.7%** | 39.6 / 30.7 ms |
| webman-swoole | 12,681 | 12,950 | **−2.1%** | 75.7 / 64.1 ms |
| hyperf | 11,331 | 13,861 | **−18.3%** | 91.0 / 63.2 ms |
| laravel-rust | 16,829 | 15,570 | **+8.1%** | 63.7 / 54.1 ms |
| laravel-go | 17,311 | 15,852 | **+9.2%** | 72.0 / 93.4 ms |
| **六栈合计** | **15,328** | **15,739** | **−2.6%** | — |

按接口看排序（rps，三工具均值），两侧只有微小位移：

- random：Kiri `webman-event 24.1k > rust 22.3k > typephp 22.2k > go 21.9k > swoole 16.1k > hyperf 14.6k`；Docker Desktop 上 rust/go/typephp 三者同为 21–22k 级别，event 同为第一梯队。
- admin：Kiri `typephp 9.7k > rust 9.6k > event 9.3k > go 8.7k > swoole 7.8k > hyperf 7.1k`；Docker Desktop 上是 `event 12.2k` 明显领先、`go 6.7k` 垫底，**go 从末位升到第四是两侧最大的一处排序变化**。
- static：Kiri `go 21.3k > typephp 19.7k > rust 18.7k > event 16.6k > swoole 14.1k > hyperf 12.3k`；Docker Desktop 上 event 排第二、go 第一，其余顺序一致。

除 laravel-go 的 admin 位次外，六栈的相对强弱结构在两个后端上一致——这也是"平台等价"最直观的一个佐证。

### 8.4 结论

> 本节基于 8.3 的单轮全量；其中第 2、3 条已被 8.6 的定点复测修正，**最终判据以 8.6.3 为准**。

**1. 平台总体等价（本节数字已被 8.7 修正）。** 54 个数据点全量平均：Kiri 15,328 rps，Docker Desktop 15,739 rps，差 −2.6%；零失败。但两侧当时的采集批次都受 VM 冷启动影响，**同等热态条件下的正确数字是 Kiri +4.0%，见 8.7**。这里保留原始记录，仅用于对照采集条件带来的偏差量级。

**2. 栈级 ±20~40% 的差异无法归因于平台。** 同一份代码在第七节已经出现过 13–44% 的同配置批间波动，本轮的 webman-event admin −25%、hyperf random −40% 都在这个带宽以内；反过来 webman-swoole admin +32%、laravel-go admin +30% 也可能是同向噪声。**只有单轮数据时，不能拿这些数字得出"某框架在 WSL2 上更慢"的结论。**（8.6 复测后，这些负差中的大部分被确认为 VM 冷启动伪影，反而 laravel-go 的正差被证实。）

**3. admin 的尾延迟在多数栈上偏高，但不是内存压力造成的。** 六栈在 oha / gst（200 并发）下的 admin p99，Kiri **全部**高于 Docker Desktop：typephp 165 vs 111、hyperf 133 vs 107、webman-swoole 104 vs 85、laravel-rust 83 vs 71、webman-event 52 vs 40；ab（50 并发单线程）下则几乎持平。差异只在高并发排队时暴露。8.6 复测时宿主与 VM 内存都很宽裕，typephp 仍稳定跑出 142/119 ms，说明这是栈与虚拟化层的交互，**不是内存回收压力**——原来把它归因于"16 GB 配额压低宿主可用内存"的说法不成立。

**4. laravel-go 的"六栈最差"结论被推翻。** 在 Docker Desktop 上它 admin 只有 6.7k、p99 128 ms；换到 Kiri 后同一镜像跑出 8.7k、p99 99 ms（ab/oha/gst 分别 +26%/+30%/+34%），并且 p99 反而低于 Docker Desktop。8.6 的 3 轮复测把这个差距稳定在 +27%~+30%、极差 0.4%~1.2%，**是本次唯一被重复测量确认的平台差异**。结合第七节"19 万请求只建 20 条连接"的实测，之前的低分确实来自宿主虚拟化层，不代表 Go 栈本身的上限。

**5. 需要重复测才能判定。** 8.6 就是这条的验证：单次运行里 40% 的差距，三轮取中位数后缩到 2%。任何小于 10% 的跨平台差异，单次测量都不足以支撑结论。

### 8.5 配置层面的建议

- **内存配额不要贴着宿主余量。** 本次 16 GB 配额下，压测时宿主可用内存掉到 13.6 GB（物理 31.5 GB，其余被 IDE / 浏览器占用）。Kiri 用的是整块 VM 内存，宿主一旦换页，容器内所有栈的 p99 一起变差。常驻建议 12 GB，需要跑满配压测时再临时上调。
- **引擎版本差距应在文档里标注。** 跨 27.5.1 / 29.10.1 两个大版本，跨平台的 rps 对比只能当量级参考；若要做严格对照，先把 Kiri 升到同版本再复测。
- **`kiri engine restart` 不重载 RAM 配额。** 改完配额必须 `wsl --shutdown` 重建 VM（本次就是卡在这里，误判为"Kiri 不吃 `.wslconfig`"）。`~/.wslconfig` 的 `processors` / `swap` 对它有效，`memory` 被 Kiri 设置页的配额覆盖。
- **两侧配置本身没有错误项。** 六 compose、MySQL 参数、容器资源限制（均未设 cpus/mem 上限）、端口映射、镜像层全部一致，可直接用 Kiri 复现同一套压测。

### 8.6 定点复测：把噪声压掉

#### 8.6.1 方法

8.3 里差异最大的三个点（hyperf random、webman-event static、laravel-go admin）各跑 3 轮取中位数，再补测五个栈的 admin（各 2 轮）确认尾延迟。工具与 7.1 完全一致（oha c=200 / 8 线程 / 30s，gst c=200 / n=4000 / cpu=4）。每一轮之间停机 3s，每个点每轮单独出 JSON/MD，另起一个采样任务每 5s 记录宿主可用内存、Kiri VM 可用内存、MySQL `Threads_connected`。脚本：`.doubao\scripts\bench-repeat.ps1`。

与 8.3 的关键区别：8.3 那轮是在 `wsl --shutdown` 重建 VM 之后约 5 分钟启动的，镜像层与 page cache 全冷；本轮 VM 已连续运行数十分钟。

#### 8.6.2 结果

**三个疑点，各 3 轮**

| 点 | 上轮单次（oha / gst） | 本轮中位（oha / gst） | 单点极差 | Docker Desktop（oha / gst） | 中位 vs DD |
| --- | --- | --- | --- | --- | --- |
| hyperf / random | 14,541 / 16,273 | **20,672 / 16,977** | 13.5% / 2.2% | 24,164 / 16,996 | **−14.5% / −0.1%** |
| webman-event / static | 19,486 / 14,806 | **27,103 / 23,369** | 6.6% / 8.6% | 27,633 / 23,881 | **−1.9% / −2.1%** |
| laravel-go / admin | 8,743 / 8,963 | **8,551 / 8,718** | 0.4% / 1.2% | 6,725 / 6,683 | **+27.2% / +30.5%** |

**五个栈的 admin，各 2 轮**

| 栈 | oha 中位 | oha DD | Δ | gst 中位 | gst DD | Δ | p99 中位 Kiri（oha / gst） | p99 DD（oha / gst） |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| typephp | 9,756 | 9,718 | **+0.4%** | 10,664 | 10,433 | **+2.2%** | 142 / 119 | 111 / 91 |
| webman-event | 10,451 | 12,364 | **−15.5%** | 9,805 | 12,183 | **−19.5%** | 48 / 51 | 40 / 41 |
| webman-swoole | 7,927 | 6,297 | **+25.9%** | 8,166 | 6,725 | **+21.4%** | 99 / 98 | 85 / 86 |
| hyperf | 9,135 | 7,591 | **+20.3%** | 10,005 | 8,456 | **+18.3%** | 77 / 73 | 107 / 62 |
| laravel-rust | 9,498 | 8,103 | **+17.2%** | 8,558 | 8,146 | **+5.1%** | 82 / 89 | 71 / 74 |
| laravel-go | 8,551 | 6,725 | **+27.2%** | 8,718 | 6,683 | **+30.5%** | 102 / 100 | 127 / 128 |

**资源采样**（161 个采样点，覆盖两段压测全程）：宿主可用内存 17,329–18,436 MB，Kiri VM 可用内存 14,657–14,909 MB，MySQL `Threads_connected` 峰值 11。全程没有任何内存压力——VM 16 GB 里始终有约 14.7 GB 空闲。对比 8.3 那轮压测时宿主可用内存曾掉到 13.6 GB。

#### 8.6.3 修正后的判据

**1. 两处最大的负差是 VM 冷启动伪影，不是平台特性。** webman-event static 从上轮 −38% 回到 −2%（23.4k vs 23.9k），hyperf random 在 gst 上完全一致（16,977 vs 16,996）。同时 hyperf admin 也从上轮 −16% 翻成 **+20%/+18%**。冷启动的影响集中在每次 `wsl --shutdown` 后重建 VM 的头几十分钟：镜像层要重新从 vhdx 读、page cache 是空的，前几个被压的栈吃亏最大。

**2. laravel-go admin 的 +27%~+30% 是真实的。** 六次独立测量（3 轮复测 + 2 轮补测 + 上轮全量）全部落在 8.5k–9.0k 区间，极差 0.4%~1.2%，而 Docker Desktop 上六次测量都在 6.7k 附近。这是本次唯一跨平台、跨批次都稳定复现的差异，说明 Docker VMM 对 Go 栈的 admin 路径（`database/sql` + 短查询）确有额外开销。

**3. p99 偏高不是内存造成的。** 8.3 那轮我把它归因于宿主内存被压到 13.6 GB 后的内存回收。本轮内存充裕（VM 剩 14.7 GB），typephp 依然跑出 142/119 ms（DD 111/91），webman-event 48/51（DD 40/41），webman-swoole 99/98（DD 85/86）——**方向一致、幅度相当**。所以这是栈与 WSL2 虚拟化层在高并发排队时的交互，与内存水位无关，原判断撤回。hyperf 是反例且不稳定（本轮 77/73，上轮 133/108，DD 107/62），不适合作为判据。

**4. 平台层面的最终结论见 8.7。** 本节复测用的是 Docker Desktop 的历史批次（非热态），只能说明"差异被冷启动放大了"。8.7 用两侧热态、同配置、54 点全量的数据给出最终判据：**Kiri 吞吐 +4.0%，admin 尾延迟更差**。

**5. 复测的纪律要固化下来。** 以后凡是 Kiri 上的数据，必须在 VM 稳定运行 20 分钟以上、且连续两轮预热后再采；单点差异小于 15% 的一律按噪声处理。这一条已写进脚本默认流程（预热 8s + 3s 冷却，但 VM 冷启动无法由脚本规避，只能靠手动等待）。

### 8.7 热态对热态：最终对照

8.3 的两侧数据都受 VM 冷启动影响（Kiri 是 `wsl --shutdown` 后 5 分钟采集，Docker Desktop 那几轮是第七章的历史批次），所以 −2.6% 这个数字不可用。本节是唯一采集条件对等的对照：**两侧各自在 VM 稳定运行 10 分钟以上后起跑，同样 8 核 / 16 GB、同样 54 个点、同样三工具、零失败，且两侧交替切换到同一台机器上跑，不同时运行**。

数据：`bench-host-dd-vmm-20261206-003725.csv`、`bench-host-kiri-hot-20261206-012609.csv`。

**九项总均**

| 栈 | Docker Desktop（VMM） | Kiri（WSL2） | Δ（Kiri 相对 DD） |
| --- | --- | --- | --- |
| typephp | 17,537 | 18,219 | **+3.9%** |
| webman-event | 19,342 | 19,882 | **+2.8%** |
| webman-swoole | 15,675 | 16,937 | **+8.1%** |
| hyperf | 13,607 | 14,180 | **+4.2%** |
| laravel-rust | 17,238 | 17,672 | **+2.5%** |
| laravel-go | 16,941 | 17,419 | **+2.8%** |
| **六栈合计** | **16,723** | **17,385** | **+4.0%** |

**逐接口（rps 均值 / p99 均值，单位 ms）**

random

| 栈 | DD rps | Kiri rps | Δ | DD p99 | Kiri p99 |
| --- | --- | --- | --- | --- | --- |
| typephp | 22,146 | 23,268 | +5.1% | 15.9 | 13.3 |
| webman-event | 23,501 | 24,075 | +2.4% | 15.0 | 12.3 |
| webman-swoole | 21,294 | 22,720 | +6.7% | 16.6 | 15.5 |
| hyperf | 18,254 | 17,854 | −2.2% | 31.8 | 30.3 |
| laravel-rust | 23,061 | 23,542 | +2.1% | 14.3 | 12.9 |
| laravel-go | 21,753 | 22,446 | +3.2% | 16.1 | **24.4** |

admin

| 栈 | DD rps | Kiri rps | Δ | DD p99 | Kiri p99 |
| --- | --- | --- | --- | --- | --- |
| typephp | 11,626 | 12,204 | +5.0% | 65.3 | 98.3 |
| webman-event | 12,268 | 12,202 | −0.5% | 30.3 | 29.6 |
| webman-swoole | 8,533 | 9,998 | **+17.2%** | 47.7 | 61.7 |
| hyperf | 7,988 | 9,567 | **+19.8%** | 56.5 | 62.9 |
| laravel-rust | 9,682 | 9,717 | +0.4% | 47.1 | 62.1 |
| laravel-go | 8,153 | 8,577 | +5.2% | 77.0 | 73.5 |

static

| 栈 | DD rps | Kiri rps | Δ | DD p99 | Kiri p99 |
| --- | --- | --- | --- | --- | --- |
| typephp | 18,839 | 19,186 | +1.8% | 19.4 | 18.6 |
| webman-event | 22,256 | 23,370 | +5.0% | 16.2 | 13.0 |
| webman-swoole | 17,197 | 18,092 | +5.2% | 20.6 | 19.5 |
| hyperf | 14,577 | 15,119 | +3.7% | 29.7 | 31.5 |
| laravel-rust | 18,971 | 19,756 | +4.1% | 17.9 | 16.0 |
| laravel-go | 20,918 | 21,233 | +1.5% | 16.7 | **31.6** |

**结论**

**1. 吞吐上 Kiri 小幅领先，且六栈同向。** 六栈的九项总均全部高于 Docker Desktop，幅度 +2.5%~+8.1%，合计 +4.0%。这是本轮唯一在同等采集条件下、跨全部数据点同向的结果，可信度最高。

**2. 增益主要来自 admin。** webman-swoole +17.2%、hyperf +19.8%，两个协程栈在 WSL2 上的数据库点查明显更顺；random 和 static 的领先幅度都在 5% 上下，属于量级持平。

**3. 尾延迟是 Kiri 的短板，集中在 admin 和 laravel-go。** admin 上 typephp 98.3 vs 65.3、laravel-rust 62.1 vs 47.1、webman-swoole 61.7 vs 47.7，Kiri 的 p99 高出 30%~50%，虽然吞吐不低，但排队抖动更大；laravel-go 在 random（24.4 vs 16.1）和 static（31.6 vs 16.7）上的 p99 也接近翻倍。要稳定低延迟，Docker VMM 更好。

**4. 之前得出的 −2.6% 应作废，正确结论是 +4.0%。** 差异全部来自采集条件：同一台 Docker Desktop，热态这一轮的 typephp admin 是 11,626，而第七章那轮只有 9,636——VM 冷启动能把单个点压掉 20%。**任何跨虚拟化后端的对比，都必须先把两侧都跑到热态**，否则测的是 VM 启动开销而不是平台能力。

**5. 选型建议。** 追吞吐、且能接受 admin 的 p99 高 30%~50%，Kiri 更合适（+4%，且启动快、内存占用可控）；追稳定尾延迟（比如对外 SLA 卡 p99），Docker Desktop 的 VMM 后端更稳。两者功能等价，六栈一套镜像、一套 compose 在两边都能直接跑。

## 九、当前运行状态

当前运行在 **Kiri（WSL2，8 核 / 15.62 GB / overlayfs / cgroup v2 / 引擎 27.5.1）**，docker context 为 `kiri`，Docker Desktop 已停止。`testapi-net` 与 `testapi-mysql`（1000 行、`max_connections=800`）在线；六栈容器在压测脚本跑完后已按纪律停掉，需要时用各自 compose 单独 `up -d`。

- 两侧的 `testapi-mysql-data` 卷同名但独立，切回 Docker Desktop 后看到的是 Desktop 侧的数据。
- 两侧不能同时运行：各自的 VM 都申请约 16 GB，宿主 31.5 GB 扛不住两个，会互相挤压导致结果失真。切换顺序：先 `kiri engine stop`（或 `docker desktop stop`），确认释放后再启另一个。
- 压测脚本按栈串行执行，会自动 `stop` 其余栈，跑完当前栈后也会停掉它。
- Kiri 冷态全量：`.doubao\logs\bench-host-kiri-20261205-221230.csv`（54 点、零失败，VM 冷启动后采集，见 8.6）。
- Kiri 热态全量：`.doubao\logs\bench-host-kiri-hot-20261206-012609.csv`（54 点、零失败，8.7 的对照数据）。
- Docker Desktop 热态全量：`.doubao\logs\bench-host-dd-vmm-20261206-003725.csv`（54 点、零失败，8.7 的对照数据）。
- 定点复测：`.doubao\logs\bench-repeat-kiri-locate-20261205-234538.csv`（3 个疑点 × 3 轮）与 `bench-repeat-kiri-admin-20261206-000224.csv`（5 栈 admin × 2 轮），各自的 `-res.csv` 是内存与连接数采样。
