# TypePHP 接口延迟优化：从《webman 延迟优化最佳实践》里能用的部分

> 对应文档：`docs/webman-latency-best-practices.md`（写给 webman/Workerman 项目的）
> 本篇只回答一个问题：**同一个目标架构下，那份文档哪些能直接搬、哪些搬过来是错的、哪些本项目已经做完了。**
> 结论以当前代码为准，每个判断都给了文件与行号，方便复核。

---

## 0. 结论先行

那份文档约 60% 的篇幅在解决「webman 从 Select 循环切到 Swoole 协程」——**TypePHP 天生就是这个形态**，
§1（镜像）、§2（事件循环）、§3.1（进程数/reusePort）、§3.2（连接池）整段跳过。

真正有迁移价值的是它自己标注的「★ 与驱动无关」部分：热路径 SQL、索引、日志出响应路径、
协程避坑清单、压测口径。按这些逐条核了一遍本项目，**查出一个真问题：`admin.token` 没有索引**。

---

## 1. 对照表：哪一章能直接用

| 原文 | 对 TypePHP | 依据 |
|---|---|---|
| §1 换 `phpswoole/swoole` 镜像 | **不适用** | 运行镜像是 `ubuntu:22.04` + AOT 二进制（`Dockerfile` 阶段 2），运行期没有 PHP 解释器 |
| §1.3 opcache / JIT / `validate_timestamps` | **不适用** | 代码在编译期已变成机器码，没有 opcache 这一层 |
| §2 显式配 `event_loop => Swoole` | **已完成**（且无需配置） | 直接用 `Swoole\Coroutine\Http\Server`，不存在 Workerman 的 Select 循环 |
| §2.3 `SWOOLE_HOOK_ALL` 存量代码自动协程化 | **已完成** | `HttpServer.php:58` `Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL])` |
| §3.1 进程数下调 + `reusePort` | **已完成** | entrypoint `WORKERS=auto`（min(nproc,4)）+ `SO_REUSEPORT`；T2 补了崩溃自愈（§10.60） |
| §3.2 连接池调参 | **已完成，公式可借用** | `ConnectionPool`（Channel，min 4 / max 32，`timeout_seconds=5`）；4 副本 → 上限 128 连接 |
| §4 `controller_reuse => true` | **可借鉴，但不是配置** | 本项目每请求 `new $class()`（`ControllerInvoker.php:47`），没有这个开关 |
| §4 session / 静态资源 | 部分适用 | API 链路不碰 session；静态文件走 `StaticFile`，生产建议 nginx 直出 |
| **§5 热路径** | **★ 最有用** | 见第 2、3 节，直接命中本项目 |
| §5.4 predis → phpredis | **不适用** | 自研 RESP 客户端（`Redis\Redis`），本身跑在 Swoole 协程 socket 上 |
| §5.5 日志「先 INSERT 再 UPDATE」 | **已是一级**，还能到二级 | `AdminLogService::write()` 就是单条 INSERT，但仍在响应路径上 |
| §5.6 `Workerman\Coroutine\Parallel` | **缺这个工具** | 本项目没有 Parallel 抽象，需要的话用 `Coroutine\WaitGroup` 自己包；当前无多源聚合场景，不急 |
| **§6 协程避坑** | **★ 已逐条扫过** | 见第 4 节 |
| **§7 数据库** | **★ 有用，且有发现** | `admin.token` 缺索引；`ATTR_PERSISTENT` 正确地没有设 |
| §8 nginx 前置 | 可选 | 现在是 compose 直接暴露 8080，生产建议加；keepalive 对 JSON 接口省 0.5~2ms |
| §9 压测口径 | **可直接用** | `QueryLogger` 已经能数每请求 SQL，接上即可 |

---

## 2. 现状实测：一个 CMS 请求到底跑几条 SQL

看 `AdminDispatchController::resolve()` 的顺序：

```
1. AdminAuthService::adminByToken()   → SELECT admin WHERE token = ?      （每请求 1 条）
2. AdminLogService::write()           → INSERT admin_log                  （每请求 1 条）
3. PermissionService::check()
     ├─ 超管(is_admin=10)              → 直接放行，0 条
     └─ 普通管理员
          ├─ permissionIds()          → SELECT admin_group WHERE id IN (...)      （1 条）
          └─ paths($ids)              → SELECT admin_permission WHERE id IN (...) （1 条）
```

| 角色 | 每请求 SQL | 说明 |
|---|---|---|
| 超管（admin） | **2** | token 查询 + 日志写入 |
| 普通管理员 | **4** | 多两次权限表查询 |

单个请求看不算多，但前端一个页面会连发「列表 + 分类树 + 配置」好几个请求，
**同一份权限映射被重复查了 N 次**——这正是原文 §5.2/§5.3 说的场景，而且本项目的权限表很小
（`admin_permission` 33 行、`admin_group` 5 行、`admin` 9 行），是进程内缓存的理想对象。

---

## 3. 可落地项（按收益/成本排序）

### P0-1 `admin.token` 加索引（真问题，已实施）

`docker/mysql80-init/01_admin.sql` 里 `admin` 只有 `PRIMARY KEY (id)` 和 `UNIQUE KEY (username)`，
`token` 列没有索引。而**每个后台请求**都走 `WHERE token = ?` —— 现在是 9 行无感，
一旦账号上百就是每请求一次全表扫。

```sql
ALTER TABLE typephp_cms.admin ADD KEY idx_token (token);
```

种子 DDL 与现网两个库都要加（与 §10.59 给日志表加 `idx_create_at` 是同一类事）。

### P0-2 权限映射进程内缓存（已实施）

原文 §5.3 的 `PermissionCache` 思路可以直接搬，但**键必须包含角色**，否则会串号：

- 缓存 `permissionIds($admin)`（组 → 权限 id）与 `paths($ids)`（id → path）两级结果；
- TTL 60s，无需跨进程一致（改权限 60s 内生效，可接受）；
- 写路径要 flush：`adminGroup/save`、`adminPermission/save` 之后清空，否则要等 TTL。

预期：普通管理员从 4 条降到 2 条（token + 日志），且列表页连续请求全部命中缓存。

⚠️ 原文 §5.3 的警告在 AOT 下同样成立且更狠：**静态变量是进程级共享，只能放只读/只增数据**。
权限映射是只读快照，可以；任何「当前请求是谁」都只能走 `$request`，不能进静态。

### P0-3（可选）操作日志出响应路径

`AdminLogService::write()` 是同步 INSERT，位置在权限判断之前（故意的：被拒请求也要留痕）。
下一步按原文 §5.5 的二级做法：`lpush` 到 Redis list，由 Timer 批量 `lpop` 落库。
收益是响应路径少一次写库往返；代价是多一条异步链路要观测，不急可以先不做。

### P1-1 控制器实例复用

`ControllerInvoker` 每请求 `new $class()`。本项目控制器全部无状态（只接收 `$request` 参数），
按类缓存实例是安全的，省一次分配 + 构造。

⚠️ 前提要写成规矩：**控制器不得持有请求级成员属性**，一旦有人加了 `private array $cache = []` 就会跨请求串号。

### P1-2 列表只取需要的列

`AdminResource::listColumns()` 默认 `['*']`。CMS 契约要求整行回给前端（编辑弹窗要回显），
所以只在明确知道用不到大字段（`news.content`、`request_log.data`）的列表上裁，别全局改。

### P2-1 日志表按月分区

现在靠 `LogPruner` 到水位后 `DELETE`（§10.59）。分区（`PARTITION BY RANGE (TO_DAYS(create_at))`）
是更彻底的方案：删旧数据变 `DROP PARTITION`，不产生 binlog 洪峰。代价是 DDL 复杂、MySQL 5.7 上要关外键约束，
当前数据量（`admin_log` 几百行）完全不急。

### P2-2 nginx 前置 + upstream keepalive

现在是 compose 直接映射 8080。生产建议 nginx 终止 TLS、接静态文件、`keepalive 64`。
`max_idle_time=60` 已经是给 keep-alive 留的（`ListenConfig.php:57`）。

### P2-3 每请求 SQL 条数进监控

`QueryLogger::fromConfig()` 已经在记 SQL。加一个按请求聚合的计数器，把「动态接口 ≤ 3 条」作为健康线，
挂在 `/doctor` 或 `monitor/overview` 上——这是原文 §9 第 3 条，本项目有现成钩子。

---

## 4. 协程避坑清单（对本项目逐条扫过）

| 坑 | 本项目情况 | 结论 |
|---|---|---|
| `exit()` / `die()` | `app/`、`support/` 全扫，**0 处** | 安全；以后加调试助手别用 `die` |
| `exec/system/shell_exec/proc_open` | **0 处** | 安全（这类不会被 hook，会卡死整个进程） |
| `pcntl_*` | AOT 产物里没有 pcntl，**0 处** | 天然规避 |
| 请求级状态放静态变量 | 现有静态都是进程级设计：`ConnectionPool::$pools`、`RegistryHolder`、`LoggerFactory` 的 handler 表 | 保持这条线；权限缓存只能放只读快照 |
| 静态缓存无界增长 | 目前没有进程内业务缓存 | 加 P0-2 时必须有 TTL + 有界（33 行/5 组，天然有界） |
| CPU 密集独占进程 | 上传做了图片内容嗅探（`getimagesize`），属轻量 | 大图处理（缩略图/转码）要走队列，不要放请求路径 |
| reload 语义 | **没有 reload**：改代码 = 重建镜像 + 重启容器 | 进程内缓存的失效靠重启，所以 TTL 要短（60s 级） |
| Composer 包兼容 | core 全自研，外部依赖只有少量工具包 | 风险低 |

---

## 5. 压测口径（照原文 §9，换成本项目的命令）

```bash
# 基线：带 token 的列表接口，注意本机 curl 要 --noproxy
wrk -t4 -c64 -d30s --latency \
  -H "X-Token: <token>" \
  -H "Content-Type: application/json" \
  -d '{"page":1,"pageSize":10}' \
  http://127.0.0.1:8080/api/admin/news/getList
```

关注 P50/P99、错误数、每请求 SQL 条数、`/doctor` 的 `workers.alive`（应恒为 4）。

**纪律**：一次只上一项，前后同一口径对比。P0-1（索引）和 P0-2（缓存）不要一起上，否则归因不了。

---

## 6. 明确不要照搬的

- **`FROM phpswoole/swoole:...`**：会丢掉 AOT 的全部意义，运行镜像必须是「二进制 + 系统库」。
- **opcache / JIT / `validate_timestamps`**：编译期的事，运行期没有这些开关。
- **`php start.php reload` / `php start.php status`**：没有这个命令体系；等价物是 `docker compose up -d --build app` 与 `/doctor`。
- **`'controller_reuse' => true`**：配置项不存在，要复用得在 `ControllerInvoker` 里自己实现。
- **`REDIS_CLIENT=phpredis`**：本项目用的是自研 RESP 客户端，换扩展等于推翻现有实现。

---

## 7. 一句话优先级

**先加 `admin.token` 索引，再缓存权限映射，再谈日志异步；其余都是锦上添花。**
前两项加起来大约半天，能把普通管理员的每请求 SQL 从 4 条压到 2 条，且不动任何对外契约。

补充（第 8 节核查后的修正）：**§8.2 的 LogPruner 出请求路径应该排在最前**——它改动最小
（一段 1/200 的代码挪进已有的 TimerService），但直接把 P99 的那根尖刺削掉。

---

# 第二部分：项目自身（与上面那份 webman 文档无关）

以下是在读代码过程中查出来的、属于本框架/本 CMS 自己的延迟成本，按「收益 / 改动成本」排序。
每条都给了文件与行号，判断标准和第一部分一致：能不能落到请求路径上的「往返次数」和「不可抢占的 CPU」。

## 8. 项目自身的优化点

### 8.1 日志写在响应路径上（P0）

前台开放接口（`app/middleware/ApiLogMiddleware.php`）每个请求做两次 DB 写：

- `begin()`（:62）`INSERT request_log` 拿自增 id；
- `finish()`（:91）`UPDATE request_log SET data, return_at WHERE id`。

`finish` 在 `process()` 返回前执行（:36-38），而响应真正写出发生在更外层的
`HttpServer::dispatch()`——也就是说**用户要多等一次 UPDATE 的往返**才看到响应。
两次写各是一次 `prepare` + `execute`，合计 4 个网络来回。

后台（`app/Service/Cms/AdminLogService.php:105`）是单条 INSERT，位置在权限判定之前（故意的，
被拒请求也要留痕），所以是 1 次写、2 个来回。

改法（**已实施，且第一条被证伪**）：

1. ~~最小改动：把 `finish()` 塞进协程 defer~~ —— **AOT 下不可用**。实测 `Swoole\Coroutine::defer()`
   会让 worker 以 rc=255 静默退出（`entrypoint` 日志里能看到 `worker #N exited rc=255`，
   与 `Swoole\Timer::tick` 是同一类问题），且 defer 从未执行，日志行停在 `return_at = NULL`。
2. **实际采用**：请求侧只在内存里攒快照，响应回来时**一次 INSERT 写完整行**
   （`params` / `data` / `return_at` / `duration_ms` 一起写）。往返从 4 个降到 2 个，
   也不再需要「先 INSERT 拿 id 再 UPDATE」。
3. 想彻底移出响应路径，只剩 Redis 缓冲 + TimerService 批量落库这条路（未做，列为后续）。

原文 §5.5 批评的「先 INSERT 拿 id 再 UPDATE」在本轮已经消除。

### 8.2 LogPruner 落在请求里，制造 P99 尖刺（P0，已实施）

`LogPruner::maybePrune()` 以 1/200 的概率在**请求内部**执行：两张表各一次 `COUNT(*)`，
超水位再 `DELETE ... LIMIT 500`。单次成本 5–20ms，1/200 的触发率正好压在 P99 上。

它注释里「`Swoole\Timer::tick` 在 AOT 下不可用」的理由成立，但项目自己的 `TimerService`
（`vendor/typephp-skeleton-core/server/src/Timer/TimerService.php`，50ms 轮询的调度协程）
正是为绕开它写的。本轮新增 `app/Timer/MaintenanceTimers.php`，在 `Kernel::serve()`
里注册每分钟一次的 `sweep()`；`maybePrune()` 保留为 `timer.enabled=false` 时的兜底。
清理成本从此与请求路径无关。

### 8.3 `AdminInput::params()` 每次调用都重新解析 JSON（P1，已实施）

`support/AdminInput.php` 的 `params()` 原来没有任何缓存：每次调用都 `json_decode` + 递归 `flatten`。
而调用点很密：

- `MonitorController::handle` 一个请求里调了 12 次（`AdminInput::int/get`），即同一份 body 被解析 12 次；
- 登录接口 5 次；留言提交 5 次；
- 后台每个资源请求：`AdminResourceController` 一次 + `AdminLogService` 一次。

本轮在 `Request` 上加了惰性缓存：`jsonBody()`（原始结构）与 `flattenedJsonBody()`（压平结果），
`AdminInput::params()` 改为调用后者。同一请求内无论取多少次参数，body 只解析一次。

### 8.4 压缩是同步 CPU，阻塞整个进程（P1，已把阈值提到 8KB）

`SwooleResponseWriter::shouldCompress()` 只要响应 ≥1KB 且有 `Accept-Encoding: gzip` 就
`gzencode(level 5)`。这是纯 CPU、不可抢占：一个 100KB 的 JSON（news 列表带 `content`
很容易到这个量级）压缩要 1–3ms，这 1–3ms 里**同进程的其他协程全部停摆**。

本轮把阈值从 1KB 提到 8KB（`COMPRESS_MIN_BYTES = 8192`）：小 JSON 压缩的收益抵不上 CPU。
生产环境仍建议把压缩交给前置 nginx（`gzip on; gzip_types application/json;`）后关掉应用层压缩。

### 8.5 每条 SQL 两个网络往返（P2）

`DB::select/execute/insert`（`vendor/typephp-skeleton-core/database/src/DB.php:87/102/120`）每条都
`$pdo->prepare($sql)` 再 `execute()`。`ConnectionFactory` 没开 `ATTR_EMULATE_PREPARES`，
所以 PDO 走服务端预处理：`COM_STMT_PREPARE`（1 个来回）+ `COM_STMT_EXECUTE`（1 个来回）。

本地容器 RTT 约 30–100µs，跨主机 0.2–1ms。以每请求 2 条 SQL 算，多花 0.1–0.4ms。

改法：在连接池那一层按 `sql` 缓存 `PDOStatement`（statement 绑定连接，连接归还后仍可用）。
风险是游标状态（必须 `fetchAll` 取完、不残留 `closeCursor` 问题），收益是每条 SQL 省一个来回。
优先级低于「减少 SQL 条数」——**先把 4 条压到 2 条，再考虑每条省半个来回**。

### 8.6 分页无条件 count（P2，已实施）

`Builder::paginate()` 原来先 `COUNT(*)` 再取页。首页（`page=1`）返回的行数小于 `pageSize` 时，
`total` 就等于行数——`OFFSET 0` 下这个推论严格成立。本轮改成「先取页，首页不足一页则免 count」，
大表首页从两条查询降到一条；`page>1` 或刚好满页时仍走 count。

### 8.7 列表 `SELECT *` 带长字段（P2，受前端契约限制）

`ResourceService::listColumns()`（`app/Service/Cms/ResourceService.php:181`）默认 `['*']`，
news/product/video 的列表会把 `content`、`pics`、`seo_*` 整行吐回来。一页 10 条可能 100KB+。

**但不能直接裁**：`admin_ui` 的编辑弹窗不请求详情，而是 `setData(row)` 把列表行灌进表单
（代码注释 :174-176 已经把这个坑写清楚了）。要裁必须同时让前端编辑改走 `getOne`——
那是前端改动，按「不要动前端」的约定先记在这里。

### 8.8 连接池余量只够再加一个副本（P2，已降到 24）

`database.pool_max` 原来是 32，4 副本 = 128 条常驻上限，而 MySQL `max_connections` 默认 151。
扩到第 5 个副本就是 160，直接顶爆。本轮把 `POOL_MAX` 降到 24（4×24=96、5×24=120），
并在 `Config\Database` 的注释里写清了这条容量约束。

### 8.9 监控页自己是最重的页面（P2，已实施）

`MonitorService::overview()` 每 30 秒被前端刷一次，每次跑：

- `SHOW GLOBAL STATUS` + `SHOW VARIABLES`（各几百行，PHP 侧还要 `keyValue()` 逐行搬）；
- `information_schema` 大小统计 + `SELECT VERSION()`；
- 11 个子查询的 `businessInfo()` + `content_trend` 的 `news`/`message` 联合聚合；
- `slowInfo()` 对 `request_log` 三次 `TIMESTAMPDIFF` 聚合（**函数列无法走索引，全表扫**）；
- 两次 `glob` 目录统计 + `disk_free_space`。

本轮两处都改了：

1. `overview` 结果在进程内缓存 15s（前端 30s 一刷，等于每次刷新最多算一遍）；
2. `request_log` 增加 `duration_ms` 列（在 `ApiLogMiddleware` 写 `return_at` 时一并算好），
   `slowList` / `slowInfo` / `cleanSlow` 全部改按这一列过滤，`TIMESTAMPDIFF` 从查询里彻底消失；
   列上带 `idx_duration_ms` 索引。

### 8.10 已经做得好的，不要再改

避免以后有人「优化」回去：

- 路由：静态路由 O(1) 数组索引，动态路由按首段分桶（`RouteCollector.php:29` 注释里有实测：
  5000 条线性扫 30ms/次，分桶后 <1µs）；
- 中间件实例进程内缓存（`MiddlewareResolver.php:32`），每请求只做数组拼装；
- 控制器签名反射按 `类::方法` 缓存（`ControllerInvoker`）；
- 静态文件：无扩展名的路径直接短路，不做 `realpath` + `stat`（`StaticFile.php:43`）；
- 连接池**不在每次借出时 ping**、不设 `ATTR_PERSISTENT`：每条 SQL 多一次 RTT 是负收益。
  只有「空闲超过 `pool_probe_seconds`（默认 30s）的连接」才探活，见 §10.2；
- `HttpServer::dispatch` 只在 `compression` 开启时才读 `accept-encoding`。

---

## 9. 本轮实施记录

按优先级落地了 6 组改动，全部在 `scripts/gate.ps1 -DualDb` 下验证过。

| 改动 | 文件 | 效果 |
|---|---|---|
| `admin.token` 索引 | `docker/mysql80-init/02_cms.sql`、`scripts/db-migrate.ps1` | 后台每请求的 token 查询不再全表扫 |
| 权限映射缓存（TTL 60s，写后 flush） | `app/Service/Cms/PermissionService.php`、`ResourceService.php` | 普通管理员每请求 SQL 4 → 2（缓存命中时） |
| 请求日志「两次写」→「一次写」 | `app/middleware/ApiLogMiddleware.php` | 每请求 DB 往返 4 → 2 |
| 日志清理迁定时器 | `app/Timer/MaintenanceTimers.php`、`LogPruner.php`、`Kernel.php` | P99 尖刺从「1% 的请求」移到「每分钟一次」 |
| 请求体解析缓存 | `Request::jsonBody/flattenedJsonBody`、`support/AdminInput.php` | 监控页单请求 12 次解析 → 1 次 |
| 压缩阈值 1KB→8KB | `SwooleResponseWriter::COMPRESS_MIN_BYTES` | 小响应不再为省几百字节付 1ms CPU |
| 首页免 count | `orm/src/Query/Builder.php::paginate` | 列表首页查询 2 → 1 |
| 连接池 32→24 | `config/Database.php` | 4 副本 96 连接，留出第 5 个副本的余量 |
| 监控缓存 + `duration_ms` 列 | `MonitorService.php`、`ApiLogMiddleware.php`、`02_cms.sql`、`db-migrate.ps1` | 监控页最多 15s 全算一次；慢请求查询可用索引 |

**没做的两项，以及原因**：

- **SQL 语句缓存（8.5）**：每条 SQL 省一个往返（0.1–0.4ms），但 `PDOStatement` 绑定连接的
  游标状态很容易在池化下出错。先把 SQL 条数降下来更划算，这项留到有压测数据再说。
- **列表裁 `content`（8.7）**：前端编辑弹窗依赖 `setData(row)` 回填，裁列必须同时改前端，
  按「不动前端」的约定不做。

**一个被证伪的方案**：`Swoole\Coroutine::defer()` 在 AOT 下会让 worker 以 rc=255 退出，
和 `Swoole\Timer::tick` 是同一类问题。别把它当成「把副作用挪到响应之后」的通用手段。

**现网数据库补丁**：`pwsh -NoProfile -File scripts/db-migrate.ps1`（幂等，mysql80 / mysql57 都跑）。
新建的库由 `02_cms.sql` 直接带上索引和列，不需要再补。

---

## 10. 第二轮：对标 webman / hyperf 的实现差距

对照 `webman-2.2.3`（`workerman\webman-framework`、`webman\redis`）与 `hyperf-3.2.5`
（`hyperf\pool`、`hyperf\db-connection`、`hyperf\redis`）的源码逐项核对后的结论：
**路由/配置/中间件实例/控制器签名这些骨架已经预编译的部分没有明显浪费**，
差距集中在「连接池生命周期」和「响应体零拷贝」两块。本轮把这 4 + 4 项做完，并补了 `max_request`。

### 10.1 静态文件改 sendfile（P0）

原来 `StaticFile::response()` 是 `file_get_contents()` + `$res->end($body)`：1MB 的文件就是
1MB 的 PHP 堆分配 + 一次用户态拷贝，并发上来先打满内存带宽。

现在 `Response` 多了一个 `?string $file`：

- `StaticFile` / `Response::file()` 只给**路径**，body 留空；
- `SwooleResponseWriter::write()` 见到 `file` 就 `$res->sendfile($path)`，内核在 socket 上直传；
- 两者与 gzip 天然互斥：`shouldCompress()` 看的是 body 长度，文件响应 body 为空，恒不压缩
  （压缩本来也必须把内容读进内存，不可能零拷贝）；
- `php -S` 开发期没有 sendfile，`Kernel::handleHttpRequest()` 退化成 `readfile()`。

顺带两个小优化：根目录 `realpath()` 从「每请求一次」改为「构造期一次」；`filesize()+filemtime()`
两次 `stat` 合成一次 `stat()`；扩展名 → MIME 按扩展名缓存。

对照组：webman `Response::withFile()` → workerman sendfile；hyperf `Response::sendfile()`。

### 10.2 连接池借出前探活（P0）

**这是本轮最有价值的一条。** 原来 `ConnectionPool::get()` 只判断 `$pdo instanceof PDO` 就借出，
而 MySQL `wait_timeout`（默认 28800s）到点是**服务端单方面**断开的：池里躺着的就是死连接，
借出去执行第一条 SQL 抛 `MySQL server has gone away`，`DB` 虽然会 `discard()`，
但**这次请求已经 500 了**，没法重试。

现在的策略是**懒探活**：

- 每条连接记 `lastUsedAt`（`spl_object_id` → 时间戳）；
- 借出时如果空闲时长 > `database.pool_probe_seconds`（默认 30s），先 `SELECT 1`；
- 探活失败 → **就地换一条新连接**（`total` 槽位不变），对调用方完全透明，不会变成 500；
- 刚归还的连接（毫秒级间隔）不探——每次 borrow 都 ping 等于每条 SQL 多一次 RTT。

Redis 同构，探活用 `ping()`（`RedisConnection::isAlive()` 本来就有）。

对照组：webman/redis `setHeartbeatChecker(PING)` + `heartbeat_interval=50`；
hyperf `Pool\Connection::check()`（按 `max_idle_time` 判死）+ `getConnection()` catch 后重试一次。

### 10.3 连接池空闲收缩（P0）

池原来只涨不缩：一次突发把 24 条全建出来，之后一直挂着，4 副本就是 96 条常驻连接白占
MySQL 的连接数和内存。

`ConnectionPool::sweep()` / `RedisPool::sweep()`：非阻塞抽干空闲队列 → 逐条判断
「空闲超过 `pool_max_idle_seconds`（默认 120s）且 total > pool_min」→ 关掉，新鲜的放回。
抽干期间 `total` 不变，别的协程最多在 `pop` 上等一个微秒级窗口，不需要额外锁。

触发方式：kernel 在 `TimerService` 上注册 `pool.sweep`（30s 一次）。**没有新起协程**——
多一个常驻协程会让 `Co\run` 在 `shutdown()` 后不返回（见 10.5 的坑），而且停机时要单独停它。
代价是 `Config\Timer::ENABLED` 的语义变了：它现在只管业务 demo 任务，调度协程本身始终在跑。

### 10.4 `package_max_length` / `buffer_output_size`（P0）

`ListenConfig::toServerSettings()` 原来只给 4 个键，Swoole 的这两个值都是默认 **2MB**：
上传超过 2MB 会被**连接层直接断开**（业务代码看不到请求，也不会有 413），大响应还要多走临时文件。

现在显式配到 8MB（`Config\Server::PACKAGE_MAX_LENGTH` / `BUFFER_OUTPUT_SIZE`），并在启动日志里回显。
注意这是「三层里最短的板」：网关/前端的上传限制要一起调。

### 10.5 `max_request`（P2，本轮唯一做的 P2）

常驻进程的 PHP 堆只涨不还（碎片、循环引用、第三方静态缓存）。`Config\Server::MAX_REQUEST`
（默认 200000，0 = 关闭）到点后走**同一条优雅停机路径**：停止 accept → 等在途排空 →
关长连接 → `shutdown()` → `exit(0)`。entrypoint 把 **rc=0 认成「主动回收」**，
直接补位、不计崩溃预算、不退避（`restarts` 与 `recycles` 分开计数，`/doctor` 都能看到）。

两个坑，都写进注释了：

1. **`shutdown()` 之后 `start()` 不会自己返回**。实测 drain 打印 `drained` 后进程仍挂着，
   只是不再 accept，端口被 docker-proxy 接住，后续请求全部挂起、槽位永远不补位。
   所以主动回收必须显式 `exit(0)`。
2. **回收不能计入崩溃预算**。4 副本同时回收，在「60s 内 3 次」的窗口里会被判成连续崩溃，
   容器直接 exit 1。entrypoint 用退出码区分：rc=0 是回收，其余是崩溃。

实测（`TYPEPHP_SERVER_WORKERS=1 TYPEPHP_SKELETON_SERVER_MAX_REQUEST=3`）：

```
serve: max_request reached (3/3), recycling gracefully
shutdown: draining (inflight=0) → shutdown: drained (inflight=0)
[entrypoint] worker #1 recycled gracefully (rc=0), restarting slot
serve: listening on 0.0.0.0:8080 ...
```

连续 8 个请求全部 200，`/doctor` 的 `workers` 为 `{"restarts":0,"recycles":2,...}`。

### 10.6 P1 四项微优化

| 项 | 做法 | 说明 |
|---|---|---|
| 中间件链预编译 | `App::chain()` 按 `类::方法\|中间件签名` 缓存已解析实例列表 | 键不含路由参数，条目数 = 路由数；`CHAIN_CACHE_MAX=512` 兜底 |
| 控制器实例缓存 | `ControllerInvoker::controller()` 按类复用 | 代价是契约：**控制器必须无状态**（请求级数据放形参） |
| 请求体惰性化 | `Request::body()` + `RequestBodyProviderInterface`，Swoole 侧实现 `SwooleRequestBody` | 大上传不读 body 就不产生整包拷贝；JSON 解析仍只做一次 |
| 静态文件 root / MIME 缓存 | 见 10.1 | — |

⚠️ **破坏性变更**：`Request::$rawBody` 属性删了（无法惰性化），改为 `Request::body()` 方法。
`jsonBody()` / `flattenedJsonBody()` 内部已改用它，业务侧只读 `post`/`files` 的不受影响。

### 10.7 验证

- `phpunit`：`498 tests / 2467 assertions`（8.0.46）；
- 新增 `database/tests/ConnectionPoolTest.php`（3 例）：**用 `KILL <id>` 真杀连接**，
  证明借出时能换新；`sweep()` 能关到 0、且不低于 `pool_min`；
- 新增 `redis/tests/RedisPoolTest.php`（2 例）：`CLIENT KILL ID` 同法验证；
- `AOT compile`：`Successfully compiled 166 files`；
- 冒烟：`/doctor`、`/api/test/{random,admin,static}` 全 200，`/test/demo.html` 615B + ETag + 304 正常；
- `max_request` 回收链路见 10.5 的实测日志。

---

## 11. 第三轮：Redis 复合命令合成一次往返

### 11.1 先量清楚：一次往返值多少钱

本机 docker 网络到 redis 容器（2026-12-03，`.doubao/bench-redis-pipeline.php`）：

| 场景 | 耗时 |
| --- | --- |
| 单命令往返（裸连接） | 58–73 µs |
| 单命令往返（`Redis::` 门面，含池借还） | 71–83 µs（池 get+put 本身 0.26 µs） |
| 3 条命令顺序 / 一次管道 | 170 µs / 96 µs |
| 10 条命令顺序 / 一次管道 | 576 µs / 75 µs（边际 0.2 µs/条） |

结论：命令本身的协议开销可以忽略，**成本几乎全是往返**。所以优化方向只有两个——减少往返次数，或者把往返合起来。跨机房 Redis（RTT 0.3–0.5 ms）时同样的改法收益放大 4–6 倍。

### 11.2 为什么选 Lua（EVAL）而不是 pipeline

- 限流这类「读 → 判断 → 写」不是批量，而是**复合**：`INCR` 之后要看结果决定是否 `EXPIRE`。pipeline 能把两条命令一起发，但省不掉窗口，逻辑还得回 PHP 再判一次。
- 一次写多命令、读多回复时，中途异常会留半包在连接缓冲里，必须整条连接 `discard`。这个约束交给调用方很容易写错（本项目门面是「每命令借还」，天然不适合）。
- Lua 在服务端一次跑完，**省往返 + 消窗口**，代价是脚本字符串要当常量维护。

### 11.3 改了什么

| 位置 | 改法 |
| --- | --- |
| `redis/src/Redis.php` | 新增 `evalScript(string $script, array $keys, array $args)`，keys 自动过 `redis.key_prefix` |
| `rate-limiter/src/RedisStore.php` | `hit()` / `peek()` 各一段 Lua，**1 次往返**；`hit()` 里 `count==1` 或 `ttl<0` 都补 `EXPIRE` |
| `cache/src/RedisStore.php` | `increment()` 去掉 `GET`：直接 `INCRBY`，只在「值不是整数」时回退 `SET`；`WRONGTYPE` 继续抛 |

限流的原子性顺带修好了：旧实现「`INCR` 之后才 `EXPIRE`」之间进程退出，键会永久没有 TTL（计数永不过期＝把用户永久限死）；现在同一个脚本里完成，这个窗口不存在。

### 11.4 实测对比

`.doubao/bench-redis-hit.php`（旧路径用等价命令序列复现，不是估算）：

| 调用 | 旧 | 新 | 省 |
| --- | --- | --- | --- |
| `RateLimiter\RedisStore::hit()` | 122.2 µs（INCR+TTL） | 71.2 µs（1×EVAL） | 51.0 µs/次 |
| `Cache\RedisStore::increment()` | 130.0 µs（GET+INCRBY） | 60.9 µs（1×INCRBY） | 69.1 µs/次 |

限流是每个受限请求都走的路径，这条改动等于**每请求固定省 50 µs**（跨机房 0.2–0.3 ms）。

### 11.5 没做的，以及为什么

- **通用 pipeline API**：当前请求里能合并的独立命令最多 2 条，收益 80 µs，但要引入连接独占与半包处理；等业务出现「一次读 5+ 个键」再说。
- **DI 容器**：实测每次解析 0.006–0.08 µs（`new` 0.033、反射 0.079、闭包工厂 0.046、单例命中 0.006），一个请求解析 20 个服务 ≈ 1–1.6 µs，**性能上等于没有**。它的价值是装配、生命周期、可替换（测试替身）。而且在 AOT + 协程下有三个坑：反射/注解不可靠、单例持有连接会串协程（与池探活/收缩直接冲突）、请求级作用域清理没有 `defer` 可用。等 Service 数量到几十个再评估，且只能是零反射的编译期注册表。
- **会话的 2 次往返**：读 1 + 写 1 省不掉；跳过写会变成「绝对过期」，语义变了。

### 11.6 验证

- `phpunit`：`504 tests / 2483 assertions`（+6 例）；
  新增用例覆盖：首次 `hit` 当次就带 TTL、无 TTL 键会被补回窗口、缺键 `peek` 为 0、
  `EVAL` 键前缀生效、脚本错误能冒泡到 PHP、`WRONGTYPE` 不被静默覆盖成字符串；
- `AOT compile`：`Successfully compiled 166 files`（Lua 脚本作为 nowdoc 常量，编译无碍）；
- 门禁见 `.doubao/gate-round3.log`。

---

## 12. 第四轮：零反射 DI 容器（A7），先量后做

> **已被 §13 取代**：这一节记录的是「运行时容器」形态（闭包工厂 + 实例表），性能对照仍然有效，
> 但装配方式后来改成了 Wire 形态（生成代码）。保留此节作为对照与「为什么换」的上下文。

### 12.1 先立靶子：容器到底值多少钱

改之前先用微基准把「一次控制器调用」的成本量出来（`.doubao/bench-invoke.php`，20 万次）：

| 项 | 改前 | 改后 |
| --- | --- | --- |
| `ControllerInvoker::invoke()` 平均 | 0.867 µs | 0.876 µs |
| 端到端 p50（单副本 c=4，8000 请求） | 279 / 279 / 281 µs | 277 / 280 / 279 µs |
| 端到端吞吐（同条件） | 13799 / 12522 / 13378 rps | 13878 / 13136 / 13481 rps |

**结论：多一层容器解析的代价是 +9 ns/请求（约 +1% 的 invoke 成本，占一次请求的 0.003%），端到端测不出来。**

### 12.2 对照是怎么做的（避免自欺）

端到端差异只有纳秒级，单跑几次随机性远大于效应量，所以做了双镜像 A/B：

1. 同一容器规格（`TYPEPHP_SERVER_WORKERS=1`，关掉多副本分摊，减少调度噪声），`c=4`；
2. 用 `git worktree` 在 `HEAD`（改前）另建一棵树，`docker build` 出 `app:0.1.0-baseline`；主工作树构建 `app:0.1.0-di`；
3. 两个容器同时挂在 `typephp-skeleton_default`，`a`→`b` 交替各打 3 轮 8000 请求；
4. 只比 p50 与 rps 的中位数：`279 µs` vs `279 µs`，`13378` vs `13481` rps——差异落在同一台 Windows + Docker Desktop 的噪声带（±10%）里。

顺带记录一个坑：`c=50` 的压法在这台机器上波动极大（44k–52k rps），第三轮甚至掉到 32k，**不适合做 1% 量级的对比**；压小并发（`c=4`）反而稳定。

### 12.3 容器长什么样

`kernel/src/Container.php`，只有闭包工厂表 + 实例表，没有反射：

```php
$container->bind(FooService::class, static fn (Container $c): FooService => new FooService($c->get(BarRepo::class)));
$container->get(FooService::class);   // 命中实例表 = 一次数组查找
```

- 未注册的类走无参构造兜底（控制器这类零依赖类不用逐个登记）；
- 构造器有必填参数时抛 `requires constructor arguments; bind it explicitly`，不让调用方去猜 `ArgumentCountError`；
- 实例上限 512，超了整体清空（与控制器缓存同一策略，防动态类名吃内存）；
- `Container::class` 自注册，需要容器的服务可以直接按类型取到同一个实例。

`ControllerInvoker` 原来的 `$controllers` 缓存换成容器：行为不变（控制器仍是进程级单例），但缓存策略、上限、错误信息收敛到一处。

### 12.4 三条硬约束（写进类的注释）

1. **容器里只放无状态服务与池，不放连接**：`PDO` / `RedisConnection` 是单条物理连接，被单例长期持有会跨协程串线，还会和连接池的探活/收缩打架；
2. **请求级数据不进容器**，走形参 `Request`；容器是进程级表，塞请求态就是泄漏；
3. **控制器必须无状态**（原契约不变）。

### 12.5 为什么不是 Laravel 式自动装配

- AOT 下反射/注解不可靠：编译期看不到的类名，运行期也别指望；
- 实测 `new` 0.033 µs、闭包工厂 0.046 µs、单例命中 0.006 µs——自动装配省不下什么，只会把「依赖从哪来」藏进运行时；
- Go 生态的答案也是这个方向：Wire（编译期生成）、`svc.ServiceContext`（手写字段）、GoFrame 的 `g.DB()`（单例门面），运行时反射容器只有 Uber fx/dig 与 Goravel 这类刻意模仿 Laravel 的框架。

### 12.6 验证

- 门禁 11 道全过：`513 tests / 2502 assertions`（双库）、`AOT compile: 167 files`（+Container）、冒烟 `aot ok, 3 endpoints 200, restarts 0`；
- 新增 `kernel/tests/ContainerTest.php`（9 例）：单例语义、工厂依赖链、无参兜底、必填参数报错可读、工厂必须返回对象、`instance()` 优先、`forget`/`reset` 语义、`has`/`ids`；
- 性能对照见 12.1/12.2。

---

## 13. 第五轮：把「零反射容器」改成 Wire 形态（生成代码）

### 13.1 上一轮错在哪

第四轮做的是**运行时容器**：`bind()` 存闭包、`get()` 先查实例表再跑工厂，未注册走无参构造兜底。
它是 GoFrame `gcontainer` / go-zero `ServiceContext` 那一类——**依赖关系存成数据，运行期才解析**。

实测它不慢（+9ns），但它有三个结构性问题：

1. **缺依赖的报错发生在运行期**，而且是第一次请求到那条路由时——不是构建时；
2. 工厂闭包形参是容器，依赖关系只能靠读闭包体，`get()` 拿到的类型是否正确全靠人；
3. 它天生是「惰性」的：构造顺序、构造次数都取决于调用顺序，想静态分析也分析不了。

google/wire 的答案相反：**构建期把图算好，生成一段显式的 `new` 链**，运行期没有容器。

### 13.2 现在的形态

三件套：

```text
app/Wire/Providers.php      手写：一个静态方法 = 一种类型，参数是它的依赖
tools/wire/generate.php     构建期：读 provider + 路由表，算闭包与拓扑序，生成代码
app/Generated/Wire.php      生成物：一串显式 new，最后返回 类名 => 实例 的表（提交进仓库）
```

生成物长这样（骨架当前的真实输出）：

```php
final class Wire
{
    public static function controllers(): array
    {
        $indexController = new \App\Controller\IndexController();
        $adminRepository = \App\Wire\Providers::adminRepository();
        $testController = \App\Wire\Providers::testController($adminRepository);

        return [
            \App\Controller\IndexController::class => $indexController,
            \App\Controller\TestController::class => $testController,
        ];
    }
}
```

规则与 wire 一致：

- **根是控制器**：从 `Config\Route` 注册的 handler 出发做闭包，没被用到的 provider 不进生成物；
- **共享依赖只构造一次**：同一类型在整张表里只出现一次赋值（进程级单例由此而来，不需要再搞实例表）；
- **拓扑序**：依赖先赋值，消费者后赋值；
- **无参类可以省 provider**：直接 `new`，但构造器一旦有必填参数就必须显式声明 provider。

`ControllerInvoker` 因此只剩一次数组读（`$this->controllers[$class]`），`Container` 类与它的 9 个测试一起删掉了。

### 13.3 性能对照

微基准（`ControllerInvoker::invoke()`，20 万次，同机三次取中位数）：

| 项 | 第四轮：运行时容器 | 第五轮：Wire 生成 |
| --- | --- | --- |
| 平均 | 0.887 µs | 0.876 µs |

端到端（单副本 `TYPEPHP_SERVER_WORKERS=1`、`c=4`、8000 请求，两个容器交替各 3 轮）：

| 轮次 | 容器版 p50 / rps | Wire 版 p50 / rps |
| --- | --- | --- |
| 1 | 280 µs / 13413 | 276 µs / 13400 |
| 2 | 279 µs / 13421 | 275 µs / 13695 |
| 3 | 281 µs / 13198 | 276 µs / 13696 |
| 中位数 | **280 µs / 13413 rps** | **276 µs / 13696 rps** |

**结论：省下的是「一次容器查找 + 一次分支」，-4 µs（-1.4%）在噪声带边缘，3 轮方向一致但不值得当作卖点。**
Wire 的价值在别处：依赖错误提前到生成阶段、运行期零反射、装配代码可读、AOT 编译期就能看到全部构造。

### 13.4 生成期就会失败的四类错误

`php tools/wire/generate.php` 会直接退出，而不是留到线上：

| 错误 | 触发 | 报错信息（节选） |
| --- | --- | --- |
| 缺依赖 | 控制器构造器要 `AdminRepository` 但没人提供 | `构造器参数 $adminRepository 需要 App\Service\AdminRepository，但没有 provider 提供它` |
| 成环 | `A → B → A` | `依赖成环：A -> B -> A` |
| 标量参数 | `provider(int $port)` | `参数 $port 是内置类型 int：标量配置请在 provider 方法体里自己读 Repository::get()` |
| 重复提供 | 两个方法都返回同一类型 | `被多个 provider 重复提供` |

门禁新增一道 **`wire generated`**：`php tools/wire/generate.php --check`，生成物和 Providers/路由不一致就直接挂
（等价于 CI 里的 `wire check`），防止「改了 provider 忘了重新生成」上线才发现控制器没登记。

### 13.5 约束

1. **只放无状态服务与池，不放连接**：`PDO` / `RedisConnection` 是单条物理连接，被单例长期持有会跨协程串线，
   还会和池的探活/收缩打架——这条从第四轮延续，换形态不改变物理事实；
2. **请求级数据不进 provider**，走形参 `Request`；
3. **provider 方法体里不要做 IO**：它在 worker 启动时各跑一次，慢查询会拖慢冷启动；
4. **生成物提交进仓库**：线上不跑生成器，AOT 也只认生成后的那份代码；
5. 控制器必须无状态（原契约）。

### 13.6 与 Go 生态的对应

| 做法 | 代表 | 解析时机 |
| --- | --- | --- |
| 生成代码 | google/wire | 构建期（AST 分析 → `wire_gen.go`） |
| 手写字段 | go-zero `svc.ServiceContext` | 写代码时 |
| 单例门面 | GoFrame `g.DB()`、`g.Redis()` | 首次调用（账在库里，不在容器） |
| 反射容器 | Uber fx/dig、Goravel | 运行期 |

骨架现在站在第一列：和 wire 一样，用构建期换运行期的确定性。差别只有一个——wire 解析 Go AST，
这里解析 PHP 反射，但都只发生在构建期，生成的代码里一行反射都没有。

### 13.7 验证

- 门禁 12 道全过：`512 tests / 2507 assertions`（mysql80 + mysql57）、`AOT compile: 169 files`、冒烟
  `aot ok, 3 endpoints 200, restarts 0`；
- 生成器测试 8 例（`tests/WireGeneratorTest.php`）：拓扑序、共享依赖只构造一次、`write`/`isUpToDate`，
  以及缺依赖/成环/标量/默认值/重复提供五类错误的报错内容；
- 性能对照见 13.3。
