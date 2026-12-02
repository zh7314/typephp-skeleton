<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\AdminAuthService;
use PHPUnit\Framework\TestCase;

/**
 * Z2：登录相关的纯逻辑（不连库的部分）。
 *
 * 密码算法与 token 过期判定是「兼容性的根」，一旦写错，前端登录/续期会全线失败，
 * 所以单独用已知向量锁住，避免以后有人"顺手改成 password_verify"。
 */
final class AdminAuthServiceTest extends TestCase
{
    public function testPasswordHashMatchesLegacyVector(): void
    {
        // 种子数据真实值：账号 `admin`，salt 为空串，password = c3284d0f94606de1fd2af172aba15bf3
        self::assertSame(
            'c3284d0f94606de1fd2af172aba15bf3',
            AdminAuthService::hashPassword('admin', '')
        );
    }

    public function testPasswordHashUsesSalt(): void
    {
        // 带 salt 时必须先拼 salt 再两次 md5，不能只算裸密码
        self::assertNotSame(
            AdminAuthService::hashPassword('admin', ''),
            AdminAuthService::hashPassword('admin', 'c1a2')
        );
        self::assertSame(
            AdminAuthService::hashPassword('admin', 'c1a2'),
            md5(md5('admin' . 'c1a2'))
        );
    }

    public function testTokenExpiryBoundary(): void
    {
        $issued = '2026-12-01 10:00:00';
        $issuedTs = (int) strtotime($issued);

        self::assertFalse(AdminAuthService::tokenExpired($issued, $issuedTs + AdminAuthService::TOKEN_TTL));
        self::assertTrue(AdminAuthService::tokenExpired($issued, $issuedTs + AdminAuthService::TOKEN_TTL + 1));
        self::assertFalse(AdminAuthService::tokenExpired($issued, $issuedTs));
    }

    public function testEmptyOrInvalidTokenTimeIsExpired(): void
    {
        // 解析失败 / 空值一律按过期处理：宁可让用户重新登录，也不能放行
        self::assertTrue(AdminAuthService::tokenExpired('', time()));
        self::assertTrue(AdminAuthService::tokenExpired('not-a-date', time()));
    }
}
