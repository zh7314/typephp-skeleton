# =============================================================================
# TypePHP 镜像：以 phpswoole/swoole:6.3-php8.4 作为**唯一**基础镜像
#
#   toolchain    同一镜像 + cmake/pcntl + 现编 libphpx.so（AOT 编译组件都在这一层）
#   builder      同一镜像继续叠：composer install + vendor/bin/tpc.php 编译，产物 /out/typephp-app
#   runtime      回到 phpswoole/swoole:6.3-php8.4 原样 + 编译产物，二进制就在这个镜像里跑
#   runtime-aot  runtime 的别名（compose 的 app-aot 服务沿用这个名字）
#
# 与上一版（php:8.4.28-cli + 官方 docker-swoole Dockerfile 原文自己搭）的差别：
#
#   1) 基础镜像换成 phpswoole/swoole:6.3-php8.4 —— 官方编好的 Swoole 6.3、redis/igbinary/
#      pdo_mysql/sockets/sodium、tini、supervisor、autoreload 都在里面，构建期不用再下
#      Swoole 与 PECL 源码、不用重编扩展。
#   2) PHP 与 libphp.so 同源：镜像自带 /usr/local/lib/libphp.so（官方 PHP 镜像本来就
#      --enable-embed），php-config、/usr/local/include/php、/usr/src/php.tar.xz 也都在，
#      所以 libphpx.so 直接用镜像里的 php-config 编，PHP ABI 天然一致（文档「优先使用已有本地库」）。
#   3) 运行面就是同一个镜像：不再有 debian:trixie-slim + 手工裁的 PHP 运行库，
#      也不再维护那一长串 ldd 推导出来的运行库清单。代价是镜像从 212MB 变成 ~850MB
#      （换来 PHP CLI、完整扩展、tini/supervisor 都在，排障不用另起容器）。
#   4) 编译器仍是项目级 dev 依赖：composer.json 的 require-dev 里 `swoole/typephp`，
#      编译命令 `vendor/bin/tpc.php project.yml -O2`（https://www.swoole.com/aot/zh/docs/composer）。
#
# 升级：改 SWOOLE_IMAGE 的 tag（或钉 digest）。镜像换 PHP 版本时 libphp.so 跟着换，
# 而 libphpx.so 用同一镜像的 php-config 现编，因此不存在 ABI 分叉；只有 swoole/phpx
# 包版本变化时才需要动 PHPX_VERSION（builder 里有显式比对，不一致直接失败并报出目标版本）。
#
# 钉 digest（可选，换 tag 时顺手更新）：
#   docker inspect phpswoole/swoole:6.3-php8.4 --format '{{index .RepoDigests 0}}'
#   当前: phpswoole/swoole@sha256:880cb3e53f0601d6f1e9d3433b6ee58dfb85fc1e01ed3a6a02ebd11e6e9a933a
# =============================================================================

ARG SWOOLE_IMAGE=phpswoole/swoole:6.3-php8.4

# =============================================================================
# toolchain：编译底座（compose 的 toolchain 服务，也是 builder 的底座）
#
# 只补三样基础镜像没有的东西：
#   cmake + gmp/mpfr 头文件   编 libphpx.so 用（gcc/g++/make/pkg-config 镜像自带）
#   pcntl                     project.yml 的 ext-deps 要它，镜像默认没有（优雅停机兜底）
#   libphpx.so                用镜像自己的 php-config 现编，$PHP_HOME=/usr/local
# =============================================================================
FROM ${SWOOLE_IMAGE} AS toolchain

# 只钉 phpx（C++ 源码）版本，要与项目 composer.lock 里 swoole/phpx 一致；builder 会显式比对。
ARG PHPX_VERSION=2.9.8

ENV COMPOSER_NO_INTERACTION=1 \
    COMPOSER_ALLOW_SUPERUSER=1 \
    PHP_HOME=/usr/local \
    PHPX_HOME=/opt/phpx \
    PHPX_SRC=/tmp/phpx-src

# -----------------------------------------------------------------------------
# T1. 编译依赖
#
# 文档「环境要求」列的 build-essential/cmake/pkg-config/libgmp-dev/libmpfr-dev。
# 镜像已带 gcc/g++/make/autoconf/phpize，这里只补 cmake 与 gmp/mpfr 头文件。
# cmake 必须 3.24+（trixie 自带 3.31）。
#
# apt 的包索引与 .deb 都挂 cache mount：不写进镜像层（省体积），重建时也不用重新下载。
# 所以这里不再 rm -rf /var/lib/apt/lists（那是给「索引落在层里」时用的）。
# -----------------------------------------------------------------------------
RUN --mount=type=cache,target=/var/lib/apt/lists,sharing=locked \
    --mount=type=cache,target=/var/cache/apt,sharing=locked \
    set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        cmake build-essential pkg-config libgmp-dev libmpfr-dev; \
    cmake --version | head -1

# -----------------------------------------------------------------------------
# T2. pcntl
#
# 镜像没有 pcntl（官方不编这个扩展），而 project.yml 的 ext-deps 要求它。
# /usr/src/php.tar.xz 镜像保留着，docker-php-source extract 可用，编完再删。
# -----------------------------------------------------------------------------
RUN set -eux; \
    docker-php-source extract; \
    docker-php-ext-install -j"$(nproc)" pcntl; \
    docker-php-source delete; \
    php -r 'exit(function_exists("pcntl_signal") ? 0 : 1);'

# -----------------------------------------------------------------------------
# T3. swoole/phpx 源码
#
# 只为编 libphpx.so 取 C++ 源码，不装编译器：在临时空项目里 require 一次 swoole/phpx，
# 把 vendor/swoole/phpx 拷出来用，临时目录随后删掉。
# -----------------------------------------------------------------------------
RUN set -eux; \
    mkdir -p "${PHPX_SRC}"; \
    composer require --working-dir="${PHPX_SRC}" \
        --no-interaction --no-progress "swoole/phpx:~${PHPX_VERSION}"; \
    test -f "${PHPX_SRC}/vendor/swoole/phpx/CMakeLists.txt"; \
    composer show --working-dir="${PHPX_SRC}" swoole/phpx | head -4

# -----------------------------------------------------------------------------
# T4. libphpx.so
#
# 参数照文档「手工构建 PHPX」：-Dphp_dir 指向 PHP_HOME，保证 PHPX 与 libphp.so 用同一套
# 头文件（文档「PHP ABI 一致性」）。并行数取 min(CPU, 8)。
# 版本写进 .phpx-version，供 builder 与项目 vendor 里的 swoole/phpx 比对。
# -----------------------------------------------------------------------------
RUN set -eux; \
    cp -a "${PHPX_SRC}/vendor/swoole/phpx" "${PHPX_HOME}"; \
    jobs="$(nproc)"; \
    [ "${jobs}" -le 8 ] || jobs=8; \
    cmake -S "${PHPX_HOME}" -B "${PHPX_HOME}/build" \
        -DCMAKE_BUILD_TYPE=Release \
        -DBUILD_TESTS=OFF \
        -Dphp_dir="${PHP_HOME}"; \
    cmake --build "${PHPX_HOME}/build" --parallel "${jobs}" --target phpx; \
    test -f "${PHPX_HOME}/lib/libphpx.so"; \
    test -d "${PHPX_HOME}/include"; \
    test -d "${PHPX_HOME}/src"; \
    ver="$(composer show --working-dir="${PHPX_SRC}" swoole/phpx | awk '/^versions/{print $NF}')"; \
    printf '%s\n' "${ver#v}" > "${PHPX_HOME}/.phpx-version"; \
    rm -rf "${PHPX_HOME}/build" "${PHPX_SRC}" /root/.composer; \
    cat "${PHPX_HOME}/.phpx-version"

# compose 的 toolchain 服务按 `tpc xxx` 调用（tpc 来自挂载项目的 vendor/bin/tpc.php）
WORKDIR /src

COPY docker/scripts/toolchain-entrypoint.sh /usr/local/bin/typephp-toolchain-entrypoint
RUN chmod +x /usr/local/bin/typephp-toolchain-entrypoint

ENTRYPOINT ["/usr/local/bin/typephp-toolchain-entrypoint"]
CMD ["tpc", "--version"]

# =============================================================================
# builder：composer install + vendor/bin/tpc.php 编译，产物 /out/${APP_BINARY}
# =============================================================================
FROM toolchain AS builder

# 编译输入：project.yml（框架项目）或带 main() 的单个 php 文件
ARG TPC_INPUT=project.yml
ARG TPC_ARGS=-O2
ARG APP_BINARY=typephp-app
# 不能加 --no-dev：tpc.php 来自 require-dev 的 swoole/typephp，装了 --no-dev 就没有编译器
ARG COMPOSER_FLAGS=--prefer-dist --no-progress --optimize-autoloader

WORKDIR /src
COPY . .

RUN --mount=type=cache,target=/tmp/composer-cache \
    if [ -f composer.json ]; then \
        COMPOSER_CACHE_DIR=/tmp/composer-cache composer install ${COMPOSER_FLAGS}; \
    else \
        echo "no composer.json, skip composer install"; \
    fi

# -----------------------------------------------------------------------------
# B1. 编译器与 phpx 版本对齐检查
#
# 项目 vendor 里的 swoole/typephp（tpc.php）与 toolchain 编 libphpx.so 用的 phpx 是
# 两个独立解析的包：typephp 升级常会连带抬 phpx 版本，而 libphpx.so 固定在镜像层里。
# 不一致时头文件与 .so 不匹配，报错要到链接期才出现，所以这里显式拦下。
# -----------------------------------------------------------------------------
RUN set -eux; \
    test -f vendor/bin/tpc.php || { \
        echo "vendor/bin/tpc.php 不存在：项目需要在 require-dev 里装 swoole/typephp" >&2; \
        echo "  composer require --dev swoole/typephp:^0.10" >&2; \
        exit 1; \
    }; \
    want="$(composer show swoole/phpx 2>/dev/null | awk '/^versions/{print $NF}' | sed 's/^v//' || true)"; \
    have="$(sed 's/^v//' "${PHPX_HOME}/.phpx-version" 2>/dev/null || true)"; \
    echo "phpx: 项目 vendor=${want:-?} 镜像 libphpx=${have:-?}"; \
    if [ -z "${want}" ] || [ -z "${have}" ] || [ "${want}" != "${have}" ]; then \
        echo "phpx 版本不一致或不明确：把 Dockerfile 的 PHPX_VERSION 改成 ${want:-项目 vendor 里的版本} 后重建 toolchain" >&2; \
        exit 1; \
    fi; \
    php vendor/bin/tpc.php --version

# -----------------------------------------------------------------------------
# B2. 编译并**跑一次真产物**
#
# 不再单编 hello 冒烟：上一版需要它，是因为 libphpx 现编、libphp.so 来自另一个 stage，
# ABI 不合只在链接/启动时才炸。现在 php-config、libphp.so、头文件、运行镜像同源，
# 这类风险已由 T4 的同源构建 + B1 的版本比对挡住。
#
# 「能链接」仍然不等于「能启动」（rpath 错、dlopen 缺符号都要到运行才暴露），所以编译完
# 直接无参跑一次产物：它只打印 help 并 exit 0，等价于一次启动自检，且不必多编一个替身。
# 产物自带 rpath（-Wl,-rpath,/usr/local/lib:/opt/phpx/lib），不用设 LD_LIBRARY_PATH。
#
# tpc 的 C++ 中间产物缓存在 <项目>/build，这里挂 cache mount：改一个文件重建时只重编变动的
# 那几个 .cc，而不是 173 个（实测 23s → 3s 量级）。缓存不写进镜像层。
# -----------------------------------------------------------------------------
RUN --mount=type=cache,target=/src/build \
    set -eux; \
    test -e "${TPC_INPUT}" || { \
        echo "编译入口不存在: ${TPC_INPUT}" >&2; \
        exit 1; \
    }; \
    mkdir -p /out; \
    php vendor/bin/tpc.php "${TPC_INPUT}" ${TPC_ARGS} --no-progress -o "/out/${APP_BINARY}"; \
    test -x "/out/${APP_BINARY}"; \
    strip --strip-unneeded "/out/${APP_BINARY}"; \
    out="$( "/out/${APP_BINARY}" 2>&1 )" || { \
        echo "产物编译成功但启动失败：" >&2; \
        echo "${out}" >&2; \
        exit 1; \
    }; \
    echo "${out}" | head -3; \
    echo "${out}" | grep -q 'commands: serve' || { \
        echo "产物启动输出不符合预期（无参应打印 help）" >&2; \
        exit 1; \
    }; \
    ls -l "/out/${APP_BINARY}"

# =============================================================================
# runtime-full：phpswoole/swoole:6.3-php8.4 原样 + 编译产物（未剪裁，1.0GB 里有编译工具）
#
# 不复用 toolchain 当运行底座：它带着 cmake/头文件/源码，体积更大且没必要。
# 这里重新 FROM 基础镜像，只搬「编出来的东西」：
#   pcntl.so + ini        toolchain 里现编的扩展（基础镜像没有）
#   /opt/phpx/lib         现编的 libphpx.so
#   /app/typephp-app      tpc 产物
# 其余（libphp.so、swoole/redis/igbinary/pdo_mysql、tini、PHP CLI）全部是基础镜像自带的。
#
# 这一层本身 844MB+，默认交付用的是下面剪裁过的 runtime。保留这个 target 是为了排障：
# 里面 gcc、composer、supervisor、php-cgi 都还在。
# =============================================================================
FROM ${SWOOLE_IMAGE} AS runtime-full

ARG APP_BINARY=typephp-app
ARG APP_UID=10001
ARG APP_GID=10001
ARG PHP_MEMORY_LIMIT=1G
# 重新声明全局 ARG 才能在 stage 内取值（写进 BUILD-INFO.txt，便于确认镜像底）
ARG SWOOLE_IMAGE=phpswoole/swoole:6.3-php8.4

ENV DEBIAN_FRONTEND=noninteractive \
    APP_BINARY=${APP_BINARY} \
    TZ=UTC \
    LANG=C.UTF-8 \
    PHP_HOME=/usr/local \
    PHPX_HOME=/opt/phpx \
    LD_LIBRARY_PATH=/usr/local/lib:/opt/phpx/lib \
    TYPEPHP_SERVER_MODE=master

# 扩展目录整份覆盖：内容与基础镜像一致，只多一个 pcntl.so
# （目录名带 PHP API 版本号，不写死，换 PHP 版本也不用改）
COPY --from=toolchain /usr/local/lib/php/extensions /usr/local/lib/php/extensions
COPY --from=toolchain /usr/local/etc/php/conf.d/docker-php-ext-pcntl.ini /usr/local/etc/php/conf.d/docker-php-ext-pcntl.ini
COPY --from=toolchain /opt/phpx/lib /opt/phpx/lib
# 版本标记跟着进镜像，写进 BUILD-INFO.txt；排障时能直接确认 libphpx 与 vendor 是否同版本
COPY --from=toolchain /opt/phpx/.phpx-version /opt/phpx/.phpx-version

COPY --from=builder /out/${APP_BINARY} /app/${APP_BINARY}
# 静态资源目录运行时要读（/api/test/static 直接走 /app/public）
COPY --from=builder /src/public /app/public
COPY docker/conf.d/99-typephp.ini /usr/local/etc/php/conf.d/99-typephp.ini
COPY docker/scripts/aot-entrypoint.sh /usr/local/bin/entrypoint

# -----------------------------------------------------------------------------
# 运行期 ini
#
# 基础镜像不带 php.ini（只有 php.ini-production/-development），内存上限、错误去向这些
# 必须自己写。opcache 的 ini 去掉：embed SAPI 下不分配共享内存，AOT 产物也用不到它
# （见 docs §二十二）。
# -----------------------------------------------------------------------------
RUN set -eux; \
    printf '%s\n' \
        "memory_limit=${PHP_MEMORY_LIMIT}" \
        'precision=17' \
        'error_reporting=E_ALL' \
        'display_errors=0' \
        'display_startup_errors=0' \
        'log_errors=1' \
        'error_log=/dev/stderr' \
        'date.timezone=UTC' \
        'zend.assertions=-1' \
        > /usr/local/etc/php/conf.d/99-runtime.ini; \
    rm -f /usr/local/etc/php/conf.d/docker-php-ext-opcache.ini; \
    chmod +x /usr/local/bin/entrypoint "/app/${APP_BINARY}"; \
    groupadd -g "${APP_GID}" typephp; \
    useradd -u "${APP_UID}" -g typephp -s /bin/bash -M -d /app typephp; \
    mkdir -p /app/runtime /app/public/uploads; \
    printf '%s\n' \
        "file=${APP_BINARY}" \
        "built_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
        "sha256=$(sha256sum "/app/${APP_BINARY}" | cut -d' ' -f1)" \
        "size_bytes=$(wc -c < "/app/${APP_BINARY}" | tr -d ' ')" \
        "php=$(php -r 'echo PHP_VERSION;')" \
        "swoole=$(php -r 'echo SWOOLE_VERSION;')" \
        "phpx=$(cat /opt/phpx/.phpx-version 2>/dev/null || echo unknown)" \
        "base_image=${SWOOLE_IMAGE}" \
        > /app/BUILD-INFO.txt; \
    chown -R typephp:typephp /app

# 扩展自检：基础镜像的扩展 + 我们补的 pcntl 必须都能加载
RUN set -eux; \
    php -r 'foreach (["swoole","pdo_mysql","redis","igbinary","pcntl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing ext: $e\n"); exit(1); } }'; \
    php -r 'exit(defined("SWOOLE_VERSION") && function_exists("pcntl_signal") ? 0 : 1);'

# 动态链接自检：二进制与两个 .so 的依赖必须都能解析。基础镜像已带全部运行库，
# 这条主要拦「换了基础镜像 tag、依赖变了」的情况。
RUN set -eux; \
    libs="/app/${APP_BINARY} /usr/local/lib/libphp.so /opt/phpx/lib/libphpx.so"; \
    if ldd ${libs} | grep -i "not found"; then \
        echo "上面这些共享库在基础镜像里不存在" >&2; \
        exit 1; \
    fi

WORKDIR /app
USER typephp

EXPOSE 9501
STOPSIGNAL SIGTERM
# 基础镜像的 ENTRYPOINT 是 tini + /entrypoint.sh（supervisor 那套），这里换成 AOT 产物入口；
# tini 保留：AOT 二进制是 PID 1 的子进程，僵尸回收交给它
ENTRYPOINT ["/usr/bin/tini", "-s", "--", "/usr/local/bin/entrypoint"]

# =============================================================================
# runtime-pruned：把运行期用不到的东西从 runtime-full 里删掉
#
# 基础镜像为了能编 Swoole/PECL 扩展，把整套 binutils+gcc 留在里面（/usr/libexec/gcc 101MB、
# /usr/lib/gcc 26MB、binutils 几十 MB），还带着 python3+supervisor（28MB）、php 源码（14MB）、
# 头文件（8MB）、php-cgi/phpdbg（各 21MB）、gcc 的 sanitizer 库（28MB）。AOT 产物运行时全都用不到。
#
# 注意：在普通 FROM 里删除只是「在新层里隐藏」，旧层的字节还在，镜像不会变小。所以下面紧接着
# 用 FROM scratch + COPY 把整棵树拍平（见 runtime），删掉的字节才真正消失：844MB → 约 470MB。
# 代价：运行镜像里没有 gcc/composer/supervisor 了；要排查这类东西用 runtime-full。
# =============================================================================
FROM runtime-full AS runtime-pruned

# runtime-full 末尾是 USER typephp，剪裁要 apt/dpkg，先切回 root（最终镜像的 USER 在 runtime 重新声明）
USER root

RUN set -eux; \
    apt-get purge -y --no-install-recommends \
        gcc g++ cpp cpp-14 g++-14 gcc-14 binutils binutils-common \
        binutils-x86-64-linux-gnu dpkg-dev autoconf make pkg-config \
        python3 python3-minimal python3.13 supervisor inotify-tools \
        libasan8 libtsan2 libubsan1 libhwasan0 liblsan0; \
    rm -rf /usr/libexec/gcc /usr/lib/gcc \
           /usr/src \
           /usr/local/include \
           /usr/share/doc /usr/share/man \
           /usr/local/bin/phpize /usr/local/bin/php-config \
           /usr/local/bin/php-cgi /usr/local/bin/phpdbg \
           /usr/local/bin/composer \
           /usr/bin/composer \
           /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini-development \
           /var/lib/apt/lists/* /var/cache/apt/archives/* /root/.cache; \
    mkdir -p /tmp /var/tmp /run; \
    chmod 1777 /tmp /var/tmp; \
    touch /tmp/.keep /var/tmp/.keep /run/.keep; \
    php -r 'exit(extension_loaded("swoole") && function_exists("pcntl_signal") ? 0 : 1);'

# =============================================================================
# runtime：剪裁后的运行镜像（拍平成单层，默认交付这个）
#
# FROM scratch + COPY / 会把上面删掉的文件真正去掉，代价是**镜像元数据不随文件走**：
# ENV / USER / WORKDIR / EXPOSE / STOPSIGNAL / ENTRYPOINT 必须在这里重新声明一遍。
# /etc/passwd 里有 typephp，所以 USER typephp 能解析。
# =============================================================================
FROM scratch AS runtime

ARG APP_BINARY=typephp-app

ENV APP_BINARY=${APP_BINARY} \
    TZ=UTC \
    LANG=C.UTF-8 \
    PHP_HOME=/usr/local \
    PHPX_HOME=/opt/phpx \
    LD_LIBRARY_PATH=/usr/local/lib:/opt/phpx/lib \
    TYPEPHP_SERVER_MODE=master

COPY --from=runtime-pruned / /

WORKDIR /app
USER typephp

EXPOSE 9501
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/bin/tini", "-s", "--", "/usr/local/bin/entrypoint"]

# 打平后做一次启动自检：确认去掉的东西确实用不到（二进制能跑、扩展能加载）
RUN ["/app/typephp-app", "--help"]

# =============================================================================
# runtime-aot：runtime 的别名
#
# compose 的 app-aot 服务按名字引用这个 target；内容和 runtime 完全一致（同一层，不额外占空间）。
# =============================================================================
FROM runtime AS runtime-aot
