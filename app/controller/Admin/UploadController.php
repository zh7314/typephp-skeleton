<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\AdminAuthService;
use App\Service\Cms\UploadService;
use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 后台上传（Z5）：`uploadPic` / `uploadFile`。
 *
 * 落盘与校验在 `UploadService`（前台上传共用同一份），这里只做鉴权与响应包装。
 * 返回 `/upload/...` 站内绝对路径——`StaticFile` 以 `Config\Server::PUBLIC_PATH` 为根，
 * 直接拼域名即可访问，不需要额外路由。
 */
final class UploadController
{
    private const PIC_MAX = 5 * 1024 * 1024;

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
        $admin = AdminAuthService::adminByToken(AdminAuthService::tokenFrom($request));
        if ($admin === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        try {
            $result = UploadService::store($request, [
                'exts' => $isPic ? UploadService::PIC_EXTS : UploadService::ADMIN_FILE_EXTS,
                'max' => $isPic ? self::PIC_MAX : self::FILE_MAX,
                'image' => $isPic,
                'adminId' => (int) ($admin['id'] ?? 0),
            ]);

            return ApiResponse::ok($result, '上传成功');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail($e->getMessage());
        } catch (\Throwable $e) {
            error_log('[admin] upload ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('上传失败', ApiResponse::CODE_ERROR);
        }
    }
}
