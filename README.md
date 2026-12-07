# TypePHP Skeleton

骨架 = **TypePHP（Swoole 官方 PHP AOT 编译器）+ Swoole**，调用习惯对齐 webman：`app/` 写业务、`config/` 写配置、路由表登记 handler，其余交给内核。与 webman 的差异只有一个源头——**代码先要能被 `tpc` 编译成原生二进制，再谈运行时行为**。

## 1. 框架设计

### 1.1 三条硬约束（后面所有设计都是它们的推论）

| 约束 | 直接后果 |
|---|---|
| bin 模式**全局作用域只允许声明**，可执行代码必须在函数/方法里 | 没有 `return [...]` 的配置文件，也没有顶层语句：`config/*.php` 全是 `final class` + 类常量/静态方法；入口只有 `main.php` 里一个 `main()` |
| 恒开严格类型，native 类型直映 C++ | 全量 `declare(strict_types=1)`；属性/参数/返回值写死类型，不用联合类型形参、引用重绑这类动态写法 |
| 运行期没有「加载代码」这件事 | 类在编译期静态链接，`support/Autoload.php` 只服务开发期 `php -S`；运行期靠**构建期生成的装配代码**，不靠 autoload 发现 |

### 1.2 分层与依赖方向

```
app/                            业务层：Controller / Service / Middleware / Server / Tcp / WebSocket /
  │                             Timer / Event / Listener / Wire
  │                             只允许向下依赖
vendor/typephp-skeleton-core/   18 个第一方组件包：kernel / http / route / server / database / orm /
  │                             schema / redis / cache / session / validation / event / rate-limiter /
  │                             captcha / cors / log / config / contracts
  │                             只允许向下依赖
contracts（契约包）+ PHP 原生 + ext
```

依赖是单向的：组件包**不许**反向依赖 `app`、`Config\`、`Support\`；组件之间只认 `contracts` 里的接口，跨组件协作由 `app` 装配。`kernel` 是唯一例外——它是组合根，可以依赖全部组件。这条约束保证了每个包都能单独拆成 Composer 包发版（根 `composer.json` 现在用 path repository 引用，发布后换回正常依赖即可）。

### 1.3 一次请求怎么走

`Kernel\App::handle()` 是唯一入口，开发期（`php -S`）和二进制（`serve`）走同一条管道 —— 不存在「只在解释器下能跑」的分支：

```
① 静态文件        public/ 命中 → 直接 sendfile（php -S 下退化成 readfile）返回，不进路由
② 路由前中间件    CORS 预检在这里短路（必须早于 405/404，否则 OPTIONS 会被路由判成 405）
③ 路由匹配        未命中 → fallback / 404；路径命中但方法不符 → 405 + Allow
④ 中间件洋葱      全局 → 控制器 → 路由 → 方法（同层按数组顺序，控制器在路由之前，与 webman 一致）
⑤ 参数注入        {id:\d+} 按名匹配、按声明类型转换后注入控制器方法
⑥ 返回值归一化    数组/对象 → {"code":0,"data":...}；任何抛出 → ExceptionHandler 统一错误体
```

两个细节值得知道：**404 默认不走全局中间件**（除非注册了 fallback），所以「给 404 补 CORS 头」这类需求只能放在②；中间件链按「`类::方法` + 各层类名」缓存（上限 512 条），进程常驻时不会每请求重建。

### 1.4 装配：构建期生成，运行期零反射

没有容器，也没有运行期反射注入。`php tools/wire/generate.php` 读 `app/Wire/Providers.php`（一个静态方法 = 一种类型，参数即依赖）和 `config/Route.php`，从路由表里的控制器出发做依赖闭包，生成 `app/Generated/Wire.php`：

```php
$indexController = new \App\Controller\IndexController();
$adminRepository = \App\Wire\Providers::adminRepository();
$testController  = \App\Wire\Providers::testController($adminRepository);
```

生成物**提交进仓库**（同 google/wire 的 `wire_gen.go`），每个 worker 启动时构造一次、请求期只读。依赖缺失或成环在生成阶段就报错，而不是等某个请求 500；AOT 编译器也只认这份显式 `new`。改完路由/provider 记得重跑生成器，`--check` 是只校验不写盘的版本，适合放进门禁（当前 `ci.yml` 只校验了 ide-helper，没校验这一步）。

### 1.5 进程模型：只有 master/worker

- `Swoole\Http\Server` 起 1 个 master + N 个 worker：master 只 `accept`，业务在 worker 里并行；worker 数默认 `min(nproc, TYPEPHP_SERVER_WORKERS_MAX)`，`TYPEPHP_MASTER_WORKER_NUM` 可显式指定。
- 同一端口（容器内 9501）按路径分流：`/` 走 HTTP、`/ws` 升级 WebSocket、`/events` 是 SSE；TCP 另开 9502。三条通道共用一个运行时，不是三个服务。
- 优雅停机由 `pcntl` 捕获 SIGTERM（`Swoole\Process::signal` 在 AOT 下不触发），日志在 `register_shutdown_function` 里刷盘。
- Redis 负责跨副本中继（`sse:relay` / `ws:relay`）以及缓存、session；中继连不上就自动降级成「只投本副本」，接口本身不受影响。

### 1.6 配置与扩展点

配置 = **类常量 + 环境变量覆盖**：`Config\Xxx::CONST` 是默认值，同名键可用 `TYPEPHP_SKELETON_` + 键路径（`.` 换成 `_`、全大写）覆盖（`app.debug` → `TYPEPHP_SKELETON_APP_DEBUG`），统一从 `Config\Repository::get('database.servers')` 读终值。读到未登记的键会打 warning，拼错能当场发现。

| 要做的事 | 改哪里 |
|---|---|
| 新增接口 | `Config\Route::routes()` 里追加（业务项目写自己的 `Config\Route`，别改骨架这份） |
| 新增中间件 | 实现 `Contracts\MiddlewareInterface`，注册进 `Config\Middleware` 的 preRouting / global / controllers / methods 四层之一 |
| 控制器要新依赖 | `App\Wire\Providers` 加一个静态方法，再跑 `php tools/wire/generate.php` |
| 新增通用能力 | 下沉成 `vendor/typephp-skeleton-core/<pkg>` 组件包；只有业务域专属逻辑才放 `app/Service` |

### 1.7 刻意不做的事

| 不做 | 原因 |
|---|---|
| 运行期容器 / 反射注入 | AOT 下反射拿不到运行期类信息，容器也无法在编译期解析；改用构建期 Wire 生成显式 `new` |
| 配置文件 `return [...]`、配置缓存 | bin 模式全局作用域只允许声明，`return [...]` 编不过；配置即代码，直接随二进制编译进去 |
| 多副本 + `SO_REUSEPORT` 抢核 | master 模式由 Swoole 自己 fork worker，已经吃满多核；多副本只会抢 accept（`Config\Server::REUSE_PORT` 默认 `false`） |
| 依赖 `eval` / 动态 include 的第三方库 | `tpc` 编不过；退一步走 `embedded-files` 也不获 native 优化，主链路不允许依赖 |

## 2. 两条编译管线互不共用产物

| 命令 | 编译发生在哪 | 产物去向 |
|---|---|---|
| `docker compose up -d --build app` | 镜像构建的 builder 阶段，`-o /out/typephp-app` | 只进镜像 `/app/typephp-app`，宿主看不到 |
| `docker compose --profile aot run --rm dist` | 一次性容器的 `compile.sh`，`-o dist/typephp-app` 再 mv 成带时间戳的名字 | 只进宿主 `dist/typephp-app-<YYYYmmdd-HHMMSS>` |

因此只跑 `up -d --build app` 时 `dist/` 一定是空的，这不是失败——那条命令根本不写 `dist/`。

# **想让两个都满足，按顺序执行**：

```bash
docker compose --profile aot run --rm dist     # 1. 编译 → dist/typephp-app-<时间戳>
docker compose up -d --build app               # 2. 构建镜像 + 起容器
curl -s http://localhost:9501/doctor           # 3. 验证
```

## 3. 接口一览

骨架只暴露 4 个 HTTP 接口 + 3 条长连接/其他通道，全部在 `config/Route.php` 与 `config/Server.php` / `config/Sse.php` / `config/Tcp.php` 里登记。

### 3.1 HTTP 接口（都是 `GET`）

| 方法 | 路径 | 处理器 | 用途 | 实测 |
|---|---|---|---|---|
| GET | `/doctor` | `IndexController::doctor` | 运行时自检：PHP 版本 / SAPI / 扩展 / worker 状态 | 200 `application/json`，276 B |
| GET | `/api/test/random` | `TestController::random` | 纯计算链路（路由 → 控制器 → JSON），不碰 IO | 200，56 B |
| GET | `/api/test/admin` | `TestController::admin` | 数据链路：连接池 → PDO → `typephp_test.admin` 随机一条 | 200 / 404 表空 / 500 连不上 MySQL |
| GET | `/api/test/static` | `TestController::staticFile` | 静态文件链路：`public/test/demo.html` 直读 | 200 `text/html; charset=utf-8`，615 B |

请求/响应样例（实测）：

```
GET /doctor              → {"code":0,"data":{"php":"8.4.28","sapi":"embed","pdo_mysql":true,
                                            "swoole":true,"config":{"app":"TypePhpSkeleton","version":"0.1.0"},
                                            "workers":{"workers":8,"alive":8,"restarts":0,"recycles":0,
                                                       "last_exit_slot":0,"last_exit_rc":0,"mode":"master",...}}}
GET /api/test/random     → {"code":0,"data":{"random":122658,"min":0,"max":999999}}
GET /api/test/admin      → {"code":0,"data":{"admin":{"id":7,"username":"...","display_name":"...","role":"...","created_at":"..."}}}
GET /api/test/static     → <!DOCTYPE html> ... （demo.html 原文）
```

`/api/test/admin` 依赖 MySQL：`config/Database.php` 的 `SERVERS[1]` 写死 `host=mysql80` / `root` / `root` / `db=typephp_test`。compose 里已内置 `mysql80` 服务（见 §4），首次启动自动执行 `docker/mysql80-init/01_admin.sql`，实测返回：

```
GET /api/test/admin
→ 200 {"code":0,"data":{"admin":{"id":6,"username":"dba_sun","display_name":"孙工（DBA）","role":"operator","created_at":"2026-11-25 11:11:11"}}}
```

返回里的中文（`display_name`）正常即说明 utf8mb4 全链路没断（SQL 文件头有 `SET NAMES utf8mb4`，缺了会变成双重编码的乱码）。

### 3.2 同端口的其他通道（都在 9501）

| 方法/协议 | 路径 | 实现 | 实测 |
|---|---|---|---|
| GET（Upgrade） | `/ws` | WebSocket，与 HTTP 共用监听器按路径分流 | `101 Switching Protocols`，随即收到 `{"type":"welcome","id":"3","pid":26,...}` |
| GET | `/events` | SSE 长连接（`text/event-stream`，15s 心跳 `: ping`） | 200，首帧 `: connected` |

置空 `TYPEPHP_SKELETON_SSE_PATH` / `Server::WEBSOCKET_PATH` 可分别关掉。

### 3.3 TCP 通道（独立端口）

| 协议 | 端口 | 处理器 | 行为 |
|---|---|---|---|
| `line`（`\n` 分帧，容忍 `\r\n`） | 9502 | `App\Tcp\EchoHandler` | `ping` → `pong`；`quit` → 不回包（客户端主动关）；其它 → `echo:<帧>`；单帧上限 64KB |

容器内已监听（`/proc/net/tcp` 里 `0x251E` 有 LISTEN，同网络容器可连通），但 **compose 只映射了 9501**，宿主访问需自己加一行 `- "9502:9502"`。

### 3.4 统一响应与错误

```
成功：{"code":0,"data":{...}}
失败：{"code":<http状态码>,"message":"..."}
```

| 请求 | 状态 | 响应体（实测） |
|---|---|---|
| `GET /api/nope` | 404 | `{"code":404,"message":"not found: \/api\/nope"}` |
| `POST /doctor` | 405 | `{"code":405,"message":"method not allowed: POST \/doctor"}` |
| `OPTIONS /doctor`（带 `Origin`） | 204 | 空体 + `Access-Control-Allow-Origin: *`、`Allow-Methods`、`Max-Age: 86400` |

CORS 走**路由前**中间件（`CorsMiddleware`），所以 `OPTIONS` 预检不会被 405 拦掉；访问日志走全局中间件 `RequestLogMiddleware`，默认关闭（`log.http_access_log=false`）。

### 3.5 扩展位置

三个改动入口（完整清单见 §1.6）：新路由加在 `config/Route.php` 的 `routes()`、中间件注册进 `config/Middleware.php` 的四层、控制器依赖写进 `App\Wire\Providers` 并重新生成 Wire。

另有一个**已实现但未注册**的方法：`TestController::param()`，是 `{id:\d+}` → `int $id` 参数注入的示例，目前只被 `Support\SelfCheck` 直接调用。

## 4. 依赖服务：MySQL 8.0 / Redis 7

`app` 通过 `depends_on`（`condition: service_healthy`）等这两个服务健康后再起，`docker compose up -d` 会一起拉起，不用额外 `--profile`。

| 服务 | 镜像 | 宿主端口 | 容器内地址 | 卷 | 用途 |
|---|---|---|---|---|---|
| `mysql80` | `mysql:8.0` | 3306 | `mysql80:3306` | `typephp-skeleton-mysql80` | `/api/test/admin`；root/root；库 `typephp_test` |
| `redis` | `redis:7-alpine` | 6379 | `redis:6379` | `typephp-skeleton-redis` | SSE/WS 跨副本中继（`sse:relay` / `ws:relay`）、缓存、session |

**服务名不能改**：`config/Database.php` 的 `host` 是 `mysql80`、`config/Redis.php` 的 `HOST` 是 `redis`，容器内靠服务名解析（不是 `127.0.0.1`）。要改端口用环境变量 `MYSQL80_PORT` / `REDIS_PORT`（只影响宿主映射，容器内仍是 3306/6379）。

**MySQL 初始化 SQL 只执行一次**：官方镜像仅在数据目录为空时跑 `/docker-entrypoint-initdb.d/*.sql`。因此改 `docker/mysql80-init/01_admin.sql` 后想重跑，必须连卷一起重建：

```bash
docker compose down
docker volume rm typephp-skeleton-mysql80     # ⚠️ 会丢库里所有数据
docker compose up -d
```

**验证命令**

```bash
# 种子数据（16 行，中文显示要带 --default-character-set=utf8mb4）
MSYS_NO_PATHCONV=1 docker compose exec -T mysql80 \
  mysql --default-character-set=utf8mb4 -uroot -proot \
  -e "SELECT COUNT(*) FROM typephp_test.admin;"

# 中继是否连上（应看到 sse:relay / ws:relay）
MSYS_NO_PATHCONV=1 docker compose exec -T redis redis-cli pubsub channels
curl -s localhost:9501/api/test/admin
```

**没有 Redis 时**应用自动降级为「只投本副本」，日志会持续刷 `subscribe error ... redis:6379`，接口本身不受影响；接上后启动日志会变成 `serve: sse relay on channel=sse:relay`。

**日志里的 `timer: task failed name=demo.boom` 是预期行为**：骨架自带一个故意失败的定时器示例，用来验证错误上报链路，每 10s 一条。
