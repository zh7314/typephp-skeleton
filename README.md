# typephp-skeleton

TypePHP + Swoole 框架骨架，**Swoole master/worker 形态、直接跑 PHP 源码**：

- 一个 master 只 accept，业务在 N 个 worker 里跑（`worker_num = min(nproc, cap)`）；
- 运行镜像就是 `phpswoole/swoole:6.3-php8.4` 加源码，不编 PHP、不出 AOT 二进制；
- 同一个进程里挂 HTTP / WebSocket（`/ws`）/ SSE（`/events`）/ TCP 四条通道。

**这个仓库只放框架。** 业务代码（CMS 后台、权限、新闻、上传、监控等）已拆分到
`typephp-skeleton-cms`，两者共用同一套包依赖；业务项目在自己的
`Config\Route`、`App\Controller`、`App\Service` 上叠加即可，不需要改骨架内部。

## 一个健康检查 + 三个测试接口

| 接口 | 用途 | 依赖 |
| --- | --- | --- |
| `GET /doctor` | 运行时环境：PHP 版本 / SAPI / pdo_mysql / swoole / worker 状态 | 无 |
| `GET /api/test/random` | 纯计算链路：路由 → 控制器 → JSON | 无 |
| `GET /api/test/admin` | 数据链路：连接池 → PDO → `typephp_test.admin` 随机一条（返回含中文，乱码即 utf8mb4 断了） | mysql80 |
| `GET /api/test/static` | 静态文件链路：`public/test/demo.html` 以 `text/html` 返回 | `public/test/demo.html` |

```bash
curl http://127.0.0.1:9501/doctor
curl http://127.0.0.1:9501/api/test/random
curl http://127.0.0.1:9501/api/test/admin
curl http://127.0.0.1:9501/api/test/static
```

## 目录

```
app/
  Controller/        IndexController（/doctor）、TestController（random / admin / static）
  Middleware/        RequestLogMiddleware（HTTP 访问日志示例）
  Server/            MasterHttpServer + WS / SSE / TCP 监听器装配
  Event/ Listener/   事件与监听器示例
  Timer/             DemoTimers（进程内定时任务示例）
  Tcp/ WebSocket/    原生 TCP / WebSocket 回显示例
config/              路由、中间件、数据库、Redis、缓存、会话、限流、验证码、SSE、TCP、Timer
support/             App 引导、SelfCheck、WorkerStatus、Events 门面
vendor/typephp-skeleton-core/  第一方包（http / kernel / route / database / orm / schema /
                               redis / cache / session / validation / event / rate-limiter /
                               captcha / log / config / cors / server / contracts）
docker/              镜像脚本、mysql 初始化、nginx 示例、压测脚本
scripts/             gate.ps1（提交门禁）、accept.ps1（验收）、check-deps.ps1、ws/tcp 客户端
main.php / project.yml  tpc 的 bin 模式入口与 AOT 编译配置（只服务 aot profile）
 tools/ide-helper/    配置键检查、模型 ↔ 表结构检查
```

## 快速开始

```powershell
docker compose up -d mysql80 redis app
curl.exe --noproxy '*' http://127.0.0.1:9501/doctor
```

改代码后重建镜像（镜像里是源码，构建几秒）：

```powershell
docker compose build app; docker compose up -d app
```

worker 数、监听端口、`max_request` 都是环境变量，改完 `docker compose up -d app` 即可，不用重建：

| 环境变量 | 默认 | 作用 |
| --- | --- | --- |
| `TYPEPHP_MASTER_WORKER_NUM` | auto | worker 数；auto = `min(nproc, TYPEPHP_SERVER_WORKERS_MAX)` |
| `TYPEPHP_SERVER_WORKERS_MAX` | 4 | auto 的上限 |
| `TYPEPHP_SKELETON_SERVER_LISTEN_PORT` | 8080（compose 里 9501） | 容器内监听端口 |
| `TYPEPHP_SKELETON_SERVER_MAX_REQUEST` | 200000（compose 里 20000000） | 单 worker 请求上限，满了优雅回收 |

## 编译成二进制（可选）

默认形态跑源码；需要单个可执行文件时走 `aot` profile，同一条链路也能编出来：

```powershell
docker compose --profile aot run --rm dist     # → ./dist/typephp-app（约 5.8MB）
docker compose --profile aot up -d app-aot     # 跑二进制，宿主 9503 → 容器 9501
```

- 编译链是 `toolchain`（自编 PHP ZTS+embed + tpc）→ `builder`（tpc 编译）→ `runtime-aot`；
  首次构建要编 PHP，约 1 小时，之后命中缓存约 1 分钟。
- 二进制只能跑 master/worker，不能进 Swoole 6 线程模式（会 `zend_mm_heap corrupted`）。
- 同一台机器上跑两种形态请错开端口，压测时只留一个。

实测（4 vCPU，wrk `-t2 -c64 -d20s`）：源码 random 150–164k，AOT 64k；static 77–89k vs 42–47k；
admin 13.4k vs 11.2k。**AOT 比源码慢**，收益在「单文件分发」而不是吞吐。

## 门禁与验收

```powershell
pwsh -NoProfile -File scripts\gate.ps1 -DualDb   # composer / 依赖方向 / 配置键 / 风格 /
                                                 # 自检 / 模型 schema ×2 / PHPUnit ×2 / 镜像冒烟
pwsh -NoProfile -File scripts\accept.ps1         # 容器编排 → 三接口 → SSE → WS → TCP
```

`-SkipSmoke` 可只跑静态检查与单测（改文档/测试时用）。

## 数据库

- MySQL 8.0（33068）与 5.7（33067，`--profile matrix`）双代矩阵，Redis 16379。
- `typephp_test` 只放 ORM / Database 包集成测试用的夹具表（`admin`），建表见
  `docker/mysql80-init/01_admin.sql`。
- 排序规则统一 `utf8mb4_general_ci`，不要用 `0900_ai_ci` / `unicode_ci`（5.7 不认前者）。

## 约定

- 配置一律走 `TypePhpSkeleton\Config\Repository::get()`，环境变量名是 `TYPEPHP_SKELETON_<KEY>`；
  新增键要在 `php tools/ide-helper/generate.php` 里登记，否则门禁拦。
- 包依赖方向由 `scripts/check-deps.ps1` 守：`declared ⊆ allowed`、`src 使用 ⊆ 声明`。
- 定时任务统一走 `TypePhpSkeleton\Server\Timer\TimerService`（`Timer::tick` 与 worker 生命周期不兼容）。
- 控制器必须**无状态**：实例由生成期装配表全程复用（`App\Generated\Wire::controllers()`），请求级数据放形参 `$request`。
- 需要依赖的服务：在 `app/Wire/Providers.php` 加一个 `public static function foo(Bar $bar): Foo`，
  跑 `php tools/wire/generate.php`，控制器构造器直接声明参数即可。依赖在**构建期**解析成显式 `new`
  （Wire 形态），运行期没有容器、没有反射；`app/Generated/Wire.php` 要跟改动一起提交。
  **只注册无状态服务与连接池，不要放 PDO / Redis 连接实例。**
- 读原始请求体用 `$request->body()`（惰性，不读就不拷贝）；`$request->rawBody` 属性已移除。

## 运维相关开关

| 环境变量 | 默认 | 作用 |
| --- | --- | --- |
| `TYPEPHP_SKELETON_SERVER_PACKAGE_MAX_LENGTH` | 8MB | 单请求字节上限（Swoole 默认 2MB，超了连接层直接断） |
| `TYPEPHP_SKELETON_SERVER_BUFFER_OUTPUT_SIZE` | 8MB | 单次响应写出缓冲上限 |
| `TYPEPHP_SKELETON_SERVER_MAX_REQUEST` | 200000 | 单 worker 处理 N 个请求后优雅回收（0 = 关闭） |
| `TYPEPHP_SKELETON_DATABASE_POOL_PROBE_SECONDS` | 30 | 空闲超过这么久才在借出前 `SELECT 1` 探活 |
| `TYPEPHP_SKELETON_DATABASE_POOL_MAX_IDLE_SECONDS` | 120 | 空闲超过这么久就关掉，收缩到 `POOL_MIN` |
| `TYPEPHP_SKELETON_REDIS_POOL_PROBE_SECONDS` / `..._POOL_MAX_IDLE_SECONDS` | 30 / 120 | Redis 池同上（探活用 `PING`） |
| `TYPEPHP_SKELETON_SERVER_HTTP_COMPRESSION` | 1 | 应用层 gzip（阈值 8KB）。前面有 nginx 时设 `0`，压缩只留一层 |
| `TYPEPHP_SKELETON_SERVER_MAX_IDLE_TIME` | 60 | 空闲连接保持秒数；前面有 nginx 时它的上游 `keepalive_timeout` 要更小 |

`/doctor` 的 `workers` 字段给出 worker 数、各 worker 的 pid 与处理量。

多核形态的选择、四形态压测对照与两次形态回滚的根因分析见
`docs/Swoole多核与进程模型.md`；结论先行版（四种进程模型对比、AOT 归因、改造经验与踩坑清单）见
`docs/进程模型选型与改造复盘.md`；应用前面挂 nginx 时的配置见 `docs/nginx反向代理部署.md`。
