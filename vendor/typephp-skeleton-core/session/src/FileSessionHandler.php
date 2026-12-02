<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session;

use TypePhpSkeleton\Contracts\SessionHandlerInterface;

/**
 * 文件会话处理器：`sess_<id>` 一文件，内容就是 JSON 字符串。
 *
 * - 写入走 tmp + `rename()`，读到的永远是完整文件；
 * - 会话 ID 必须通过 `Session::isValidId()` 才会落盘，路径里不可能出现 `../`；
 * - `gc()` 按 mtime 删过期文件——文件系统没有原生 TTL，只能靠 GC 兜底（低频跑，别放到热路径）。
 * - 不建子目录：会话文件数量级在「在线用户数」而不是「日志行数」，单目录够用；
 *   上到几万文件再按 ID 前两位分桶。
 */
final class FileSessionHandler implements SessionHandlerInterface
{
    private readonly string $directory;

    public function __construct(string $directory)
    {
        $trimmed = rtrim($directory, '/\\');
        if ($trimmed === '') {
            throw new Exception\SessionException('session directory must not be empty');
        }
        $this->directory = $trimmed;
    }

    public function read(string $id): string
    {
        $path = $this->pathFor($id);
        if ($path === null || !is_file($path)) {
            return '';
        }

        $body = @file_get_contents($path);

        return is_string($body) ? $body : '';
    }

    public function write(string $id, string $data): bool
    {
        $path = $this->pathFor($id);
        if ($path === null) {
            return false;
        }
        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return false;
        }

        $tmp = $path . '.' . (string) random_int(100000, 999999) . '.tmp';
        if (@file_put_contents($tmp, $data) !== strlen($data)) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    public function destroy(string $id): bool
    {
        $path = $this->pathFor($id);
        if ($path === null || !is_file($path)) {
            return false;
        }

        return @unlink($path) === true;
    }

    /**
     * @return int 删除的文件数
     */
    public function gc(int $maxLifetime): int
    {
        if ($maxLifetime <= 0 || !is_dir($this->directory)) {
            return 0;
        }
        $files = glob($this->directory . DIRECTORY_SEPARATOR . 'sess_*');
        if (!is_array($files)) {
            return 0;
        }

        $deadline = time() - $maxLifetime;
        $removed = 0;
        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if (is_int($mtime) && $mtime < $deadline && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    private function pathFor(string $id): ?string
    {
        // 只接受本包生成的 ID 形态，杜绝路径穿越（id 来自 cookie，属于外部输入）
        if (!Session::isValidId($id)) {
            return null;
        }

        return $this->directory . DIRECTORY_SEPARATOR . 'sess_' . $id;
    }
}
