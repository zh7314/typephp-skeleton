<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 上传文件契约（PSR-7 UploadedFileInterface 的极简对应物）。
 *
 * contracts 只定义形状，具体实现由 http 包提供（Swoole 形态与 php -S 形态各不相同）。
 */
interface UploadedFileInterface
{
    /** 客户端原始文件名 */
    public function getClientFilename(): string;

    /** 客户端声明的 MIME（不可信，落盘前应重新嗅探） */
    public function getClientMediaType(): string;

    /** 字节数 */
    public function getSize(): int;

    /** UPLOAD_ERR_* 之一 */
    public function getError(): int;

    /** 临时文件绝对路径 */
    public function getTemporaryPath(): string;

    /** 是否上传成功且临时文件存在 */
    public function isValid(): bool;

    /** 移动到目标路径（目标目录不存在时自动创建） */
    public function moveTo(string $targetPath): void;
}
