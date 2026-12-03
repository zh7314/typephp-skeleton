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

### P0-1 `admin.token` 加索引（真问题）

`docker/mysql80-init/01_admin.sql` 里 `admin` 只有 `PRIMARY KEY (id)` 和 `UNIQUE KEY (username)`，
`token` 列没有索引。而**每个后台请求**都走 `WHERE token = ?` —— 现在是 9 行无感，
一旦账号上百就是每请求一次全表扫。

```sql
ALTER TABLE typephp_cms.admin ADD KEY idx_token (token);
```

种子 DDL 与现网两个库都要加（与 §10.59 给日志表加 `idx_create_at` 是同一类事）。

### P0-2 权限映射进程内缓存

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
