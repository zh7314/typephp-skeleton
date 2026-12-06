#!/usr/bin/env bash
# 编译容器入口：委托 tpc，并把本次编译在挂载目录里新建的 root 文件交回宿主属主。
# 与 typephp-docker1111 的 entrypoint 等价，但只保留 shared 动态链接一条路径。
#
# tpc 不再装在镜像里：编译器是项目自己的 dev 依赖
#   composer require --dev swoole/typephp   →   vendor/bin/tpc.php
# 这里只把它接到 PATH 上，调用方仍可写 `tpc <project.yml|main.php>`。
set -euo pipefail

tpc_shim_dir=/tmp/tpc-bin
if [[ -f "${PWD}/vendor/bin/tpc.php" ]]; then
    mkdir -p "${tpc_shim_dir}"
    printf '#!/bin/sh\nexec php %s "$@"\n' "${PWD}/vendor/bin/tpc.php" > "${tpc_shim_dir}/tpc"
    chmod 0755 "${tpc_shim_dir}/tpc"
    export PATH="${tpc_shim_dir}:${PATH}"
fi

need_tpc() {
    if ! command -v tpc >/dev/null 2>&1; then
        echo "找不到编译器 tpc：当前目录没有 vendor/bin/tpc.php" >&2
        echo "项目需要装一次: composer require --dev swoole/typephp" >&2
        echo "（容器内可执行: composer install）" >&2
        exit 127
    fi
}

chown_output() {
    local uid="${HOST_UID:-}" gid="${HOST_GID:-}"
    if [[ -z "${uid}" ]]; then
        return 0
    fi
    if [[ -z "${gid}" ]]; then
        gid="${uid}"
    fi
    # 只处理当前目录下属于 root 的文件，失败不影响编译结果
    find . -xdev -user 0 -exec chown "${uid}:${gid}" {} + 2>/dev/null || true
}

status=0
if [[ $# -eq 0 ]]; then
    set -- tpc --version
fi

if [[ "${1}" == "tpc" ]]; then
    shift
    need_tpc
    tpc "$@" || status=$?
elif [[ "${1}" == -* ]]; then
    need_tpc
    tpc "$@" || status=$?
else
    if ! command -v -- "${1}" >/dev/null 2>&1 && [[ ! -x "${1}" ]]; then
        echo "找不到命令: ${1}" >&2
        echo "编译: tpc <project.yml|main.php>" >&2
        echo "版本: tpc --version" >&2
        exit 127
    fi
    exec -- "$@"
fi

chown_output
exit "${status}"
