#!/bin/sh
# 容器入口（PID 1）：把 SIGTERM 翻译成「排水标记文件」，并负责拉起 N 个服务副本。
#
# 为什么需要它：TypePHP 的 AOT 二进制里信号回调不可用——
#   Swoole\Process::signal() 返回 true 但回调永不执行（实测 SIGTERM 直接杀进程，exit 255），
#   pcntl 只有静态编进 builder 的 PHP，dist 里没有 pcntl.so。
# shell 捕获信号是可靠的，所以由这里落标记文件，各副本 50ms 轮询后自行 drain。
#
# 多进程为什么放在 shell 而不是二进制里 fork：同样是上面的 AOT 限制，进程管理交给 shell 最稳；
# 每个副本是完整的一进程一事件循环，靠 SO_REUSEPORT 让内核按连接分流（keep-alive 会粘在某个副本，
# 这是连接级哈希的固有行为，压测时表现为各副本略有不均）。
set -e

FLAG="${TYPEPHP_DRAIN_FLAG:-./runtime/drain.flag}"
# auto（默认）= 按容器可用核数取副本，上限 TYPEPHP_SERVER_WORKERS_MAX（默认 4；副本数只由这里决定，PHP 侧不再有 worker_count）
WORKERS="${TYPEPHP_SERVER_WORKERS:-auto}"
MAX_WORKERS="${TYPEPHP_SERVER_WORKERS_MAX:-4}"

is_uint() {
    case "$1" in
        ''|*[!0-9]*) return 1 ;;
        *) return 0 ;;
    esac
}

if ! is_uint "$MAX_WORKERS" || [ "$MAX_WORKERS" -lt 1 ]; then
    MAX_WORKERS=4
fi

if [ "$WORKERS" = "auto" ]; then
    cores=$(nproc 2>/dev/null || echo 1)
    is_uint "$cores" || cores=1
    [ "$cores" -lt 1 ] && cores=1
    WORKERS=$cores
    if [ "$WORKERS" -gt "$MAX_WORKERS" ]; then
        WORKERS=$MAX_WORKERS
    fi
    echo "[entrypoint] auto workers: nproc=$cores cap=$MAX_WORKERS -> $WORKERS"
fi

# 只接受正整数，非法值退回 1（别让一个拼写错误把容器变成 0 副本静默空转）
is_uint "$WORKERS" || WORKERS=1
if [ "$WORKERS" -lt 1 ]; then
    WORKERS=1
fi

# 多副本必须开 SO_REUSEPORT，否则第二个进程 bind 会 Address already in use
if [ "$WORKERS" -gt 1 ]; then
    TYPEPHP_SKELETON_SERVER_REUSE_PORT=1
    export TYPEPHP_SKELETON_SERVER_REUSE_PORT
fi

mkdir -p "$(dirname "$FLAG")"
rm -f "$FLAG"

pids=""
i=1
while [ "$i" -le "$WORKERS" ]; do
    ./start.sh "$@" &
    pids="$pids $!"
    i=$((i + 1))
done

echo "[entrypoint] workers=$WORKERS reuse_port=${TYPEPHP_SKELETON_SERVER_REUSE_PORT:-0} flag=$FLAG"

drain() {
    echo "[entrypoint] signal received -> drain (flag: $FLAG)"
    touch "$FLAG"
    # 等所有副本排空退出；docker stop 的 stop_grace_period 兜底强杀
    for pid in $pids; do
        wait "$pid" || true
    done
    exit 0
}

trap drain TERM INT

# 任一副本退出就继续等其余副本（不做自动重启：崩溃应先暴露，而不是被 supervisor 掩盖）
for pid in $pids; do
    wait "$pid" || true
done
