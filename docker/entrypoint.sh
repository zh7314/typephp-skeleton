#!/bin/sh
# 容器入口（PID 1）：唯一职责是把 SIGTERM 翻译成「排水标记文件」。
#
# 为什么需要它：TypePHP 的 AOT 二进制里信号回调不可用——
#   Swoole\Process::signal() 返回 true 但回调永不执行（实测 SIGTERM 直接杀进程，exit 255），
#   pcntl 只有静态编进 builder 的 PHP，dist 里没有 pcntl.so。
# shell 捕获信号是可靠的，所以由这里落标记文件，服务端 50ms 轮询后自行 drain。
set -e

FLAG="${TYPEPHP_DRAIN_FLAG:-./runtime/drain.flag}"
mkdir -p "$(dirname "$FLAG")"
rm -f "$FLAG"

./start.sh "$@" &
child=$!

drain() {
    echo "[entrypoint] signal received -> drain (flag: $FLAG)"
    touch "$FLAG"
    # 等子进程自己排空退出；docker stop 的 stop_grace_period 兜底强杀
    wait "$child"
    exit $?
}

trap drain TERM INT

wait "$child"
