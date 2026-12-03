#!/bin/sh
# 容器入口（PID 1）：拉起 N 个服务副本、盯着它们、必要时补位，并把 SIGTERM 翻译成排水标记。
#
# 为什么进程管理放在 shell 而不是二进制里：TypePHP 的 AOT 产物里信号回调不可用——
#   Swoole\Process::signal() 返回 true 但回调永不执行（实测 SIGTERM 直接杀进程，exit 255），
#   pcntl 只有静态编进 builder 的 PHP，dist 里没有 pcntl.so。shell 的 trap/wait 是可靠的。
#
# 为什么副本是「同容器多进程 + SO_REUSEPORT」而不是 Swoole master/worker：
#   AOT 下没有 onWorkerStart、也没有 reload，进程生命周期本来就归外部管；一个进程一个完整事件循环，
#   崩溃只影响自己，靠内核按连接分流。代价是没有自动重启——本脚本补的就是这一层（T2，见 §10.60）。
#
# 自愈策略：偶发崩溃补位，连续崩溃退出。
#   - 每 POLL_SECONDS（默认 1s）轮询一次，**不串行 wait**：旧实现 `wait` 第一个 pid 会一直卡住，
#     第二个副本崩了也看不见，属于静默降级；
#   - 窗口（RESTART_WINDOW，默认 60s）内崩溃 <= RESTART_MAX（默认 3）→ 补一个同槽位副本，记 ERROR；
#   - 超过阈值 → 认为不是偶发（编译产物/内存/端口），落排水标记、exit 1，交给 compose restart 策略，
#     让问题以「容器 Restarting」暴露，而不是带着残兵长期跑；
#   - **rc=0 是主动回收**（`Config\Server::MAX_REQUEST` 满了走优雅停机退出）：直接补位，
#     不计崩溃预算、不退避。两者靠退出码区分，不需要额外的握手文件；
#   - 状态写 STATUS_FILE，/doctor 读出来挂在 workers 字段上（restarts 只统计崩溃，回收另记 recycles）。
#
# 环境变量（都有默认值，不配也能跑）：
#   TYPEPHP_SERVER_WORKERS=auto            副本数；auto = min(nproc, TYPEPHP_SERVER_WORKERS_MAX)
#   TYPEPHP_SERVER_WORKERS_MAX=4           副本数上限
#   TYPEPHP_WORKER_RESTART_MAX=3           窗口内允许的重启次数
#   TYPEPHP_WORKER_RESTART_WINDOW=60       重启计数窗口（秒）
#   TYPEPHP_WORKER_RESTART_BACKOFF_MS=500  补位前的等待（毫秒）
#   TYPEPHP_WORKER_POLL_SECONDS=1          存活轮询间隔（秒）
#   TYPEPHP_WORKER_STATUS_FILE=runtime/worker-status.json
#   TYPEPHP_DRAIN_FLAG=./runtime/drain.flag

set -u

FLAG="${TYPEPHP_DRAIN_FLAG:-./runtime/drain.flag}"
WORKERS="${TYPEPHP_SERVER_WORKERS:-auto}"
MAX_WORKERS="${TYPEPHP_SERVER_WORKERS_MAX:-4}"
RESTART_MAX="${TYPEPHP_WORKER_RESTART_MAX:-3}"
RESTART_WINDOW="${TYPEPHP_WORKER_RESTART_WINDOW:-60}"
BACKOFF_MS="${TYPEPHP_WORKER_RESTART_BACKOFF_MS:-500}"
STATUS_FILE="${TYPEPHP_WORKER_STATUS_FILE:-runtime/worker-status.json}"
POLL_SECONDS="${TYPEPHP_WORKER_POLL_SECONDS:-1}"

is_uint() {
    case "$1" in
        ''|*[!0-9]*) return 1 ;;
        *) return 0 ;;
    esac
}

# 非法值一律退回默认，别让一个拼写错误把容器变成 0 副本静默空转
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

is_uint "$WORKERS" || WORKERS=1
[ "$WORKERS" -lt 1 ] && WORKERS=1

is_uint "$RESTART_MAX" || RESTART_MAX=3
is_uint "$RESTART_WINDOW" || RESTART_WINDOW=60
[ "$RESTART_WINDOW" -lt 1 ] && RESTART_WINDOW=60
is_uint "$BACKOFF_MS" || BACKOFF_MS=500

# 多副本必须开 SO_REUSEPORT，否则第二个进程 bind 会 Address already in use
if [ "$WORKERS" -gt 1 ]; then
    TYPEPHP_SKELETON_SERVER_REUSE_PORT=1
    export TYPEPHP_SKELETON_SERVER_REUSE_PORT
fi

mkdir -p "$(dirname "$FLAG")" 2>/dev/null || true
mkdir -p "$(dirname "$STATUS_FILE")" 2>/dev/null || true
rm -f "$FLAG"

# 存活判定必须能识别「僵尸」：子进程退出但还没被 wait 时，kill -0 仍然成功，
# 只靠 kill -0 会把僵尸体当活人，永远发现不了崩溃。Linux 容器里读 /proc 最直接。
if [ ! -r /proc/1/status ]; then
    echo "[entrypoint] WARN: /proc 不可读，副本存活检测退化为 kill -0（可能漏掉僵尸，仅限非 Linux 环境）" >&2
fi

worker_alive() {
    pid=$1
    if [ -r "/proc/$pid/status" ]; then
        if grep -q '^State:[[:space:]]*Z' "/proc/$pid/status" 2>/dev/null; then
            return 1
        fi
        return 0
    fi
    if [ -d /proc ]; then
        return 1
    fi
    kill -0 "$pid" 2>/dev/null
}

write_status() {
    alive_n=$1
    restarts_n=$2
    slot_n=$3
    rc_n=$4
    now=$(date +%s)
    printf '{"workers":%s,"alive":%s,"restarts":%s,"recycles":%s,"last_exit_slot":%s,"last_exit_rc":%s,"updated_at":%s}\n' \
        "$WORKERS" "$alive_n" "$restarts_n" "$total_recycles" "$slot_n" "$rc_n" "$now" > "$STATUS_FILE.tmp" 2>/dev/null \
        && mv "$STATUS_FILE.tmp" "$STATUS_FILE" 2>/dev/null
}

drain_all() {
    touch "$FLAG" 2>/dev/null || true
    for item in $pids; do
        wait "${item#*:}" 2>/dev/null || true
    done
}

# 启动初始副本。注意：`./start.sh "$@"` 只能出现在顶层（脚本作用域）——
# 放进函数里 "$@" 会变成函数参数，CMD 里的「serve」就丢了。
pids=""
slot=0
while [ "$slot" -lt "$WORKERS" ]; do
    slot=$((slot + 1))
    ./start.sh "$@" &
    pids="$pids $slot:$!"
done

echo "[entrypoint] workers=$WORKERS reuse_port=${TYPEPHP_SKELETON_SERVER_REUSE_PORT:-0} flag=$FLAG"
echo "[entrypoint] self-heal: restart_max=$RESTART_MAX window=${RESTART_WINDOW}s poll=${POLL_SECONDS}s status=$STATUS_FILE"

STOP=0
EXIT_CODE=0
trap 'STOP=1' TERM INT

total_restarts=0
total_recycles=0
window_start=$(date +%s)
window_count=0
last_slot=0
last_rc=0

write_status "$WORKERS" 0 0 0

while [ "$STOP" -eq 0 ]; do
    survivors=""
    crashed=""
    recycled=""
    for item in $pids; do
        s=${item%%:*}
        p=${item#*:}
        if worker_alive "$p"; then
            survivors="$survivors $s:$p"
        else
            # 回收退出码（137=被 SIGKILL/OOM，139=段错误，1=启动失败，0=主动回收）
            wait "$p" 2>/dev/null
            rc=$?
            last_slot=$s
            last_rc=$rc
            if [ "$rc" -eq 0 ]; then
                # rc=0 是**主动回收**（`Config\Server::MAX_REQUEST` 满了之后走优雅停机退出）：
                # 它和崩溃的区别就在退出码，所以绝不能计入崩溃预算——4 副本一起回收时
                # 会被误判成「窗口内 4 次崩溃」直接把容器打成 exit 1。
                recycled="$recycled $s"
                total_recycles=$((total_recycles + 1))
                echo "[entrypoint] worker #$s recycled gracefully (rc=0), restarting slot"
            else
                crashed="$crashed $s"
                total_restarts=$((total_restarts + 1))
                echo "[entrypoint] ERROR: worker #$s (pid $p) exited rc=$rc" >&2
            fi
        fi
    done
    pids=$survivors

    alive_n=0
    for item in $pids; do
        alive_n=$((alive_n + 1))
    done

    if [ -n "$crashed" ]; then
        now=$(date +%s)
        if [ $((now - window_start)) -ge "$RESTART_WINDOW" ]; then
            window_start=$now
            window_count=0
        fi
        crashed_n=0
        for s in $crashed; do
            crashed_n=$((crashed_n + 1))
        done
        window_count=$((window_count + crashed_n))

        if [ "$window_count" -gt "$RESTART_MAX" ]; then
            echo "[entrypoint] FATAL: $window_count crash(es) within ${RESTART_WINDOW}s (limit $RESTART_MAX) -> drain and exit 1" >&2
            echo "[entrypoint] FATAL: 连续崩溃不是偶发，交给 compose restart 策略；先看上面每条 exited 的 rc" >&2
            write_status "$alive_n" "$total_restarts" "$last_slot" "$last_rc"
            EXIT_CODE=1
            STOP=1
            break
        fi

        # 补位前等一下：崩溃常伴随瞬时资源压力，立刻重拉容易再撞一次
        if [ "$BACKOFF_MS" -gt 0 ]; then
            sleep "$((BACKOFF_MS / 1000)).$(printf '%03d' $((BACKOFF_MS % 1000)))"
        fi
        for s in $crashed; do
            ./start.sh "$@" &
            pids="$pids $s:$!"
            echo "[entrypoint] worker #$s restarted (${window_count}/${RESTART_MAX} in ${RESTART_WINDOW}s window)" >&2
        done

        alive_n=0
        for item in $pids; do
            alive_n=$((alive_n + 1))
        done
        write_status "$alive_n" "$total_restarts" "$last_slot" "$last_rc"
    fi

    # 主动回收的槽位：无条件补位，不计崩溃预算、不做退避（进程是正常退出的）
    if [ -n "$recycled" ]; then
        for s in $recycled; do
            ./start.sh "$@" &
            pids="$pids $s:$!"
        done
        alive_n=0
        for item in $pids; do
            alive_n=$((alive_n + 1))
        done
        write_status "$alive_n" "$total_restarts" "$last_slot" "$last_rc"
    fi

    if [ "$STOP" -eq 0 ]; then
        sleep "$POLL_SECONDS"
    fi
done

if [ "$EXIT_CODE" -eq 0 ]; then
    echo "[entrypoint] signal received -> drain (flag: $FLAG)"
else
    echo "[entrypoint] drain after fatal, remaining workers:$pids"
fi
drain_all
write_status 0 "$total_restarts" "$last_slot" "$last_rc"
exit "$EXIT_CODE"
