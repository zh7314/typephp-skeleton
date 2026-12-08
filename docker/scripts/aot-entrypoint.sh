#!/usr/bin/env bash
# 运行 AOT 产物的入口（PID 1）。
#
# 用法：
#   docker run ... <image>                  -> 单副本，直接 exec 业务二进制（无参 = help）
#   docker run ... <image> serve            -> 单副本，exec 二进制 serve
#   docker run ... <image> bash             -> 进容器排查（命令存在则原样执行）
#   docker run ... <image> --flag ...       -> 参数透传给业务二进制
#
# 进程模型（2026-12-04 起默认 master/worker）：
#   TYPEPHP_SERVER_MODE=master（默认）  单进程 exec，Swoole 自己 fork worker_num 个 worker，
#                                       worker 数见 TYPEPHP_MASTER_WORKER_NUM（auto = min(nproc, 上限)）
#   TYPEPHP_SERVER_MODE=coroutine       回到下面的多副本 supervisor（TYPEPHP_SERVER_WORKERS 才生效）
#
# 副本数（仅协程模式，T2 自愈 + 多核）：
#   TYPEPHP_SERVER_WORKERS=auto            副本数；auto = min(nproc, TYPEPHP_SERVER_WORKERS_MAX)
#   TYPEPHP_SERVER_WORKERS_MAX=4           副本上限
#   只有 >1 才进 supervisor 模式：拉起 N 个二进制、自动打开 SO_REUSEPORT、盯存活、崩溃补位、
#   超预算退出交给 compose 重启策略、SIGTERM 翻译成排水标记。
#   单副本保持 exec 直跑（PID 1 就是二进制，信号路径与以前完全一致）。
#
# 为什么进程管理放在 shell：AOT 产物里 Swoole\Process::signal() 回调不执行（AOT 没有信号回调），
# pcntl 也没编进运行时；shell 的 trap/wait 是这台机器上唯一可靠的信号与回收通道。
#
# 其它可调项：
#   TYPEPHP_WORKER_RESTART_MAX=3           窗口内允许的崩溃补位次数
#   TYPEPHP_WORKER_RESTART_WINDOW=60       崩溃计数窗口（秒）
#   TYPEPHP_WORKER_RESTART_BACKOFF_MS=500  补位前等待（毫秒）
#   TYPEPHP_WORKER_POLL_SECONDS=1          存活轮询间隔（秒）
#   TYPEPHP_WORKER_STATUS_FILE=runtime/worker-status.json   /doctor 的 workers 字段读它
#   TYPEPHP_DRAIN_FLAG=./runtime/drain.flag 排水标记（AOT 下信号回调不可用，只能走文件）
set -euo pipefail

export LD_LIBRARY_PATH="/usr/local/lib:/opt/phpx/lib${LD_LIBRARY_PATH:+:${LD_LIBRARY_PATH}}"

app_bin="/app/${APP_BINARY:-typephp-app}"

run_args=()
if [[ $# -gt 0 ]]; then
    if [[ "${1}" == -* ]]; then
        exec "${app_bin}" "$@"
    fi
    if command -v -- "${1}" >/dev/null 2>&1; then
        exec -- "$@"
    fi
    # 首参是二进制的子命令（serve/doctor/help），交给 supervisor 判定
    run_args=("$@")
fi

is_uint() {
    case "$1" in
        ''|*[!0-9]*) return 1 ;;
        *) return 0 ;;
    esac
}

WORKERS="${TYPEPHP_SERVER_WORKERS:-auto}"
MAX_WORKERS="${TYPEPHP_SERVER_WORKERS_MAX:-4}"
RESTART_MAX="${TYPEPHP_WORKER_RESTART_MAX:-3}"
RESTART_WINDOW="${TYPEPHP_WORKER_RESTART_WINDOW:-60}"
BACKOFF_MS="${TYPEPHP_WORKER_RESTART_BACKOFF_MS:-500}"
POLL_SECONDS="${TYPEPHP_WORKER_POLL_SECONDS:-1}"
STATUS_FILE="${TYPEPHP_WORKER_STATUS_FILE:-runtime/worker-status.json}"
FLAG="${TYPEPHP_DRAIN_FLAG:-./runtime/drain.flag}"

if ! is_uint "$MAX_WORKERS" || [ "$MAX_WORKERS" -lt 1 ]; then
    MAX_WORKERS=4
fi

if [ "$WORKERS" = "auto" ] && [ "${TYPEPHP_SERVER_MODE:-master}" = "coroutine" ]; then
    cores=$(nproc 2>/dev/null || echo 1)
    is_uint "$cores" || cores=1
    [ "$cores" -lt 1 ] && cores=1
    WORKERS=$cores
    [ "$WORKERS" -gt "$MAX_WORKERS" ] && WORKERS=$MAX_WORKERS
    echo "[entrypoint] auto workers: nproc=$cores cap=$MAX_WORKERS -> $WORKERS"
fi

# master/thread 模式下多核由 Swoole 自己在进程内 fork/起线程，外面再叠 supervisor 会变成
# 「N 副本 × M worker」共抢一个端口。这里强制单副本，worker 数交给 TYPEPHP_MASTER_WORKER_NUM。
SERVER_MODE="${TYPEPHP_SERVER_MODE:-master}"
if [ "$SERVER_MODE" != "coroutine" ]; then
    WORKERS=1

    # auto 在这里算：容器里 nproc 看的是 CPU 亲和性（比 /proc/cpuinfo 准），
    # PHP 侧只兜底「直接跑二进制、不经过 entrypoint」的场景。
    MASTER_WORKERS="${TYPEPHP_MASTER_WORKER_NUM:-auto}"
    if [ "$MASTER_WORKERS" = "auto" ] || ! is_uint "$MASTER_WORKERS" || [ "$MASTER_WORKERS" -lt 1 ]; then
        cores=$(nproc 2>/dev/null || echo 1)
        is_uint "$cores" || cores=1
        [ "$cores" -lt 1 ] && cores=1
        MASTER_WORKERS=$cores
        [ "$MASTER_WORKERS" -gt "$MAX_WORKERS" ] && MASTER_WORKERS=$MAX_WORKERS
        [ "$MASTER_WORKERS" -lt 1 ] && MASTER_WORKERS=1
        echo "[entrypoint] master workers: nproc=$cores cap=$MAX_WORKERS -> $MASTER_WORKERS"
    fi
    export TYPEPHP_MASTER_WORKER_NUM="$MASTER_WORKERS"
else
    is_uint "$WORKERS" || WORKERS=1
    [ "$WORKERS" -lt 1 ] && WORKERS=1
fi

is_uint "$RESTART_MAX" || RESTART_MAX=3
is_uint "$RESTART_WINDOW" || RESTART_WINDOW=60
[ "$RESTART_WINDOW" -lt 1 ] && RESTART_WINDOW=60
is_uint "$BACKOFF_MS" || BACKOFF_MS=500

# master/worker：进程管理在 Swoole 里，入口直接 exec（PID 1 = 二进制）。
# 停机耗时由 Config\Server::MASTER_MAX_WAIT_TIME（Swoole max_wait_time）决定，
# compose 里的 stop_grace_period 要大于它，否则 docker 会先 SIGKILL（exit 137）。

# gateway 必须留在 supervisor 里：AOT 没有可靠的信号回调，SIGTERM 时由 shell
# 落 runtime/drain.flag，网关轮询到后主动发 server.drain 再关闭连接。
GATEWAY_CMD=0
if [ "${#run_args[@]}" -gt 0 ] && [ "${run_args[0]}" = "gateway" ]; then
    GATEWAY_CMD=1
fi

# 单副本：保持老行为，PID 1 直接是二进制（gateway 例外，见上）。
if [ "$WORKERS" -eq 1 ] && [ "$GATEWAY_CMD" -eq 0 ]; then
    exec "${app_bin}" ${run_args[@]+"${run_args[@]}"}
fi

# 多副本必须开 SO_REUSEPORT，否则第二个进程 bind 会 Address already in use
export TYPEPHP_SKELETON_SERVER_REUSE_PORT=1

mkdir -p "$(dirname "$FLAG")" 2>/dev/null || true
mkdir -p "$(dirname "$STATUS_FILE")" 2>/dev/null || true
rm -f "$FLAG"

if [ ! -r /proc/1/status ]; then
    echo "[entrypoint] WARN: /proc 不可读，存活性判定退化为 kill -0（可能漏僵尸）" >&2
fi

# 存活判定要能识别僵尸：子进程退出但还没被 reap 时 kill -0 仍成功，只靠它会永远发现不了崩溃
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

total_restarts=0
total_recycles=0

write_status() {
    alive_n=$1
    slot_n=$2
    rc_n=$3
    now=$(date +%s)
    printf '{"workers":%s,"alive":%s,"restarts":%s,"recycles":%s,"last_exit_slot":%s,"last_exit_rc":%s,"updated_at":%s}\n' \
        "$WORKERS" "$alive_n" "$total_restarts" "$total_recycles" "$slot_n" "$rc_n" "$now" > "$STATUS_FILE.tmp" 2>/dev/null \
        && mv "$STATUS_FILE.tmp" "$STATUS_FILE" 2>/dev/null
    return 0
}

# 起一个副本，pid 写进全局 WORKER_PID。
# 注意：不能用 `pid=$(start_worker)` 取 pid —— 命令替换会等子进程关闭 stdout（= 永不返回），
# 而且后台进程会变成子 shell 的孩子，wait 也管不到。必须在当前 shell 里直接 `&` 后取 $!。
WORKER_PID=0
start_worker() {
    "${app_bin}" ${run_args[@]+"${run_args[@]}"} &
    WORKER_PID=$!
}

pids=""
slot=0
while [ "$slot" -lt "$WORKERS" ]; do
    slot=$((slot + 1))
    start_worker
    pids="$pids $slot:$WORKER_PID"
done

echo "[entrypoint] workers=$WORKERS reuse_port=1 bin=$app_bin args=${run_args[*]:-<none>} flag=$FLAG"
echo "[entrypoint] self-heal: restart_max=$RESTART_MAX window=${RESTART_WINDOW}s poll=${POLL_SECONDS}s status=$STATUS_FILE"

STOP=0
EXIT_CODE=0
trap 'STOP=1' TERM INT

window_start=$(date +%s)
window_count=0
last_slot=0
last_rc=0

write_status "$WORKERS" 0 0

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
            # 回收退出码：137=OOM/SIGKILL，139=段错误，1=启动失败，0=主动回收（MAX_REQUEST 满）
            rc=0
            wait "$p" 2>/dev/null || rc=$?
            last_slot=$s
            last_rc=$rc
            if [ "$rc" -eq 0 ]; then
                # rc=0 = 主动回收，绝不计入崩溃预算：4 副本一起回收会被误判成 4 次崩溃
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
            alive_n=0
            for item in $pids; do alive_n=$((alive_n + 1)); done
            write_status "$alive_n" "$last_slot" "$last_rc"
            EXIT_CODE=1
            STOP=1
            break
        fi

        # 补位前等一下：崩溃常伴随瞬时资源压力，立刻重拉容易再撞一次
        if [ "$BACKOFF_MS" -gt 0 ]; then
            sleep "$((BACKOFF_MS / 1000)).$(printf '%03d' $((BACKOFF_MS % 1000)))"
        fi
        for s in $crashed; do
            start_worker
            pids="$pids $s:$WORKER_PID"
            echo "[entrypoint] worker #$s restarted (${window_count}/${RESTART_MAX} in ${RESTART_WINDOW}s window)" >&2
        done
    fi

    # 主动回收的槽位：无条件补位，不计崩溃预算、不退避
    if [ -n "$recycled" ]; then
        for s in $recycled; do
            start_worker
            pids="$pids $s:$WORKER_PID"
        done
    fi

    if [ -n "$crashed" ] || [ -n "$recycled" ]; then
        alive_n=0
        for item in $pids; do alive_n=$((alive_n + 1)); done
        write_status "$alive_n" "$last_slot" "$last_rc"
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

# 排水：服务端 50ms 轮询 runtime/drain.flag，看到即等在途请求排空后退出
touch "$FLAG" 2>/dev/null || true
for item in $pids; do
    wait "${item#*:}" 2>/dev/null || true
done
write_status 0 "$last_slot" "$last_rc"
exit "$EXIT_CODE"
