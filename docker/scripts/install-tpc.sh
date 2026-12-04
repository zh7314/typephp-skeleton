#!/usr/bin/env bash
# Install the self-hosted tpc binary published for this PHP version.
# The archive contains only tpc; libphp.so and libphpx.so come from this image.
set -euo pipefail

: "${TYPEPHP_VERSION:?TYPEPHP_VERSION is required}"
: "${PHP_VERSION:?PHP_VERSION is required}"

case "$(uname -m)" in
    x86_64) platform="x64" ;;
    aarch64|arm64) platform="arm64" ;;
    *)
        echo "unsupported architecture: $(uname -m)" >&2
        exit 1
        ;;
esac

asset="tpc_${TYPEPHP_VERSION}_linux_${platform}_php${PHP_VERSION}-zts.tar.gz"
: "${TPC_SHA256:?TPC_SHA256 is required (x64 / arm64 checksum from the TypePHP release)}"
expected="${TPC_SHA256}"

workdir="$(mktemp -d)"
trap 'rm -rf "${workdir}"' EXIT

attempt=0
until curl -fL --retry 3 --retry-all-errors --retry-delay 2 \
    -o "${workdir}/tpc.tar.gz" \
    "https://github.com/swoole/typephp/releases/download/${TYPEPHP_VERSION}/${asset}"
do
    attempt=$((attempt + 1))
    if [[ "${attempt}" -ge 8 ]]; then
        echo "failed to download ${asset}" >&2
        exit 1
    fi
    sleep $((attempt * 3))
done
echo "${expected}  ${workdir}/tpc.tar.gz" | sha256sum -c -
tar -xzf "${workdir}/tpc.tar.gz" -C "${workdir}"

tpc_bin="$(find "${workdir}" -type f -name tpc -print -quit)"
test -n "${tpc_bin}"
install -m 0755 "${tpc_bin}" /usr/local/bin/tpc

# The release binary records the GitHub Actions library path. Point it at
# the copies built in this image so it runs without LD_LIBRARY_PATH.
patchelf --set-rpath "${PHPX_HOME}/lib:${PHP_HOME}/lib" /usr/local/bin/tpc
ldconfig
