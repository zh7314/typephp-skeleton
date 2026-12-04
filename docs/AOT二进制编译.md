# TypePHP 二进制（AOT）编译手册

> 读者对象：要在这台 Windows 机器上把 `typephp-skeleton` 编成原生二进制的人。
> 一句话：**`docker compose run --rm builder-glibc` 一条命令出 `dist/`，`dist/start.sh` 直接跑。**
> 本文命令均为 PowerShell（pwsh），在仓库根目录执行。

---

## 一、三条命令，先跑通再读细节

```powershell
cd D:\php_code\typephp-skeleton

# 1) 编译：出 dist/ 便携包（二进制 + 依赖库 + 扩展 + php.ini + 启动器）
docker compose run --rm builder-glibc

# 2) 运行：把 dist/ 挂进容器启动（不要在 Windows 宿主机直接跑 start.sh，原因见 7.1）
docker run -d --rm --name aot-verify -p 8081:8080 `
  -v "D:\php_code\typephp-skeleton\dist:/app" ubuntu:22.04 /app/start.sh serve

# 3) 验证：AOT 语言级检查必须 required_failed = 0
curl.exe -s "http://127.0.0.1:8081/doctor?aot=1"
```

要**可交付镜像**（而不是目录）时，把第 1 步换成 `docker compose build app`，见第四节。

---

## 二、编译链的三层结构

```
  docker/builder/Dockerfile                    ← 编译引擎镜像（只在换机/升级时构建一次）
  tinywan/typephp-webman-builder:v0.9.4-fixed
        + Swoole 6.3.0（源码编译，协程内核）
        ↓ docker build -t typephp-skeleton/builder:0.1.0
  ┌─────────────────────────────────────────────────────┐
  │ builder 镜像里的 /entrypoint.sh（引擎自带，不在本仓库） │
  │   1. /workspace 同步到容器原生存储（规避 Windows 挂载 I/O）│
  │   2. tpc project.yml 编译 → 原生二进制                  │
  │   3. ldd 追依赖，打包 dist/ 便携目录                     │
  └─────────────────────────────────────────────────────┘
        ↓ 产物：dist/
  ┌─────────────────────────────────────────────────────┐
  │ typephp-skeleton.bin   主程序（5.5 MB 左右）            │
  │ typephp-skeleton       启动器（290 B shell）           │
  │ libphp.so / libphpx.so PHP 运行时与 TypePHP 胶水        │
  │ lib/                  全部 .so（RPATH 已修为 $ORIGIN）  │
  │ ext/                  pdo_mysql、swoole、redis 等扩展   │
  │ php.ini               扩展注册 + opcache + 时区         │
  │ config/ public/ support/ runtime/  运行期资源           │
  │ start.sh              设 PHPRC / LD_LIBRARY_PATH 并 exec│
  └─────────────────────────────────────────────────────┘
        ↓ docker compose build app（多阶段）
  typephp-skeleton/app:0.1.0   318 MB，ubuntu:22.04 底座
```

要点：**编译发生在 builder 容器里，产物落在宿主机的 `dist/`**（compose 把 `./` 挂到 `/workspace`），所以宿主机不需要装 tpc、g++、PHP 运行时。

---

## 三、方式一：只要二进制（日常最常用）

```powershell
docker compose run --rm builder-glibc
```

发生的事：

1. compose 启动 `builder-glibc` 服务（`typephp-skeleton/builder:0.1.0`，`platform: linux/amd64`）；
2. 服务已声明三个环境变量，**不要覆盖**：

   | 变量 | 值 | 作用 |
   |---|---|---|
   | `TYPEPHP_OUTPUT_DIR` | `dist` | 产物目录 |
   | `TYPEPHP_OUTPUT_NAME` | `typephp-skeleton` | 产物文件名 |
   | `TYPEPHP_FORCE` | `1` | 强制重编，禁用增量缓存 |

3. 引擎按 `project.yml` 收集源码，PHP → C++ 转换，再并形编译（`job: 8`，实测用 4 并发）；
4. 成功后把 `dist/` 回写到宿主机。

**判据**：输出里出现 `Build successful`（门禁脚本就是匹配这一行）。失败时见第九节。

### 产物结构核对

```powershell
Get-ChildItem dist | Format-Table Name,Length
```

| 项 | 期望 |
|---|---|
| `typephp-skeleton.bin` | 数 MB，主程序 |
| `typephp-skeleton` | 约 290 B，shell 启动器 |
| `libphp.so` / `libphpx.so` | 运行时 |
| `lib/` `ext/` | 依赖库与扩展 |
| `php.ini` `start.sh` | 启动配置 |

### 运行便携包

Windows 宿主机上**不要**直接 `bash dist/start.sh`：`C:\Windows\System32\bash.exe` 只是 WSL 的中转，本机 WSL 没有安装发行版，会报 `execvpe(/bin/bash) failed`。把 `dist/` 挂进一个带 bash 的容器即可：

```powershell
docker run -d --rm --name aot-verify -p 8081:8080 `
  -v "D:\php_code\typephp-skeleton\dist:/app" ubuntu:22.04 /app/start.sh serve
```

实测结果：`/doctor` 200，`/doctor?aot=1` 的 `required_failed = 0`，`/api/test/random` 与 `/api/test/static` 200。`/api/test/admin` 返回 500 是预期——那个端点要连 MySQL，而这个临时容器没接数据库网络（日志里 redis 连接失败同理）。

`start.sh` 做了三件事，漏一件就跑不起来：

```bash
export PHPRC="$SCRIPT_DIR"            # 让 PHP 读 dist/php.ini
export PHP_INI_SCAN_DIR=""            # 屏蔽宿主机残留的 conf.d
export LD_LIBRARY_PATH="$SCRIPT_DIR:$SCRIPT_DIR/lib:$LD_LIBRARY_PATH"
exec "$SCRIPT_DIR/typephp-skeleton" "$@"
```

> **不要直接执行 `dist/typephp-skeleton.bin`**。不做 `LD_LIBRARY_PATH` 与 `PHPRC` 的话，会表现成「找不到 libphp.so」或「扩展未加载」。

---

## 四、方式二：要可交付镜像（部署用）

`Dockerfile` 是多阶段构建，一次 `build` 同时完成"编译"和"打包运行镜像"：

```powershell
docker compose build app      # 阶段1 编译 + 阶段2 组装，产出 typephp-skeleton/app:0.1.0
docker compose up -d app      # 起容器：8080（HTTP）、9502（原生 TCP）
```

阶段 1（builder）：只 `COPY` 编译需要的目录，然后 `RUN bash /entrypoint.sh`：

```
project.yml  main.php  vendor/  support/  config/  app/  public/
```

阶段 2（runtime）：`ubuntu:22.04` → 换阿里云源 → 装 `ca-certificates tzdata` → 时区 `Asia/Shanghai` → **只拷 `dist/`** 到 `/app` → 加 `docker/entrypoint.sh`。

运行镜像里没有任何编译工具，只有产物，所以是 318 MB（builder 是 1.02 GB）。

**注意阶段 1 的 COPY 清单**：新增顶层源码目录（比如 `database/`、`routes/`）时，Dockerfile 与 `project.yml` 的 `sources` 两处都要加，否则镜像里编不到。

---

## 五、方式三：从零构建编译引擎镜像

只在换机器、升级 Swoole/PHP 版本时做一次：

```powershell
docker build -t typephp-skeleton/builder:0.1.0 docker/builder/
```

`docker/builder/Dockerfile` 做的事：

| 步骤 | 内容 | 为什么 |
|---|---|---|
| 基础镜像 | `tinywan/typephp-webman-builder:v0.9.4-fixed` | 编译链自洽（tpc 与 PHPX 版本配套） |
| 换源 | 阿里云 apt | `archive.ubuntu.com` 直连易 503 |
| 装 Swoole | 从 pecl 源码编 `6.3.0`，各特性全关（sockets/openssl/http2/mysqlnd/curl/json） | 只要协程内核；Swoole 6 无 `Coroutine\MySQL`，统一 PDO + `SWOOLE_HOOK_ALL` |
| 注册扩展 | `phpenmod -v 8.4 swoole` | 引擎打包时按 conf.d 顺序把 .so 拷进 `dist/ext/` |
| 补 libphp | `cp -L /usr/lib/libphp.so /usr/lib/libphp.so.embed` | 引擎用 `find ... -type f` 找 libphp，而 Debian 里它只是符号链接 |
| 自检 | `php -m \| grep swoole` | 镜像构建期就把扩展问题暴露 |

### 镜像拉不下来怎么办

加速节点繁忙时换源拉取再重打标签（Dockerfile 头部注释里也写了）：

```powershell
docker pull docker.m.daocloud.io/tinywan/typephp-webman-builder:v0.9.4-fixed
docker tag  docker.m.daocloud.io/tinywan/typephp-webman-builder:v0.9.4-fixed `
            tinywan/typephp-webman-builder:v0.9.4-fixed
docker build -t typephp-skeleton/builder:0.1.0 docker/builder/
```

本机已验证可用的镜像（2026-11-30 spike）：

- `tinywan/typephp-webman-builder:v0.9.4-fixed`（glibc 动态，默认）
- ⚠️ **不要用** `zx-cms-typephp-builder:latest`：它的 tpc 与 PHPX 版本不配套，会报 `typephp_opcode_table_*` 链接失败

---

## 六、`project.yml`：编译配置逐项

```yaml
name: typephp-skeleton
mode: bin                 # bin=原生可执行；-m ext 可改编成 PHP 扩展挂 FPM
version: 0.1.0
php-version: "8.4"
output: bin/typephp-skeleton   # 引擎靠这个键定位产物
optimize: 2
job: 8
build-dir: build
cxx-std: c++17
```

### `sources`：编什么

```yaml
sources:
  - vendor/typephp-skeleton-core
  - support
  - config
  - app
  - main.php
```

**只有列在这里的目录才会被编进二进制。** 新增第一方目录必须同步加，否则运行期是"类不存在"。

### `ignore`：不编什么

```yaml
ignore:
  - build
  - dist
  - tests
  - web
  - vendor/typephp-skeleton-core/contracts/tests
  - ...（每个组件包一行）
```

⚠️ **`ignore` 只做路径前缀匹配，不支持 glob**。每加一个组件包，必须把它的 `tests` 目录单独列一行，否则报 `inherits from a non-existent class PHPUnit\Framework\TestCase`。

### `ext-deps`：需要哪些扩展

```yaml
ext-deps: [pdo_mysql, curl, mbstring, zlib, pcntl]
```

`bin` 模式下用于链接宿主 `libphp` 时校验；实际打进 `dist/ext/` 的扩展由 builder 镜像里的 conf.d 决定（`php.ini` 里能看到约 40 个）。

### 引入第三方 Composer 包时

`embedded-files` 段目前是注释状态：

```yaml
# embedded-files:
#   - vendor
```

默认 **`vendor` 不进二进制**，只有 `vendor/typephp-skeleton-core` 因为写在 `sources` 里才被编译。真接第三方包时，要么把它加进 `sources`（编译成代码，推荐），要么启用 `embedded-files` 打成字节码（体积大、AOT 行为要重验）。这一步和 DI 方案里的"包能不能编进二进制"是同一件事。

---

## 七、产物怎么跑

### 7.1 宿主机是 Linux / WSL2 / Git Bash

```bash
cd dist && ./start.sh serve
```

本机 WSL 没装发行版（`bash.exe` 在，但 `execvpe(/bin/bash)` 失败），所以 Windows 上请用 7.2 的容器方式。

### 7.2 只要一个能跑的容器（不重新编译）

```bash
docker run --rm -p 8080:8080 -v "$PWD/dist:/app" ubuntu:22.04 /app/start.sh serve
```

需要 `ca-certificates`（HTTPS 出站）与时区时，用 `typephp-skeleton/app:0.1.0` 更省事。

### 7.3 compose 起全栈

```powershell
docker compose up -d app        # 依赖 mysql80 + redis 自动拉起
```

`docker/entrypoint.sh` 是本项目自己写的进程管理层，不是引擎的：

- 按 `TYPEPHP_SERVER_WORKERS`（默认 `auto` = min(nproc, 4)）拉起 N 个副本，多副本自动开 `SO_REUSEPORT`；
- 每秒轮询 `/proc/<pid>/status` 判活（能识别僵尸，`kill -0` 不行）；
- 崩溃补位：窗口 60s 内 ≤3 次补位并记 ERROR，超了落排水标记 `exit 1`，交给 compose 的 `restart: unless-stopped`；
- **`rc=0` 视为主动回收**（`MAX_REQUEST` 满了优雅退出），不计崩溃预算；
- 状态写 `runtime/worker-status.json`，`/doctor` 的 `workers` 字段读它。

原因写在脚本注释里：AOT 产物里 `Swoole\Process::signal()` 回调不执行、`pcntl` 没有 `.so`，所以信号处理和进程管理只能放在 shell。

---

## 八、编译完必须做的验证

### 8.1 一句话判据

```powershell
pwsh -NoProfile -File scripts\gate.ps1
```

12 道门禁，其中第 5 道是 AOT 编译（匹配 `Build successful`），第 6 道是镜像重建 + 冒烟（`/doctor?aot=1`、三个端点 200、`RestartCount = 0`）。

只改文档时跳过重的两道：

```powershell
pwsh -NoProfile -File scripts\gate.ps1 -SkipAot -SkipSmoke
```

### 8.2 手动冒烟

```powershell
curl.exe -s "http://127.0.0.1:8080/doctor"                  # 200
curl.exe -s "http://127.0.0.1:8080/doctor?aot=1"            # data.aot.required_failed = 0
curl.exe -s -o NUL -w "%{http_code}" "http://127.0.0.1:8080/api/test/random"
docker inspect -f "{{.RestartCount}}" typephp-skeleton-app   # 0
```

**为什么必须验二进制而不是只跑 phpunit**：`docs/AOT兼容性检查清单.md` 记录过三次「Zend 全绿、二进制错」——`Timer::tick()` 静默 `exit 255`、`$ms / 1000` 走 C++ 整除、`func_num_args()` 按固定形参计数。这些都只有把代码放进 `.bin` 才能看见。

---

## 九、常见失败与排查

| 现象 | 原因 | 处理 |
|---|---|---|
| `Build successful` 不出现，日志停在 `convert:` | PHP 转换期报错（语法/继承/常量） | 往上翻第一条 `error`，通常是引用了未进 `sources` 的类 |
| `inherits from a non-existent class PHPUnit\Framework\TestCase` | 组件包 tests 未加进 `ignore` | `project.yml` 的 `ignore` 加该包 `tests` 路径 |
| `typephp_opcode_table_*` 链接失败 | builder 镜像 tpc 与 PHPX 不配套 | 换回 `typephp-skeleton/builder:0.1.0`，别用 `zx-cms-typephp-builder` |
| 容器起不来，报 `libphp.so: cannot open shared object file` | 直接跑了 `.bin` 或没设 `LD_LIBRARY_PATH` | 用 `start.sh`，不要绕过它 |
| 扩展未加载（`pdo_mysql` 缺失） | `PHPRC` 没指到 `dist/`，或 `PHP_INI_SCAN_DIR` 被宿主机污染 | 用 `start.sh`；它显式清空 `PHP_INI_SCAN_DIR` |
| 改了代码但产物没变 | 增量缓存 | `TYPEPHP_FORCE=1`（compose 已设） |
| 容器反复 Restarting | 入口脚本判定"连续崩溃"（窗口内 >3 次） | `docker logs typephp-skeleton-app` 找 `rc=`，137 是 OOM，139 是段错误 |
| 编译中途退出，`exit code 137` | Docker Desktop 内存不足 | 调大 Desktop 内存（建议 ≥ 8 GB），或降 `job` |
| Windows 上编译特别慢 | 挂载盘 I/O | 引擎已先把 `/workspace` 同步到容器原生存储；仍慢就把仓库放到 C: 盘 |
| `pull access denied` / 拉取超时 | 镜像源 | 见 5.1 换源重打标签 |

---

## 十、耗时与资源（本机实测）

- builder 镜像 1.02 GB，运行镜像 318 MB；
- 编译一次共 169 个 C++ 翻译单元，4 并发；
- **本机一次完整编译约 42 秒**（含 PCH 重建、169 文件编译、链接、打包）；
- `dist/` 合计约 137 MB，其中 `lib/` 103 MB、`ext/` 21 MB、主程序 5.5 MB；
- 内存建议 ≥ 8 GB 给 Docker Desktop，磁盘预留 ≥ 5 GB（`build/` 缓存 + `dist/`）。

---

## 十一、和 CI / 门禁的关系

`scripts/gate.ps1` 把这条链固定成两道：

```powershell
# 第 5 道
docker compose run --rm builder-glibc        # 断言输出含 'Build successful'

# 第 6 道
docker compose build app                     # 断言退出码 0
docker compose up -d app
# 30s 内 /doctor 200 → /doctor?aot=1 required_failed=0 → 3 端点 200 → RestartCount=0
```

所以「本地能编译」和「CI 能过」是同一套命令，不需要另写 CI 脚本。

---

## 十二、单文件 musl 静态（已跑通：自建 builder）

### 12.1 怎么跑

```powershell
# 直接拉 tinywan/typephp-builder:alpine 会超时（registry-1.docker.io 连不上），走 rat.dev 源
docker pull hub.rat.dev/tinywan/typephp-builder:alpine
docker tag  hub.rat.dev/tinywan/typephp-builder:alpine tinywan/typephp-builder:alpine

docker run --rm --platform linux/amd64 `
  -v "D:\php_code\typephp-skeleton:/workspace" `
  -e TYPEPHP_OUTPUT_DIR=dist-static -e TYPEPHP_OUTPUT_NAME=typephp-skeleton `
  -e TYPEPHP_FORCE=1 -e TYPEPHP_STATIC=1 `
  tinywan/typephp-builder:alpine
```

### 12.2 编译确实成功了

```text
Successfully compiled 169 files
clang ... -static -B '/opt/typephp/vendor/swoole/phpx/full-static/sdk/lib/musl' \
      --target=x86_64-unknown-linux-musl -lphpx -lphp
Build successful: /native/.../bin/typephp-skeleton
[INFO] Packaging full-static single binary...
  ELF 64-bit LSB executable, x86-64, statically linked, stripped
[SUCCESS] 🎉 Full-static AOT binary created at 'dist-static'
```

`dist-static/` 只有六项，合计 **28.0 MB**：

| 项 | 体积 |
|---|---|
| `typephp-skeleton`（单文件） | 27.9 MB |
| `config/` `public/` `support/` `runtime/` | 70 KB |
| `start.sh` | 343 B |

`ldd` 返回 `Not a valid dynamic program` —— 确实是静态链接。

### 12.3 官方镜像出的单文件：能编出来，但启动就挂

```text
Warning: Cannot load module "typephp_typephp_skeleton" because required module "pdo_mysql" is not loaded
Fatal error: Failed to startup module [typephp_typephp_skeleton]
```

`alpine:3.20`、`tinywan/typephp-builder:alpine` 里表现一致。

### 12.4 根因：镜像自带的静态 PHP 里没有 pdo_mysql、没有 swoole

实测 `php -m`，这个镜像的 PHP 只有 29 个模块：

```text
Core ctype curl date dom filter hash json lexbor libxml mbstring openssl pcntl
pcre Phar posix random readline Reflection session SimpleXML SPL standard
tokenizer uri xml OPcache zlib
```

**缺 `pdo_mysql`、`swoole`、`redis`——正好是本项目必须的三个。**

全静态模式下 `dist-static/` 里没有 `ext/` 目录，扩展不能外挂 `.so`，只能编进镜像里那份预编译的 `full-static/sdk/lib/libphp.a`。tctb 生成的最终链接命令又是固定的：

```text
clang ... -static --target=x86_64-unknown-linux-musl -lphpx -lphp
```

它不会替我们加 `-lssl -lcurl -lcares`。所以**任何新依赖都必须先并进 `libphp.a`**。

### 12.5 解决：自建 static builder，把缺的扩展编进 SDK

做法见 `docker/builder-static/`（`Dockerfile` + `build-sdk.sh`），思路是"重编 SDK 而不是改 tctb"：

1. 以 `tinywan/typephp-builder:alpine` 为基础（它自带 1.35 GB 的 full-static SDK 和 musl 工具链）；
2. 源码编**非 LTO** 的 brotli 与 curl；
3. 把 swoole 6.3.0、phpredis 6.3.0 塞进 `php-src/ext`，`buildconf --force` 后重新 `./configure`，额外打开
   `--with-openssl`、`--with-curl`、`--enable-pdo --with-pdo-mysql=mysqlnd`、`--enable-swoole`、`--enable-redis`；
4. `make -j libphp.la` 只出静态归档，再用 `ar` 把 `libssl/libcrypto/libcurl/libbrotli*/libcares/libz/libonig/libc/libstdc++` 全部并进 `libphp.a`；
5. 重编 `libphpx.a`、同步头文件，最后 `nm` 自检 5 个模块入口。

产物（`dist-static/`）：

| 项 | 值 |
|---|---|
| 单文件 `typephp-skeleton` | **40.26 MB**（静态、stripped） |
| 整个目录 | 40.33 MB |
| 内置 | PHP 8.5.0、Swoole 6.3.0、phpredis 6.3.0、OpenSSL 3.5.10、libcurl 8.11.1、c-ares、brotli、mysqlnd |

### 12.6 首次跑通的验证（`alpine:3.20` 纯净容器）

```text
/doctor           200  {"php":"8.5.0","sapi":"embed","pdo_mysql":true,"swoole":true}
/doctor?aot=1     200  "aot":{"ok":true,"total":16,"required":12,"required_failed":0,"failed":0}
/api/test/random  200
/api/test/static  200
/api/test/admin   200  ← 真查了 MySQL
```

另外两条针对性验证：

- **Redis**：接进 `typephp-skeleton_default` 网络后 `ws/sse relay` 全部订阅成功（接了 phpredis）。
- **caching_sha2 + TLS**：在 mysql80 上建 `REQUIRE SSL` + `caching_sha2_password` 的账号，改产物配置指过去，`/api/test/admin` 仍 200。MySQL 端强制 TLS，能连通就说明 mysqlnd 的 TLS 握手和 caching_sha2 全流程是通的（靠镜像自带 openssl）。

### 12.7 五处实际踩到的坑

1. **swoole 的 configure 强制查 `libssl`**：报 `Package requirements (libssl) were not met`。加 `openssl-dev openssl-libs-static`。
2. **phpredis 6.1.0 在新 PHP 上编不过**：`ext/standard/php_smart_string.h: No such file`（PHP 8 早就删了）。换 6.3.0，实测 6.3.0 / 6.4.0RC2 都能在 8.5 下编。
3. **Alpine 的 `brotli-static`、`libpsl-static` 是 GCC LTO 瘦对象**：最终链接直接调 `ld` 不带 `-plugin`，报 `plugin needed to handle lto object`；手动补 `-plugin` 又触发 `lto_wrapper_argv` 断言。只能自己编不带 LTO 的 brotli，再用"不带 psl/idn2/zstd"的 curl 替掉 `curl-static`。
4. **PHP 的 libcurl 探测只链 `-lcurl`**：静态 libcurl 的传递依赖没跟上就报 `The libcurl check failed`。configure 前把 `curl-config --static-libs` 塞进 `LIBS`。
5. **`start.sh` 是 `#!/usr/bin/env bash`**：`alpine:3.20` 没 bash，`/app/start.sh serve` 直接 `exec 127`。要么装 bash，要么直接跑二进制 `./typephp-skeleton serve`。

### 12.8 命令（构建 + 部署）

```powershell
# ① 构建一次静态 builder（约 12 分钟，1.67 GB）
docker build --platform linux/amd64 -t typephp-skeleton/builder-static:0.2.0 docker/builder-static

# ② 出单文件（约 1 分钟，169 单元）
docker run --rm --platform linux/amd64 `
  -v "D:/php_code/typephp-skeleton:/workspace" `
  -e TYPEPHP_OUTPUT_DIR=dist-static -e TYPEPHP_OUTPUT_NAME=typephp-skeleton `
  -e TYPEPHP_FORCE=1 -e TYPEPHP_STATIC=1 `
  typephp-skeleton/builder-static:0.2.0

# ③ 部署：任何 linux/amd64 容器都行，不用装 PHP
docker run -d -p 8080:8080 -w /app `
  -v "D:/php_code/typephp-skeleton/dist-static:/app" `
  alpine:3.20 /app/typephp-skeleton serve
```

要 `./start.sh serve` 那条老用法，就把最后一行换成 `-w /app alpine:3.20 sh -c "apk add -q bash && /app/start.sh serve"`。

### 12.9 部署形态：`app` 镜像换成静态单文件（已切换）

`docker-compose.yml` 的 `app` 服务现在构建 `docker/app-static/Dockerfile`，产物：

| 项 | 动态形态（旧 `app:0.1.0`） | 静态形态（`app:0.2.0-static`） |
|---|---|---|
| 镜像 | 318 MB | **70.3 MB** |
| `/app` 内容 | `ext/ lib/ libphp.so libphpx.so php.ini *.bin 启动器 config support public runtime` | **`typephp-skeleton`（40.3 MB）+ `public/` + `runtime/` + `start.sh` + `entrypoint.sh`** |
| 依赖 | glibc ≥ 2.31（`ubuntu:22.04` 底座） | 无（musl 静态，`alpine:3.20`） |
| 扩展 | 外挂 `.so` | 全编进二进制 |

`entrypoint.sh` 没改，仍然是「N 副本 + 自愈 + SIGTERM 排水」；只是它调的 `start.sh` 换成了三行 POSIX sh（原版 tctb 生成的是 bash，alpine 里没有）。

实测（4 副本、reuse_port=on）：`/doctor` 200（`pdo_mysql/swoole=true`、`workers 4/4`）、`/api/test/random` 200、`/api/test/static` 200、`/api/test/admin` 200。

回滚：把 `docker-compose.yml` 里 `app` 的 `dockerfile` / `args` / `image` 三行指回 `Dockerfile` + `app:0.1.0`，`docker compose up -d app` 即可（旧镜像仍在本地）。

---

**日期**：2026-12-03　**机器**：ZX（Windows，PowerShell 7）　**HEAD**：`7ae3a14`

### 命令

```powershell
cd D:\php_code\typephp-skeleton
docker compose run --rm builder-glibc 2>&1 | Tee-Object .doubao\aot-build.log
```

### 结果

| 项 | 值 |
|---|---|
| 耗时 | 18:29:35 → 18:30:18，**约 42 秒** |
| 翻译单元 | 169 个，4 并发 |
| 日志行数 | 778 行 |

关键输出：

```text
[pch] built: build/cache/pch/466f2fee67a964df274c351a/typephp_pch.hpp.gch
Starting parallel compilation with 4 jobs for 169 files
[169/169] 100% vendor/typephp-skeleton-core/http/src/MimeTypes.cc
Successfully compiled 169 files
Build successful: /native/20261203T102935Z-1/bin/typephp-skeleton
[INFO] Packaging PHP extensions from /usr/lib/php/20240924 to dist/ext/ ...
[SUCCESS] Portable directory created at 'dist' (run ./start.sh from it)
```

### 产物体积

| 项 | 体积 |
|---|---|
| `lib/` | 103,401,600 B（约 99 MB） |
| `ext/` | 20,817,568 B（约 20 MB） |
| `typephp-skeleton.bin` | 5,516,920 B（5.3 MB） |
| `libphp.so` | 5,967,896 B |
| `libphpx.so` | 1,050,368 B |
| `typephp-skeleton`（启动器） | 290 B |
| `support/` `config/` `public/` | 约 71 KB |

### 便携包实测运行

```powershell
docker run -d --rm --name aot-verify -p 8081:8080 `
  -v "D:\php_code\typephp-skeleton\dist:/app" ubuntu:22.04 /app/start.sh serve
```

启动日志（节选，redis 报错是没接数据库网络，属预期）：

```text
serve: listening on 0.0.0.0:8080 (Swoole 协程 HTTP, pid: 1, reuse_port: off,
  max_coroutine: 200000, max_conn: 8192, package_max_length: 8388608,
  buffer_output_size: 8388608, max_request: 200000, graceful_timeout: 10s)
```

| 检查 | 结果 |
|---|---|
| `/doctor` | 200 |
| `/doctor?aot=1` → `data.aot.ok` | `True` |
| `/doctor?aot=1` → `data.aot.required_failed` | `0` |
| `/api/test/random` | 200 |
| `/api/test/static` | 200 |
| `/api/test/admin` | 500（该端点需 MySQL，此容器未接 DB 网络） |
