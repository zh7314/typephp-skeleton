<?php

declare(strict_types=1);

namespace App\Service\Cms;

use App\Model\Cms\Admin;
use InvalidArgumentException;
use Support\AdminInput;
use Support\Captchas;
use TypePhpSkeleton\Contracts\Request;

/**
 * 后台登录 / 令牌 / 改密（Z2，照抄 webman 版行为）。
 *
 * 三条存量事实（docs §12.2，不能"优化"）：
 * 1. 密码是 `md5(md5($password . $salt))`——库里 9 行种子都是这个格式，验通才算对齐；
 * 2. token 存 `admin.token` + `admin.token_time`（datetime），有效期 24h；
 * 3. 登录需要图形验证码，答案是**一次性**的（校验即销毁，重放拿到 `not_found_or_used`）。
 *
 * 模型注意：`App\Model\Cms\Admin` 的 `salt` 为 null 与 `''` 是两种含义
 * （`admin` 账号的 salt 是空串），这里统一 `(string)` 转换后参与哈希，
 * 与 webman 版 `$admin['salt'] ?? ''` 等价。
 */
final class AdminAuthService
{
    /** token 有效期（秒）：webman 版写死 24h */
    public const TOKEN_TTL = 86400;

    /** 正常状态码（10 正常 / 20 禁登） */
    public const STATUS_ACTIVE = 10;

    /** 超级管理员标记：`admin.is_admin = 10` 跳过权限校验（99 是普通管理员） */
    public const IS_ADMIN = PermissionService::SUPER_ADMIN;

    /** 存量密码算法，别改（技术债：后续单独迁 bcrypt 并双写） */
    public static function hashPassword(string $password, string $salt): string
    {
        return md5(md5($password . $salt));
    }

    /** `token_time` 是 datetime 字符串；解析失败按过期处理（宁可不放行） */
    public static function tokenExpired(string $tokenTime, int $now): bool
    {
        if (trim($tokenTime) === '') {
            return true;
        }
        $issuedAt = strtotime($tokenTime);
        if ($issuedAt === false) {
            return true;
        }

        return $issuedAt + self::TOKEN_TTL < $now;
    }

    /**
     * 登录：验证码 → 账号 → 密码 → 状态 → 发新 token。
     *
     * @return array<string, mixed> admin 行（含新 token）
     * @throws InvalidArgumentException 任一步失败（文案直接给前端看）
     */
    public static function login(string $name, string $password, string $captchaKey, string $code): array
    {
        if ($captchaKey === '' || $code === '') {
            throw new InvalidArgumentException('请输入验证码');
        }
        $verdict = Captchas::make()->verify($captchaKey, $code);
        if (!$verdict->valid) {
            throw new InvalidArgumentException($verdict->reason === 'expired' ? '验证码已过期' : '验证码错误');
        }

        $name = trim($name);
        if ($name === '' || $password === '') {
            throw new InvalidArgumentException('账号或密码不能为空');
        }

        $row = Admin::query()->where('name', $name)->first();
        if ($row === null) {
            throw new InvalidArgumentException('账号或密码错误');
        }
        if (self::hashPassword($password, (string) ($row['salt'] ?? '')) !== (string) ($row['password'] ?? '')) {
            throw new InvalidArgumentException('账号或密码错误');
        }
        if ((int) ($row['status'] ?? 0) !== self::STATUS_ACTIVE) {
            throw new InvalidArgumentException('账号已被停用');
        }

        $token = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        Admin::updateById((int) $row['id'], [
            'token' => $token,
            'token_time' => $now,
            'login_ip' => '',
        ]);

        $row['token'] = $token;
        $row['token_time'] = $now;

        return $row;
    }

    /**
     * 按 token 取管理员；token 不存在 / 过期 / 停用都返回 null。
     *
     * @return array<string, mixed>|null
     */
    public static function adminByToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $row = Admin::query()->where('token', $token)->first();
        if ($row === null) {
            return null;
        }
        if (self::tokenExpired((string) ($row['token_time'] ?? ''), time())) {
            return null;
        }
        if ((int) ($row['status'] ?? 0) !== self::STATUS_ACTIVE) {
            return null;
        }

        return $row;
    }

    public static function logout(int $adminId): void
    {
        if ($adminId <= 0) {
            return;
        }
        Admin::updateById($adminId, ['token' => null, 'token_time' => null]);
    }

    /**
     * 从请求里取 token：`X-Token` 头优先，其次 body/query 的 `X-Token`。
     *
     * 后者是 webman 版的遗留约定（下载链接会把 token 拼在参数里），
     * 后台所有受保护端点统一走这里，避免各处各写一遍。
     */
    public static function tokenFrom(Request $request): string
    {
        $header = $request->header('x-token');
        if ($header !== '') {
            return $header;
        }

        return AdminInput::get($request, 'X-Token');
    }

    /**
     * 改密：原密码必须对，新密码两次一致。
     *
     * @throws InvalidArgumentException
     */
    public static function changePassword(int $adminId, string $oldPassword, string $newPassword, string $confirm): void
    {
        // 只做「非空 + 上限」：种子账号密码是 5 位 `admin`，若加 6 位下限，
        // 演示账号连自己改回原密码都做不到（实测踩到）。上限防超长塞库。
        if ($newPassword === '' || strlen($newPassword) > 64) {
            throw new InvalidArgumentException('新密码不能为空，且不超过 64 位');
        }
        if ($newPassword !== $confirm) {
            throw new InvalidArgumentException('两次输入的新密码不一致');
        }

        $row = Admin::query()->where('id', $adminId)->first();
        if ($row === null) {
            throw new InvalidArgumentException('账号不存在');
        }
        if (self::hashPassword($oldPassword, (string) ($row['salt'] ?? '')) !== (string) ($row['password'] ?? '')) {
            throw new InvalidArgumentException('原密码错误');
        }

        Admin::updateById($adminId, ['password' => self::hashPassword($newPassword, (string) ($row['salt'] ?? ''))]);
    }
}
