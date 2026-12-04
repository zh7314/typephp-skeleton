#!/bin/sh
# 静态单文件形态的启动器（POSIX sh，alpine 里没有 bash）。
#
# 动态形态的 dist/start.sh 是 tctb 生成的 bash 脚本，要设 PHPRC / LD_LIBRARY_PATH；
# 静态单文件不需要任何环境变量——它是 statically linked，扩展全在二进制里。
# 这里只做两件事：切到自身目录（config/public/runtime 是相对路径）、exec 二进制。
set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$SCRIPT_DIR"

if [ ! -f "$SCRIPT_DIR/typephp-skeleton" ]; then
    echo "[ERROR] typephp-skeleton not found in $SCRIPT_DIR" >&2
    exit 1
fi

chmod +x "$SCRIPT_DIR/typephp-skeleton" 2>/dev/null || true
exec "$SCRIPT_DIR/typephp-skeleton" "$@"
