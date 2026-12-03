<?php

declare(strict_types=1);

namespace App\Service\Cms;

use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 后台接口级权限检查（Z9，对齐 webman `app/middleware/AdminCheck.php`
 * + `app/service/Admin/CommonService::permissionCheck()`）。
 *
 * 在 Z8 之前，我们的兼容层只校验 token：任何登录的后台账号都能调用 24 个资源的
 * 全部动作，包括 `admin/add`（给自己加个超管）和 `adminGroup/save`（给自己提权）。
 * 前端确实按 `permissions` 数组隐藏了菜单和按钮，但那只防手滑 —— 请求是裸 HTTP，
 * 换个 token 直接 POST 就进去了。这不是「兼容性差异」，是安全缺口。
 *
 * 规则（与参考实现一致，别自己发明）：
 * 1. `is_admin = 10` 为超级管理员，直接放行（种子数据里只有 `admin` 是 10，
 *    其余 8 个账号是 99，各自挂在权限递减的组上 —— 所以按 99 跳过等于权限体系不存在）；
 * 2. `ALLOW_URL` 白名单：登录态即可访问的公共接口（登录/登出/取菜单/上传/监控概览）；
 * 3. 否则取「管理员 → 组 → 权限 id → path」集合，
 *    请求 path 直接命中（接口级权限，种子里的 monitor 那 4 条）或
 *    按模块前缀映射到菜单 path 后命中，才算有权限。
 *
 * 与参考实现的两处差异：
 * - `is_admin` 判等用 `=== 10`；原版是 `!== 10` 才检查，等价；
 * - 拒绝文案不用「没有权限1/2/3」，改成能看懂的一句话（原版那些数字是调试残留）。
 */
final class PermissionService
{
    /** 超级管理员：`admin.is_admin = 10` */
    public const SUPER_ADMIN = 10;

    /**
     * 权限映射的进程内缓存 TTL（秒）。
     *
     * 每请求要查两次（组 → 权限 id、id → path），而 `admin_permission` 只有 45 行、
     * `admin_group` 只有 5 行，缓存收益远大于失效延迟。写路径会立刻 `flush()`，
     * 多副本场景下其他进程最迟 TTL 后看到新权限。
     */
    private const CACHE_TTL = 60.0;

    /** 缓存键上限；组组合远到不了这个数量，超了整体清空（不做 LRU） */
    private const CACHE_MAX = 256;

    /** @var array<string, array{value: list<int>, at: float}> 组 id 串 → 权限 id 集合 */
    private static array $idCache = [];

    /** @var array<string, array{value: list<string>, at: float}> 权限 id 串 → path 集合 */
    private static array $pathCache = [];

    /** 清空权限缓存：`adminGroup` / `adminPermission` 被写之后调用（见 ResourceService） */
    public static function flush(): void
    {
        self::$idCache = [];
        self::$pathCache = [];
    }

    /** 登录态即可访问，不含具体业务模块（照抄 webman 的 $allowUrl） */
    public const ALLOW_URL = [
        '/api/admin/login',
        '/api/admin/logout',
        '/api/admin/getInfo',
        '/api/admin/getMenu',
        '/api/admin/getVersion',
        '/api/admin/changePwd',
        '/api/admin/getMenuTree',
        '/api/admin/getGroupTree',
        '/api/admin/getBannerCateTree',
        '/api/admin/getDownloadCateTree',
        '/api/admin/getNewsCateTree',
        '/api/admin/getProductCateTree',
        '/api/admin/getVideoCateTree',
        '/api/admin/uploadPic',
        '/api/admin/uploadFile',
        '/api/admin/monitor/overview',
    ];

    /**
     * 业务模块前缀 → 权限菜单 path。
     *
     * 原版这张表手写维护，和 24 个资源一一对应；我们照抄后补了 `file`
     * （原版没有这个资源，我们多出来一个上传记录表，归到「文件」菜单下）。
     */
    public const API_PERMISSION_MAP = [
        '/api/admin/admin' => '/system/admin/index',
        '/api/admin/adminGroup' => '/system/group/index',
        '/api/admin/adminPermission' => '/system/permission/index',
        '/api/admin/adminLog' => '/system/log/index',
        '/api/admin/requestLog' => '/system/apiLog/index',
        '/api/admin/config' => '/system/config/index',
        '/api/admin/monitor' => '/system/monitor/index',
        '/api/admin/file' => '/system/file/index',
        '/api/admin/banner' => '/website/banner/index',
        '/api/admin/bannerCate' => '/website/bannerCate/index',
        '/api/admin/download' => '/website/download/index',
        '/api/admin/downloadCate' => '/website/downloadCate/index',
        '/api/admin/feedback' => '/website/feedback/index',
        '/api/admin/friendLink' => '/website/friendLink/index',
        '/api/admin/jobOffers' => '/website/jobOffers/index',
        '/api/admin/lang' => '/website/lang/index',
        '/api/admin/platform' => '/website/platform/index',
        '/api/admin/news' => '/website/news/index',
        '/api/admin/newsCate' => '/website/newsCate/index',
        '/api/admin/product' => '/website/product/index',
        '/api/admin/productCate' => '/website/productCate/index',
        '/api/admin/seo' => '/website/seo/index',
        '/api/admin/video' => '/website/video/index',
        '/api/admin/videoCate' => '/website/videoCate/index',
        '/api/admin/message' => '/website/message/index',
    ];

    /**
     * 校验一次请求。通过返回 null，拒绝返回给前端看的文案。
     *
     * @param array<string, mixed> $admin 已通过 token 校验的管理员行
     */
    public static function check(array $admin, string $path): ?string
    {
        if (self::isSuper($admin)) {
            return null;
        }

        $path = self::normalize($path);
        if (in_array($path, self::ALLOW_URL, true)) {
            return null;
        }

        $ids = self::permissionIds($admin);
        if ($ids === []) {
            return '当前账号未分配权限组，请联系超级管理员';
        }

        $paths = self::paths($ids);
        if (in_array($path, $paths, true)) {
            return null;
        }

        $menu = self::matchApi($path);
        if ($menu !== null && in_array($menu, $paths, true)) {
            return null;
        }

        return '没有访问该模块的权限';
    }

    /** @param array<string, mixed> $admin */
    public static function isSuper(array $admin): bool
    {
        return (int) ($admin['is_admin'] ?? 0) === self::SUPER_ADMIN;
    }

    /**
     * 管理员 → 组 → 权限 id 集合。
     *
     * `admin.admin_group_ids` 与 `admin_group.permission_ids` 都是逗号分隔字符串
     * （参考实现的 model 里是 accessor，不是 JSON 列），别当数组直接遍历。
     *
     * @param array<string, mixed> $admin
     * @return list<int>
     */
    public static function permissionIds(array $admin): array
    {
        $groupIds = self::splitIds((string) ($admin['admin_group_ids'] ?? ''));
        if ($groupIds === []) {
            return [];
        }

        // 键用「组 id 串」而不是 admin id：同组的人共享同一份结果，命中率更高
        $key = implode(',', $groupIds);
        $now = microtime(true);
        $hit = self::$idCache[$key] ?? null;
        if ($hit !== null && ($now - $hit['at']) < self::CACHE_TTL) {
            return $hit['value'];
        }

        $groupRows = (new Builder())
            ->table('typephp_cms.admin_group')
            ->whereIn('id', $groupIds)
            ->get();

        $ids = [];
        foreach ($groupRows as $row) {
            foreach (self::splitIds((string) ($row['permission_ids'] ?? '')) as $id) {
                $ids[$id] = $id;
            }
        }

        $ids = array_values($ids);
        if (count(self::$idCache) >= self::CACHE_MAX) {
            self::$idCache = [];
        }
        self::$idCache[$key] = ['value' => $ids, 'at' => $now];

        return $ids;
    }

    /**
     * 权限 id → path 集合（只取非空 path，`is_menu=20` 的接口级权限也在内）。
     *
     * @param list<int> $ids
     * @return list<string>
     */
    public static function paths(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $key = implode(',', $ids);
        $now = microtime(true);
        $hit = self::$pathCache[$key] ?? null;
        if ($hit !== null && ($now - $hit['at']) < self::CACHE_TTL) {
            return $hit['value'];
        }

        $out = [];
        foreach ((new Builder())->table('typephp_cms.admin_permission')->whereIn('id', $ids)->get() as $row) {
            $path = (string) ($row['path'] ?? '');
            if ($path !== '') {
                $out[$path] = $path;
            }
        }

        $paths = array_values($out);
        if (count(self::$pathCache) >= self::CACHE_MAX) {
            self::$pathCache = [];
        }
        self::$pathCache[$key] = ['value' => $paths, 'at' => $now];

        return $paths;
    }

    /**
     * 请求 path → 模块菜单 path，最长前缀优先。
     *
     * 必须按「前缀 + /」判等，否则 `/api/admin/adminLog/getList` 会被
     * `/api/admin/admin`（管理员）吞掉，变成「看日志的人需要管理员权限」。
     */
    public static function matchApi(string $path): ?string
    {
        $path = self::normalize($path);
        $matched = null;
        $matchedLength = 0;
        foreach (self::API_PERMISSION_MAP as $prefix => $menuPath) {
            if (($path === $prefix || str_starts_with($path, $prefix . '/')) && strlen($prefix) > $matchedLength) {
                $matched = $menuPath;
                $matchedLength = strlen($prefix);
            }
        }

        return $matched;
    }

    /** 去首尾空白与尾部斜杠，`/api/admin/news/getList/` 与不带斜杠视为同一路径 */
    public static function normalize(string $path): string
    {
        $path = trim($path);
        while ($path !== '/' && str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }

        return $path;
    }

    /** @return list<int> */
    public static function splitIds(string $text): array
    {
        $ids = [];
        foreach (explode(',', $text) as $part) {
            $part = trim($part, " \t\n\r\0\x0B\"'[]");
            if ($part === '' || !ctype_digit($part)) {
                continue;
            }
            $id = (int) $part;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
