#!/usr/bin/env bash
# 运行入口（PID 1）：直接起 PHP 源码服务，进程形态固定为 Swoole master/worker。
#
# 用法：
#   docker run ... <image>        -> 起服务（master/worker，监听 9501）
#   docker run ... <image> bash   -> 进容器排查
#
# 可调项全部在 docker-compose.yml：
#   TYPEPHP_SKELETON_SERVER_LISTEN_PORT   监听端口（默认 8080，compose 对齐到 9501）
#   TYPEPHP_MASTER_WORKER_NUM             worker 数（auto = min(nproc, cap)）
#   TYPEPHP_SERVER_WORKERS_MAX            auto 的上限
#   TYPEPHP_SKELETON_SERVER_MAX_REQUEST   单 worker 请求上限（优雅回收）
set -euo pipefail

# 第一个参数是可执行命令（bash/sh/php...）就原样执行，方便排查
if [[ $# -gt 0 ]] && command -v -- "${1}" >/dev/null 2>&1; then
    exec -- "$@"
fi

exec php /app/docker/serve.php ${1+"$@"}
