<?php

declare(strict_types=1);

namespace Config;

use App\Controller\Admin\AdminAuthController;
use App\Controller\Admin\AdminDispatchController;
use App\Controller\Admin\AdminMenuController;
use App\Controller\Admin\UploadController;
use App\Controller\Cms\NewsController;
use App\Controller\IndexController;
use App\Controller\Open\OpenController;
use App\Controller\Server\StatusController;
use App\Controller\TestController;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 路由表（webman `config/route.php` 的 TypePHP 对应物）。
 *
 * A9 起改为**声明式注册**：`routes(RouteCollector $routes)`，不再返回
 * `"METHOD /path" => handler` 的数组。好处：
 * - 动态路由、可选段、路由级中间件都能在声明处一次写清；
 * - 多方法路由（`GET+POST /api/test/echo`）写成一次 `add(['GET','POST'], ...)`；
 * - 与 webman 的 `Route::get('/x', ...)` 写法对齐，迁移成本低。
 */
final class Route
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/', [IndexController::class, 'index']);
        $routes->get('/doctor', [IndexController::class, 'doctor']);

        $routes->get('/api/server/status', [StatusController::class, 'status']);
        $routes->get('/api/server/databases', [StatusController::class, 'databases']);
        // A9 示例接口：路径参数 {id} → 控制器形参 int $id（数据来自 Repository 的 database.servers）
        $routes->get('/api/server/database/{id:\d+}', [StatusController::class, 'database']);
        // B6 schema 包验收接口：表列表与单表详情（列 + 索引，版本能力感知）
        $routes->get('/api/server/tables', [StatusController::class, 'tables']);
        $routes->get('/api/server/table/{db:\w+}/{table:\w+}', [StatusController::class, 'table']);

        $routes->get('/api/test/random', [TestController::class, 'random']);
        $routes->get('/api/test/admin', [TestController::class, 'admin']);
        $routes->get('/api/test/static', [TestController::class, 'staticFile']);
        $routes->add(['GET', 'POST'], '/api/test/echo', [TestController::class, 'echoRequest']);
        $routes->post('/api/test/upload', [TestController::class, 'upload']);
        $routes->get('/api/test/sleep', [TestController::class, 'sleep']);
        // A5 验收用：动态路由 + 路径参数注入（`{id:\d+}` 限定数字，`name` 为可选段）
        $routes->get('/api/test/param/{id:\d+}[/{name}]', [TestController::class, 'param']);
        $routes->get('/api/test/log', [TestController::class, 'log']);
        $routes->get('/api/test/config', [TestController::class, 'config']);
        $routes->get('/api/test/slow-sql', [TestController::class, 'slowSql']);
        // B4 验收用：模型 → 查询构造器 → 连接池 的端到端链路（含 late static binding）
        $routes->get('/api/test/model', [TestController::class, 'modelList']);
        // AOT 兼容探针：同一段代码在 .bin 里跑，专门抓「Zend 通过 / AOT 走样」的语言级差异
        $routes->get('/api/test/aot', [TestController::class, 'aotCompat']);
        // B7 验收用：跨库 CMS 模型（typephp_cms.news）+ news→news_cate 关联
        $routes->get('/api/test/cms', [TestController::class, 'cmsNews']);
        // C1 验收用：Redis 协程连接池 + RESP2 客户端（string/counter/hash/list/set 全类型往返）
        $routes->get('/api/test/redis', [TestController::class, 'redis']);
        // C2 验收用：array / file / redis 三存储同一套语义（类型往返、计数器、TTL、Redis 不可达降级）
        $routes->get('/api/test/cache', [TestController::class, 'cache']);
        // C3 验收用：会话 cookie 解析/下发 + 跨请求复用（默认 file，容器内可切 redis）
        $routes->get('/api/test/session', [TestController::class, 'session']);
        // C4 验收用：18 条内置规则跑「全合法 / 全非法」两组数据
        $routes->get('/api/test/validation', [TestController::class, 'validation']);
        // C5 验收用：类型化事件 + 3 监听器，?blocked=1 演示停止传播
        $routes->get('/api/test/event', [TestController::class, 'event']);
        // C6 验收用：默认 3 次 / 10 秒，超限返回 429
        $routes->get('/api/test/ratelimit', [TestController::class, 'ratelimit']);
        // C7 验收用：生成 SVG/算术验证码（?type=arithmetic，?debug=1 回填答案），校验一次性
        $routes->get('/api/test/captcha', [TestController::class, 'captcha']);
        $routes->get('/api/test/captcha/verify', [TestController::class, 'captchaVerify']);
        // D4 验收：进程内定时任务（tick / after / 异常隔离）
        $routes->get('/api/test/timer', [TestController::class, 'timer']);
        // D5 验收：往 SSE 频道推一条（SSE 流本身走 /events，不进路由表）
        $routes->get('/api/test/sse/push', [TestController::class, 'ssePush']);
        // E 验收：往 WS 连接推一条（?uid=u1 定向，缺省广播；跨副本走 Redis 中继）
        $routes->get('/api/test/ws/push', [TestController::class, 'wsPush']);

        // Z5 上传（单段路径）
        $routes->post('/api/admin/uploadPic', [UploadController::class, 'pic']);
        $routes->post('/api/admin/uploadFile', [UploadController::class, 'file']);
        // Z7 版本信息
        $routes->post('/api/admin/getVersion', [AdminAuthController::class, 'getVersion']);

        // Z7 前台开放接口（不校验 admin token，各自限流）
        $routes->get('/open/test', [OpenController::class, 'test']);
        $routes->post('/open/uploadPic', [OpenController::class, 'uploadPic']);
        $routes->post('/open/uploadFile', [OpenController::class, 'uploadFile']);
        $routes->post('/open/messageUploadPic', [OpenController::class, 'messageUploadPic']);
        $routes->post('/message/feedback', [OpenController::class, 'feedback']);

        // Z4 菜单与下拉树（单段路径，进不了通配形态）
        $routes->post('/api/admin/getMenu', [AdminMenuController::class, 'getMenu']);
        $routes->post('/api/admin/getGroupTree', [AdminMenuController::class, 'groupTree']);
        $routes->post('/api/admin/getMenuTree', [AdminMenuController::class, 'menuTree']);
        $routes->post('/api/admin/getNewsCateTree', [AdminMenuController::class, 'newsCateTree']);
        $routes->post('/api/admin/getVideoCateTree', [AdminMenuController::class, 'videoCateTree']);
        $routes->post('/api/admin/getProductCateTree', [AdminMenuController::class, 'productCateTree']);
        $routes->post('/api/admin/getDownloadCateTree', [AdminMenuController::class, 'downloadCateTree']);
        $routes->post('/api/admin/getBannerCateTree', [AdminMenuController::class, 'bannerCateTree']);

        // Z1 后台兼容层：前端全部 POST /api/admin/{resource}/{action}；
        // 未实现的 action 由控制器回 code=404 但 HTTP 仍 200（docs §12.1）
        $routes->post('/api/admin/{resource:\w+}/{action:\w+}', [AdminDispatchController::class, 'dispatch']);

        // Z2 登录相关（只有一段路径，不在通配形态里）
        $routes->get('/api/admin/getCaptcha', [AdminAuthController::class, 'captcha']);
        $routes->post('/api/admin/login', [AdminAuthController::class, 'login']);
        $routes->post('/api/admin/logout', [AdminAuthController::class, 'logout']);
        $routes->post('/api/admin/getInfo', [AdminAuthController::class, 'getInfo']);
        $routes->post('/api/admin/changePwd', [AdminAuthController::class, 'changePwd']);

        // B8 后台只读接口：筛选 / 排序 / 详情 / 分类树（全部走 Builder，排序字段走白名单）
        $routes->get('/api/cms/news', [NewsController::class, 'index']);
        $routes->get('/api/cms/news/{id:\d+}', [NewsController::class, 'show']);
        $routes->get('/api/cms/cate/tree', [NewsController::class, 'cates']);

        // B9 写操作：新增 / 编辑 / 删除（校验在 NewsWrite，未知字段与超长一律 400）
        $routes->post('/api/cms/news', [NewsController::class, 'store']);
        $routes->put('/api/cms/news/{id:\d+}', [NewsController::class, 'update']);
        $routes->delete('/api/cms/news/{id:\d+}', [NewsController::class, 'destroy']);
    }
}
