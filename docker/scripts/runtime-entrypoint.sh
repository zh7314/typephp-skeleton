#!/usr/bin/env bash
# 运行入口（PID 1）：源码模式 + Swoole 6 线程模式（SWOOLE_THREAD）。
#
# 形态：单进程、N 个线程（N = TYPEPHP_MASTER_WORKER_NUM，默认 4），每线程一个事件循环 + epoll。
# 线程之间不共享 Zend 堆，所以不能用 AOT 二进制（会 zend_mm_heap corrupted，见 docs §15.4）。
#
# 原先的「多副本 + SO_REUSEPORT + supervisor 自愈 + drain.flag」整套装配已删除：
# 线程模式自己在进程内吃满多核，外面再叠 N 个副本只会变成 N×M 抢同一个端口。
#
# 用法：
#   docker run ... <image>            -> 起线程模式服务（默认）
#   docker run ... <image> bash       -> 进容器排查
#   THREAD_PORT / TYPEPHP_MASTER_WORKER_NUM   监听端口 / 线程数
set -euo pipefail

export LD_LIBRARY_PATH="/opt/php/lib:/opt/phpx/lib${LD_LIBRARY_PATH:+:${LD_LIBRARY_PATH}}"

# 第一个参数是可执行命令（bash/sh/php...）就原样执行，方便排查
if [[ $# -gt 0 ]] && command -v -- "${1}" >/dev/null 2>&1; then
    exec -- "$@"
fi

exec php /app/docker/thread/server.php ${1+"$@"}
