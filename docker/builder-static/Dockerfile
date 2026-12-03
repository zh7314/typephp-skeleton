# ===========================================================================
# typephp-skeleton 静态编译引擎（在 tinywan/typephp-builder:alpine 基础上补齐扩展）
#
#   为什么需要它：
#     官方 alpine 镜像的 libphp.a 由 alpine/build-sdk-internal.sh 用
#       ./configure --disable-all --enable-embed=static ...
#     现场编译，扩展清单里只有 session/filter/json/ctype/tokenizer/posix/pcntl/
#     sockets/zlib/mbstring/fileinfo/phar/bcmath —— 没有 pdo_mysql、swoole、redis。
#     全静态模式下扩展不能外挂 .so，只能编进 libphp.a，所以必须重编。
#
#   产物：一个能编出「单文件静态二进制」的编译引擎镜像（实测 1.67 GB）。
#     产出的单文件 40.3 MB，内置 pdo_mysql/swoole/redis/openssl/curl/c-ares/brotli。
#
#   构建：
#     docker build -t typephp-skeleton/builder-static:0.2.0 docker/builder-static/
#
#   用法（与官方镜像完全一致，只是换了 image）：
#     docker run --rm --platform linux/amd64 `
#       -v "$($PWD.Path):/workspace" `
#       -e TYPEPHP_OUTPUT_DIR=dist-static -e TYPEPHP_OUTPUT_NAME=typephp-skeleton `
#       -e TYPEPHP_FORCE=1 -e TYPEPHP_STATIC=1 `
#       typephp-skeleton/builder-static:0.2.0
#
#   TLS 全覆盖：openssl 3.5.10 静态链进 libphp.a，所以
#     - 出站 HTTPS（curl 扩展 + swoole SSL 客户端）可用
#     - MySQL caching_sha2_password + REQUIRED TLS 可用（实测 200）
#     - phpredis 的 TLS 参数可用
# ===========================================================================
ARG BASE_IMAGE=tinywan/typephp-builder:alpine
FROM ${BASE_IMAGE}

ARG PHP_VERSION=8.5.0
ARG SWOOLE_VERSION=6.3.0
ARG REDIS_VERSION=6.3.0

ENV PHP_VERSION=${PHP_VERSION} \
    SWOOLE_VERSION=${SWOOLE_VERSION} \
    REDIS_VERSION=${REDIS_VERSION}

# 基础镜像已含 clang/build-base/cmake/gmp/mpfr；这里补 PHP 源码构建需要的
LABEL org.opencontainers.image.title="typephp-skeleton static builder (alpine + pdo_mysql + swoole + redis)"
LABEL org.opencontainers.image.description="TypePHP full-static builder with pdo_mysql, swoole and redis compiled into libphp.a"

RUN apk add --no-cache \
        bash bison re2c autoconf pkgconf curl xz tar file cmake \
        pcre2-dev zlib-dev zlib-static oniguruma-dev libxml2-dev \
        gmp-dev gmp-static mpfr-dev \
        openssl-dev openssl-libs-static \
        c-ares-dev \
        linux-headers \
    && rm -rf /var/cache/apk/*

COPY build-sdk.sh /tmp/build-sdk.sh

RUN chmod +x /tmp/build-sdk.sh && /tmp/build-sdk.sh && rm -f /tmp/build-sdk.sh

# 自检：编出来的 libphp.a 里必须能找到三个扩展的模块入口
RUN set -eux; \
    SDK=/opt/typephp/vendor/swoole/phpx/full-static/sdk; \
    for sym in pdo_mysql_module_entry swoole_module_entry redis_module_entry \
               curl_module_entry openssl_module_entry; do \
        nm -g --defined-only "$SDK/lib/libphp.a" 2>/dev/null | grep -q "$sym" \
            || { echo "[FAIL] $sym 不在 libphp.a 里"; exit 1; }; \
        echo "[OK] $sym"; \
    done

WORKDIR /workspace
ENTRYPOINT ["/entrypoint.sh"]
