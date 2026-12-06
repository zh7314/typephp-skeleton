# 五栈压测项目操作方案（PHP 8.4 / Docker）

> 目标：在 `D:\php_code\test-api` 下重建 5 个最小可压测工程，**共用一套 MySQL**（MySQL 独立一份 compose，5 个 app 各一份 compose），
> 全部实现同一组 3 个接口，与已完成的 `typephp-skeleton` 形成 6 栈横向对比基线。
>
> 已定口径：共享 MySQL / `admin` 统一主键 id 查询 / `admin` 表 1000 条数据。
> 本文件是施工方案，不含代码实现。确认后按 P0 → P3 顺序落地。

---

## 1. 现状盘点（已核对源码）

| 参考项目 | 技术栈 | 现状 | 可复用程度 |
|---|---|---|---|
| `D:\php_code\test-api\typephp-skeleton` | TypePHP + Swoole master/worker，PHP 8.4 | **已完成**，三接口 + Docker 全链路 | 契约基准、Docker 写法基准、`AdminRepository` 主键点查策略 |
| `D:\php_code_finsh\zx-webman-cms\webman-2.2.3` | webman 2.2.3 + Workerman，PHP 8.4（`php:8.4-cli-alpine3.20`） | 完整 CMS，业务很重；`TestController` 只是调试接口，路由是 `/open/test` | 骨架结构、`docker/entrypoint.sh`、`docker/php.ini`、`config/server.php` / `config/process.php` 的 `event_loop` 空槽 |
| `D:\php_code_finsh\zx-hyperf-cms\hyperf-3.2.5` | Hyperf 3.2.5 + Swoole，PHP 8.4，`SWOOLE_BASE` | 完整 CMS，注解扫描 + 大量业务 Controller | `compose.Dockerfile`、`config/autoload/server.php` 调优项、compose healthcheck 写法 |
| `D:\php_code\zx-laravel-rust-cms\laravel-rust` | Rust，`laravel-rust = 0.1.4`（crates.io），edition 2024 / rustc 1.100 | 已实现 `/api/test/*` | 三接口实现、Dockerfile（rust:1.100-slim → debian:trixie-slim） |
| `D:\php_code\zx-laravel-go-cms\laravel-go` | Go 1.27，`go.laravel.com v0.1.1` | 已实现 `/api/test/*` | 三接口实现、多阶段 Dockerfile、`--skip-name-resolve` 等调优 |

**结论**：五栈都不需要从零发明。路线是「取参考工程的最小公共子集 + 换掉业务层 + 统一契约」。

两个 webman 的差异**只换事件循环驱动**：同一份代码，`webman-event` 用 `Workerman\Events\Event`（libevent），`webman-swoole` 用 `Workerman\Events\Swoole`（epoll）。差别落在两处配置 + 一个扩展。

---

## 2. 目标矩阵

| # | 目录 | 运行时 | 事件循环 / 驱动 | 宿主端口 | 容器内名 |
|---|---|---|---|---|---|
| 0 | `typephp-skeleton`（已有，本轮不动） | PHP 8.4 + Swoole | Swoole master/worker | 9501 | — |
| 1 | `webman-event` | PHP 8.4 + **ext-event** | Workerman 5 + `Workerman\Events\Event` | 9701 | webman-event |
| 2 | `webman-swoole` | PHP 8.4 + **ext-swoole** | Workerman 5 + `Workerman\Events\Swoole` | 9702 | webman-swoole |
| 3 | `hyperf-3.2.5` | PHP 8.4 + Swoole | Hyperf `SWOOLE_BASE` + 协程 | 9703 | hyperf |
| 4 | `laravel-rust` | Rust 1.100（release, LTO） | tokio 多线程 | 9704 | laravel-rust |
| 5 | `laravel-go` | Go 1.27（静态二进制） | net/http + 连接池 | 9705 | laravel-go |
| DB | `.doubao\mysql`（独立 compose） | MySQL 8.0 | — | 33200 | testapi-mysql |

端口选 97xx / 332xx 的理由：9501/9503/8790/8001/8002、33062/33068/33088/33098、13307/16380 均已被现有栈占用，新号段整段避开。

目录布局（**6 份独立 compose：1 份 MySQL + 5 份 app**）：

```
D:\php_code\test-api\
├── typephp-skeleton\          # 已有基准（不挂进新编排）
├── webman-event\              # Dockerfile + 源码 + docker-compose.yml（ext-event）
├── webman-swoole\             # Dockerfile + 源码 + docker-compose.yml（ext-swoole）
├── hyperf-3.2.5\              # Dockerfile + 源码 + docker-compose.yml
├── laravel-rust\              # Dockerfile + 源码 + docker-compose.yml
├── laravel-go\                # Dockerfile + 源码 + docker-compose.yml
├── docs\
│   ├── benchmark-plan.md      # 本文件
│   └── benchmark-report.md    # P3 产出
└── .doubao\
    ├── mysql\docker-compose.yml   # 独立 MySQL 栈（网络 testapi-net 的创建者）
    ├── sql\01_admin.sql           # 共享库初始化：typephp_test + admin 1000 条
    ├── scripts\smoke.ps1
    ├── scripts\bench.ps1
    └── logs\
```

---

## 3. 接口契约（六栈必须逐字节对齐）

三个接口挂在 `/api/test/*` 下，`GET`，无鉴权、无中间件副作用（不写日志表、不写缓存）。

### 3.1 `GET /api/test/random`

纯计算，不碰 IO。

```json
{"random": 123456, "min": 0, "max": 999999}
```

- HTTP 200，`Content-Type: application/json`；键顺序 `random / min / max`，整数，闭区间 `[0, 999999]`

### 3.2 `GET /api/test/admin`

每次请求真打一次 MySQL，不做结果缓存。

```json
{"admin": {"id": 731, "username": "bench_0731", "display_name": "赵子轩·运维", "role": "operator", "created_at": "2026-03-14 10:00:00"}}
```

- HTTP 200，UTF-8 不转义中文
- 空表/表不存在：404 + `{"error": "admin 表为空或不存在（检查 mysql 初始化 SQL 是否已执行）"}`
- `id` 整数；`display_name` 回显中文原文（utf8mb4 链路校验点）；`created_at` 格式 `Y-m-d H:i:s`

### 3.3 `GET /api/test/static`

```http
HTTP/1.1 200 OK
Content-Type: text/html; charset=utf-8
```

- body 等于 `public/test/demo.html` 原文（沿用 typephp 的 demo 页，只改标题里的框架名）
- 必须走应用路由返回，**不允许**交给 Swoole / workerman / nginx 的静态文件处理器直吐

### 3.4 `admin` 取行：统一主键 id 查询

**六栈统一为同一份 SQL 语义**，直接照抄 typephp `AdminRepository`：

1. 进程内缓存 `MAX(id)`，TTL 60s（每 worker 各一份）
2. `SELECT id, username, display_name, role, created_at FROM typephp_test.admin WHERE id >= ? ORDER BY id ASC LIMIT 1`
3. 落在尾洞回绕：`ORDER BY id ASC LIMIT 1`

`ORDER BY RAND()` / `InRandomOrder()` 全部弃用——InnoDB 上会建临时表 + filesort，把 DB 开销混进框架开销，六栈就不可比了。

### 3.5 初始化数据：1000 条

`.doubao\sql\01_admin.sql`，库 `typephp_test`（utf8mb4 / utf8mb4_general_ci），`admin` 表 1000 行：

- `id` 1~1000 连续，无空洞 → 主键点查的随机落点必然命中，回绕分支实际不会走
- 1~16 保留原 16 条（与 typephp / laravel-rust 现有种子一致，便于跨栈对照）
- 17~1000 生成：`username = bench_0017..bench_1000`（唯一键），`display_name = 中文姓名·岗位`
- `role` 按确定性比例分布 super / operator / auditor / viewer，保证四类都覆盖
- `created_at` 从 `2026-01-01 08:00:00` 起每条 +2 小时
- 抽样若干条 `display_name` 带 4 字节 emoji（验证真 utf8mb4 而非 utf8mb3）
- 开头必须 `SET NAMES utf8mb4;`（官方镜像导入时客户端默认 latin1，会双重编码中文）
- 批量多值 INSERT（每 50 行一条），20 条语句，导入秒级

压测前用 `COUNT(*) = 1000` 与 `HEX(display_name)` 抽验中文没坏。

---

## 4. 编排：6 份独立 compose

MySQL 单独一份 compose，5 个 app 各自一份 compose，互不依赖对方的生命周期；连通方式是一个**固定名的外部网络**，app 直连容器 IP，不走宿主端口转发（避免 Windows 下 `host.docker.internal` 的 vpnkit 转发开销污染读数）。

### 4.1 MySQL 栈（`.doubao\mysql\docker-compose.yml`）

```yaml
name: testapi-db
services:
  mysql:
    image: mysql:8.0
    container_name: testapi-mysql
    ports: ["33200:3306"]            # 仅供宿主排查，app 不走这里
    command:
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_general_ci
      - --default-authentication-plugin=mysql_native_password
      - --max-connections=800        # 5×100 连接池 + 余量
      - --innodb-buffer-pool-size=2G
      - --skip-name-resolve
    volumes:
      - mysql-data:/var/lib/mysql
      - ../sql:/docker-entrypoint-initdb.d:ro
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h127.0.0.1", "-uroot", "-proot"]
      interval: 5s
      timeout: 3s
      retries: 30
      start_period: 30s
    networks:
      - testapi-net
networks:
  testapi-net:
    name: testapi-net                 # 固定名，供 5 个 app compose 以 external 引用
volumes:
  mysql-data:
```

关键点：compose 的 `name: testapi-db` 会让隐式默认网络变成 `testapi-db_default`，所以必须显式声明 `networks.testapi-net.name: testapi-net`，否则其他 compose 引用不到。

### 4.2 每个 app（`<stack>\docker-compose.yml`）

```yaml
name: testapi-webman-event
services:
  app:
    build: .
    container_name: testapi-webman-event
    ports: ["9701:9701"]
    environment:
      DB_HOST: testapi-mysql
      DB_PORT: "3306"
      DB_DATABASE: typephp_test
      DB_USERNAME: root
      DB_PASSWORD: root
    networks:
      - testapi-net
networks:
  testapi-net:
    external: true
```

- `DB_HOST` 写**容器名** `testapi-mysql`：同一网络内 Docker 内置 DNS 可解析，跨 compose 的 service 别名不保证可用
- `external: true` 要求网络已存在 → 启动顺序固定为「先 MySQL compose，后任意 app compose」；`bench.ps1` 先探 `docker network inspect testapi-net`，不存在就先起 MySQL 栈并等 healthy
- 每栈一份 `.env`（端口、`DB_MAX_CONNECTIONS`、`SERVER_COUNT`），不用顶层共享 `.env`
- 连接池统一 100 上限（`5×100=500 < 800`）
- 日志 `json-file, max-size 10m, max-file 3`（长时间压测防写满盘）
- 容器名统一 `testapi-` 前缀；每栈独立 `name:`，单个栈 build/up/down 不影响其他栈

### 4.3 共享 MySQL 的公平性纪律（写进 `bench.ps1`，强制执行）

1. 压测前对 5 个 app compose 逐个 `stop`（或 `down`，保留 MySQL），只 `up` 被测栈
2. 每轮前 `SELECT 1` 探活，记录 `Threads_connected` 与 `SHOW GLOBAL STATUS LIKE 'Threads_running'`
3. 每栈压测完 `docker compose -f <stack>\docker-compose.yml down`，释放连接
4. 报告注明「6 栈共享同一 MySQL 实例」：admin 接口读数含同一份固定成本，对六栈一致，不影响横向差值

---

## 5. 各栈实现要点

### 5.1 / 5.2 `webman-event` 与 `webman-swoole`

两栈**共用一份代码**，只差三处：Dockerfile 装的扩展、`config/server.php` 的 `event_loop`、`config/process.php` 的 `eventLoop`。

**共用部分**

- 依赖：`workerman/webman-framework ^2.1`、`workerman/workerman ^5.1`、`webman/database ^2.1`、`monolog/monolog`
- 骨架：从 `webman-2.2.3` 取 `start.php`、`support/`、`config/`、`public/`；删掉 `app/controller/Admin/*`、`app/model/*`、`app/service`、`app/validate` 等业务层，只留：
  ```
  app/controller/TestController.php
  app/process/Http.php
  app/process/Monitor.php
  config/route.php
  config/server.php
  config/process.php
  config/database.php
  public/test/demo.html
  ```
- 路由：`config/route.php` 三条 `Route::get('/api/test/...')` + `Route::disableDefaultRoute()`
- 静态：`response()->file(public_path() . '/test/demo.html')`，显式 `Content-Type: text/html; charset=utf-8`
- worker 数 `count = 8`（与 typephp `TYPEPHP_SERVER_WORKERS_MAX=8` 对齐）
- ini：`opcache.enable_cli=1`、`opcache.validate_timestamps=0`、`zend.assertions=-1`、`memory_limit=512M`
- 监听端口统一容器内 9701（两栈同端口，宿主 9701 / 9702 区分）

**差异点（唯一变量，只允许差这三处）**

| | `webman-event` | `webman-swoole` |
|---|---|---|
| 扩展 | `pecl install event`（`libevent-dev`） | `pecl install swoole`（`libstdc++`、`openssl-dev`） |
| `config/server.php` | `'event_loop' => \Workerman\Events\Event::class` | `'event_loop' => \Workerman\Events\Swoole::class` |
| `config/process.php` | `'eventLoop' => \Workerman\Events\Event::class` | `'eventLoop' => \Workerman\Events\Swoole::class` |

**关键风险：Swoole 事件循环下的连接复用**

`webman/database`（illuminate）是「每 worker 一条 PDO」，在非协程模型下安全。一旦 `Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL)`，同一 worker 内多请求并发进协程共用同一条 PDO，`admin` 会串数据。

所以 `webman-swoole` 第一版**只用 Swoole 事件循环替换 `stream_select`，不开全量 hook**。要单独看「协程 hook + 连接池」这一档，另开第 7 个变体（`webman-swoole-coroutine`），强制走连接池，不混进本轮对比。

**镜像策略**（保证唯一变量）

```
ARG PHP_IMAGE=php:8.4-cli-alpine3.20
ARG EVENT_DRIVER=event|swoole     # 唯一变量
```

同基础镜像 + 同 `docker-php-ext-install pdo_mysql opcache pcntl`，仅 `EVENT_DRIVER` 决定装哪个扩展。Swoole 在 alpine 下 pecl 编译约 5~10 分钟，用 `--mount=type=cache,target=/tmp/pear` 缓存。构建时间成为阻塞时才降级到 `phpswoole/swoole:6.3-php8.4`，并在报告注明基础镜像不同。

### 5.3 `hyperf-3.2.5`

- 骨架：从 `hyperf-3.2.5` 取 `bin/`、`config/`、`app/Exception`、`app/Listener`；删业务 Controller / Model（admin 直接 `Db::select`）
- 依赖裁剪：仅留 `hyperf/framework`、`http-server`、`config`、`database`、`db-connection`、`logger`、`process`、`event`；删 `redis`/`guzzle`/`filesystem`/`cache`/`laminas-mime`/`zx/php-tools`
- 服务：`SWOOLE_BASE`、`enable_coroutine=true`、`worker_num=8`、`max_request=100000`
- 路由：`config/routes.php` 三条 `Router::get('/api/test/...')`
- 连接池：`pool.max_connections = 100`、`min_connections = 2`
- 镜像：`hyperf/hyperf:8.4-alpine-v3.22-swoole`，`composer install --no-dev -o` + `php bin/hyperf.php` 预热注解缓存，`SCAN_CACHEABLE=true`
- 容器内 `mkdir -p runtime/logs runtime/container` 并 chown；healthcheck `start_period: 60s`

### 5.4 `laravel-rust`

- 最小骨架：
  ```
  Cargo.toml            # laravel-rust = { version = "0.1", features = ["database-mysql"] } + rand / serde / serde_json / mimalloc
  build.rs
  src/main.rs           # #[global_allocator] mimalloc + configure().run()
  src/lib.rs
  src/app.rs            # Application::configure().with_routing(|r, _| r.api(routes::api::routes))
  src/routes/{mod,api}.rs
  src/http/handlers/test.rs
  public/test/demo.html
  ```
- 三接口照抄参考工程，`admin` 换成统一主键点查
- 去掉 migrations / schema / auth / inertia，`app.rs` 只留 `with_routing`
- 镜像：`rust:1.100-slim` 编译（`cargo build --release --locked`）→ `debian:trixie-slim`，只 COPY 二进制 + `public`
- crates.io 拉不动时宿主机 `cargo fetch` + rsproxy

### 5.5 `laravel-go`

- 最小骨架：`go.mod`（`go.laravel.com v0.1.1`）、`main.go`、`routes/api.go`、`handlers/test/test.go`、`public/test/demo.html`
- 去掉 `node_modules`/`resources`/`vite` 与 assets 构建阶段，Dockerfile 两阶段（`golang:1.27` → `debian:trixie-slim`）
- `CGO_ENABLED=0`、`-trimpath -ldflags="-s -w"`、`GOPROXY=https://goproxy.cn,direct`
- `admin` 换成统一主键点查（现在是 `InRandomOrder()`）

---

## 6. Docker 统一约定

- 6 份 compose 各自独立：`.doubao\mysql\docker-compose.yml` 一条，每栈目录内一条 `docker-compose.yml`（与 `Dockerfile`、`.dockerignore`、`.env.example` 同级）
- 每份 compose 有自己的 `name:`（`testapi-db` / `testapi-<stack>`），单个栈 `up`/`down`/`build` 不影响其他栈
- 跨栈连通只靠 `testapi-net`（MySQL 栈创建，app 侧 `external: true` 引用）；不共用 `depends_on`
- 容器名 `testapi-<stack>`；网络 `testapi-net`
- `restart: unless-stopped`、`init: true`、`stop_grace_period: 15s`（Swoole 栈）/`30s`
- `ulimits.nofile: 65535`
- app healthcheck：`php -r 'exit(@fsockopen("127.0.0.1", PORT) ? 0 : 1);'`（rust/go 用 `nc -z` 或 wget）
- PHP ini：`memory_limit=512M`、`display_errors=0`、`log_errors=1`、`error_log=/dev/stderr`、`opcache.enable=1`、`opcache.validate_timestamps=0`、`date.timezone=Asia/Shanghai`、`zend.assertions=-1`
- 关闭逐请求访问日志（webman 不挂 `ApiLog`、hyperf 不挂 `ApiLogMiddleware`、rust/go `LOG_LEVEL=warn`）
- 依赖只在构建期装，运行期不联网；装不进去就失败，不 fallback 到宿主机 vendor 混挂

---

## 7. 验证与压测

### 7.1 冒烟（P0 先写，全栈共用）

`.doubao\scripts\smoke.ps1 -Port 9701`：

1. `/api/test/random` → 200、三键齐全、`0 ≤ random ≤ 999999`
2. `/api/test/admin` → 200、五字段齐全、`display_name` 含中文、`created_at` 匹配 `^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$`、`id` 在 1~1000
3. `/api/test/static` → 200、`Content-Type` 含 `text/html`、body 含 `静态文件返回 OK`

另加一条**分布校验**：连续请求 `/api/test/admin` 100 次，`id` 去重数应 > 30（确认随机落点真的分散，而不是每条都命中同一行）。

### 7.2 压测口径

- `wrk -t4 -c200 -d30s`（无 lua），另用 `-t4 -c50` 看低并发延迟
- 每栈每接口 3 轮取中位数，轮间 `sleep 30`
- 每轮前：只起被测栈 → `sleep 60` → 预热一次 admin → 记录 `Threads_connected`
- 记录：RPS、平均延迟、p50/p90/p99、错误数、`docker stats --no-stream`、MySQL `Threads_connected`
- **禁止**压测期间 build、IDE 索引、其他 MySQL 实例全表扫描
- 报告落 `docs/benchmark-report.md`，原始数据落 `.doubao\logs\<stack>-<endpoint>-<ts>.txt`

---

## 8. 执行计划（P0 → P3）

**P0 地基（约 0.5 天，全栈复用）**
1. `.doubao\mysql\docker-compose.yml`：mysql 8.0 + 卷 + init SQL 挂载 + 固定网络 `testapi-net`
2. `.doubao\sql\01_admin.sql`：`typephp_test` + `admin` 1000 条（**已生成并校验 1000 行**）
3. 5 份 `public/test/demo.html`（改标题为对应框架名）
4. `smoke.ps1` / `bench.ps1`，先在 `typephp-skeleton:9501` 上跑通校准
5. 起 MySQL 栈后校验 `COUNT(*) = 1000` 与中文 HEX；`docker network inspect testapi-net` 可见
6. 5 份 `<stack>\docker-compose.yml` 骨架（`external: true` 接入 `testapi-net`）

**P1 三个 PHP 栈（约 1.5 天）**
6. `webman-event`：骨架裁剪 → `Event` 驱动 → 三接口 → 镜像 → 冒烟
7. `webman-swoole`：复制 6 的代码 → 换扩展与 `event_loop` → 镜像 → 冒烟
8. `hyperf-3.2.5`：骨架裁剪 → 三接口 → 镜像 → 冒烟（首次 60s 预热）

**P2 两个编译型栈（约 1.5 天）**
9. `laravel-rust`：最小骨架 → 三接口（统一主键点查）→ release 构建 → 冒烟
10. `laravel-go`：最小骨架 → 三接口 → 两阶段构建 → 冒烟

**P3 压测（约 1 天）**
11. 六栈串行压测（含 typephp 基准）→ 填报告 → 输出「框架开销 / DB 开销 / 静态路径开销」三段分解

每个 P 结束有检查点：冒烟全绿才算完成。

---

## 9. 风险清单

| 风险 | 影响 | 处置 |
|---|---|---|
| 共享 MySQL 被多栈同时连接 | 读数互相污染 | 压测前逐个 `down` 其他 app compose，只起被测栈；`bench.ps1` 强制校验 |
| app compose 先于 MySQL 启动 | `external: true` 网络不存在，直接报错 | `bench.ps1` 先检查 `docker network inspect testapi-net`，必要时先起 MySQL 并等 healthy |
| Swoole 事件循环下 PDO 跨协程串线 | `admin` 返回错乱 | 第一版不开 `SWOOLE_HOOK_ALL`；协程档另开变体并上连接池 |
| Swoole 在 alpine 下 pecl 编译慢 | 迭代成本 | `--mount=type=cache` 缓存 pear；必要时降级官方 swoole 镜像并注明 |
| ext-event 缺 libevent | 构建失败 | `apk add libevent-dev` 后 `pecl install event`，运行期保留 `libevent` |
| composer / crates.io / goproxy 拉取失败 | 构建卡住 | 授权我用 v2rayN 切节点；composer 阿里云镜像、Rust rsproxy、Go goproxy.cn |
| 5 栈同时起内存不足 | 数据抖动 | 压测串行，脚本强制 `down` 其余栈；buffer pool 可降到 1G |
| hyperf 注解扫描首次启动慢 | 冒烟超时 | 构建期预热 `php bin/hyperf.php`，`start_period: 60s` |
| 端口/容器名与现有栈冲突 | 启动失败 | 已避开到 97xx/332xx，容器名统一 `testapi-` |

---

## 10. 口径确认

已定，不再询问：

- **MySQL**：独立 compose（`.doubao\mysql\docker-compose.yml`），一套实例 `testapi-mysql:33200`，5 个 app 共享，独立卷，初始化 SQL 挂载 `.doubao\sql`
- **`admin` 取行**：统一 `maxId 60s 缓存 + id >= ? 主键点查 + 回绕`，六栈同一语义
- **`admin` 数据**：1000 条连续主键，1~16 原种子 + 984 条生成，含中文与 emoji 抽样
- **编排**：6 份独立 compose（1 MySQL + 5 app），靠固定外部网络 `testapi-net` 直连，各自 `name:` 独立生命周期
- **webman 双栈**：只差扩展 + `event_loop`/`eventLoop` 三处，PHP 基础镜像统一 `php:8.4-cli-alpine3.20` 自编扩展

无待确认项，P0 可直接开工。
