#!/bin/sh
# 现场编译（compose 的 dist 服务调用）。
#
# 与直接 `tpc project.yml -O2` 的唯一区别是产物多了编译时刻（精确到秒）：
#   dist/typephp-app-20261206-23-12-45
# 「这份是不是刚编的」看文件名就知道，不用去比 mtime 或猜缓存。
#
# 注意：**先编到固定名再改名**。tpc 会把输出文件名写进生成的 C++ 单元名
# （build/.../php_typephp_app_<时间戳>_*.cc），直接带时间戳编译会让每个文件的
# 增量缓存键都变，实测每次全量重编 32s；编到固定名再 `mv` 则命中缓存，约 9s。
#
# 同时写两个文件：
#   dist/LATEST              最新产物的文件名
#   dist/BUILD-INFO.txt      时间 / 耗时 / sha256 / 大小 / 编译参数
#
# 环境变量（compose 里都有默认值）：
#   TPC_INPUT=project.yml    编译入口
#   TPC_ARGS=-O2             编译参数，可写多个，如 "-O2 -g"（脚本内按空格拆开）
#   APP_BINARY=typephp-app   产物名前缀
#   OUT_DIR=dist             产物目录（挂在宿主的相对路径）
#   TPC_FORCE=0              1 = 加 -f 清增量缓存全量重编（发版建议开）
#   TZ=Asia/Shanghai         影响文件名与 BUILD-INFO 里的本地时间
#   HOST_UID / HOST_GID      Linux 宿主上把新建文件交回宿主属主
set -eu

# 编译耗时统计（秒）：包住 tpc + strip，不含写 BUILD-INFO 的几毫秒
start_ts="$(date +%s)"

input="${TPC_INPUT:-project.yml}"
args="${TPC_ARGS:--O2}"
name="${APP_BINARY:-typephp-app}"
outdir="${OUT_DIR:-dist}"
force="${TPC_FORCE:-0}"

ts="$(date +%Y%m%d-%H%M%S)"
stable="${outdir}/${name}"
out="${outdir}/${name}-${ts}"

[ -f "${input}" ] || {
    echo "编译入口不存在: ${input}（当前目录 $(pwd)）" >&2
    exit 1
}

command -v tpc >/dev/null 2>&1 || {
    echo "找不到编译器 tpc：当前目录没有 vendor/bin/tpc.php" >&2
    echo "先装一次: composer require --dev swoole/typephp" >&2
    exit 127
}

mkdir -p "${outdir}"

# 有意不加引号：TPC_ARGS 允许多个选项，需要按空格拆成多个参数
# shellcheck disable=SC2086
set -- "${input}" ${args} --no-progress
if [ "${force}" = "1" ]; then
    set -- "$@" -f
fi

echo "编译: tpc $* -o ${stable}  →  ${out##*/}"
# shellcheck disable=SC2068
tpc $@ -o "${stable}"

# 与镜像内那份保持一致：strip 掉调试符号（约 6.0MB → 5.0MB）。失败不算错。
if command -v strip >/dev/null 2>&1; then
    strip --strip-unneeded "${stable}" 2>/dev/null || true
fi

# 改名成带时间戳的交付名；同一目录内 rename，不拷字节
mv -f "${stable}" "${out}"

elapsed="$(( $(date +%s) - start_ts ))"
if [ "${elapsed}" -ge 60 ]; then
    human_elapsed="$(printf '%dm%02ds' $((elapsed / 60)) $((elapsed % 60)))"
else
    human_elapsed="${elapsed}s"
fi

size="$(wc -c < "${out}" | tr -d ' ')"
sha="$(sha256sum "${out}" | cut -d' ' -f1)"
built_local="$(date +%Y-%m-%dT%H:%M:%S%z)"
built_utc="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

printf '%s\n' "${out##*/}" > "${outdir}/LATEST"
{
    printf 'file=%s\n' "${out##*/}"
    printf 'built_at=%s\n' "${built_local}"
    printf 'built_at_utc=%s\n' "${built_utc}"
    printf 'input=%s\n' "${input}"
    printf 'args=%s\n' "${args}"
    printf 'force=%s\n' "${force}"
    printf 'duration_seconds=%s\n' "${elapsed}"
    printf 'size_bytes=%s\n' "${size}"
    printf 'sha256=%s\n' "${sha}"
} > "${outdir}/BUILD-INFO.txt"

# 挂载目录里新建的文件默认属 root，Linux 宿主上要交回宿主属主（Windows 无影响）
if [ -n "${HOST_UID:-}" ]; then
    HOST_GID="${HOST_GID:-${HOST_UID}}"
    find "${outdir}" -user 0 -exec chown "${HOST_UID}:${HOST_GID}" {} + 2>/dev/null || true
fi

human="$(awk -v b="${size}" 'BEGIN { printf "%.1fMB", b / 1048576 }')"
echo ""
echo "产物   : ${out}"
echo "大小   : ${human}（${size} 字节）"
echo "编译于 : ${built_local}"
echo "耗时   : ${human_elapsed}"
echo "sha256 : ${sha}"
echo "最新   : ${outdir}/LATEST → ${out##*/}"
