#!/bin/sh
# TypePHP AOT spike 编译运行脚本（在 builder 容器内执行）
# 用法：sh /spike/build.sh <编译镜像布局: tinywan|zxcms> <源文件> [运行参数...]
set -e

LAYOUT="$1"; SRC="$2"; shift 2

case "$LAYOUT" in
  tinywan)
    export PHP_HOME=/usr
    export PHPX_HOME=/opt/typephp/vendor/swoole/phpx
    export LD_LIBRARY_PATH="$PHPX_HOME/lib:$PHPX_HOME:/usr/lib:${LD_LIBRARY_PATH:-}"
    ;;
  zxcms)
    export PHP_HOME=/opt/typephp/php84
    export PHPX_HOME=/opt/typephp/phpx84
    export LD_LIBRARY_PATH="$PHP_HOME/lib:$PHPX_HOME/lib:${LD_LIBRARY_PATH:-}"
    ;;
  *) echo "unknown layout: $LAYOUT"; exit 1 ;;
esac

export PATH="$PHP_HOME/bin:$PATH"
cd /spike

OUT="$(basename "$SRC" .php)"
echo "== compile: tpc $SRC -O2 -o $OUT =="
tpc "$SRC" -O2 -o "$OUT"
echo "== binary =="
ls -lh "$OUT"
echo "== run =="
LD_LIBRARY_PATH="$LD_LIBRARY_PATH" ./"$OUT" "$@"
