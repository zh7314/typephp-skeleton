#!/bin/sh
# ===========================================================================
# 重编 full-static SDK 的 libphp.a：在官方脚本基础上补齐本项目需要的扩展
#
#   来源：https://github.com/Tinywan/docker-typephp-builder/blob/main/alpine/build-sdk-internal.sh
#   相对官方脚本的差异：
#     1. 源码编**非 LTO** 的 brotli + curl（官方用 alpine 的 brotli-static/libpsl-static，
#        那是 GCC LTO 瘦对象，tctb 的最终链接不带 -plugin，会直接链不上）
#     2. 把 swoole / phpredis 源码放进 php-src/ext 后再 buildconf
#     3. configure 增加 --with-openssl / --with-curl
#        --enable-pdo --with-pdo-mysql=mysqlnd / --enable-swoole / --enable-redis
#     4. 把 libssl/libcrypto/libcurl/libbrotli*/libcares 一并并进 libphp.a
#     5. 自检：确认生成物里带五个模块入口
#
#   为什么要 buildconf：官方脚本直接跑 tarball 自带的 configure，它只认识 tar 里原有的
#   扩展目录；新增 ext/swoole、ext/redis 之后必须重新生成 configure。
# ===========================================================================
set -ex

PHP_VERSION="${PHP_VERSION:-8.5.0}"
SWOOLE_VERSION="${SWOOLE_VERSION:-6.3.0}"
REDIS_VERSION="${REDIS_VERSION:-6.3.0}"

SDK_DIR="/opt/typephp/vendor/swoole/phpx/full-static/sdk"
mkdir -p "$SDK_DIR/lib/musl" "$SDK_DIR/include/php" "$SDK_DIR/include/phpx" "$SDK_DIR/include"

# ---------- 1. musl 启动目标文件（静态链接需要 crt1/crti/crtn） ----------
for crt in crt1.o crti.o crtn.o; do
  crt_file=$(find /usr/lib /lib -name "$crt" 2>/dev/null | head -n 1 || true)
  [ -n "$crt_file" ] && cp -f "$crt_file" "$SDK_DIR/lib/musl/"
done

# ---------- 1.5 源码编 brotli + libcurl（非 LTO） ----------
#   Alpine 的 brotli-static / libpsl-static 是 GCC LTO 瘦对象。tctb 生成的最终链接
#   直接调 ld、不带 -plugin，会报 "plugin needed to handle lto object"（实测手动加
#   -plugin 又触发 lto_wrapper_argv 断言）。所以这里自己编不带 LTO 的 brotli，再用
#   不带 psl/idn2/zstd 的 curl 替换 curl-static：
#     - swoole 的 http 客户端/响应压缩要 brotli（BrotliDecoder*/BrotliEncoder*）
#     - curl 用 openssl + zlib + brotli 已覆盖出站 HTTPS
BROTLI_VERSION="${BROTLI_VERSION:-1.1.0}"
CURL_VERSION="${CURL_VERSION:-8.11.1}"

cd /tmp
curl -sSL "https://github.com/google/brotli/archive/refs/tags/v${BROTLI_VERSION}.tar.gz" -o /tmp/brotli.tgz
tar -xzf /tmp/brotli.tgz
cmake -S "/tmp/brotli-${BROTLI_VERSION}" -B /tmp/brotli-build \
  -DCMAKE_BUILD_TYPE=Release \
  -DBUILD_SHARED_LIBS=OFF \
  -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
  -DCMAKE_C_FLAGS="-O2 -fno-lto" \
  -DCMAKE_INSTALL_PREFIX=/usr/local >/dev/null
cmake --build /tmp/brotli-build --parallel "$(nproc)" >/dev/null
cmake --install /tmp/brotli-build >/dev/null
echo "[SDK] brotli ${BROTLI_VERSION} 已装到 /usr/local（非 LTO）"

curl -sSL "https://curl.se/download/curl-${CURL_VERSION}.tar.xz" -o /tmp/curl.tar.xz
tar -xJf /tmp/curl.tar.xz -C /tmp
cd "/tmp/curl-${CURL_VERSION}"
./configure \
  --prefix=/usr/local \
  --disable-shared --enable-static \
  --with-openssl=/usr \
  --with-zlib=/usr \
  --with-brotli=/usr/local \
  --without-libpsl --without-libidn2 --without-zstd --without-nghttp2 \
  --without-libssh2 --disable-ldap --disable-ldaps --disable-rtsp \
  --disable-dict --disable-telnet --disable-tftp \
  --disable-manual --disable-docs \
  CFLAGS="-O2 -fno-lto" LIBS="-lbrotlicommon" >/dev/null
make -j"$(nproc)" >/dev/null
make install >/dev/null
echo "[SDK] curl ${CURL_VERSION} 已装到 /usr/local（静态、非 LTO）"

# ---------- 2. PHP 源码 ----------
PHP_BUILD_DIR="/tmp/php-src"
mkdir -p "$PHP_BUILD_DIR"
cd "$PHP_BUILD_DIR"
echo "[SDK] downloading php-${PHP_VERSION}"
curl -sSL "https://www.php.net/distributions/php-${PHP_VERSION}.tar.xz" | tar -xJ --strip-components=1

# ---------- 3. 第三方扩展塞进 ext/ ----------
echo "[SDK] fetching swoole ${SWOOLE_VERSION} / redis ${REDIS_VERSION}"
curl -sSL "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" -o /tmp/swoole.tgz
tar -xzf /tmp/swoole.tgz -C /tmp
mv "/tmp/swoole-${SWOOLE_VERSION}" "$PHP_BUILD_DIR/ext/swoole"

curl -sSL "https://pecl.php.net/get/redis-${REDIS_VERSION}.tgz" -o /tmp/redis.tgz
tar -xzf /tmp/redis.tgz -C /tmp
mv "/tmp/redis-${REDIS_VERSION}" "$PHP_BUILD_DIR/ext/redis"

# ---------- 4. 重新生成 configure 并静态编译 libphp.a ----------
#   相对官方脚本新增：
#     --with-openssl                           openssl 扩展 + swoole TLS + mysqlnd TLS
#     --with-curl=/usr/local                    curl 扩展（用第 1.5 步自己编的静态 curl）
#     --enable-pdo --with-pdo-mysql=mysqlnd   PDO + pdo_mysql（mysqlnd 内置，不依赖 libmysqlclient）
#     --enable-swoole                        协程内核
#     --enable-redis                         phpredis
./buildconf --force

# PHP 的 curl 探测只链 -lcurl，静态 libcurl 的传递依赖要自己塞进 LIBS，
# 否则 configure 阶段就报 "The libcurl check failed"。
export PKG_CONFIG_PATH="/usr/local/lib/pkgconfig:${PKG_CONFIG_PATH:-/usr/lib/pkgconfig:/usr/share/pkgconfig}"
export LIBS="$(/usr/local/bin/curl-config --static-libs | sed 's/-L[^ ]*//g')"
echo "[SDK] curl static libs: $LIBS"

./configure \
  --prefix=/usr \
  --enable-embed=static \
  --disable-all \
  --enable-cli \
  --enable-session \
  --enable-filter \
  --enable-json \
  --enable-ctype \
  --enable-tokenizer \
  --enable-posix \
  --enable-pcntl \
  --enable-sockets \
  --with-zlib \
  --enable-mbstring \
  --enable-fileinfo \
  --enable-phar \
  --enable-bcmath \
  --with-openssl \
  --with-curl=/usr/local \
  --enable-pdo \
  --with-pdo-mysql=mysqlnd \
  --enable-swoole \
  --enable-redis \
  --without-pear

make -j"$(nproc)" libphp.la

LIBPHP_STATIC=$(find "$PHP_BUILD_DIR" -name "libphp.a" | head -n 1)
[ -n "$LIBPHP_STATIC" ] && [ -f "$LIBPHP_STATIC" ] || { echo "[FAIL] libphp.a 未生成"; exit 1; }

make install-headers INSTALL_ROOT=/tmp/php-install
cp -r /tmp/php-install/usr/include/php/. "$SDK_DIR/include/php/"

# ---------- 5. 自检：三个扩展必须是内置模块 ----------
for sym in pdo_mysql_module_entry swoole_module_entry redis_module_entry; do
  nm -g --defined-only "$LIBPHP_STATIC" 2>/dev/null | grep -q "$sym" \
    || { echo "[FAIL] $sym 未编入 libphp.a"; exit 1; }
  echo "[OK] $sym 已内置"
done

# ---------- 6. gmp 桩代码（官方做法：二进制里把 gmp/mpfr 符号替成空实现） ----------
cat << 'EOF' > /tmp/gmp_compat_stubs.c
#include <stddef.h>
const char * const __gmp_version = "6.3.0";
const char * const mpfr_version = "4.2.1";
int __gmpz_init(void *x) { return 0; }
int __gmpz_init_set(void *x, const void *y) { return 0; }
int __gmpz_init_set_ui(void *x, unsigned long y) { return 0; }
int __gmpz_init_set_si(void *x, long y) { return 0; }
int __gmpz_init_set_d(void *x, double y) { return 0; }
int __gmpz_init_set_str(void *x, const char *s, int base) { return 0; }
void __gmpz_clear(void *x) {}
void __gmpz_clears(void *x, ...) {}
void __gmpz_inits(void *x, ...) {}
int __gmpz_set(void *x, const void *y) { return 0; }
int __gmpz_set_ui(void *x, unsigned long y) { return 0; }
int __gmpz_set_si(void *x, long y) { return 0; }
int __gmpz_set_d(void *x, double y) { return 0; }
int __gmpz_set_str(void *rop, const char *str, int base) { return 0; }
int __gmpz_cmp(const void *x, const void *y) { return 0; }
int __gmpz_cmp_si(const void *x, long y) { return 0; }
int __gmpz_cmp_ui(const void *x, unsigned long y) { return 0; }
int __gmpz_cmp_d(const void *x, double y) { return 0; }
void __gmpz_add(void *r, const void *a, const void *b) {}
void __gmpz_sub(void *r, const void *a, const void *b) {}
void __gmpz_mul(void *r, const void *a, const void *b) {}
void __gmpz_mul_si(void *r, const void *a, long b) {}
void __gmpz_mul_ui(void *r, const void *a, unsigned long b) {}
void __gmpz_mul_2exp(void *r, const void *a, unsigned long b) {}
void __gmpz_tdiv_q(void *q, const void *a, const void *b) {}
void __gmpz_tdiv_r(void *r, const void *a, const void *b) {}
void __gmpz_tdiv_qr(void *q, void *r, const void *a, const void *b) {}
void __gmpz_mod(void *r, const void *a, const void *b) {}
void __gmpz_neg(void *r, const void *a) {}
void __gmpz_abs(void *r, const void *a) {}
int __gmpz_sizeinbase(const void *a, int base) { return 0; }
char *__gmpz_get_str(char *s, int base, const void *a) { return (char*)0; }
unsigned long __gmpz_get_ui(const void *a) { return 0; }
long __gmpz_get_si(const void *a) { return 0; }
double __gmpz_get_d(const void *a) { return 0.0; }
void *__gmp_default_allocate(size_t s) { return (void*)0; }
void *__gmp_default_reallocate(void *p, size_t os, size_t ns) { return (void*)0; }
void __gmp_default_free(void *p, size_t s) {}
void (*__gmp_allocate_func)(size_t) = (void*)0;
void *(*__gmp_reallocate_func)(void *, size_t, size_t) = (void*)0;
void (*__gmp_free_func)(void *, size_t) = (void*)0;
EOF
gcc -fPIC -c /tmp/gmp_compat_stubs.c -o /tmp/gmp_compat_stubs.o

# ---------- 7. 合并 fat archive ----------
#   tctb 生成的最终链接命令是固定的：-lphpx -lphp -lgmp -lgmpxx -lmpfr -lstdc++
#   所以 libphp.a 依赖的每个静态库都必须并进来，否则最终链接找不到符号。
#
#   merge 清单（顺序无关：GNU ld 对同一个 .a 会反复扫描到不再有新增成员）
#     libc / libstdc++ / libz / libonig      官方原有
#     libssl / libcrypto                     openssl 扩展 + swoole TLS + mysqlnd caching_sha2
#     libbrotli*                             swoole 的 br 解压/压缩（自己编的非 LTO 版本）
#     libcurl                                curl 扩展（自己编的：openssl+z+brotli，无 psl/idn2/zstd）
#     libcares                               swoole 6 的协程 DNS 解析
MERGE_DIR="/tmp/merge_objects"
mkdir -p "$MERGE_DIR"
for libname in libc.a libstdc++.a libz.a libonig.a \
               libssl.a libcrypto.a \
               libbrotlicommon.a libbrotlidec.a libbrotlienc.a \
               libcurl.a libcares.a; do
  lib=$(find /usr/local/lib /usr/lib /lib -name "$libname" 2>/dev/null | head -n 1 || true)
  if [ -n "$lib" ] && [ -f "$lib" ]; then
    shortname="$(basename "$lib" .a)"
    subdir="$MERGE_DIR/$shortname"
    mkdir -p "$subdir"
    (
      cd "$subdir"
      ar x "$lib"
      for f in *.o; do
        [ -f "$f" ] && mv "$f" "${shortname}_${f}"
      done
    ) || true
    echo "[SDK] merged $libname"
  else
    echo "[SDK] WARN: $libname 未找到，跳过"
  fi
done

subdir="$MERGE_DIR/libphp"
mkdir -p "$subdir"
(
  cd "$subdir"
  ar x "$LIBPHP_STATIC"
  for f in *.o; do
    [ -f "$f" ] && mv "$f" "libphp_${f}"
  done
)
cp /tmp/gmp_compat_stubs.o "$MERGE_DIR/"

find "$MERGE_DIR" -name "*.o" | sort | xargs ar rcs "$SDK_DIR/lib/libphp.a"
ranlib "$SDK_DIR/lib/libphp.a"

# ---------- 8. 编译 static libphpx.a（官方流程） ----------
cmake -S /opt/typephp/vendor/swoole/phpx/full-static -B /tmp/phpx-static-build \
  -DCMAKE_BUILD_TYPE=Release \
  -DPHPX_PHP_INCLUDE_DIR="$SDK_DIR/include/php" \
  -DPHPX_GMP_INCLUDE_DIR=/usr/include \
  -DPHPX_GMP_LIB_DIR=/usr/lib \
  -DPHPX_MPFR_INCLUDE_DIR=/usr/include \
  -DPHPX_MPFR_LIB_DIR=/usr/lib
cmake --build /tmp/phpx-static-build --parallel "$(nproc)"
cp -f /tmp/phpx-static-build/libphpx.a "$SDK_DIR/lib/libphpx.a"

# ---------- 9. 头文件同步（官方流程） ----------
cp -r /opt/typephp/vendor/swoole/phpx/include/. "$SDK_DIR/include/phpx/"
cp -f /opt/typephp/vendor/swoole/phpx/thirdparty/mpdecimal/libmpdec++/decimal.hh "$SDK_DIR/include/phpx/" 2>/dev/null || true
cp -f /opt/typephp/vendor/swoole/phpx/thirdparty/mpdecimal/libmpdec/mpdecimal.h "$SDK_DIR/include/phpx/" 2>/dev/null || true
cp -f /usr/include/gmp.h /usr/include/gmpxx.h /usr/include/mpfr.h "$SDK_DIR/include/" 2>/dev/null || true
cp -f /usr/include/gmp.h /usr/include/gmpxx.h /usr/include/mpfr.h "$SDK_DIR/include/phpx/" 2>/dev/null || true
cp -f /usr/include/pcre2*.h "$SDK_DIR/include/" 2>/dev/null || true
cp -f /usr/include/pcre2*.h "$SDK_DIR/include/php/" 2>/dev/null || true

# ---------- 10. 清理 ----------
rm -rf /tmp/* "$PHP_BUILD_DIR"
echo "[SDK] static SDK rebuilt: pdo_mysql + swoole + redis 已内置"
