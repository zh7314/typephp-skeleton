#!/bin/sh
# swoole.so ABI 兼容性快试
php -n -d extension=/spike/ext/swoole.so -v 2>&1 | head -3
echo ---
php -n -d extension=/spike/ext/swoole.so -r 'echo class_exists("Swoole\\Http\\Server") ? "SWOOLE_CLASS_OK" : "CLASS_MISSING"; echo PHP_EOL;' 2>&1 | head -5
