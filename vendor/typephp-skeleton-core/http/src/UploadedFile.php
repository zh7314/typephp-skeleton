<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http;

use TypePhpSkeleton\Contracts\UploadedFileInterface;

/**
 * 上传文件实现（Swoole 与 php -S 共用）。
 *
 * 与 PHP 原生 $_FILES 的差别：Swoole 的临时文件不是「真正的 upload 文件」，
 * `is_uploaded_file()` 恒为 false，所以移动时优先 `rename()`，跨设备再退回 `copy()+unlink()`。
 */
final class UploadedFile implements UploadedFileInterface
{
    public function __construct(
        private readonly string $clientFilename,
        private readonly string $clientMediaType,
        private readonly string $temporaryPath,
        private readonly int $size,
        private readonly int $error,
    ) {
    }

    /**
     * 由 `$_FILES[$field]` / `$swooleRequest->files[$field]` 的单条描述数组构造。
     *
     * @param array<string, mixed> $file
     */
    public static function fromArray(array $file, string $fallbackName = ''): self
    {
        return new self(
            clientFilename: (string) ($file['name'] ?? $fallbackName),
            clientMediaType: (string) ($file['type'] ?? ''),
            temporaryPath: (string) ($file['tmp_name'] ?? ''),
            size: (int) ($file['size'] ?? 0),
            error: (int) ($file['error'] ?? \UPLOAD_ERR_NO_FILE),
        );
    }

    public function getClientFilename(): string
    {
        return $this->clientFilename;
    }

    public function getClientMediaType(): string
    {
        return $this->clientMediaType;
    }

    /** 客户端声明的 MIME 可能为空/伪造，落盘时按扩展名兜底 */
    public function getMediaType(): string
    {
        if ($this->clientMediaType !== '') {
            return $this->clientMediaType;
        }
        return MimeTypes::guess($this->clientFilename);
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getError(): int
    {
        return $this->error;
    }

    public function getTemporaryPath(): string
    {
        return $this->temporaryPath;
    }

    public function isValid(): bool
    {
        return $this->error === \UPLOAD_ERR_OK
            && $this->temporaryPath !== ''
            && is_file($this->temporaryPath);
    }

    public function moveTo(string $targetPath): void
    {
        if (!$this->isValid()) {
            throw new \RuntimeException('uploaded file is not valid, error code: ' . $this->error);
        }

        $dir = dirname($targetPath);
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create upload target directory: ' . $dir);
        }

        if (rename($this->temporaryPath, $targetPath)) {
            return;
        }
        if (!copy($this->temporaryPath, $targetPath)) {
            throw new \RuntimeException('cannot move uploaded file to ' . $targetPath);
        }
        @unlink($this->temporaryPath);
    }
}
