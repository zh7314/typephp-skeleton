# ===========================================================================
# typephp-skeleton 运行镜像（多阶段构建，参考 docker-typephp-builder）
#
#   阶段 1 builder：定制编译引擎 typephp-skeleton/builder（= tinywan 0.9.4-fixed + Swoole 6.3.0）
#     其 entrypoint.sh 会：
#       1. 把 /workspace 同步到容器原生存储编译（规避 Windows 挂载 I/O 延迟）
#       2. tpc project.yml 编译为原生二进制
#       3. ldd 追踪打包 dist/ 便携目录：
#          <name>.bin + <name> 启动器 + start.sh
#          lib/   （libphp.so / libphpx.so / 全部 .so 依赖，RPATH 已修为 $ORIGIN）
#          ext/   （PHP 扩展：pdo_mysql 等，php.ini 自动注册）
#          php.ini + config/public/support 运行资源
#
#   阶段 2 runtime：同版本 glibc 底座（ubuntu:22.04），只放 dist/ 直接跑
#
#   ⚠️ 镜像拉取受限时（加速节点繁忙）：换源拉取后重打标签
#      docker pull docker.m.daocloud.io/tinywan/typephp-webman-builder:v0.9.4-fixed
#      docker tag  docker.m.daocloud.io/tinywan/typephp-webman-builder:v0.9.4-fixed \
#                  tinywan/typephp-webman-builder:v0.9.4-fixed
#
#   本地已实测可用的编译镜像（2026-11-30 spike 验证编译链自洽）：
#     tinywan/typephp-webman-builder:v0.9.4-fixed   （glibc 动态，默认）
#     ⚠️ 不要用 zx-cms-typephp-builder:latest：其 tpc 与 PHPX 版本不配套，
#        会出现 typephp_opcode_table_* 链接失败
# ===========================================================================
ARG BUILDER_IMAGE=typephp-skeleton/builder:0.1.0
ARG RUNTIME_IMAGE=ubuntu:22.04

# ---------- 阶段 1：TypePHP AOT 编译 + 便携包打包 ----------
FROM ${BUILDER_IMAGE} AS builder

WORKDIR /workspace
COPY project.yml ./
COPY main.php ./
COPY vendor ./vendor
COPY support ./support
COPY config ./config
COPY app ./app
COPY public ./public

ENV TYPEPHP_OUTPUT_DIR=dist \
    TYPEPHP_OUTPUT_NAME=typephp-skeleton \
    TYPEPHP_FORCE=1

RUN bash /entrypoint.sh

# ---------- 阶段 2：极简 glibc 运行镜像 ----------
FROM ${RUNTIME_IMAGE} AS runtime

RUN sed -i 's|http://archive.ubuntu.com|http://mirrors.aliyun.com|g; s|http://security.ubuntu.com|http://mirrors.aliyun.com|g; s|http://cn.archive.ubuntu.com|http://mirrors.aliyun.com|g' \
      /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources 2>/dev/null || true \
    && apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates tzdata \
    && rm -rf /var/lib/apt/lists/* \
    && ln -sf /usr/share/zoneinfo/Asia/Shanghai /etc/localtime \
    && echo "Asia/Shanghai" > /etc/timezone

COPY --from=builder /workspace/dist/ /app/
COPY docker/entrypoint.sh /app/entrypoint.sh
RUN chmod +x /app/entrypoint.sh /app/start.sh

WORKDIR /app
EXPOSE 8080
# entrypoint.sh：捕获 SIGTERM → 落排水标记 → 服务端自行 drain（AOT 下信号回调不可用，见该脚本注释）
ENTRYPOINT ["/app/entrypoint.sh"]
CMD ["serve"]
