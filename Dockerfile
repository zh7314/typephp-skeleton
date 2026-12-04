# TypePHP 应用镜像：Swoole 官方镜像 + 源码，master/worker 形态。
#
# 只有一个阶段，构建不做任何编译：
# - PHP 8.4 + Swoole 6.3 + opcache + pdo_mysql + redis 由官方镜像提供，
#   运行的直接是 PHP 源码（`php docker/serve.php`）；
# - vendor 随仓库提交，直接拷进镜像，不再在构建期 composer install；
# - 不再有 toolchain / builder / tpc，也不产出 AOT 二进制。
#
# 结果：构建从「首次约一小时（自编 PHP ZTS+embed）」降到几秒，镜像只剩运行必需的文件。
#
# 换基础镜像时成组替换 SWOOLE_IMAGE 的 digest（注意对应平台的 manifest list）。
ARG SWOOLE_IMAGE=phpswoole/swoole:6.3-php8.4@sha256:880cb3e53f0601d6f1e9d3433b6ee58dfb85fc1e01ed3a6a02ebd11e6e9a933a

FROM ${SWOOLE_IMAGE} AS runtime

ARG APP_UID=10001
ARG APP_GID=10001
# 运行期 PHP 内存上限，按项目需要调（只重跑 ini 这一层）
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

# 项目级 swoole 配置（短函数名等）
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

# 非 root 运行用户；缺扩展/库在这里就失败，而不是等上线后 500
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
