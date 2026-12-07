# TypePHP Skeleton 框架介绍

> TypePHP（Swoole 官方 PHP AOT 编译器）+ Swoole 构建的常驻进程 Web 框架骨架，调用习惯对齐 webman。
> 本文面向第一次接触这个仓库的人：它是什么、怎么设计、能干什么、性能如何、哪里不能碰。
> 细节规范见 `docs/开发与组件规范.md`，构建与运行见 `docs/Docker运行说明.md`，进程模型取舍见 `docs/Swoole多核与进程模型.md`。

## 1. 一句话定位

**一个"先能被编译成原生二进制、再谈运行时行为"的 PHP Web 框架骨架。**

- 底座：TypePHP（`tpc` 编译器，把 PHP 8.4 编译成 C++ → 原生可执行文件）+ Swoole（协程、事件循环、多进程）。
- 形态：`app/` 写业务、`config/` 写配置、`config/Route.php` 登记 handler，其余（路由、中间件、DB、日志、缓存、会话、事件、限流、验证码、WS/SSE/TCP、定时任务）由框架接管。
- 风格：接口形态对齐 webman 2.2.3，但**实现全部重写**——因为 webman 依赖的很多 PHP 动态特性在 AOT 下不成立。
- 不是：CMS、不是 phpMyAdmin 复刻（该目标已于 2026-12-02 移除）、不是 Laravel 替代品。

仓库同时是**组件库 + 构建链 + 门禁**：18 个第一方组件包以标准 Composer 包布局放在 `vendor/typephp-skeleton-core/`，可以逐个拆出去独立发版。

## 2. 为什么需要它

### 2.1 常驻进程是量级跃迁

传统 FPM 每个请求都要重新引导框架（加载类、建连接、解析配置），常驻进程把这些成本摊到进程生命周期里。六框架同机对比里，最慢的常驻栈也有 FPM 的数十倍：**2 万 RPS 与数百 RPS 的差距，来自"要不要每请求引导框架"，不是来自语言**。

### 2.2 AOT 带来的是确定性和分发形态

- 编译期就能发现 AOT 不兼容的写法，问题暴露在构建阶段而不是某个请求。
- 产物是一个**5.8 MB 的原生二进制**（含运行时依赖的便携包），不依赖宿主 PHP 与扩展。
- 没有"只在解释器下能跑"的代码路径：开发期 `php -S` 与线上二进制共用同一个 `Kernel\App::handle()`。

### 2.3 它在同类里处于什么位置

同一套 `random / admin / static` 三接口、同机六栈对照（Docker Desktop VMM，九项均值）：

| 栈 | 九项均值 RPS | random（gst） | admin（gst） | static（gst） |
|---|---|---|---|---|
| webman-event | 19,342 | 24,705 | **12,183** | 23,881 |
| laravel-rust | 17,238 | **26,959** | 8,146 | 17,096 |
| **typephp** | **17,537** | 26,347 | 10,433 | 22,258 |
| laravel-go | 16,941 | 25,128 | 6,683 | 23,286 |
| webman-swoole | 15,675 | 17,861 | 6,725 | 19,382 |
| hyperf | 13,607 | 16,996 | 8,457 | 15,024 |

读法很重要：

- **random（纯计算）第一梯队**：rust / typephp / go 都在 25k–27k，差距在噪声内。
- **admin（每条请求一次 MySQL）第二梯队**：webman-event 靠"8 worker 各持一条 PDO、同步阻塞"路径最短拿了第一；typephp 10.4k 次之。
- **没有全能第一**。接口类型会翻转排序，选型要先问"跑什么业务"（详见 `docs/六框架压测白皮书.md` §7）。

## 3. 三条硬约束

框架里每个"和普通 PHP 框架不一样"的地方，都能追溯到一条 AOT 约束。

| 约束 | 直接后果 |
|---|---|
| bin 模式**全局作用域只允许声明**，可执行代码必须在函数/方法内 | 配置文件不能 `return [...]`，`config/*.php` 全是 `final class` + 类常量/静态方法；入口只有 `main.php` 的一个 `main()` |
| 恒开严格类型，native 类型直映 C++ | 全量 `declare(strict_types=1)`；参数/返回值写死类型；不用联合类型形参、引用重绑、`extract()`、`Closure::bind` 等动态写法 |
| 运行期没有"加载代码"这件事 | 类在编译期静态链接；`support/Autoload.php` 只服务开发期 `php -S`；运行期靠**构建期生成的装配代码** |

还有一条准入规则：**第三方库只有两条通道**——能通过 `tpc` 编译的纯 PHP 库进 `sources`；确实不能 AOT 的才走官方 `embedded-files`（且不获 native 优化，主链路不许依赖）。两条都不满足就不用，能力自研。这也是为什么 ORM 自己重写、不引入 Eloquent。

## 4. 架构

### 4.1 分层与依赖方向

```
app/                            业务层：Controller / Service / Middleware / Server / Tcp /
  │                             WebSocket / Timer / Event / Listener / Wire
  │                             只允许向下依赖
vendor/typephp-skeleton-core/   18 个第一方组件包（+ console 规划中）
  │                             只允许向下依赖
contracts（契约包）+ PHP 原生 + ext
```

规则：组件包不许反向依赖 `app`、`Config\`、`Support\`；组件之间默认只认 `contracts`，跨组件协作由 `app` 装配。`kernel` 是唯一组合根，可以依赖全部组件。依赖方向由 `scripts/check-deps.ps1` 强制（composer 声明 ⊆ 允许表、`use` ⊆ 声明）。

### 4.2 组件包

| 包 | 职责 |
|---|---|
| `contracts` | Request/Response 值对象与全部接口 |
| `http` | Swoole 请求/响应适配、Header/Cookie、上传文件、MIME |
| `route` | 路由收集、参数匹配、分组、命名、405/fallback、URL 生成 |
| `kernel` | App 管道、控制器调用、返回值归一化、异常处理 |
| `server` | HTTP/WS/TCP/SSE 监听器、连接注册表、Timer、优雅停机 |
| `config` | 点号配置访问，类常量 + `TYPEPHP_SKELETON_*` 覆盖 |
| `log` | 通道化日志、文件 handler、停机刷盘 |
| `cors` | 跨域中间件（挂在路由前，预检直接 204） |
| `database` | PDO 协程连接池、事务、多 profile、SQL 日志/慢查询 |
| `orm` | 查询构造器、Model、关联/预加载、Paginator |
| `schema` | information_schema 读取（5.7 / 8.0 / 8.4 / 9.x 版本能力感知） |
| `redis` | RESP 客户端（协程 Socket）、连接池、发布订阅 |
| `cache` | array / file / redis 三种存储 |
| `session` | 会话管理、Cookie 策略、file/redis handler |
| `validation` | 18 条内置规则、点号字段、异常对象 |
| `event` | 类型化事件 + 监听器类 + 停止传播 |
| `rate-limiter` | 固定窗口，进程内 / Redis 存储，429 语义 |
| `captcha` | 纯 PHP SVG 图形 / 算术验证码（不依赖 GD），一次性校验 |

### 4.3 一次请求怎么走

`Kernel\App::handle()` 是唯一入口，开发期与二进制共用：

```
① 静态文件        public/ 命中 → sendfile（php -S 下退化为 readfile），不进路由
② 路由前中间件    CORS 预检在这里短路（必须早于 405/404）
③ 路由匹配        未命中 → fallback / 404；路径命中但方法不符 → 405 + Allow
④ 中间件洋葱      全局 → 控制器 → 路由 → 方法（同层按数组顺序）
⑤ 参数注入        {id:\d+} 按名匹配、按声明类型转换后注入控制器方法
⑥ 返回值归一化    数组/对象 → {"code":0,"data":...}；异常 → 统一错误体
```

两个容易踩的细节：**404 默认不走全局中间件**（除非注册 fallback），所以给 404 补 CORS 头只能放在②；中间件链按「`类::方法` + 各层类名」缓存（上限 512 条），常驻时不会每请求重建。

### 4.4 装配：构建期生成，运行期零反射

没有容器，也没有运行期反射注入。`php tools/wire/generate.php` 读 `app/Wire/Providers.php`（一个静态方法 = 一种类型）与 `config/Route.php`，从路由表的控制器出发做依赖闭包，生成 `app/Generated/Wire.php`：

```php
$indexController = new \App\Controller\IndexController();
$adminRepository = \App\Wire\Providers::adminRepository();
$testController  = \App\Wire\Providers::testController($adminRepository);
```

生成物提交进仓库，每个 worker 启动时构造一次、请求期只读。依赖缺失或成环在**生成阶段**报错，而不是等某个请求 500；`--check` 是只校验不写盘的版本。代价是改依赖要手动重跑生成器——这是一次有意的交换：运行期零反射，换来的是可被编译的显式依赖图。

## 5. 进程模型与并发

最终形态只有一种：`Swoole\Http\Server` + `worker_num` 的 **master/worker**。

```
master（Swoole C 层，只 accept）
  └─ manager（拉活/回收 worker）
       ├─ worker 0..N-1   各持事件循环 + 协程调度器，业务全在这里
       └─ TCP 监听器      独立端口，fork 前 addListener
```

- worker 数：`min(nproc, TYPEPHP_SERVER_WORKERS_MAX)`，可用 `TYPEPHP_MASTER_WORKER_NUM` 写死。
- 每个 `onRequest` 自动跑在协程里（`enable_coroutine=true`），`hook_flags=SWOOLE_HOOK_ALL`，PDO/Redis/文件 IO 在等待时让出 worker，不阻塞线程。
- handler、连接池、注册表、中继订阅都在 `onWorkerStart` 里建——**fork 之后**，不跨进程共享。
- 同端口按路径分流：`/` HTTP、`/ws` WebSocket、`/events` SSE；TCP 另开 9502。
- 跨 worker 的 WS/SSE 投递走 Redis 中继（`ws:relay` / `sse:relay`），Redis 不可用时降级为"只投本副本"。
- 优雅停机：`max_wait_time` 排空在途请求，长连接在 `workerStop` 主动关闭，日志在 `register_shutdown_function` 刷盘。

### 5.1 数据库并发怎么算

不是线程池，是**每 worker 一份协程连接池**：

| 参数 | 值 | 说明 |
|---|---|---|
| `POOL_MIN` | 4 | 常驻预热 |
| `POOL_MAX` | 24 | 单 worker 的 DB 并发上限 |
| `TIMEOUT_SECONDS` | 5 | 池满后等归还的上限，超时抛 `PoolTimeoutException` |
| 探活 / 收缩 | 30 s / 120 s | 空闲连接先 `SELECT 1` 验活，超 120 s 关回 `POOL_MIN` |

所以**理论连接数 = worker 数 × 24**。当前 compose 默认最多 8 worker，8 × 24 = 192，已经超过 MySQL 默认 `max_connections=151`——扩 worker 前必须同步调 `POOL_MAX` 或给 MySQL 提上限。池是懒建的，稳态只有 `worker × 4`，突发才会涨满。

线程池这条路在本项目里不存在：AOT 产物按"单 VM、单堆"编译，进不了 ZTS 线程模式（`docs/Swoole多核与进程模型.md` §20）。而协程 hook 已经把阻塞调用变成 epoll 等待，也不需要线程池。

## 6. 能力清单

| 域 | 能力 |
|---|---|
| HTTP | 路由（参数/可选段/正则约束）、405 + Allow、404 fallback、命名路由、URL 生成、静态文件 sendfile + 304、gzip（客户端支持时）、上传落盘 |
| 中间件 | 四层（路由前 / 全局 / 控制器 / 方法），洋葱模型，实例缓存 |
| 配置 | 类常量 + 环境变量覆盖；读未登记键打 warning（拼错当场发现） |
| 日志 | 通道（app/sql/…）、文件 handler、缓冲 + 停机刷盘、SQL 日志与慢查询阈值 |
| 数据库 | 协程连接池、事务、多 profile、探活、定时收缩、慢查询 |
| ORM | QueryBuilder、Model、关联、预加载、Paginator |
| Schema | 库/表/列/索引元数据，按 MySQL 版本能力分支 |
| Redis | 协程客户端 + 池 + pub/sub（中继用） |
| 缓存 / 会话 | array/file/redis；会话 Cookie 策略、regenerate |
| 校验 / 事件 / 限流 / 验证码 | 18 条规则；类型化事件；固定窗口 + 429；SVG 图形与算术验证码 |
| 长连接 | WebSocket（同端口、心跳、连接注册表、跨副本广播）、SSE（心跳、断线、中继）、原生 TCP（line / length_prefix 拆帧） |
| 运维 | `/doctor` 运行时自检、定时任务、`max_request` 回收、优雅停机 |

## 7. 部署与构建

四个 Docker target，按需组合：

| target | 用途 | 成本 |
|---|---|---|
| `toolchain` | PHP ZTS+embed、PHPX、phpy、`tpc` 编译器 | 首次约 1 小时，之后走缓存 |
| `builder` | `composer install` + `tpc` 编译，产物落 `/out/typephp-app` | 命中缓存约 44 s |
| `runtime`（默认） | 源码 + Swoole 官方镜像，master/worker | **约 10 s** |
| `runtime-aot` | 私有 PHP + 原生二进制 | 命中缓存约 55 s |

两条编译管线**互不共用产物**：

- `docker compose up -d --build app` → 产物只进镜像 `/app/typephp-app`，宿主看不到，`dist/` 仍为空是正常的。
- `docker compose --profile aot run --rm dist` → 编译到宿主 `dist/typephp-app-<时间戳>`（二进制约 5.8 MB）。

运行镜像瘦身过的数字：1.13 GB → **210 MB**（去掉用不到的 PHP 运行时，只留 `libphp.so` + `swoole.so` + 二进制）。

## 8. 性能画像

### 8.1 三接口基线（master 模式，4 worker，wrk 同 netns）

| 接口 | 链路 | QPS | p50 | p99 |
|---|---|---|---|---|
| `/api/test/random` | 路由 → 控制器 → JSON | 65,169–67,907 | 0.87–1.00 ms | 5.2–17.1 ms |
| `/api/test/static` | sendfile 直出 615 B | 49,868–50,296 | 1.16–1.19 ms | 4.7–5.4 ms |
| `/api/test/admin` | 池 → PDO → MySQL 单行 | 11,853–11,916 | 4.6–4.9 ms | 22.3–26.0 ms |

### 8.2 钱花在哪

- `random` 单请求 14.7 µs、`static` 20 µs、`admin` 84 µs——admin 贵 5.7 倍，且 p99 是 p50 的 5 倍，是典型排队曲线。
- 一次空的 MySQL 往返（docker bridge）就是 **74 µs**，SQL 本身只占 30–77 µs。`admin` 的天花板 ≈ 12k 是 MySQL 往返决定的，加 worker / 加协程都不动它。
- 压测时 app 135% CPU、mysql80 122% CPU，两边一起吃满 2.5 核——**MySQL 是并列瓶颈**。

### 8.3 三个反直觉的实测结论

1. **OPcache JIT 是负优化**：三个 PHP 栈下线 17%–22%。协程切换让 JIT 编译产物频繁失效，短请求路径又吃不到热点收益。已从全部栈移除。
2. **`reuse_port` 测不出效果**：机制上有效（容器内能看到多条 LISTEN），但批次噪声完全覆盖差异（同配置两次 true 之间差 13%–44%）。保留无害，不计入优化项。
3. **连接池确实在复用**：laravel-go 19.3 万请求只新建 20 条连接（建连率 0.01%，MySQL 侧 0 个新线程）；typephp 27.8 万请求建连 103 次（0.04%）。把 `DB_MAX_CONNECTIONS` 从 2 调到 100 重测，rps 与活跃连接数完全不变。

## 9. 边界：它不适合做什么

| 边界 | 原因 / 替代 |
|---|---|
| 运行期容器、反射注入、注解扫描 | AOT 下不可用；用构建期 Wire 生成显式 `new` |
| 配置 `return [...]`、运行时 include 插件 | 全局作用域只允许声明；`include` 拿不到调用者上下文 |
| 服务端模板渲染 | 框架只输出 JSON / 静态文件；`extract()`、动态变量不可用 |
| ZTS 线程模式 | AOT 单堆，跨线程必踩堆（§20） |
| 任意 Composer 包 | 必须过 `tpc` 编译；不满足只能走 `embedded-files`，且主链路不许依赖 |
| 用 Eloquent / 魔术方法 ORM | 动态属性与方法名走 Zend 回退、无原生优化；本项目 ORM 自研 |
| 极长连接、海量在线 | WS 每连接占一个协程（阻塞 `recv()`），连接数受内存与 `max_coroutine` 约束 |
| 用应用框架扛静态资源 | 交给 Nginx / CDN，六栈的 static 都只有 15k–24k |

## 10. 快速开始

```bash
# 起服务（含 MySQL 8.0 + Redis 7）
docker compose up -d --build app

# 自检
curl -s http://localhost:9501/doctor
curl -s http://localhost:9501/api/test/random
curl -s http://localhost:9501/api/test/admin      # 依赖 mysql80，首次启动自动建表灌种子
curl -s http://localhost:9501/api/test/static

# 开发期（PHP 内置服务器，不需要 Docker）
php -S 127.0.0.1:8080 start.php

# 编译成原生二进制 → dist/typephp-app-<时间戳>
docker compose --profile aot run --rm dist

# 门禁（本地等价 CI）
pwsh -NoProfile -File scripts/gate.ps1 -DualDb
```

CI 分两块：`static`（composer validate / 依赖方向 / 配置键 / 代码风格 / 自检）与 `phpunit`（MySQL 5.7 + 8.0 双库矩阵）；镜像冒烟放在 self-hosted 上手动触发。仓库当前 18 个包各有 `tests/`，合计 460+ 个测试方法。

## 11. 延伸阅读

| 想了解 | 看 |
|---|---|
| 编码铁律与组件包规范 | `docs/开发与组件规范.md` |
| 进程模型怎么选、踩过哪些坑 | `docs/Swoole多核与进程模型.md` |
| AOT 编译链路与兼容性清单 | `docs/AOT二进制编译.md`、`docs/AOT兼容性检查清单.md` |
| Docker 构建/运行/反代 | `docs/Docker运行说明.md`、`docs/nginx反向代理部署.md` |
| 单测/冒烟/压测/门禁手册 | `docs/测试与压测手册.md` |
| 六框架横向对比 | `docs/六框架压测白皮书.md` |
| 容器后端怎么选 | `docs/容器虚拟化后端选型报告.md` |
| 任务拆解与实施进展 | `docs/TypephpSkeleton框架基础建设.md` |

> 注意：`docs/框架说明-完整版.md` 是拆分 CMS 业务前的历史文档（含已归档的接口表），当前骨架的接口与目录以仓库根 `README.md` 为准。
