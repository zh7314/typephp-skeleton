<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\AdminAuthService;
use App\Service\Cms\ResourceService;
use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 后台上传（Z5）：`uploadPic` / `uploadFile`。
 *
 * 落盘位置是静态目录 `public/upload/{pic|file}/YYYYMM/<随机名>.<ext>`，
 * 返回 `/upload/...` 这种**站内绝对路径**——前端直接拼域名即可访问，
 * 且 `StaticFile` 本来就以 `Config\Server::PUBLIC_PATH` 为根，不需要额外路由。
 *
 * 安全边界（前端不可信）：
 * 1. 扩展名白名单，且从客户端文件名里取（不是 MIME）；
 * 2. 图片再用 `getimagesize()` 嗅探一次，防止 `.jpg` 里装的是脚本；
 * 3. 大小上限分档（图片 5MB / 附件 20MB）；
 * 4. 落盘文件名完全重写（时间戳 + 随机串），客户端文件名只进数据库字段，不进路径。
 */
final class UploadController
{
    /** 图片白名单（docs §12.6） */
    private const PIC_EXTS = ['jpg', 'jpeg', 'png', 'gif'];

    private const PIC_MAX = 5 * 1024 * 1024;

    /** 附件白名单：后台常见的文档 / 压缩包 / 音视频 */
    private const FILE_EXTS = [
        'zip', 'rar', '7z', 'tar', 'gz',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'txt', 'csv', 'md',
        'mp4', 'mp3', 'wav',
    ];

    private const FILE_MAX = 20 * 1024 * 1024;

    public function pic(Request $request): Response
    {
        return $this->save($request, true);
    }

    public function file(Request $request): Response
    {
        return $this->save($request, false);
    }

    private function save(Request $request, bool $isPic): Response
    {
        try {
            $admin = AdminAuthService::adminByToken(AdminAuthService::tokenFrom($request));
            if ($admin === null) {
                return ApiResponse::fail('未登录或登录已过期');
            }

            // admin_ui 的 el-upload 默认字段名是 file；兼容 image
            $upload = $request->file('file');
            if ($upload === null) {
                $upload = $request->file('image');
            }
            if ($upload === null) {
                return ApiResponse::fail('请选择文件（字段名 file）');
            }
            if (!$upload->isValid()) {
                return ApiResponse::fail('上传失败（error code: ' . $upload->getError() . '）');
            }

            $original = basename($upload->getClientFilename());
            $ext = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
            $allowed = $isPic ? self::PIC_EXTS : self::FILE_EXTS;
            if (!in_array($ext, $allowed, true)) {
                return ApiResponse::fail('不支持的文件类型：' . ($ext === '' ? '(无扩展名)' : $ext));
            }

            $limit = $isPic ? self::PIC_MAX : self::FILE_MAX;
            if ($upload->getSize() > $limit) {
                return ApiResponse::fail('文件超过大小限制（' . intdiv($limit, 1024 * 1024) . 'MB）');
            }
            // 扩展名可以随便改，图片再用真实内容嗅探一次
            if ($isPic && getimagesize($upload->getTemporaryPath()) === false) {
                return ApiResponse::fail('不是有效的图片文件');
            }

            $relative = 'upload/' . ($isPic ? 'pic' : 'file') . '/' . date('Ym') . '/'
                . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $target = (string) \Config\Server::PUBLIC_PATH . '/' . $relative;

            $upload->moveTo($target);

            // 文件台账：后台「文件管理」页直接读 file 表
            try {
                ResourceService::add('file', [
                    'file_name' => $original,
                    'file_path' => '/' . $relative,
                    'file_size' => (string) $upload->getSize(),
                ], (int) ($admin['id'] ?? 0));
            } catch (\Throwable $e) {
                // 台账写失败不该让上传白费：文件已经落盘，前端也能拿到 URL
                error_log('[admin] upload file log ' . get_class($e) . ': ' . $e->getMessage());
            }

            return ApiResponse::ok([
                'url' => '/' . $relative,
                'name' => $original,
                'size' => $upload->getSize(),
            ], '上传成功');
        } catch (\Throwable $e) {
            error_log('[admin] upload ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('上传失败', ApiResponse::CODE_ERROR);
        }
    }
}
