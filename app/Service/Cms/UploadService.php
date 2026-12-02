<?php

declare(strict_types=1);

namespace App\Service\Cms;

use InvalidArgumentException;
use TypePhpSkeleton\Contracts\Request;

/**
 * 上传落盘（Z5 后台 + Z7 前台共用）。
 *
 * 后台（`admin/uploadPic|uploadFile`）与前台（`open/uploadPic|uploadFile|messageUploadPic`）
 * 的差别只有「白名单宽度、大小上限、是否要求登录」，落盘、重命名、台账、检查逻辑完全一样，
 * 所以抽到这里，两边只传一份配置。
 *
 * 安全边界不变：扩展名白名单 → 大小上限 → 图片内容嗅探 → 随机重命名。
 * 前台不给 `admin_id`（传 0），台账里只记 `file_path` / `file_size`。
 */
final class UploadService
{
    public const PIC_EXTS = ['jpg', 'jpeg', 'png', 'gif'];

    /** 后台附件（宽）：后台管理员可信度高于匿名访客 */
    public const ADMIN_FILE_EXTS = [
        'zip', 'rar', '7z', 'tar', 'gz',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'txt', 'csv', 'md',
        'mp4', 'mp3', 'wav',
    ];

    /** 前台附件（窄）：只留文档与压缩包，避免匿名上传可执行/脚本类 */
    public const OPEN_FILE_EXTS = ['doc', 'docx', 'xls', 'xlsx', 'pdf', 'zip', 'rar', 'txt'];

    /**
     * @param array{exts: list<string>, max: int, image: bool, adminId?: int, field?: string} $options
     * @return array{id: string, src: string, fileName: string, path: string, url: string, name: string, size: int}
     * @throws InvalidArgumentException 任一步校验失败（文案直接给前端）
     */
    public static function store(Request $request, array $options): array
    {
        $field = $options['field'] ?? 'file';
        $upload = $request->file($field);
        if ($upload === null && $field !== 'image') {
            $upload = $request->file('image');
        }
        if ($upload === null) {
            throw new InvalidArgumentException('请选择文件（字段名 ' . $field . '）');
        }
        if (!$upload->isValid()) {
            throw new InvalidArgumentException('上传失败（error code: ' . $upload->getError() . '）');
        }

        $original = basename($upload->getClientFilename());
        $ext = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext, $options['exts'], true)) {
            throw new InvalidArgumentException('不支持的文件类型：' . ($ext === '' ? '(无扩展名)' : $ext));
        }

        $max = $options['max'];
        if ($upload->getSize() > $max) {
            throw new InvalidArgumentException('文件超过大小限制（' . intdiv($max, 1024 * 1024) . 'MB）');
        }
        // 扩展名可以随便改，图片再用真实内容嗅探一次
        if ($options['image'] && getimagesize($upload->getTemporaryPath()) === false) {
            throw new InvalidArgumentException('不是有效的图片文件');
        }

        $relative = 'upload/' . ($options['image'] ? 'pic' : 'file') . '/' . date('Ym') . '/'
            . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $upload->moveTo((string) \Config\Server::PUBLIC_PATH . '/' . $relative);

        // 文件台账：后台「文件管理」页直接读 file 表；写失败不该让上传白费
        try {
            ResourceService::add('file', [
                'file_name' => $original,
                'file_path' => '/' . $relative,
                'file_size' => (string) $upload->getSize(),
            ], (int) ($options['adminId'] ?? 0));
        } catch (\Throwable $e) {
            error_log('[upload] file log ' . get_class($e) . ': ' . $e->getMessage());
        }

        // 出参形状以 admin_ui `config/upload.js#parseData` 为准：它读 `data.src` 与 `data.fileName`；
        // 同时保留 `url/name/size`（accept 脚本、日志与前台都按这两个键取用）。
        return [
            'id' => uniqid('', false),
            'src' => '/' . $relative,
            'fileName' => $original,
            'path' => '/' . $relative,
            'url' => '/' . $relative,
            'name' => $original,
            'size' => $upload->getSize(),
        ];
    }
}
