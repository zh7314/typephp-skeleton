# ===========================================================================
# typephp-skeleton 运行镜像 · 静态单文件形态（多阶段）
#
#   阶段 1 builder：typephp-skeleton/builder-static（= 官方 alpine 镜像重编 libphp.a，
#     内置 pdo_mysql / swoole / redis / openssl / curl / c-ares / brotli）
#     用 TYPEPHP_STATIC=1 出 musl 全静态单文件 dist-static/
#
#   阶段 2 runtime：alpine 底座，/app 里只有：
#     typephp-skeleton   40 MB 静态单文件（无 lib/、无 ext/、无 .so、无 php.ini）
#     public/            静态资源（/api/test/static 读它）
#     runtime/           日志与排水标记（启动时创建）
#     start.sh           三行 sh 启动器（entrypoint 调它）
#     entrypoint.sh      N 副本 + 自愈 + SIGTERM 排水
#     ca-certificates    出站 HTTPS 校验用；tzdata 让 Asia/Shanghai 生效
#
#   ⚠️ 与 docker/Dockerfile（动态形态）的区别：不需要 glibc 底座、不需要 lib/ 和 ext/，
#      镜像从 318 MB 降到 60 MB 上下，且不依赖宿主 libc 版本。
# ===========================================================================
ARG BUILDER_IMAGE=typephp-skeleton/builder-static:0.2.0
ARG RUNTIME_IMAGE=alpine:3.20

# ---------- 阶段 1：静态编译 ----------
FROM ${BUILDER_IMAGE} AS builder

WORKDIR /workspace
COPY project.yml ./
COPY main.php ./
COPY vendor ./vendor
COPY support ./support
COPY config ./config
COPY app ./app
COPY public ./public

ENV TYPEPHP_OUTPUT_DIR=dist-static \
    TYPEPHP_OUTPUT_NAME=typephp-skeleton \
    TYPEPHP_FORCE=1 \
    TYPEPHP_STATIC=1

RUN bash /entrypoint.sh

# ---------- 阶段 2：alpine 运行镜像 ----------
FROM ${RUNTIME_IMAGE} AS runtime

RUN apk add --no-cache ca-certificates tzdata \
    && update-ca-certificates \
    && ln -sf /usr/share/zoneinfo/Asia/Shanghai /etc/localtime \
    && echo "Asia/Shanghai" > /etc/timezone

ENV TZ=Asia/Shanghai

WORKDIR /app

COPY --from=builder /workspace/dist-static/typephp-skeleton /app/typephp-skeleton
COPY --from=builder /workspace/dist-static/public/ /app/public/
COPY docker/app-static/start.sh /app/start.sh
COPY docker/entrypoint.sh /app/entrypoint.sh

RUN chmod +x /app/typephp-skeleton /app/start.sh /app/entrypoint.sh \
    && mkdir -p /app/runtime/logs /app/runtime/views

EXPOSE 8080
EXPOSE 9502

ENTRYPOINT ["/app/entrypoint.sh"]
CMD ["serve"]
