# TypePHP 三步镜像：编译链 -> 编译产物 -> 精简运行时。
#
# 基础镜像是 Swoole 官方镜像 phpswoole/swoole（Debian 底座，自带 PHP ZTS + Swoole +
# Composer + 运行时依赖库），不再从 Ubuntu 起步。
#
# 为什么还要自己编一份 PHP：tpc 是「自举编译器」，它链接 embed SAPI 的 libphp.so，
# 而官方 PHP / Swoole 镜像只带 CLI，没有 libphp.so。所以 toolchain 里按 typephp-docker1111
# 的做法单独编一份 ZTS + Embed 的 PHP 到 /opt/php，运行镜像里拷的也是这一份。
#
# 三个 target：
#   toolchain  编译器镜像，可交互使用
#   builder    中间阶段，composer install + tpc 编译
#   runtime    最终应用镜像（默认 target）
#
# 版本：TypePHP v0.10.1（当前最新发布）+ PHP 8.4.27，与基础镜像的 8.4 对齐。
# tpc 官方发布包按 PHP 版本分发，v0.10.1 同时提供 php8.4.27-zts 与 php8.5.12-zts 两个构建；
# 这里用 8.4.27 那一份，PHP_VERSION 必须与发布包名里的版本一致，否则 libphp 的 ZTS ABI 对不上。
# 换版本时 PHP_VERSION、PHP_SHA256、TYPEPHP_VERSION、PHPX_REF、PHPY_REF、TPC_SHA256_* 要一起换。

# Swoole 官方镜像，按 digest 固定，避免上游 tag 漂移。
# 换基础镜像时可整体替换（注意 digest 要换成目标平台的 manifest list）。
ARG SWOOLE_IMAGE=phpswoole/swoole:6.3-php8.4@sha256:880cb3e53f0601d6f1e9d3433b6ee58dfb85fc1e01ed3a6a02ebd11e6e9a933a

# ---------------------------------------------------------------------------
# 1/3 toolchain：PHP ZTS + Embed SAPI、PHPX、phpy、tpc
# ---------------------------------------------------------------------------
FROM ${SWOOLE_IMAGE} AS toolchain

ARG PHP_VERSION=8.4.27
ARG PHP_SHA256=dcf93923b0e38e0d5252b25b796520b5a47761a08b3488b6d0b5d1115764d3f0
ARG TYPEPHP_VERSION=v0.10.1
# 与 tpc 同一次发布对应的 phpx / phpy 提交
ARG PHPX_REF=90e6d22a9c3f4d5dbd2c75d62e90bf5adfe58c89
ARG PHPY_REF=6629eec8b95e99843498c59bc1d9294315847f48
# tpc v0.10.1 的 php8.4.27-zts 发布包校验和
# （v0.10.1 未发布 8.4.27 的官方 checksum 清单，这里是对 release 资产首次下载后计算的固定值）
ARG TPC_SHA256_X64=52619f0cdcab6905b9dd2a3811555ad68a8ef45db158204e455bc4d9cbe5ac78
ARG TPC_SHA256_ARM64=a0e4800deaba77e99ebf8dacb4d8661c8788aee30f4f3b251e10029326ae5691
ARG MAKE_JOBS=2
# 编译进 libphp.so 的扩展，逗号分隔（swoole,redis,gd,...）。空值表示只要基础 PHP。
ARG TYPEPHP_EXTENSIONS=swoole

ENV DEBIAN_FRONTEND=noninteractive \
    PHP_VERSION=${PHP_VERSION} \
    PHP_SHA256=${PHP_SHA256} \
    TYPEPHP_VERSION=${TYPEPHP_VERSION} \
    MAKE_JOBS=${MAKE_JOBS} \
    PHP_HOME=/opt/php \
    PHPX_HOME=/opt/phpx \
    PATH=/opt/php/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    LD_LIBRARY_PATH=/opt/php/lib:/opt/phpx/lib \
    COMPOSER_NO_INTERACTION=1 \
    COMPOSER_ALLOW_SUPERUSER=1

# base 镜像来自 php:8.4-cli，已带 gcc/g++/make、curl、composer 和大部分 -dev 库；
# 这里把编 PHP / PHPX / 扩展要用的工具补全（重复安装无副作用）。
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        autoconf \
        bison \
        ca-certificates \
        cmake \
        curl \
        git \
        libargon2-dev \
        libcurl4-openssl-dev \
        libffi-dev \
        libgmp-dev \
        libmpfr-dev \
        libonig-dev \
        libreadline-dev \
        libsodium-dev \
        libsqlite3-dev \
        libssl-dev \
        libxml2-dev \
        libzip-dev \
        ninja-build \
        patchelf \
        pkg-config \
        re2c \
        unzip \
        xz-utils \
        zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

RUN printf '%s\n' "${PHP_HOME}/lib" "${PHPX_HOME}/lib" > /etc/ld.so.conf.d/typephp.conf

COPY docker/scripts/build-php.sh docker/scripts/build-phpx.sh docker/scripts/build-phpy.sh /tmp/scripts/
RUN chmod +x /tmp/scripts/*.sh \
    && /tmp/scripts/build-php.sh \
    && /tmp/scripts/build-phpx.sh \
    && PHPY_REF="${PHPY_REF}" /tmp/scripts/build-phpy.sh \
    && rm -rf /tmp/scripts

# 与运行镜像共用同一套 conf.d（opcache 加载、swoole.use_shortname=Off），
# 放在 PHP 编译之后，避免编 PHP 过程中加载不存在的 opcache.so
COPY docker/conf.d/ /opt/php/lib/conf.d/

COPY docker/scripts/install-tpc.sh docker/scripts/enable-extensions.sh docker/scripts/extension-mode.sh /tmp/scripts/
RUN chmod +x /tmp/scripts/*.sh \
    && install -m 0644 /tmp/scripts/extension-mode.sh /usr/local/bin/typephp-ext-mode.sh \
    && install -m 0755 /tmp/scripts/enable-extensions.sh /usr/local/bin/typephp-ext \
    && case "$(uname -m)" in \
        x86_64) tpc_sha="${TPC_SHA256_X64}" ;; \
        aarch64|arm64) tpc_sha="${TPC_SHA256_ARM64}" ;; \
        *) echo "unsupported architecture: $(uname -m)" >&2; exit 1 ;; \
    esac \
    && TPC_SHA256="${tpc_sha}" /tmp/scripts/install-tpc.sh \
    && tpc --version \
    && rm -rf /tmp/scripts

# 扩展放在最后：改 TYPEPHP_EXTENSIONS 只会重跑这一层
RUN TYPEPHP_LINK=shared TYPEPHP_EXTENSIONS="${TYPEPHP_EXTENSIONS}" /usr/local/bin/typephp-ext \
    && rm -rf /var/cache/typephp-ext \
    && php -m | tr '[:upper:]' '[:lower:]' | sort -u

COPY docker/scripts/toolchain-entrypoint.sh /usr/local/bin/typephp-toolchain-entrypoint
RUN chmod +x /usr/local/bin/typephp-toolchain-entrypoint

WORKDIR /src
ENTRYPOINT ["/usr/local/bin/typephp-toolchain-entrypoint"]
CMD ["tpc", "--version"]

# ---------------------------------------------------------------------------
# 2/3 builder：composer install + tpc 编译
# ---------------------------------------------------------------------------
FROM toolchain AS builder

# 编译输入：project.yml（框架项目）或带 main() 的单个 php 文件
ARG TPC_INPUT=project.yml
# 透传给 tpc 的参数
ARG TPC_ARGS=-O2
# 产物文件名（落在 /out 下）
ARG APP_BINARY=typephp-app
ARG COMPOSER_FLAGS=--no-dev --prefer-dist --no-progress --optimize-autoloader

WORKDIR /src
COPY . .

RUN --mount=type=cache,target=/root/.composer/cache \
    if [ -f composer.json ]; then \
        composer install ${COMPOSER_FLAGS}; \
    else \
        echo "no composer.json, skip composer install"; \
    fi

RUN set -eux; \
    test -e "${TPC_INPUT}" || { \
        echo "编译入口不存在: ${TPC_INPUT}" >&2; \
        echo "用 --build-arg TPC_INPUT=<project.yml|main.php> 指定" >&2; \
        exit 1; \
    }; \
    mkdir -p /out; \
    tpc "${TPC_INPUT}" -o "/out/${APP_BINARY}" ${TPC_ARGS}; \
    test -x "/out/${APP_BINARY}"; \
    ls -l "/out/${APP_BINARY}"

# 依赖注解扫描缓存的框架（Hyperf 这类）需要先预热、再排除同名代理类，做法见
# typephp-docker1111 的 tpc-build.sh；这里可在编译前补一步：
#   RUN TYPEPHP_LINK=shared SCAN_CACHEABLE=true php <bootstrap> && tpc aot-project.yml -o /out/app
# 然后在 runtime 阶段把预热目录一起带过去：
#   COPY --from=builder /src/runtime/container /app/runtime/container

# ---------------------------------------------------------------------------
# 3/3 runtime：Swoole 官方镜像 + 源码 + 线程模式（SWOOLE_THREAD）
#
# AOT 产物不再进运行镜像：Swoole 6 线程模式下 AOT 二进制会跨线程踩 Zend 堆
# （zend_mm_heap corrupted，见 docs §15.4），线程模式只能跑源码。
# ---------------------------------------------------------------------------
FROM ${SWOOLE_IMAGE} AS runtime

ARG APP_BINARY=typephp-app
ARG APP_UID=10001
ARG APP_GID=10001
# 运行期 PHP 内存上限，按项目需要调（改这个参数只会重跑 runtime 阶段的 ini 层）
ARG PHP_MEMORY_LIMIT=512M

ENV DEBIAN_FRONTEND=noninteractive \
    APP_BINARY=${APP_BINARY} \
    TZ=UTC \
    LANG=C.UTF-8 \
    PHP_HOME=/opt/php \
    PHPX_HOME=/opt/phpx \
    PATH=/opt/php/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    LD_LIBRARY_PATH=/opt/php/lib:/opt/phpx/lib

# libphp.so 的运行时依赖。base 镜像已带大半，这里只补缺的；不同 Debian 版本
# 包名不同（libzip4 / libzip5），逐个探测，缺哪个由下面的 ldd 兜底报错。
RUN set -eu; \
    apt-get update; \
    pkgs=""; \
    for p in \
        libzip5 libzip4 libonig5 libsodium23 libgmp10 libmpfr6 libargon2-1 \
        libcrypt1 libffi8 libsqlite3-0 libxml2 zlib1g libreadline8 libncursesw6 \
        libssl3 libcurl4 libbrotli1 libzstd1 libhiredis1.0.2; do \
        if apt-cache show "${p}" >/dev/null 2>&1; then pkgs="${pkgs} ${p}"; fi; \
    done; \
    if [ -n "${pkgs}" ]; then apt-get install -y --no-install-recommends ${pkgs}; fi; \
    rm -rf /var/lib/apt/lists/*

# 我们自建的 PHP 运行期文件（libphp.so / libphpx.so / 扩展 .so / php.ini）
COPY --from=toolchain /opt/php/lib /opt/php/lib
COPY --from=toolchain /opt/php/bin /opt/php/bin
COPY --from=toolchain /opt/phpx/lib /opt/phpx/lib

# phpy 只服务 tpc 本身，运行时产物不需要它
RUN rm -f /opt/php/lib/conf.d/90-phpy.ini /opt/php/lib/conf.d/20-phpy.ini

# 运行期 php.ini：不要 display_errors，错误进 stderr（容器日志）
RUN printf '%s\n' \
    "memory_limit=${PHP_MEMORY_LIMIT}" \
    'precision=17' \
    'error_reporting=E_ALL' \
    'display_errors=0' \
    'display_startup_errors=0' \
    'log_errors=1' \
    'error_log=/dev/stderr' \
    'date.timezone=UTC' \
    'zend.assertions=-1' \
    'opcache.enable=1' \
    'opcache.enable_cli=1' \
    'opcache.validate_timestamps=0' \
    > /opt/php/lib/php.ini

# conf.d（10-opcache.ini、99-typephp.ini、20-swoole.ini）随 /opt/php/lib 一起拷进来了

# 源码模式的运行面：app / config / vendor / public + 线程模式入口
# builder 里的 vendor 是 composer install --no-dev --optimize-autoloader 的产物，直接复用
COPY --from=builder /src/app /app/app
COPY --from=builder /src/config /app/config
COPY --from=builder /src/support /app/support
COPY --from=builder /src/vendor /app/vendor
COPY --from=builder /src/public /app/public
COPY --from=builder /src/docker /app/docker
COPY --from=builder /src/composer.json /app/composer.json
COPY docker/scripts/runtime-entrypoint.sh /usr/local/bin/entrypoint

# 建立非 root 运行用户；缺库在这里就失败，而不是等上线后 exec / library not found
RUN set -eux; \
    chmod +x /usr/local/bin/entrypoint; \
    groupadd -g "${APP_GID}" typephp; \
    useradd -u "${APP_UID}" -g typephp -s /bin/bash -M -d /app typephp; \
    mkdir -p /app/runtime; \
    chown -R typephp:typephp /app; \
    ext_dir="$(php-config --extension-dir)"; \
    libs="/opt/php/lib/libphp.so /opt/phpx/lib/libphpx.so"; \
    for so in "${ext_dir}"/*.so; do \
        if [ -e "${so}" ]; then libs="${libs} ${so}"; fi; \
    done; \
    if ldd ${libs} | grep -i "not found"; then \
        echo "上面这些共享库没有装进运行镜像" >&2; \
        exit 1; \
    fi

WORKDIR /app
USER typephp

# 默认 Swoole 服务端口；换端口改 docker-compose.yml 的 APP_PORT
EXPOSE 9501
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/entrypoint"]
