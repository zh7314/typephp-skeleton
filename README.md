# TypePHP Skeleton

## dist 编译完成后容器退出是设计如此

`/doctor` 返回 200 说明服务是好的。两件事要分开看：**`dist` 编译完成后容器退出是设计如此；但 `app` 容器确实在编译前被删掉了，这不是 `dist` 造成的。**

## 1. `dist` 本来就不常驻

`dist` 的 command 是 `sh /src/docker/scripts/compile.sh`，它属于一次性任务，并非服务。`run --rm` 执行完会做两件事：输出 `die` 事件（退出）和 `destroy` 事件（删掉临时容器）。所以 `docker ps`、`docker compose ps` 里看不到 `typephp-skeleton-dist-run-*`，这正是预期行为。

## 2. 但 `app` 是真的被 `down` 掉了（有事件证据）

`docker events` 时间线（以 00:27:26 那次 `dist` 为基准换算）：

```
00:29:17  container kill     typephp-skeleton-app-1
00:29:22  network disconnect typephp-skeleton_default
00:29:22  container stop     typephp-skeleton-app-1
00:29:23  container die      typephp-skeleton-app-1
00:29:35  container destroy  typephp-skeleton-app-1
00:29:36  network destroy    typephp-skeleton_default     ← down 的典型特征
00:29:51  network create     typephp-skeleton_default     ← dist run 自动重建网络
00:29:51  dist-run 容器 create → die → destroy
```

**一个关键判据是 `network destroy`**：`docker compose down` 默认会删除项目网络，而 `run`、`stop`、`rm` 都不会。所以 00:29:1x 前后执行过一次 `docker compose down`，`app` 容器连同网络一起被拆掉；00:29:51 之后，再次运行 `dist`，compose 才又自动创建网络，并用新容器运行编译。

`dist` 的 run 容器名字是 `typephp-skeleton-dist-run-*`，它只创建和销毁自身，**不会操作 `app`**。

## 3. 恢复方式

```
docker compose up -d app  → Container typephp-skeleton-app-1 Started
docker compose ps         → Up，0.0.0.0:9501->9501/tcp
curl /doctor              → 200
workers                   → {"workers":8,"alive":8,"mode":"master"}
```

命名卷没有被破坏（`down` 没带 `-v`）：`docker volume ls --filter name=typephp-skeleton` 里的卷都还在（`runtime` / `mysql80` / `redis`，以及历史遗留的 `runtime-aot` / `runtime-full` / `uploads`）。

## 4. 命令对照

| 命令 | 作用 | 容器是否常驻 |
|---|---|---|
| `docker compose up -d --build app` | 编镜像 + 起服务 | ✅ 常驻，9501 |
| `docker compose --profile aot run --rm dist` | 只编出 `dist/typephp-app-<时间戳>` | ❌ 跑完即删 |
| `docker compose down` | 停服务 + 删容器 + 删项目网络（卷保留） | 全清 |

所以「编译完还要有服务」的正确顺序是：先 `docker compose up -d --build app`，再按需 `run --rm dist`；或者干脆只 `up -d`（镜像构建时已编好 `/app/typephp-app`）。**不要在编译前后顺手执行 `down`**，它会连服务一起拆掉。

## 5. 两条编译管线互不共用产物

| 命令 | 编译发生在哪 | 产物去向 |
|---|---|---|
| `docker compose up -d --build app` | 镜像构建的 builder 阶段，`-o /out/typephp-app` | 只进镜像 `/app/typephp-app`，宿主看不到 |
| `docker compose --profile aot run --rm dist` | 一次性容器的 `compile.sh`，`-o dist/typephp-app` 再 mv 成带时间戳的名字 | 只进宿主 `dist/typephp-app-<YYYYmmdd-HHMMSS>` |

因此只跑 `up -d --build app` 时 `dist/` 一定是空的，这不是失败——那条命令根本不写 `dist/`。

想让两个都满足，按顺序执行：

```bash
docker compose --profile aot run --rm dist     # 1. 编译 → dist/typephp-app-<时间戳>
docker compose up -d --build app               # 2. 构建镜像 + 起容器
curl -s http://localhost:9501/doctor           # 3. 验证
```

两次编译共用宿主 `./build` 缓存（`/src/build` cache mount），第二次基本全是缓存命中，实测各 4~9s。

## 6. 跑的是不是最新代码

容器里跑的是**镜像构建时自己编的那份**，不是 `dist/` 里的文件（容器没有挂载 `dist/`，两者的 sha256 也不同：`-o` 路径会进产物，所以跨位置比对 sha256 没有意义）。

| 写法 | 容器里跑的是 |
|---|---|
| `run --rm dist` + `up -d --build app` | ✅ 最新源码（镜像内自编的那份） |
| `run --rm dist` + `up -d app` | ❌ 旧镜像里的二进制，源码改动没进去 |
| 只 `up -d --build app` | ✅ 最新源码，但 `dist/` 依旧空 |

`up -d` 看到镜像已存在就直接复用，源码改了也不会重编，**`--build` 不能省**（实测：源码改成 `0.1.2`，不带 `--build` 时容器仍是 `0.1.1`）。判断是否最新看 `/doctor` 里的 `version` 和 `dist/LATEST` 的文件名时间戳。

## 7. 接口一览

骨架只暴露 4 个 HTTP 接口 + 3 条长连接/其他通道，全部在 `config/Route.php` 与 `config/Server.php` / `config/Sse.php` / `config/Tcp.php` 里登记。

### 7.1 HTTP 接口（都是 `GET`）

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

`/api/test/admin` 依赖 MySQL：`config/Database.php` 的 `SERVERS[1]` 写死 `host=mysql80` / `root` / `root` / `db=typephp_test`。compose 里已内置 `mysql80` 服务（见 §8），首次启动自动执行 `docker/mysql80-init/01_admin.sql`，实测返回：

```
GET /api/test/admin
→ 200 {"code":0,"data":{"admin":{"id":6,"username":"dba_sun","display_name":"孙工（DBA）","role":"operator","created_at":"2026-11-25 11:11:11"}}}
```

返回里的中文（`display_name`）正常即说明 utf8mb4 全链路没断（SQL 文件头有 `SET NAMES utf8mb4`，缺了会变成双重编码的乱码）。

### 7.2 同端口的其他通道（都在 9501）

| 方法/协议 | 路径 | 实现 | 实测 |
|---|---|---|---|
| GET（Upgrade） | `/ws` | WebSocket，与 HTTP 共用监听器按路径分流 | `101 Switching Protocols`，随即收到 `{"type":"welcome","id":"3","pid":26,...}` |
| GET | `/events` | SSE 长连接（`text/event-stream`，15s 心跳 `: ping`） | 200，首帧 `: connected` |

置空 `TYPEPHP_SKELETON_SSE_PATH` / `Server::WEBSOCKET_PATH` 可分别关掉。

### 7.3 TCP 通道（独立端口）

| 协议 | 端口 | 处理器 | 行为 |
|---|---|---|---|
| `line`（`\n` 分帧，容忍 `\r\n`） | 9502 | `App\Tcp\EchoHandler` | `ping` → `pong`；`quit` → 不回包（客户端主动关）；其它 → `echo:<帧>`；单帧上限 64KB |

容器内已监听（`/proc/net/tcp` 里 `0x251E` 有 LISTEN，同网络容器可连通），但 **compose 只映射了 9501**，宿主访问需自己加一行 `- "9502:9502"`。

### 7.4 统一响应与错误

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

### 7.5 扩展位置

- 新路由：`config/Route.php` 的 `routes()` 里追加，业务项目请写在自己的 `Config\Route`，不要改骨架这份。
- 已有但**未注册**的方法：`TestController::param()`（`{id:\d+}` → `int $id` 的路由参数注入示例，仅供 `Support\SelfCheck` 内部使用）。
- 中间件：`config/Middleware.php` 的 `preRouting()` / `global()` / `controllers()` / `methods()` 四层。

## 8. 依赖服务：MySQL 8.0 / Redis 7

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
