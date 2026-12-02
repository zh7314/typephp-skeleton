# typephp-skeleton Docker 运行说明

> 更新时间：2026-12-02　|　compose 文件：`docker-compose.yml`（项目根目录）

## 0. 一条命令验收（E4）

前提：本机 Docker 可用、仓库已检出。脚本在 `scripts/accept.ps1`，验收内容与本文档的启动步骤一致。

```powershell
# 日常回归（镜像已是最新）：起服务 → 等就绪 → 打全部示例端点
pwsh -NoProfile -File scripts/accept.ps1

# 改过源码：先重编 AOT 镜像，再验收
pwsh -NoProfile -File scripts/accept.ps1 -Rebuild

# 模拟全新环境：清数据卷（下次 up 重跑初始化 SQL）+ 重编 + 验收
pwsh -NoProfile -File scripts/accept.ps1 -Fresh

# 只验已经起好的实例（连远程或手工起的服务）
pwsh -NoProfile -File scripts/accept.ps1 -SkipUp
```

脚本做六件事：docker 前置 → `compose up`（自动清理旧 compose 项目留下的同名容器）→ 等 `/doctor` 应答 →
20 个 HTTP 示例端点逐个验 200 + 关键标记 → `/events` 收到 `: connected` → WS 冒烟（握手/welcome/ping-pong/whoami/echo）
与 TCP `ping → pong`。逐项打 `PASS/FAIL` 并输出汇总表，任一失败退出码 1。

2026-12-02 实测：**27 项全绿**（4 副本 AOT 二进制；启动日志含 `serve: ws relay on channel=ws:relay origin=...` 与
`serve: websocket on /ws (same port, heartbeat=15s)`）。

## 1. 服务总览

| 容器 | 端口 | 镜像 | 用途 |
|---|---|---|---|
| `typephp-skeleton-app` | 8080 | `typephp-skeleton/app:0.1.0` | 框架主服务：TypePHP AOT 原生二进制 + Swoole 协程 HTTP 常驻 |
| `typephp-skeleton-mysql80` | 33068 → 3306 | `mysql:8.0` | 联调数据库实例（utf8mb4 + utf8mb4_general_ci） |
| `typephp-skeleton-demo` | 9501 | `phpswoole/swoole:php8.4-alpine` | Swoole 协程基线验证（M0 spike：协程 HTTP + PDO hook） |

另有一次性编译服务 `builder-glibc`（`typephp-skeleton/builder:0.1.0`），不随 `up` 启动，仅用于 `docker compose run --rm builder-glibc` 手动出 dist/ 便携包。

## 2. 常用命令

### 2.1 启动

```bash
# 启动全部服务（首次会自动 build app；mysql80 首次建卷时自动执行初始化 SQL）
docker compose up -d mysql80 app skeleton-demo

# 只启动某几个
docker compose up -d mysql80
docker compose up -d app

# 改代码后重新编译 app（AOT 编译 + 打包 + 换运行镜像，再启动）
docker compose build app && docker compose up -d app

# 前台启动（看实时日志，Ctrl+C 退出）
docker compose up mysql80 app skeleton-demo
```

### 2.2 关闭 / 重启

```bash
# 全部停止（容器保留，数据卷保留，下次 up 秒起）
docker compose stop

# 全部停止并删除容器（数据卷仍保留）
docker compose down

# ⚠️ 连数据卷一起删（mysql80 数据清空，下次 up 会重新执行初始化 SQL）
docker compose down -v

# 重启单个 / 全部
docker compose restart app
docker compose restart

# 暂停 / 恢复（不杀进程，恢复更快）
docker compose pause
docker compose unpause
```

### 2.3 状态 / 日志 / 排查

```bash
docker compose ps                        # 容器状态
docker logs -f typephp-skeleton-app      # 实时日志（app）
docker logs --tail 50 typephp-skeleton-demo
docker exec -it typephp-skeleton-app ./start.sh doctor   # 容器内自检
docker exec -it typephp-skeleton-mysql80 mysql -uroot -proot typephp_test   # 进库
```

### 2.4 编译引擎（按需）

```bash
# 手动触发 AOT 编译出 dist/ 便携包（一次性容器，跑完即删）
docker compose run --rm builder-glibc
```

### 2.4.1 多副本启动（SO_REUSEPORT）

默认 `TYPEPHP_SERVER_WORKERS=auto`：副本数 = `min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)`，
上限默认 4（`TYPEPHP_SERVER_WORKERS_MAX`）。16 核机器不配置即为 4 副本。
PHP 侧不再有 `server.worker_count` 这类开关——副本数只由 shell 层决定，避免设了不生效的死配置。

```bash
# 默认 auto（4 副本）；也可显式指定，或收紧上限
docker compose up -d app
TYPEPHP_SERVER_WORKERS=8 docker compose up -d app
TYPEPHP_SERVER_WORKERS_MAX=2 docker compose up -d app
TYPEPHP_SERVER_WORKERS=1 docker compose up -d app       # 退回单进程

# 验证
docker logs typephp-skeleton-app | grep 'auto workers'  # auto workers: nproc=16 cap=4 -> 4
docker exec typephp-skeleton-app ps -ef | grep '[t]ypephp-skeleton.bin'
docker logs typephp-skeleton-app | grep 'reuse_port'    # reuse_port: on
docker exec typephp-skeleton-app nproc                  # 容器可用核数

# 停机：entrypoint 落 runtime/drain.flag，各副本排空在途后退出
docker stop typephp-skeleton-app
```

要点：每个副本是独立进程、独立连接池（N × `pool_max` 要小于 MySQL `max_connections`）；
限流/计数器等进程内状态会变成每副本一份，需要全局口径的放 Redis；
SSE 与 WS 推送都已通过 Redis 中继覆盖所有副本（`TYPEPHP_SKELETON_SSE_RELAY_ENABLED=0` / `server.websocket_relay_enabled` 可关，退回单副本语义）；
`SO_REUSEPORT` 按连接哈希，keep-alive 下连接会粘在某个副本。详见
[`Swoole多核与进程模型.md`](./Swoole多核与进程模型.md) §十。

### 2.5 数据库重置

```bash
# 重建 mysql80（清空数据 → 重新初始化 01_admin.sql）
docker compose rm -sf mysql80
docker volume rm typephp-test_mysql80-data
docker compose up -d mysql80

# 若卷还在但缺 admin 表，手动补种
docker exec -i typephp-skeleton-mysql80 mysql -uroot -proot < docker/mysql80-init/01_admin.sql
```

## 3. 接口清单

### 3.1 app（8080，AOT 二进制，sapi=embed）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/` | 欢迎信息（app 名 / 版本） |
| GET | `/doctor` | 运行时自检（php 版本 / pdo_mysql / swoole） |
| GET | `/api/server/status` | MySQL 版本 + 全局状态（Questions / Threads_connected / Uptime） |
| GET | `/api/server/databases` | information_schema 库列表 |
| GET | `/api/test/random` | **测试 API**：返回 0~999999 随机数 |
| GET | `/api/test/admin` | **测试 API**：admin 表随机取一条（`ORDER BY RAND() LIMIT 1`） |
| GET | `/api/test/static` | **测试 API**：返回静态文件 `public/test/demo.html`（经 `Response::file()`） |
| WS | `/ws?uid=` | WebSocket（与 HTTP 同端口）：`ping`→`pong`、`whoami`、其它文本回 `echo:`；空闲 15s（`WS 心跳`）发 ping |
| GET | `/api/test/timer` | **测试 API**：定时任务观测（ticks / once_ran / boom_runs / uptime） |
| GET | `/api/test/sse/push?channel=room&msg=hi` | **测试 API**：往 SSE 频道推一条，返回 `pid` / `sent`（本副本命中）/ `relayed`（是否已发中继） |
| GET | `/api/test/ws/push?uid=42&msg=hi` | **测试 API**：往 WS 连接推一条（带 `uid` 定向，缺省广播），返回 `sent` / `relayed` / `connections` |
| SSE | `/events?channel=room&uid=` | SSE 事件流（与 HTTP 同端口，不进路由表）：先发 `: connected`，空闲按心跳 `: ping` |
| TCP | `9502`（独立端口） | 原生 TCP：默认 `line` 协议（`\n` 分帧），`TYPEPHP_SKELETON_TCP_PROTOCOL=length_prefix` 切 4 字节长度头；`ping`→`pong`、其它→`echo:` |

C 阶段组件验收端点（每个都带 `probe` 字段，便于脚本断言）：`/api/test/redis`、`/api/test/cache`、`/api/test/session`、
`/api/test/validation`、`/api/test/event`、`/api/test/ratelimit`、`/api/test/captcha?debug=1`、`/api/test/aot`。

CMS 示例（B8/B9，库里有种子数据）：`GET /api/cms/news`（筛选/排序分页）、`GET /api/cms/news/{id}`、
`GET /api/cms/cate/tree`、`POST /api/cms/news`、`PUT /api/cms/news/{id}`、`DELETE /api/cms/news/{id}`。

示例：

```bash
curl http://localhost:8080/api/test/random
curl http://localhost:8080/api/test/admin
curl -i http://localhost:8080/api/test/static
```

### 3.2 demo（9501，普通 PHP Swoole 解释执行）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/ping` | 协程 sleep 计时（应 ≈100ms） |
| GET | `/db` | PDO 协程查询（VERSION + 库列表） |
| GET | `/concurrent` | 10 协程并发 `SELECT SLEEP(0.5)`，总耗时 ≈500ms 即协程生效（串行则 ≈5s） |

## 4. 数据库

- 实例：mysql80，root/root；宿主机访问 `127.0.0.1:33068`，容器网络内 `mysql80:3306`
- 初始化：`docker/mysql80-init/01_admin.sql` 挂载到 `/docker-entrypoint-initdb.d`（仅首次建卷时执行）
- 种子表 `typephp_test.admin`：utf8mb4/utf8mb4_general_ci，4 条记录（admin/operator/auditor/readonly）
- 框架侧连接配置：`config/Database.php`（SERVERS 1=MySQL8.0，2=MySQL5.7，3=MySQL9.x 预留）；`Connection::forServer()` DSN 不选库，SQL 里显式 `typephp_test.admin`
- 若 mysql80 卷已存在且没有 admin 表：`docker exec -i typephp-skeleton-mysql80 mysql -uroot -proot < docker/mysql80-init/01_admin.sql`

### 4.1 双库矩阵（mysql57，E3）

mysql57 是 `profiles: ["matrix"]`，默认 `docker compose up` **不会**拉起，避免白占内存：

```powershell
# 起 5.7（复用同一份初始化 SQL，端口 33067）
docker compose --profile matrix up -d mysql57

# 全量用例跑在 5.7 上
docker run --rm --network typephp-skeleton_default -v "${PWD}:/app" -w /app `
  -e TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2 `
  -e TYPEPHP_SKELETON_TEST_REDIS_HOST=redis -e TYPEPHP_SKELETON_TEST_REDIS_PORT=6379 `
  phpswoole/swoole:php8.4-alpine php vendor/bin/phpunit
```

`TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2` 是唯一的切换开关（`config/Database.php` 的 SERVERS 2 指向 `mysql57:3306`）。
⚠️ 它通过 `EnvOverride` 覆盖 Registry 键 `database.default_server`，所以**测试里必须读该键**
（`Repository::get('database.default_server', 1)`），读 `Config\Database::DEFAULT_SERVER` 常量拿到的一直是 1——
2026-12-02 出现过「双库矩阵两遍都连 8.0」的假绿，已修，见 `docs/TypephpSkeleton框架基础建设.md` §10.48。
2026-12-02 实测：5.7.44 与 8.0.46 各跑一遍，均 560 用例全绿（门禁汇总会打印每遍实际连到的版本号）；
AOT 二进制指向 5.7 时 `/api/test/admin` 与 `/api/server/status` 正常。
初始化脚本是 SQL 层面的兼容性证明——同一份 DDL/种子数据两边都能执行。

## 5. 架构说明

```
源码 (app/config/support/vendor) ──tpc AOT──▶ 原生二进制 typephp-skeleton.bin
                                    │
                                    ▼  entrypoint.sh 自动打包 dist/ 便携包
                    bin + lib/(libphp/libphpx/依赖) + ext/(pdo_mysql等) + php.ini + start.sh
                                    │
                                    ▼  runtime 阶段仅拷贝 dist/（ubuntu:22.04，无 PHP 解释器）
                              typephp-skeleton/app:0.1.0
```

- app 运行形态：`Kernel::serve()` → Swoole 协程 HTTP Server（`SWOOLE_HOOK_ALL`，PDO 阻塞调用自动协程化），路由表来自 `config/Route::map()` 静态映射
- 运行容器内 `/app/typephp-skeleton.bin` 为 ELF 原生文件，`/doctor` 返回 `sapi=embed`（对比 demo 容器为普通 php CLI/Swoole）
- **改代码后必须重新 build app**，二进制才会更新

### 5.1 8080 与 9501 的部署链路（完全不同）

**8080 `typephp-skeleton-app` —— 多阶段构建（编译型，代码固化进镜像）**

```
源码 COPY 进 builder 阶段（typephp-skeleton/builder:0.1.0，含 Swoole 6.3.0）
  → entrypoint.sh：源码同步到容器原生存储（规避 Windows 挂载 I/O 延迟）
  → tpc project.yml AOT 编译 → 打包 dist/ 便携包（bin + lib/ + ext/ + php.ini + start.sh）
runtime 阶段（ubuntu:22.04）只 COPY --from=builder /workspace/dist/ /app/
  → 无 PHP 解释器，ENTRYPOINT ./start.sh，CMD serve
```

- 镜像：`typephp-skeleton/app:0.1.0`，**改码必须重新 `docker compose build app`**
- 启动命令：`start.sh` 设 `PHPRC`/`LD_LIBRARY_PATH` 后执行 `typephp-skeleton.bin serve` → `Kernel::serve()` 起协程 HTTP 监听 `0.0.0.0:8080`
- 环境变量：`TYPEPHP_SKELETON_DEBUG=1`、`TYPEPHP_SKELETON_DEFAULT_SERVER=mysql80`
- 容器内端口由 `config/Server.php` 的 `LISTEN_PORT` 常量决定，compose 映射 `8080:8080`

**9501 `typephp-skeleton-demo` —— 官方镜像 + 卷挂源码（解释型）**

```yaml
image: phpswoole/swoole:php8.4-alpine      # 现成官方镜像，不 build
command: php /app/server.php               # 直接跑 PHP 脚本
volumes:
  - ./docker/swoole-demo:/app              # 宿主机源码热挂载
```

- 改 `docker/swoole-demo/server.php` 后 `docker compose restart skeleton-demo` 即生效，无需编译
- 脚本顶层 `Co\run()` 起协程 HTTP 监听 9501，PDO 走 `SWOOLE_HOOK_ALL` hook
- 容器内端口由 `server.php` 里 `new Server('0.0.0.0', 9501, ...)` 决定，compose 映射 `9501:9501`

**共同点**：同一 compose 项目，共享 `mysql80` 实例与 bridge 网络（服务名即 DNS，均连 `mysql80:3306`）；`depends_on` 保证 MySQL 先起。

**一句话**：8080 是"源码 → AOT 二进制 → 打进极简运行镜像"，交付编译产物；9501 是"官方 Swoole 镜像 + 挂源码脚本"，交付协程基线参照。

### 5.2 9501 与 8080：都是协程，形态不同（2026-11-30 实测）

| | 9501（skeleton-demo） | 8080（skeleton-app） |
|---|---|---|
| 协程？ | ✅ 是（`Coroutine\Http\Server`） | ✅ 是（`Kernel::serve()` → `Co\run` + `Coroutine\Http\Server`） |
| 运行形态 | 普通 PHP 8.4 CLI 解释执行（phpswoole 官方镜像） | TypePHP AOT 原生二进制（ELF，链接 libphpx/libphp，sapi=embed） |
| 代码来源 | 独立 demo 脚本 `docker/swoole-demo/server.php`，不走框架路由 | 框架本体：serve → Router → 控制器（含 3 个测试 API） |
| 是否编译 | ❌ 不编译（基线参照物） | ✅ tpc AOT 编译，源码固化进二进制 |

定位一句话：**9501 是"协程模型长什么样"的参照 demo；8080 是把同一协程模型接进框架后的正式形态，且整体跑在 AOT 二进制上（二进制 + 协程兼得）**。

实测证据：

- 9501 `/concurrent`：10 协程各执行 `SELECT SLEEP(0.5)`，总耗时 516ms（串行应为 5000ms）→ 协程生效
- 8080 并发验证：5 个并发 DB 请求（各执行 `SHOW GLOBAL STATUS`）217ms，串行 306ms——多个 PDO 查询在同一 worker 内协程让出，非互相阻塞


## 6. 本次踩坑记录（已修复）

| 问题 | 原因 | 修复 |
|---|---|---|
| `tinywan/typephp-webman-builder:v0.9.4-fixed` 拉不到 | 上游 Docker Hub 只有 `v0.9.4`，`-fixed` 是当年本地补标镜像 | `docker pull hub.rat.dev/tinywan/typephp-webman-builder:v0.9.4` 后 `docker tag` 补标为 `-fixed` |
| builder/runtime 阶段 apt 503 | archive.ubuntu.com 被墙 | 两个 Dockerfile 均加 sed 换 `mirrors.aliyun.com`（ubuntu 22.04） |
| entrypoint 报 `output must be a safe workspace-relative path` | Windows 检出导致 `project.yml` 为 CRLF，awk 取值带 `\r` 过不了正则 | `project.yml` 转 LF；新增 `.gitattributes`（project.yml/Dockerfile/*.sh 强制 LF） |
| `Required library libphp.so* not found` | entrypoint 用 `find -type f` 找 libphp，Debian 包里 `libphp.so` 只是指向 `libphp8.4.so` 的符号链接 | builder Dockerfile 补 `cp -L /usr/lib/libphp.so /usr/lib/libphp.so.embed`（真实文件副本） |
| compose build 未走修补后的 builder | compose 里 `BUILDER_IMAGE` 参数覆盖了 Dockerfile 默认值 | `docker-compose.yml` app 服务改为 `BUILDER_IMAGE: typephp-skeleton/builder:0.1.0` |
| 4 副本刚 `up -d` 时压测约三成请求超时 | 副本是逐个 `listen` 的，`/doctor` 第一次 200 只说明「至少一个副本就绪」 | 等 `/doctor` **连续 3 次** 200 再打流量（`scripts/accept.ps1` 已内置）；单副本 / 稳态复测均 0 失败 |
| 本机 `curl http://127.0.0.1:8080/...` 无响应、5s 超时 | curl 读系统代理（v2rayN 等），127.0.0.1 也走代理 | 加 `--noproxy '*'`；PowerShell 的 `Invoke-WebRequest` 不受影响 |
| compose 项目改名后 `up` 报 `Conflict. container name already in use` | 旧项目（`typephp-test`）留下的同名停止态容器占名字 | `scripts/accept.ps1` 会清理「同名 + 已停止 + 非当前项目」的残留；手工执行 `docker rm -f typephp-skeleton-app` |

> 镜像拉取备用链：`hub.rat.dev/<vendor>/<image>:<tag>` → 重打标签；daocloud 白名单校验不通过时不要浪费时间。

