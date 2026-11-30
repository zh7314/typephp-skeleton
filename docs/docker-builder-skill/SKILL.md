---
name: docker-builder-skill
description: docker-typephp-builder（TypePHP AOT 编译 Docker 引擎）使用与二次定制技能。当任务涉及：用 Docker 容器把 PHP 项目一键 AOT 编译成 Linux 原生二进制/便携包、编写或调试编译容器的 Dockerfile/compose、扩展编译镜像（加 swoole 等扩展）、排查 entrypoint 报错（output 校验/产物定位/便携包打包）、或 typephp-skeleton 的 builder 镜像定制时使用。
---

# docker-typephp-builder 引擎技能

> 知识基线：本地仓库 `C:\Users\zx\Desktop\phpmyadmin\docker-typephp-builder`（MIT，Tinywan）。
> 实战基线：typephp-skeleton 项目 2026-11-30 真实编译验证（21 文件 AOT 编译 + 便携包打包 + 容器运行全通过）。

## 1. 引擎定位

把 TypePHP AOT 编译全链路（同步 → tpc 编译 → 链接 → ldd 追踪打包）封装进容器。
宿主机只需挂载源码到 `/workspace`，运行镜像即产出自包含 `dist/` 便携包。两种形态：

| 形态 | 镜像 | 产物 | 适用 |
|---|---|---|---|
| Alpine Musl 全静态 | `tinywan/typephp-builder:alpine` | ~6MB 单文件，零依赖，Scratch 直跑 | 极致分发；**无 PHP 扩展运行时**（embed core 是 PHP 8.5 libphp.a） |
| Ubuntu Glibc 便携包 | `tinywan/typephp-builder:glibc` | `<name>.bin` + lib/ + ext/ + php.ini + 启动器 | **typephp-skeleton 主线**；需要 pdo_mysql/swoole 等扩展时唯一可行形态 |

⚠️ 本项目实测注意：`tinywan/typephp-webman-builder:v0.9.4-fixed`（glibc）本地可用且编译链自洽；
`zx-cms-typephp-builder:latest` 的 tpc 与 PHPX 版本不配套（`typephp_opcode_table_*` undefined reference 链接失败），**禁用**。

## 2. 一键编译工作流（glibc）

```bash
# 在项目根目录（须含 project.yml，output 键必填且必须带目录前缀）
docker run --rm \
  -e TYPEPHP_OUTPUT_DIR=dist -e TYPEPHP_OUTPUT_NAME=typephp-skeleton -e TYPEPHP_FORCE=1 \
  -v "$(pwd)":/workspace \
  tinywan/typephp-webman-builder:v0.9.4-fixed

# 环境自检
docker run --rm tinywan/typephp-webman-builder:v0.9.4-fixed doctor
```

或走 typephp-skeleton 的 compose：`docker compose run --rm builder-glibc`。

### 环境变量

| 变量 | 默认 | 说明 |
|---|---|---|
| `TYPEPHP_OUTPUT_DIR` | `dist` | 便携包输出目录（相对 /workspace，须安全相对路径） |
| `TYPEPHP_OUTPUT_NAME` | 从 project.yml `output` 的 basename 推断 | 产物名；兜底 `app-server`；仅允许 `[A-Za-z0-9._-]` |
| `TYPEPHP_FORCE` | `0` | 输出目录已存在时 `1` 强制覆盖（否则报错退出） |
| `TYPEPHP_STATIC`（仅 alpine） | `1` | `1` 时 tpc 追加 `--full-static --compiler=clang` |

## 3. entrypoint.sh 内部机制（glibc 全流程）

读懂此节即可诊断 90% 的引擎报错。流程按序：

1. **doctor 短路**：参数为 `doctor|--doctor` 时打印环境信息退出。
2. **原生存储同步**：把 /workspace `tar` 同步到 `/native/<build_id>`（排除 `.git`/`runtime`/`build`/`<output_dir>`/`.typephp`）。
   → 规避 Docker Desktop 9P/virtiofs 挂载 I/O 延迟；**编译读的是容器内副本，不是挂载目录**。
3. **project 定位**：优先 `project.linux.yml`（根目录→build/），再 `project.yml`（根目录→build/）。找不到直接 `[ERROR] project configuration ... not found!`。
   ⚠️ 自定义 `--entrypoint sh` 绕过 entrypoint 时若仍落到它（如未覆盖完整），先想到此检查。
4. **output 键解析**：awk 抽取 project.yml 的 `output:`（去引号）。校验 `^[A-Za-z0-9._/-]+$` + 安全相对路径（段不得为 `.`/`..`/空）。
   ⚠️ **铁律：output 必须带目录前缀**，如 `bin/typephp-skeleton`。裸文件名会被归一化为 `./typephp_skeleton`（含 `.` 段）→ `[ERROR] ... unsafe` 退出。
5. **归一化规则**：`dirname(output)/basename(output)` 且 **basename 中 `-` 全部替换为 `_`**。tpc 实际写出的产物若不带 `_`，引擎自动回退找归一化路径——所以产物名含 `-` 是安全的。
6. **并行度**：`nproc` 封顶 8，`sed` 直接改写容器内副本 project.yml 的 `job:` 行（不回写挂载目录）。
7. **编译**：`tpc project.yml --no-progress`（glibc 不加 `--full-static`）。
8. **ldd 预检**：`LD_LIBRARY_PATH=PHPX/lib:/usr/lib ldd`，有 `not found` 即失败退出。
9. **打包** stage_dir：
   - `<name>.bin`（0755，编译产物改名）
   - `ext/`：`php-config --extension-dir`（/usr/lib/php/20240924）下**全部 .so 拷入**
   - `lib/`：对 .bin、ext/*.so 逐个 ldd 追踪非平台库（libc/ld-linux/libm/libpthread/libdl/librt/libstdc++/libgcc_s 除外）拷入
   - 根下 `libphp.so` + `libphpx.so`（find /opt /usr 强制找到，缺失即失败）
   - patchelf 修 RPATH：bin 和 lib/ → `$ORIGIN:$ORIGIN/lib`；ext/ → `$ORIGIN/../lib:$ORIGIN:$ORIGIN/..`
   - `php.ini`：生成干净运行时（memory_limit=4G、`extension_dir="./ext"`、zend_extension=opcache.so、date.timezone=Asia/Shanghai），再按 `/etc/php/*/cli/conf.d/*.ini` 顺序追加 `extension=xxx.so`（已在 ext/ 里的才追加）
   - `<name>` 启动器（sh）：cd 到包目录、`PHPRC=包目录`、`LD_LIBRARY_PATH=$DIR:$DIR/lib`、exec `.bin`
   - `start.sh`（bash）：同上再套一层，找不到可执行文件报错
   - 运行资源：`config/ public/ support/`（剔除 support/bootstrap.php）、`runtime/logs views`、`app/view`、`app/functions.php`、build-manifest.json
10. **回写**：stage_dir `cp -a` 到挂载目录 `<TYPEPHP_OUTPUT_DIR>`；已存在且未 FORCE 则报错；失败时清理 stage。

## 4. 二次定制镜像（加 swoole 等扩展）

镜像 PHP 是 Debian 打包（Ondrej PPA）PHP 8.4.26 NTS + embed，phpize/php-config/g++/make/autoconf/pkg-config 齐全，
头文件在 `/usr/include/php/20240924`，扩展目录 `/usr/lib/php/20240924`，conf.d 在 `/etc/php/8.4/{cli,embed}/conf.d`。
**镜像无 pecl/php-pear**，源码直编是标准路径：

```dockerfile
FROM tinywan/typephp-webman-builder:v0.9.4-fixed
ARG SWOOLE_VERSION=6.3.0
RUN apt-get update && apt-get install -y --no-install-recommends zlib1g-dev \
    && rm -rf /var/lib/apt/lists/* \
    && curl -fsSL -o /tmp/swoole.tgz https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz \
    && tar xzf /tmp/swoole.tgz -C /tmp && cd /tmp/swoole-${SWOOLE_VERSION} \
    && phpize \
    && ./configure --enable-sockets=no --enable-openssl=no --enable-http2=no \
                   --enable-mysqlnd=no --enable-swoole-curl=no --enable-swoole-json=no \
    && make -j"$(nproc)" && make install \
    && echo "extension=swoole.so" > /etc/php/8.4/mods-available/swoole.ini \
    && phpenmod -v 8.4 swoole \
    && php -m | grep -i swoole
```

要点（实战验证）：
- **编译 flags 极简**：Swoole 6 协程内核自带，sockets/openssl/http2/mysqlnd/curl/json 全关，仅需 zlib1g-dev（镜像已有）。
- **注册用 phpenmod**（Debian 规范）：写 mods-available + `phpenmod -v 8.4`，cli 与 embed 的 conf.d 一起生效；
  entrypoint 打包时按 conf.d 顺序自动把 swoole.so 追加进 dist/php.ini 并拷进 ext/。
- **Swoole 6 行为差异**：已移除 `Swoole\Coroutine\MySQL` 客户端（统一走 PDO + `SWOOLE_HOOK_ALL`）；`Response->status` 是方法非属性。
- 构建后打标签：`docker build -t typephp-skeleton/builder:0.1.0 docker/builder/`。

## 5. 镜像拉取受阻（加速节点繁忙）

Docker Hub 直连或加速节点 403（"免费节点当前繁忙"广告页）时，标准解法 daocloud 换源 + 重打标签：

```bash
docker pull docker.m.daocloud.io/<vendor>/<image>:<tag>
docker tag  docker.m.daocloud.io/<vendor>/<image>:<tag> <vendor>/<image>:<tag>
```

已验证可用：`docker.m.daocloud.io/library/ubuntu:22.04`、`docker.m.daocloud.io/phpswoole/swoole:php8.4-alpine`。
pecl.php.net 直连可达（HTTP 200），源码下载 `https://pecl.php.net/get/<ext>-<ver>.tgz` 不受影响。

## 6. 排障速查（实战积累）

| 症状 | 根因 | 处置 |
|---|---|---|
| `project configuration not found` | workspace 无 project.yml；或 docker run 未覆盖 entrypoint 却换了 CMD | 放好 project.yml；调试用 `--entrypoint sh` + `-c` |
| `output must be a safe ... path` / `Normalized ... unsafe` | project.yml `output:` 裸文件名 | 改为 `bin/<name>`（目录前缀必须有） |
| `typephp_opcode_table_* undefined reference` | 镜像 tpc 与 PHPX 版本不配套（zx-cms 镜像） | 换 `tinywan/typephp-webman-builder:v0.9.4-fixed` |
| 编译成功但 `Compiled executable not found` | output 与 tpc 实际产物名不一致 | 引擎已兼容 `-`→`_` 归一化回退；仍失败则检查 tpc 输出路径 |
| dist 运行时区警告 Invalid date.timezone | 运行镜像 purge 了 tzdata | 保留 tzdata 或 `ln -sf /usr/share/zoneinfo/... /etc/localtime` |
| Windows 挂载编译奇慢 | 9P/virtiofs I/O 延迟 | 引擎已自动同步容器内存储，无需处理；勿绕过 entrypoint 直跑 tpc 于挂载目录 |
| `sh start.sh` 报 Bad substitution | start.sh 是 bash 脚本（BASH_SOURCE） | 用 `./start.sh` 或 `bash start.sh`，别用 sh |

## 7. 与 typephp-skeleton 的对接约定

- compose 服务 `builder-glibc`：镜像建议用定制版 `typephp-skeleton/builder:<ver>`（含 swoole），ENV 与 §2 相同。
- `app` 多阶段构建：builder 阶段直接跑 `bash /entrypoint.sh`；runtime 阶段（ubuntu:22.04 + tzdata）只拷 dist/，
  `ENTRYPOINT ["./start.sh"]`、`CMD ["serve"]`。
- dist/ 与 bin/ 进 .gitignore；产物验证 `docker compose run --rm app doctor`。
