# typephp-skeleton

TypePHP + Swoole 框架骨架，**只出 AOT 单二进制**：用 `tpc` 把 PHP 源码编成原生可执行文件，
运行镜像里没有 PHP 源码、没有 `vendor/`、没有编译器。

- 一个 master 只 accept，业务在 N 个 worker 里跑（`worker_num = min(nproc, cap)`）；
- 运行镜像是 `phpswoole/swoole:6.3-php8.4` 剪裁出来的 399MB，里面只有二进制 + `libphp.so` + `libphpx.so`；
- 同一个进程里挂 HTTP / WebSocket（`/ws`）/ SSE（`/events`）/ TCP 四条通道。

**这个仓库只放框架。** 业务代码（CMS 后台、权限、新闻、上传、监控等）已拆分到
`typephp-skeleton-cms`，两者共用同一套包依赖。

## 一、快速开始

```bash
docker compose up -d --build          # 编镜像 + 起服务（宿主 9501）
curl http://127.0.0.1:9501/doctor     # 健康检查
```

`up -d` 之后改 PHP 源码**必须**带 `--build`，否则跑的还是镜像里那份旧二进制：

```bash
docker compose up -d --build app
```

| 服务 | 端口 | 说明 |
| --- | --- | --- |
| `app` | 9501 | 默认形态，跑镜像内编译好的二进制 |
| `dist` | — | 只产二进制到 `dist/`，不起服务（`--profile aot`） |
| `toolchain` | — | 编译底座，交互式编译/排障（`--profile toolchain`） |

`app-aot`（9503，同镜像再起一套）与 `app-full`（9505，未剪裁 854MB 镜像）已在
`docker-compose.yml` 里整块注释停用：前者只多占 399MB unique 层，灰度/双副本才需要；
后者是排障退路，要临时用时 `docker build --target runtime-full -t typephp-skeleton-full:latest .`
现场构建即可，不必常驻服务定义。Dockerfile 里两个 target 都还保留。

## 二、怎么编译（重点）

### 2.1 前置条件

| 依赖 | 要求 | 检查 |
| --- | --- | --- |
| Docker | 有 BuildKit（默认开启） | `docker version` |
| composer 依赖 | `vendor/` 存在，且 `vendor/bin/tpc.php` 在 | `ls vendor/bin/tpc.php` |
| 编译器来源 | 项目 `require-dev: swoole/typephp`（不是全局安装） | `grep typephp composer.json` |

`vendor/bin/tpc.php` 缺少时（新克隆的仓库）先在宿主或容器里装一次：

```bash
composer install                 # 装上 require-dev 里的 swoole/typephp
```

编译底座（`toolchain` 镜像）里已经准备好 `libphp.so`、`php-config`、`libphpx.so`、cmake，
不需要自编 PHP，也不会去下载 PHP 源码。

### 2.2 方式一：在镜像里编（部署用）

产物直接进镜像的 `/app/typephp-app`，启动即用：

```bash
docker compose up -d --build app
```

- 编译发生在 `builder` 阶段：`php vendor/bin/tpc.php project.yml -O2 --no-progress -o /out/typephp-app`，
  随后 `strip --strip-unneeded`，再**无参跑一次产物**做启动自检（输出 `commands: serve` 才算成功）；
- 构建完可以用镜像里的构建信息确认是不是新编的：

```bash
docker compose exec app cat /app/BUILD-INFO.txt
# file=typephp-app
# built_at=2026-12-06T15:16:30Z          ← 镜像构建时刻（UTC）
# sha256=f44f6fb7dfce2b50f6ec4929b5e71d9405e646338858c7ea221d05c6cb9cb17b
# size_bytes=5275608
# php=8.4.28  swoole=6.3.0  phpx=2.9.8
# base_image=phpswoole/swoole:6.3-php8.4
```

### 2.3 方式二：导出二进制到宿主（要文件不要镜像）

```bash
docker compose --profile aot run --rm dist
```

在容器里现场执行 `tpc project.yml -O2`，产物名**带秒级时间戳**，看文件名就知道是不是刚编的：

```
dist/typephp-app-20261206-231537      ← 5.0MB
dist/typephp-app-20261206-231606      ← 下一次编译又一份，不会互相覆盖
dist/LATEST                           ← 只有一行，最新产物的文件名
dist/BUILD-INFO.txt                   ← 时间 / sha256 / 大小 / 参数
```

`BUILD-INFO.txt` 示例：

```
file=typephp-app-20261206-231606
built_at=2026-12-06T23:16:09+0800     ← 本地时间（TZ 控制，默认 Asia/Shanghai）
built_at_utc=2026-12-06T15:16:09Z
input=project.yml
args=-O2
force=0
size_bytes=5275608
sha256=80db6808eac3f28bb85742dfc1922a4d17de16476bea15827ed428f3f3f2784f
```

校验某份产物：

```bash
cat dist/LATEST                                   # 最新是哪份
sha256sum dist/typephp-app-20261206-231606        # 与 BUILD-INFO.txt 里的 sha256 比对
docker run --rm -v "$PWD/dist:/d" --entrypoint /d/$(cat dist/LATEST) typephp-skeleton:latest   # 冒烟
```

> 时间戳是「先编到固定名 `dist/typephp-app`，再 `mv` 成带时间戳的名字」。
> 不能直接把 `-o` 写成带时间戳的路径 —— tpc 会把输出名写进生成的 C++ 单元名，
> 每次编译都变成全量重编（实测 32s vs 4s）。

### 2.4 方式三：toolchain 交互式编译（改参数试验用）

```bash
# 看编译器版本
docker compose --profile toolchain run --rm toolchain tpc --version

# 换个优化级别 / 加调试符号，产物落宿主 dist/
docker compose --profile toolchain run --rm toolchain \
  tpc project.yml -O0 --no-progress -o dist/typephp-app-O0
```

`toolchain` 把宿主目录挂在 `/src`，`tpc` 由入口脚本从 `vendor/bin/tpc.php` 接进 PATH。

### 2.5 编译参数

| 变量 | 默认 | 作用 |
| --- | --- | --- |
| `TPC_INPUT` | `project.yml` | 编译入口；也可以是单个带 `main()` 的 php 文件 |
| `TPC_ARGS` | `-O2` | 编译选项，可写多个：`TPC_ARGS="-O2 -g"` |
| `APP_BINARY` | `typephp-app` | 产物名前缀（镜像内与 `dist/` 都按它命名） |
| `OUT_DIR` | `dist` | `dist` 服务写到宿主哪个目录 |
| `TPC_FORCE` | `0` | `1` = 加 `-f` 清增量缓存、全量重编 |
| `TZ` | `Asia/Shanghai` | 产物名里时间戳用的时区 |
| `SRC` | `.` | `dist` / `toolchain` 挂载的源码目录 |

`project.yml` 里还写着 `optimize: 2`、`job: 8`、`build-dir: build`、`sources`、`ext-deps`、
`ignore` 等；命令行 `-O2` 与 `optimize: 2` 一致。

### 2.6 什么时候要强制全量编译

`dist` 用宿主 `./build` 做增量缓存（第二次 4s，冷编 30~35s）。但缓存命中判断实测会漏检：
把某个常量改回原值（长度相同、mtime 落在同一秒），再跑仍打印 `[incremental] link cache`，
产物还是旧内容。**发版、验收、怀疑产物不对时，强制全量**：

```bash
TPC_FORCE=1 docker compose --profile aot run --rm dist
# 等价于
docker compose --profile aot run --rm dist   # 里面执行: tpc project.yml -O2 -f -o dist/typephp-app
rm -rf build                                  # 或者直接删缓存目录
```

### 2.7 编译链路与耗时

```
toolchain  phpswoole/swoole:6.3-php8.4 + cmake + pcntl + 现编 libphpx.so（946MB）
   └─ builder  composer install + tpc project.yml -O2 + strip + 启动自检
        ├─ runtime-full  基础镜像 + 二进制（854MB，--profile debug 排障用）
        └─ runtime       剪裁后的交付镜像（399MB）
dist        跑在 toolchain 上，挂载源码现场编译 → dist/typephp-app-<时间戳>
```

| 操作 | 耗时（4 vCPU） |
| --- | --- |
| 全冷构建（含 toolchain） | 约 1m50s |
| 只改 PHP 源码后 `up -d --build app` | 30~40s（编译 173 文件约 26s，其余命中缓存） |
| `dist` 冷编（`./build` 为空） | 30~35s |
| `dist` 增量（改 1 个文件） | 4~10s |
| `dist` 无改动再跑 | 约 4s（只有链接） |

### 2.8 常见问题

| 现象 | 原因 / 处理 |
| --- | --- |
| `找不到编译器 tpc：当前目录没有 vendor/bin/tpc.php` | `composer install`（`swoole/typephp` 在 require-dev） |
| `phpx 版本不一致` | 项目 vendor 的 `swoole/phpx` 与镜像编 `libphpx.so` 用的版本不同；按报错把 Dockerfile 的 `PHPX_VERSION` 改成目标版本后重建 toolchain |
| 改了代码但 `/doctor` 还是旧值 | `up -d` 没带 `--build`；`docker compose up -d --build app` |
| 产物内容和源码不一致 | 增量缓存漏检；`TPC_FORCE=1` 或 `rm -rf build` |
| `dist` 产物执行报 Exec format error | 产物是 Linux ELF，Windows/macOS 宿主不能直接跑；用容器跑或部署到 Linux |
| `dist/typephp-app` 与镜像内 sha256 不同 | 两者是两次独立编译（路径不同），字节可能不同；功能一致即可 |
| `dist` 产物 6.0MB、镜像内 5.0MB | 脚本已 `strip`；若工具链里没有 `strip` 会跳过，手动 `strip --strip-unneeded` 即可 |

## 三、一个健康检查 + 三个测试接口

| 接口 | 用途 | 依赖 |
| --- | --- | --- |
| `GET /doctor` | 运行时环境：PHP 版本 / SAPI / pdo_mysql / swoole / worker 状态 | 无 |
| `GET /api/test/random` | 纯计算链路：路由 → 控制器 → JSON | 无 |
| `GET /api/test/admin` | 数据链路：连接池 → PDO → `typephp_test.admin` 随机一条 | 外部 MySQL（compose 里未带） |
| `GET /api/test/static` | 静态文件链路：`public/test/demo.html` 以 `text/html` 返回 | `public/test/demo.html` |

```bash
curl http://127.0.0.1:9501/doctor
curl http://127.0.0.1:9501/api/test/random
curl http://127.0.0.1:9501/api/test/static
```

## 四、目录

```
app/                  Controller / Middleware / Server / Event / Timer / Tcp / WebSocket
config/               路由、中间件、数据库、Redis、缓存、会话、限流、验证码、SSE、TCP、Timer
support/              App 引导、SelfCheck、WorkerStatus、Events 门面
vendor/typephp-skeleton-core/  第一方包（http / kernel / route / database / orm / schema /
                     redis / cache / session / validation / event / rate-limiter / captcha /
                     log / config / cors / server / contracts）
docker/
  conf.d/99-typephp.ini   运行期 ini（Dockerfile 拷进镜像）
  scripts/                compile.sh（dist 现场编译）、toolchain-entrypoint.sh、aot-entrypoint.sh
  nginx/                  可选：反向代理样例（compose 未启用，见 docs/nginx反向代理部署.md）
  mysql80-init/           可选：mysql 初始化 SQL（compose 未启用）
  bench/                  可选：Swoole 协程压测器（见 docs/压测工具与结果.md）
main.php              AOT 入口（`project.yml` 的 sources 里登记）
project.yml           tpc 编译配置（入口、源码目录、扩展依赖、ignore）
Dockerfile            toolchain → builder → runtime-full / runtime（runtime-aot 为别名）
docker-compose.yml    app / dist / toolchain（app-aot、app-full 已注释）
docs/                 多核进程模型、压测复盘、nginx 部署等
```

### 4.1 运行镜像里到底需要哪些文件

AOT 产物运行时**不需要**源码、`vendor/`、`config/`、composer——这些在编译期已经变成
C++ 并链接进二进制。镜像里 `ldd /app/typephp-app` 能列出全部依赖（15 个系统库 +
`libphp.so` + `libphpx.so`），当前运行面是（`ls /app`）：

```
/app/typephp-app       tpc 产物（5.0MB，已 strip）
/app/public/           静态资源（当前被宿主 `./public` 只读 bind 覆盖）
/app/public/uploads/   上传目录（镜像内已建好；`:ro` 下不可写，见 §4.3）
/app/runtime/          运行期可写目录（空，应用自己往里写）
/app/BUILD-INFO.txt    构建信息（sha256 / 时间 / php+phpx 版本）
```

| 必须项 | 来源 | 缺了会怎样 |
|---|---|---|
| **cwd = `/app`** | Dockerfile `WORKDIR /app` | `public/`、`runtime/` 都是**相对路径**（`config/Server.php` 里 `PUBLIC_PATH='public'`）。实测 `-w /` 时服务照常起、`/doctor` 200，但 `/api/test/static` 变 **404** |
| `/app/public` | 构建期 `COPY --from=builder` | 静态资源 404 |
| `/app/public/uploads` | Dockerfile `mkdir` + `chown typephp` | 启用 uploads 卷时属主变 root，`typephp` 写不进去（卷继承镜像内目录属主） |
| `/app/runtime` | Dockerfile `mkdir` + `chown typephp` | 日志 / cache / session 写不进，`worker-status.json` 失败 |
| `/usr/local/lib/libphp.so` | 基础镜像自带 | 二进制起不来（直接链接依赖） |
| `/opt/phpx/lib/libphpx.so` | toolchain 现编后 COPY | 同上 |
| libgmp / libmpfr / libssl / libcurl / libsqlite3 / libonig / libargon2 / libreadline / libxml2 / libz / libstdc++ / libgcc_s / libtinfo | 基础镜像 | `ldd` 断言在构建期就拦下 |

### 4.2 卷与挂载

`app` 直接声明两行挂载（不再用锚点）：`runtime/` 走命名卷持久化，`public/` 直接 bind 宿主目录只读。

| # | 挂载 | 类型 | 说明 |
|---|---|---|---|
| 1 | `typephp-runtime:/app/runtime` | named volume | 运行期状态（logs / cache / sessions / drain.flag / worker-status.json），容器重建不丢 |
| 2 | `./public:/app/public:ro` | bind（只读） | 改宿主 HTML 立即生效、不用重建镜像；镜像自包含性随之放弃 |
| ~~`app-aot`~~ | ~~`typephp-skeleton-runtime-aot`~~ | — | 服务已注释。恢复时必须独立卷：`worker-status.json`、`drain.flag` 是本实例状态，共用会互相覆盖 |
| ~~`app-full`~~ | ~~`typephp-skeleton-runtime-full`~~ | — | 服务已注释，排障用 |

`runtime/` 用**卷**而不是 bind：Docker 用镜像内目录的属主（`typephp:10001`）初始化空卷，
不会出现“宿主属主 root、容器写不进去”。实测把容器内路径 bind 出来会 `Permission denied`；
Windows 宿主目录 bind（`./runtime:/app/runtime`）可以写，也能在宿主看到 `worker-status.json`，
想直接看日志可以换成这种。

实测：
- `docker compose down` → `up -d`，卷里写的标记文件仍在；
- `mount` 在容器内显示 `host on /app/public type virtiofs (ro, ...)`、
  `/dev/vda1 on /app/runtime type ext4 (rw, ...)`；
- 改宿主 `public/test/demo.html` 后，`GET /test/demo.html` 的 md5 立即变化（`13ea7a36…` → `56ae14dd…`），
  镜像未重建。


### 4.3 上传文件写哪里（当前 `:ro` 下不可写）

`public/` 是**静态直出根**（`Kernel\StaticFile`：命中 `public/` 下的真实文件就直接返回、不进路由），
上传天然该落 `public/uploads/`——写进去就能 `GET /uploads/<name>` 直链拿到，不用写 readfile 路由。

但当前 compose 是 `./public:/app/public:ro`，**只看静态、不给写**：

| 尝试 | 实测结果 |
|---|---|
| `ls -ld /app/public/uploads` | `No such file or directory`——镜像里的空目录被宿主 `public/` 覆盖了 |
| `mkdir -p /app/public/uploads` | `mkdir: cannot create directory: Read-only file system` |
| 只读父挂载下再挂 uploads 子卷 | `runc create failed: mkdirat /app/public/uploads: read-only file system`（挂载点都建不出来） |

**要上传，三选一：**

1. **去掉 `:ro`**（最简单，单机够用）：

   ```yaml
   volumes:
     - typephp-runtime:/app/runtime
     - ./public:/app/public          # 可写 bind
   ```

   实测：容器内 `typephp` 能 `mkdir` + 写入，宿主 `public/uploads/t.txt` 立即可见（15 字节内容一致）。
   上传落点就是宿主 `public/uploads/`，直链 `GET /uploads/<name>`。宿主要先有这个目录也行、容器自己建也行。
   `.gitignore` 已忽略 `public/uploads/`。

2. **上传落 `runtime/uploads`，加一条读取路由**：`public` 保持只读、容器仍不可写，
   文件走 `typephp-runtime` 卷（已持久化），由控制器 `Response::file('runtime/uploads/…')` 输出。
   代价是没有直链，每次都要过 PHP（sendfile，开销不大）。

3. **不 bind `public`，改用 uploads 子卷**（回到镜像自包含）：
   `- typephp-uploads:/app/public/uploads` + 顶层声明该卷。前提是镜像里先 `mkdir -p /app/public/uploads`
   （Dockerfile 已有），空卷才会继承 `typephp:10001` 属主。实测：重建容器后文件 sha256 不变、
   `GET /uploads/probe.txt` 200。

上传代码（AOT 产物 `cwd=/app`，方案 1/3 通用）：

```php
$dir = 'public/uploads/' . date('Ymd');
is_dir($dir) || mkdir($dir, 0775, true);
move_uploaded_file($tmp, $dir . '/' . $name);   // → GET /uploads/20261206/<name>
```

多副本部署时本地上传目录无法跨主机共享，换对象存储（S3/OSS）或 NFS；
`runtime/` 的 cache/session 同理。

## 五、运行期环境变量

| 环境变量 | 默认 | 作用 |
| --- | --- | --- |
| `TYPEPHP_MASTER_WORKER_NUM` | auto | worker 数；auto = `min(nproc, TYPEPHP_SERVER_WORKERS_MAX)` |
| `TYPEPHP_SERVER_WORKERS_MAX` | 8 | auto 的上限 |
| `TYPEPHP_SKELETON_SERVER_LISTEN_PORT` | 8080（compose 里 9501） | 容器内监听端口 |
| `TYPEPHP_SKELETON_SERVER_MAX_REQUEST` | 0（关闭） | 单 worker 请求上限，满了优雅回收 |
| `PHP_MEMORY_LIMIT` | 1G | 编译进镜像的 `memory_limit`，改了要 `--build` |
| `APP_PORT` | 9501 | 宿主端口（`APP_AOT_PORT` / `APP_FULL_PORT` 随服务一起注释了） |
| `TYPEPHP_RUNTIME_VOLUME` | `typephp-skeleton-runtime` | 命名卷名，多项目同宿主时换掉以免撞名（`TYPEPHP_UPLOADS_VOLUME` 随 uploads 卷一起注释） |

## 六、门禁与验收

```powershell
pwsh -NoProfile -File scripts\gate.ps1 -DualDb   # composer / 依赖方向 / 配置键 / 风格 /
                                                 # 自检 / 模型 schema ×2 / PHPUnit ×2 / 镜像冒烟
pwsh -NoProfile -File scripts\accept.ps1         # 容器编排 → 三接口 → SSE → WS → TCP
```

`-SkipSmoke` 可只跑静态检查与单测（改文档/测试时用）。

## 七、约定

- 配置一律走 `TypePhpSkeleton\Config\Repository::get()`，环境变量名是 `TYPEPHP_SKELETON_<KEY>`；
  新增键要在 `php tools/ide-helper/generate.php` 里登记，否则门禁拦。
- 包依赖方向由 `scripts/check-deps.ps1` 守：`declared ⊆ allowed`、`src 使用 ⊆ 声明`。
- 定时任务统一走 `TypePhpSkeleton\Server\Timer\TimerService`（`Timer::tick` 与 worker 生命周期不兼容）。
- 控制器必须**无状态**：实例由生成期装配表全程复用（`App\Generated\Wire::controllers()`）。
- 需要依赖的服务：在 `app/Wire/Providers.php` 加一个 `public static function foo(Bar $bar): Foo`，
  跑 `php tools/wire/generate.php`。依赖在**构建期**解析成显式 `new`，运行期没有容器、没有反射；
  `app/Generated/Wire.php` 要跟改动一起提交。**只注册无状态服务与连接池。**
- 读原始请求体用 `$request->body()`（惰性，不读就不拷贝）。
- 编译相关的细节与实测数据见 `docs/Swoole多核与进程模型.md`（§28 ~ §32）。

## 八、运维相关开关

| 环境变量 | 默认 | 作用 |
| --- | --- | --- |
| `TYPEPHP_SKELETON_SERVER_PACKAGE_MAX_LENGTH` | 8MB | 单请求字节上限（Swoole 默认 2MB，超了连接层直接断） |
| `TYPEPHP_SKELETON_SERVER_BUFFER_OUTPUT_SIZE` | 8MB | 单次响应写出缓冲上限 |
| `TYPEPHP_SKELETON_SERVER_MAX_REQUEST` | 0 | 单 worker 处理 N 个请求后优雅回收 |
| `TYPEPHP_SKELETON_DATABASE_POOL_PROBE_SECONDS` | 30 | 空闲超过这么久才在借出前 `SELECT 1` 探活 |
| `TYPEPHP_SKELETON_DATABASE_POOL_MAX_IDLE_SECONDS` | 120 | 空闲超过这么久就关掉，收缩到 `POOL_MIN` |
| `TYPEPHP_SKELETON_REDIS_POOL_PROBE_SECONDS` / `..._POOL_MAX_IDLE_SECONDS` | 30 / 120 | Redis 池同上（探活用 `PING`） |
| `TYPEPHP_SKELETON_SERVER_HTTP_COMPRESSION` | 1 | 应用层 gzip（阈值 8KB）。前面有 nginx 时设 `0` |
| `TYPEPHP_SKELETON_SERVER_MAX_IDLE_TIME` | 60 | 空闲连接保持秒数；前面有 nginx 时它的上游 `keepalive_timeout` 要更小 |

`/doctor` 的 `workers` 字段给出 worker 数、各 worker 的 pid 与处理量。

多核形态的选择、四形态压测对照与两次形态回滚的根因分析见 `docs/Swoole多核与进程模型.md`；
结论先行版见 `docs/进程模型选型与改造复盘.md`；前面挂 nginx 的配置见 `docs/nginx反向代理部署.md`。

## 九、数据库

- `typephp_test` 只放 ORM / Database 包集成测试用的夹具表（`admin`），建表见
  `docker/mysql80-init/01_admin.sql`；compose 里已不带 mysql 服务，需要时自行起。
- 排序规则统一 `utf8mb4_general_ci`，不要用 `0900_ai_ci` / `unicode_ci`。
