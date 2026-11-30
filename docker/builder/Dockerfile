# ===========================================================================
# typephp-skeleton 自定义编译引擎镜像
#   基于 tinywan/typephp-webman-builder:v0.9.4-fixed（本地实测编译链自洽），
#   增补 TypePHP AOT 项目所需的 PHP 扩展（swoole 协程内核等）。
#
#   构建：
#     docker build -t typephp-skeleton/builder:0.1.0 docker/builder/
#   （镜像拉取受限时先 daocloud 换源重打标签，见项目 docker-compose.yml 头注释）
#
#   与 docker-typephp-builder 引擎的配合：
#     - entrypoint.sh 打包时会自动把 /usr/lib/php/20240924/*.so 拷进 dist/ext/，
#       并按 /etc/php/8.4/*/conf.d 顺序把扩展追加进 dist/php.ini
#     - 因此这里只需 phpenmod 注册，无需手动改 dist 打包逻辑
# ===========================================================================
FROM tinywan/typephp-webman-builder:v0.9.4-fixed

ARG SWOOLE_VERSION=6.3.0

LABEL org.opencontainers.image.title="typephp-skeleton builder (tinywan base + swoole)"
LABEL org.opencontainers.image.description="TypePHP AOT builder with Swoole 6 coroutine kernel for typephp-skeleton"

# ---------- 1. 扩展编译系统依赖（zlib 供 swoole；其余 tinywan 已内置） ----------
#   ⚠️ 先换国内 apt 源（archive.ubuntu.com 直连易 503）
RUN sed -i 's|http://archive.ubuntu.com|http://mirrors.aliyun.com|g; s|http://security.ubuntu.com|http://mirrors.aliyun.com|g; s|http://cn.archive.ubuntu.com|http://mirrors.aliyun.com|g' \
      /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources 2>/dev/null || true \
    && apt-get update && apt-get install -y --no-install-recommends zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

# ---------- 2. 源码编译 Swoole 6（协程 HTTP 服务器 + PDO 协程 hook） ----------
#   flags 保持极简：sockets/openssl/http2/mysqlnd/curl/json 全关，
#   协程内核自带；与 spike 实测配置一致（2026-11-30 ALL PASS）
#   Swoole 6 行为：无 Swoole\Coroutine\MySQL（统一 PDO + SWOOLE_HOOK_ALL）
RUN set -eux \
    && curl -fsSL -o /tmp/swoole.tgz https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz \
    && tar xzf /tmp/swoole.tgz -C /tmp \
    && cd /tmp/swoole-${SWOOLE_VERSION} \
    && phpize \
    && ./configure \
        --enable-sockets=no \
        --enable-openssl=no \
        --enable-http2=no \
        --enable-mysqlnd=no \
        --enable-swoole-curl=no \
        --enable-swoole-json=no \
    && make -j"$(nproc)" \
    && make install \
    && strip --strip-all "$(php-config --extension-dir)/swoole.so" \
    && rm -rf /tmp/swoole.tgz /tmp/swoole-${SWOOLE_VERSION}

# ---------- 3. Debian 规范注册扩展（cli + embed conf.d 一并生效） ----------
RUN echo "extension=swoole.so" > /etc/php/8.4/mods-available/swoole.ini \
    && phpenmod -v 8.4 swoole

# ---------- 3.5 兼容 entrypoint 打包检查 ----------
#   entrypoint 用 find /opt /usr -name 'libphp.so*' -type f 找 libphp，
#   而 Debian 包里 libphp.so 只是指向 libphp8.4.so 的符号链接（-type f 匹配不到），
#   这里补一个真实文件副本（libphp.so* 通配且为普通文件）
RUN cp -L /usr/lib/libphp.so /usr/lib/libphp.so.embed

# ---------- 4. 自检：扩展必须可加载 ----------
RUN php -m | grep -qi swoole \
    && php -r 'exit(extension_loaded("swoole") && defined("SWOOLE_VERSION") ? 0 : 1);' \
    && echo "[OK] builder ready: swoole $(php -r 'echo SWOOLE_VERSION;')"

ENV TYPEPHP_OUTPUT_DIR=dist \
    TYPEPHP_OUTPUT_NAME=typephp-skeleton \
    TYPEPHP_FORCE=1

WORKDIR /workspace
