# TypePHP 镜像，四个 target：
#
#   toolchain   编译器镜像：PHP ZTS + Embed SAPI、PHPX、phpy、tpc（只在编 AOT 用）
#   builder     中间阶段：composer install + tpc 编译，产物在 /out/typephp-app
#   runtime     默认运行镜像：Swoole 官方镜像 + 源码，master/worker 直接跑 PHP
#   runtime-aot 可选运行镜像：debian slim + 私有 PHP 运行库 + AOT 二进制（约 260MB）
#
# 为什么还要自编一份 PHP：tpc 是自举编译器，链接的是 embed SAPI 的 libphp.so，
# 官方 Swoole 镜像只有 CLI，没有 libphp.so。所以 toolchain 单独编一份 ZTS+embed PHP 到 /opt/php。
#
# 日常用 runtime（源码，构建几秒）；要二进制时用 `--profile aot`，见 docker-compose.yml。
ARG SWOOLE_IMAGE=phpswoole/swoole:6.3-php8.4@sha256:880cb3e53f0601d6f1e9d3433b6ee58dfb85fc1e01ed3a6a02ebd11e6e9a933a
# runtime-aot 的基础镜像：必须和上面 SWOOLE_IMAGE 同一发行版（当前都是 Debian 13 trixie），
# 否则 libphp.so 依赖的 glibc/openssl/curl 符号版本对不上，容器启动即崩。
ARG AOT_BASE_IMAGE=debian:trixie-slim

# ---------------------------------------------------------------------------
# 1/4 toolchain：PHP ZTS + Embed SAPI、PHPX、phpy、tpc
# ---------------------------------------------------------------------------
FROM ${SWOOLE_IMAGE} AS toolchain

ARG PHP_VERSION=8.4.27
ARG PHP_SHA256=dcf93923b0e38e0d5252b25b796520b5a47761a08b3488b6d0b5d1115764d3f0
ARG TYPEPHP_VERSION=v0.10.1
# 与 tpc 同一次发布对应的 phpx / phpy 提交
ARG PHPX_REF=90e6d22a9c3f4d5dbd2c75d62e90bf5adfe58c89
ARG PHPY_REF=6629eec8b95e99843498c59bc1d9294315847f48
# tpc v0.10.1 的 php8.4.27-zts 发布包校验和
ARG TPC_SHA256_X64=52619f0cdcab6905b9dd2a3811555ad68a8ef45db158204e455bc4d9cbe5ac78
ARG TPC_SHA256_ARM64=a0e4800deaba77e99ebf8dacb4d8661c8788aee30f4f3b251e10029326ae5691
ARG MAKE_JOBS=2
# 编译进 libphp.so 的扩展，逗号分隔（swoole,redis,gd,...）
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

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        autoconf bison ca-certificates cmake curl git \
        libargon2-dev libcurl4-openssl-dev libffi-dev libgmp-dev libmpfr-dev \
        libonig-dev libreadline-dev libsodium-dev libsqlite3-dev libssl-dev \
        libxml2-dev libzip-dev ninja-build patchelf pkg-config re2c unzip \
        xz-utils zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

RUN printf '%s\n' "${PHP_HOME}/lib" "${PHPX_HOME}/lib" > /etc/ld.so.conf.d/typephp.conf

COPY docker/scripts/build-php.sh docker/scripts/build-phpx.sh docker/scripts/build-phpy.sh /tmp/scripts/
RUN chmod +x /tmp/scripts/*.sh \
    && /tmp/scripts/build-php.sh \
    && /tmp/scripts/build-phpx.sh \
    && PHPY_REF="${PHPY_REF}" /tmp/scripts/build-phpy.sh \
    && rm -rf /tmp/scripts

# 与 AOT 运行镜像共用同一套 conf.d；放在 PHP 编译之后，避免编 PHP 时加载不存在的 opcache.so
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
# 2/4 builder：composer install + tpc 编译
# ---------------------------------------------------------------------------
FROM toolchain AS builder

# 编译输入：project.yml（框架项目）或带 main() 的单个 php 文件
ARG TPC_INPUT=project.yml
ARG TPC_ARGS=-O2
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
        exit 1; \
    }; \
    mkdir -p /out; \
    tpc "${TPC_INPUT}" -o "/out/${APP_BINARY}" ${TPC_ARGS}; \
    test -x "/out/${APP_BINARY}"; \
    ls -l "/out/${APP_BINARY}"

# ---------------------------------------------------------------------------
# 3/4 runtime（默认）：Swoole 官方镜像 + 源码，master/worker 直接跑 PHP
# ---------------------------------------------------------------------------
FROM ${SWOOLE_IMAGE} AS runtime

ARG APP_UID=10001
ARG APP_GID=10001
ARG PHP_MEMORY_LIMIT=512M

ENV DEBIAN_FRONTEND=noninteractive \
    TZ=UTC \
    LANG=C.UTF-8 \
    TYPEPHP_SERVER_MODE=master

# 运行期 ini：错误进 stderr（容器日志）、关 assert、opcache 常驻。
# opcache 由官方镜像的 zend_extension 加载，这里只调参数，不重复 zend_extension。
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
    > /usr/local/etc/php/conf.d/99-runtime.ini

COPY docker/conf.d/99-typephp.ini /usr/local/etc/php/conf.d/99-typephp.ini

# 运行面：源码 + vendor + 单一入口
COPY app /app/app
COPY config /app/config
COPY support /app/support
COPY vendor /app/vendor
COPY public /app/public
COPY composer.json /app/composer.json
COPY docker/serve.php /app/docker/serve.php
COPY docker/scripts/runtime-entrypoint.sh /usr/local/bin/entrypoint

RUN set -eux; \
    chmod +x /usr/local/bin/entrypoint; \
    groupadd -g "${APP_GID}" typephp; \
    useradd -u "${APP_UID}" -g typephp -s /bin/bash -M -d /app typephp; \
    mkdir -p /app/runtime; \
    chown -R typephp:typephp /app; \
    php -r 'foreach (["swoole","pdo_mysql","redis"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing ext: $e\n"); exit(1); } }' \
    && php -r 'exit(defined("SWOOLE_VERSION") ? 0 : 1);'

WORKDIR /app
USER typephp

EXPOSE 9501
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/entrypoint"]

# ---------------------------------------------------------------------------
# 3/4-1 phpslim：裁过的私有 PHP 运行库（只剩 libphp.so / libphpx.so / 用到的扩展）
#
# 单独一层做裁剪：剥离符号表需要 binutils，放在 final 阶段装完再删会在层里留垃圾。
# 减去的东西：opcache.so（embed SAPI 下不分配共享内存，见 docs §二十二）、
# 编译用的 build/ 与头文件、phpy 的 ini（只服务 tpc）。
# ---------------------------------------------------------------------------
FROM debian:trixie-slim AS phpslim

ARG PHP_MEMORY_LIMIT=512M

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends binutils; \
    rm -rf /var/lib/apt/lists/*

COPY --from=toolchain /opt/php/lib /opt/php/lib
COPY --from=toolchain /opt/phpx/lib /opt/phpx/lib

RUN set -eux; \
    rm -rf /opt/php/lib/build /opt/php/lib/include; \
    rm -f /opt/php/lib/extensions/*/opcache.so /opt/php/lib/conf.d/10-opcache.ini; \
    rm -f /opt/php/lib/conf.d/90-phpy.ini /opt/php/lib/conf.d/20-phpy.ini; \
    for so in /opt/php/lib/libphp.so /opt/phpx/lib/libphpx.so /opt/php/lib/extensions/*/*.so; do \
        if [ -e "${so}" ]; then strip --strip-unneeded "${so}"; fi; \
    done; \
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
        > /opt/php/lib/php.ini

# ---------------------------------------------------------------------------
# 4/4 runtime-aot（可选）：debian slim + 私有 PHP 运行库 + AOT 二进制
#
# 不再基于 Swoole 官方镜像：那份 844MB 里自带一整套 PHP 8.4（/usr/local），AOT 完全用不到。
# 只装 ldd 推导出来的运行库（Debian 13 trixie，t64 包名），缺一个下面的 ldd 检查会直接构建失败。
# 注意：AOT 只能跑 master/worker，不能进 Swoole 6 线程模式（zend_mm_heap corrupted，见 docs §二十）。
# ---------------------------------------------------------------------------
FROM ${AOT_BASE_IMAGE} AS runtime-aot

ARG APP_BINARY=typephp-app
ARG APP_UID=10001
ARG APP_GID=10001

ENV DEBIAN_FRONTEND=noninteractive \
    APP_BINARY=${APP_BINARY} \
    TZ=UTC \
    LANG=C.UTF-8 \
    PHP_HOME=/opt/php \
    PHPX_HOME=/opt/phpx \
    PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    LD_LIBRARY_PATH=/opt/php/lib:/opt/phpx/lib \
    TYPEPHP_SERVER_MODE=master

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates tzdata \
        libstdc++6 libgcc-s1 zlib1g libssl3t64 libcurl4t64 \
        libgmp10 libmpfr6 libreadline8t64 libtinfo6 \
        libxml2 libsqlite3-0 libffi8 libonig5 libsodium23 libzip5 \
        liblzma5 libzstd1 libbz2-1.0 libbrotli1 libidn2-0 libunistring5 \
        libnghttp2-14 libnghttp3-9 libpsl5t64 librtmp1 libssh2-1t64 \
        libldap2 libsasl2-2 libgnutls30t64 libp11-kit0 libtasn1-6 \
        libgssapi-krb5-2 libkrb5-3 libk5crypto3 libkrb5support0 libcom-err2 \
        libkeyutils1 libnettle8t64 libhogweed6t64; \
    rm -rf /var/lib/apt/lists/*

# 只有运行期库，没有 /opt/php/bin（php CLI 56MB，AOT 不需要）
COPY --from=phpslim /opt/php/lib /opt/php/lib
COPY --from=phpslim /opt/phpx/lib /opt/phpx/lib

COPY --from=builder /out/${APP_BINARY} /app/${APP_BINARY}
# 静态资源目录运行时要读（/api/test/static 直接走 /app/public）
COPY --from=builder /src/public /app/public
COPY docker/scripts/aot-entrypoint.sh /usr/local/bin/entrypoint

RUN set -eux; \
    chmod +x /usr/local/bin/entrypoint "/app/${APP_BINARY}"; \
    groupadd -g "${APP_GID}" typephp; \
    useradd -u "${APP_UID}" -g typephp -s /bin/bash -M -d /app typephp; \
    mkdir -p /app/runtime; \
    chown -R typephp:typephp /app; \
    libs="/app/${APP_BINARY} /opt/php/lib/libphp.so /opt/phpx/lib/libphpx.so"; \
    for so in /opt/php/lib/extensions/*/*.so; do \
        if [ -e "${so}" ]; then libs="${libs} ${so}"; fi; \
    done; \
    if ldd ${libs} | grep -i "not found"; then \
        echo "上面这些共享库没有装进运行镜像" >&2; \
        exit 1; \
    fi

WORKDIR /app
USER typephp

EXPOSE 9501
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/entrypoint"]
