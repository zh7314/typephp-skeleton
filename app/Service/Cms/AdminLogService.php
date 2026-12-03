<?php

declare(strict_types=1);

namespace App\Service\Cms;

use Support\AdminInput;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 后台操作日志（对齐 webman 的 `app/middleware/AdminLog.php`）。
 *
 * webman 版是挂在后台路由组上的中间件：每个 `/api/admin/*` 请求都写一行
 * `admin_log`，前端「操作日志」页读的就是这张表。Z 阶段一直没实现，
 * 于是那个页面永远只有种子里的 48 条死数据 —— 用户改了新闻也看不见痕迹。
 *
 * 两处刻意的偏离（都是为了不被自己淹掉）：
 * - 不记 `adminLog/*` 与 `monitor/*`：日志页自己刷新一次就产生一条日志，
 *   原版会这样自激，翻两页就多十条噪声；
 * - `data` 里 `password` / `newPassword` / `oldPassword` 一律打码，
 *   原版是把整个请求体原样 json_encode 进库的。
 *
 * 写失败只 error_log，绝不影响业务响应：日志是旁路，不是前置条件。
 */
final class AdminLogService
{
    /** 不记日志的资源：自身与高频轮询 */
    private const SKIP = ['adminLog', 'monitor', 'adminLogClean'];

    /** `data` 里要打码的键 */
    private const MASK_KEYS = ['password', 'newPassword', 'confirmNewPassword', 'oldPassword', 'userPassword', 'token'];

    /** 动作 → 中文（权限表里查不到时兜底，日志页那列才不会整列空白） */
    private const ACTION_LABELS = [
        'getList' => '列表',
        'getAll' => '全量',
        'getOne' => '详情',
        'add' => '新增',
        'save' => '保存',
        'delete' => '删除',
        'login' => '登录',
        'logout' => '登出',
        'changePwd' => '修改密码',
        'uploadPic' => '上传图片',
        'uploadFile' => '上传文件',
        'overview' => '监控概览',
        'tableStatus' => '表容量',
        'slowList' => '慢请求',
        'cleanSlow' => '清理慢请求',
    ];

    /** 资源 → 中文 */
    private const RESOURCE_LABELS = [
        'admin' => '管理员',
        'adminGroup' => '管理组',
        'adminLog' => '操作日志',
        'adminPermission' => '权限',
        'banner' => '轮播图',
        'bannerCate' => '轮播分类',
        'config' => '配置',
        'download' => '下载',
        'downloadCate' => '下载分类',
        'feedback' => '反馈',
        'file' => '文件',
        'friendLink' => '友情链接',
        'jobOffers' => '招聘',
        'lang' => '语言',
        'message' => '留言',
        'monitor' => '监控',
        'news' => '新闻',
        'newsCate' => '新闻分类',
        'platform' => '平台',
        'product' => '产品',
        'productCate' => '产品分类',
        'requestLog' => '请求日志',
        'seo' => 'SEO',
        'video' => '视频',
        'videoCate' => '视频分类',
    ];

    /** path → 权限名，进程内缓存（权限表一天也改不了几次） */
    private static array $descCache = [];

    /**
     * @param array<string, mixed> $admin 已登录管理员（登录接口传登录成功的那条）
     */
    public static function write(Request $request, array $admin, string $resource, string $action): void
    {
        if (in_array($resource, self::SKIP, true)) {
            return;
        }

        // 注意：不要试图用 `Swoole\Coroutine::defer()` 把它推到响应之后——
        // AOT 下 defer 会让进程静默退出（rc=255），与 `Swoole\Timer::tick` 同一类问题。
        // 现在是一条 INSERT、一次往返；要彻底移出请求路径只能走 Redis 缓冲 + Timer 批量落库。
        self::persist($request, $admin, $resource, $action);
    }

    /**
     * 真正落库（原 `write()` 的方法体）。
     *
     * @param array<string, mixed> $admin
     */
    private static function persist(Request $request, array $admin, string $resource, string $action): void
    {
        try {
            $params = AdminInput::params($request);
            foreach (self::MASK_KEYS as $key) {
                if (isset($params[$key])) {
                    $params[$key] = '***';
                }
            }

            $path = (string) $request->path;
            $now = date('Y-m-d H:i:s');

            (new Builder())->table('typephp_cms.admin_log')->insert([
                'method' => substr((string) $request->method, 0, 10),
                'url' => substr($path, 0, 500),
                'route_name' => substr($resource . '/' . $action, 0, 50),
                'path' => substr($path . ($request->query === [] ? '' : '?' . http_build_query($request->query)), 0, 500),
                'request_ip' => substr((string) ($request->clientIp ?? ''), 0, 15),
                'data' => json_encode($params, JSON_UNESCAPED_UNICODE),
                'admin_id' => (int) ($admin['id'] ?? 0),
                'admin_name' => substr((string) ($admin['real_name'] ?? $admin['name'] ?? ''), 0, 20),
                'route_desc' => self::describe($path, $resource, $action),
                'create_at' => $now,
                'update_at' => $now,
            ]);

            // 水位清理：1/200 的概率看一眼，表不大就什么都不做（见 LogPruner 注释）
            LogPruner::maybePrune();
        } catch (\Throwable $e) {
            error_log('[admin-log] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * 权限表里 `path` 对得上就用它的中文名；对不上退化成「资源 - 动作」。
     *
     * 种子 `admin_permission` 只有 monitor 那几条是 API 路径，其余全是前端路由，
     * 所以绝大多数请求走不到第一分支 —— 原版这一列因此大面积空白。
     */
    private static function describe(string $path, string $resource, string $action): string
    {
        if (!array_key_exists($path, self::$descCache)) {
            $row = (new Builder())
                ->table('typephp_cms.admin_permission')
                ->where('path', $path)
                ->first();
            self::$descCache[$path] = (string) ($row['name'] ?? '');
        }

        if (self::$descCache[$path] !== '') {
            return substr(self::$descCache[$path], 0, 100);
        }

        $name = self::RESOURCE_LABELS[$resource] ?? $resource;
        $verb = self::ACTION_LABELS[$action] ?? $action;

        return substr($name . ' - ' . $verb, 0, 100);
    }
}
