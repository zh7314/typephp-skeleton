<?php

declare(strict_types=1);

namespace App\Controller\Open;

use App\Service\Cms\UploadService;
use Support\AdminInput;
use Support\ApiResponse;
use Support\RateLimits;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 前台开放接口（Z7）：`/open/*` 与 `/message/feedback`。
 *
 * 这几条**不校验 admin token**——它们是 CMS 前台表单用的（留言、投稿、图片上传）。
 * 匿名可写意味着必须防刷，所以每个写入口先过限流（默认 3 次 / 10 秒，按 IP + 用途分桶），
 * 上传白名单也比后台窄（前台附件只留文档与压缩包，不给音视频）。
 */
final class OpenController
{
    private const OPEN_PIC_MAX = 2 * 1024 * 1024;

    private const OPEN_FILE_MAX = 5 * 1024 * 1024;

    /** GET /open/test：联调健康检查 */
    public function test(Request $request): Response
    {
        return ApiResponse::ok([
            'name' => 'TypePhpSkeleton',
            'server_time' => date('Y-m-d H:i:s'),
        ]);
    }

    public function uploadPic(Request $request): Response
    {
        return $this->upload($request, 'open:uploadPic', true);
    }

    public function uploadFile(Request $request): Response
    {
        return $this->upload($request, 'open:uploadFile', false);
    }

    public function messageUploadPic(Request $request): Response
    {
        return $this->upload($request, 'open:messageUploadPic', true);
    }

    /** POST /message/feedback：前台留言 */
    public function feedback(Request $request): Response
    {
        $limit = RateLimits::allow('open:feedback:' . $request->clientIp);
        if (!$limit) {
            return ApiResponse::fail('提交太频繁，请稍后再试');
        }

        try {
            $content = trim(AdminInput::get($request, 'content'));
            if ($content === '') {
                return ApiResponse::fail('留言内容不能为空');
            }
            if (strlen($content) > 2000) {
                return ApiResponse::fail('留言内容不能超过 2000 字');
            }

            // 截断长度按 feedback 表实际列宽留余量：nick_name(30) / contact(50) / platform(10) / lang(10)。
            // 超长会直接被 MySQL 拒（1406 Data too long），所以必须在这里先截。
            $data = [
                'content' => $content,
                'nick_name' => mb_substr(trim(AdminInput::get($request, 'nick_name')), 0, 20),
                'contact' => mb_substr(trim(AdminInput::get($request, 'contact')), 0, 30),
                'platform' => mb_substr(trim(AdminInput::get($request, 'platform', 'pc')), 0, 10),
                'lang' => mb_substr(trim(AdminInput::get($request, 'lang', 'zh-cn')), 0, 10),
            ];

            $id = \App\Service\Cms\ResourceService::add('feedback', $data);

            return ApiResponse::ok(['id' => $id], '提交成功');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail($e->getMessage());
        } catch (\Throwable $e) {
            error_log('[open] feedback ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('提交失败', ApiResponse::CODE_ERROR);
        }
    }

    private function upload(Request $request, string $bucket, bool $isPic): Response
    {
        $limit = RateLimits::allow($bucket . ':' . $request->clientIp);
        if (!$limit) {
            return ApiResponse::fail('上传太频繁，请稍后再试');
        }

        try {
            $result = UploadService::store($request, [
                'exts' => $isPic ? UploadService::PIC_EXTS : UploadService::OPEN_FILE_EXTS,
                'max' => $isPic ? self::OPEN_PIC_MAX : self::OPEN_FILE_MAX,
                'image' => $isPic,
            ]);

            return ApiResponse::ok($result, '上传成功');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail($e->getMessage());
        } catch (\Throwable $e) {
            error_log('[open] upload ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('上传失败', ApiResponse::CODE_ERROR);
        }
    }
}
