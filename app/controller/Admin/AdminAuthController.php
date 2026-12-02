<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\AdminAuthService;
use App\Service\Cms\AdminLogService;
use Support\AdminInput;
use Support\ApiResponse;
use Support\Captchas;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 后台登录相关端点（Z2）：captcha / login / logout / getInfo / changePwd。
 *
 * 与通配的 `AdminDispatchController` 分开：这五条路径只有一段（`/api/admin/login`），
 * 不在 `{resource}/{action}` 形态里，必须单独注册路由。
 *
 * 入参一律走 `AdminInput`（表单优先、JSON 兜底）；
 * 令牌统一用 `AdminAuthService::tokenFrom()`（头优先、body/query 兜底）。
 */
final class AdminAuthController
{
    /** GET /api/admin/getCaptcha：返回 data URI + 一次性 key（答案在服务端缓存里） */
    public function captcha(Request $request): Response
    {
        try {
            // `?debug=1` 只在 app.debug 为真时回填答案，生产 debug=0 不生效；
            // 与既有 /api/test/captcha?debug=1 同一口径，用于脚本化验收登录链路
            $withAnswer = (bool) Repository::get('app.debug', false)
                && AdminInput::get($request, 'debug') === '1';

            $captcha = Captchas::make();
            $challenge = $captcha->generate('svg', $withAnswer);

            $payload = [
                'img' => $captcha->renderer()->dataUri($challenge->svg),
                'key' => $challenge->key,
            ];
            if ($challenge->answer !== null) {
                $payload['answer'] = $challenge->answer;
            }

            return ApiResponse::ok($payload);
        } catch (\Throwable $e) {
            error_log('[admin] getCaptcha ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('验证码生成失败（检查缓存存储 / Redis）', ApiResponse::CODE_ERROR);
        }
    }

    public function login(Request $request): Response
    {
        try {
            $admin = AdminAuthService::login(
                AdminInput::get($request, 'name', AdminInput::get($request, 'username')),
                AdminInput::get($request, 'password'),
                AdminInput::get($request, 'captchaKey'),
                AdminInput::get($request, 'code'),
            );

            AdminLogService::write($request, $admin, 'admin', 'login');

            return ApiResponse::ok([
                'token' => (string) ($admin['token'] ?? ''),
                'name' => (string) ($admin['name'] ?? ''),
                'real_name' => (string) ($admin['real_name'] ?? ''),
                'is_admin' => (int) ($admin['is_admin'] ?? 0),
            ]);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail($e->getMessage());
        } catch (\Throwable $e) {
            error_log('[admin] login ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('登录失败', ApiResponse::CODE_ERROR);
        }
    }

    public function logout(Request $request): Response
    {
        try {
            $admin = $this->currentAdmin($request);
            if ($admin !== null) {
                AdminAuthService::logout((int) ($admin['id'] ?? 0));
                AdminLogService::write($request, $admin, 'admin', 'logout');
            }

            // token 已失效也回成功：登出的语义是「清掉本地凭证」，不该拦住前端跳登录页
            return ApiResponse::ok(null);
        } catch (\Throwable $e) {
            error_log('[admin] logout ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('登出失败', ApiResponse::CODE_ERROR);
        }
    }

    public function getInfo(Request $request): Response
    {
        $admin = $this->currentAdmin($request);
        if ($admin === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        $name = (string) ($admin['name'] ?? '');
        $realName = (string) ($admin['real_name'] ?? '');

        return ApiResponse::ok([
            'name' => $realName !== '' ? $realName : $name,
            'avatar' => (string) ($admin['avatar'] ?? ''),
            'introduction' => '',
            'roles' => ['admin'],
        ]);
    }

    public function changePwd(Request $request): Response
    {
        $admin = $this->currentAdmin($request);
        if ($admin === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        try {
            AdminAuthService::changePassword(
                (int) ($admin['id'] ?? 0),
                AdminInput::get($request, 'userPassword'),
                AdminInput::get($request, 'newPassword'),
                AdminInput::get($request, 'confirmNewPassword'),
            );

            AdminLogService::write($request, $admin, 'admin', 'changePwd');

            return ApiResponse::ok(null, '修改成功');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail($e->getMessage());
        } catch (\Throwable $e) {
            error_log('[admin] changePwd ' . get_class($e) . ': ' . $e->getMessage());

            return ApiResponse::fail('修改失败', ApiResponse::CODE_ERROR);
        }
    }

    /** POST /api/admin/getVersion：前端「关于」弹窗用；不敏感，登录后即可读 */
    public function getVersion(Request $request): Response
    {
        return ApiResponse::ok([
            'name' => 'TypePhpSkeleton',
            'version' => '0.1.0',
            'php_version' => PHP_VERSION,
            'swoole_version' => defined('SWOOLE_VERSION') ? (string) SWOOLE_VERSION : '',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function currentAdmin(Request $request): ?array
    {
        return AdminAuthService::adminByToken(AdminAuthService::tokenFrom($request));
    }
}
