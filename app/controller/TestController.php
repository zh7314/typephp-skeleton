<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Database\DB;

/**
 * 测试 API 控制器（联调冒烟用）：
 *   GET /api/test/random  随机数返回
 *   GET /api/test/admin   admin 表随机取一条
 *   GET /api/test/static  静态文件返回（public/test/demo.html）
 */
final class TestController
{
    public function random(Request $request): Response
    {
        $min = 0;
        $max = 999999;
        return Response::json([
            'random' => random_int($min, $max),
            'min' => $min,
            'max' => $max,
        ]);
    }

    public function admin(Request $request): Response
    {
        /** @var array<string, mixed> $row */
        $row = DB::run(static function (\PDO $pdo): array {
            $stmt = $pdo->query(
                'SELECT id, username, role, created_at FROM typephp_test.admin ORDER BY RAND() LIMIT 1'
            );
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row === false ? [] : $row;
        }, (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));

        if ($row === []) {
            return Response::error('admin 表为空或不存在（检查 mysql80 初始化 SQL 是否已执行）', 404);
        }
        return Response::json(['admin' => $row]);
    }

    public function staticFile(Request $request): Response
    {
        $path = (string) \TypePhpSkeleton\Config\Repository::get('server.public_path', 'public') . '/test/demo.html';
        return Response::file($path, 'text/html; charset=utf-8');
    }

    /**
     * GET /api/test/sleep?ms=800：慢请求，用于验证优雅停机（SIGTERM 后在途请求不被掐断）。
     * 协程环境下 sleep 是挂起当前协程，不阻塞事件循环。
     */
    public function sleep(Request $request): Response
    {
        $ms = (int) $request->queryParam('ms', '200');
        if ($ms < 0) {
            $ms = 0;
        }
        if ($ms > 30000) {
            $ms = 30000;
        }
        $start = microtime(true);
        // ⚠️ TypePHP 的 native int 算术是 C++ 语义：`$ms / 1000` 会走整除得 0，
        //    必须显式转 float，否则 sleep(0) 直接返回（踩过一次）。
        $seconds = (float) $ms / 1000.0;
        if (extension_loaded('swoole')) {
            \Swoole\Coroutine::sleep($seconds);
        } else {
            usleep((int) round($seconds * 1000000.0));
        }
        return Response::json([
            'requested_ms' => $ms,
            'slept_ms' => (int) round((microtime(true) - $start) * 1000),
        ]);
    }

    /**
     * GET/POST /api/test/echo：把框架 Request 的每个字段原样回显，用于验证
     * 「客户端 → Swoole → 适配器 → Request」无损（头、Cookie、query、post、rawBody、上传文件）。
     */
    public function echoRequest(Request $request): Response
    {
        $files = [];
        foreach ($request->files() as $field => $file) {
            $files[(string) $field] = [
                'client_filename' => $file->getClientFilename(),
                'client_media_type' => $file->getClientMediaType(),
                'size' => $file->getSize(),
                'error' => $file->getError(),
                'valid' => $file->isValid(),
                'sha1' => $file->isValid() ? (string) sha1_file($file->getTemporaryPath()) : '',
            ];
        }

        return Response::json([
            'method' => $request->method,
            'path' => $request->path,
            'query' => $request->query,
            'post' => $request->post,
            'headers' => $request->headers,
            'cookies' => $request->cookies,
            'client_ip' => $request->clientIp,
            'body_length' => strlen($request->rawBody),
            'body_sha1' => $request->rawBody === '' ? '' : (string) sha1($request->rawBody),
            'files' => $files,
        ])->withHeader('X-Echo-Server', 'typephp-skeleton')
            ->withHeader('Set-Cookie', 'echo_cookie=ok; Path=/; HttpOnly');
    }

    /**
     * POST /api/test/upload：multipart 表单字段 `file`，落盘到 runtime/uploads 并回报校验值。
     */
    public function upload(Request $request): Response
    {
        $file = $request->file('file');
        if ($file === null) {
            return Response::error('缺少表单字段 file（multipart/form-data）', 400);
        }
        if (!$file->isValid()) {
            return Response::error('上传失败，error code: ' . $file->getError(), 400);
        }

        $name = basename($file->getClientFilename());
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? 'upload.bin';
        $target = (string) \TypePhpSkeleton\Config\Repository::get('server.runtime_path', 'runtime') . '/uploads/' . $name;
        $sha1 = (string) sha1_file($file->getTemporaryPath());
        $file->moveTo($target);

        return Response::json([
            'saved_to' => $target,
            'client_filename' => $file->getClientFilename(),
            'media_type' => $file->getMediaType(),
            'size' => $file->getSize(),
            'sha1' => $sha1,
        ]);
    }

    /**
     * GET /api/test/param/{id:\d+}[/{name}]：A5 验收用——路由参数按形参名注入并按类型转换。
     *
     * `$id` 声明成 int，`/param/42` 进来必须是整数 42（不是字符串 "42"）；
     * `$name` 是可选段，不传时用默认值 `'anonymous'`。
     */
    public function param(Request $request, int $id, string $name = 'anonymous'): Response
    {
        return Response::json([
            'id' => $id,
            'id_type' => gettype($id),
            'name' => $name,
            'path' => $request->path,
        ]);
    }

    /**
     * GET /api/test/log?msg=xxx&level=info：A6 验收用——写一条日志并回报当前缓冲状态。
     *
     * 用来验证「缓冲 + 进程退出刷盘」：调用后文件里可能还没有内容（未到 8KB），
     * `docker stop` 之后必须能在 `runtime/logs/app-YYYY-MM-DD.log` 里看到这行。
     */
    public function log(Request $request): Response
    {
        $level = $request->queryParam('level', 'info');
        $message = $request->queryParam('msg', 'hello from /api/test/log');
        $logger = \TypePhpSkeleton\Log\LoggerFactory::make('app');
        $logger->log($level, $message, ['path' => $request->path]);

        return Response::json([
            'logged' => true,
            'level' => $level,
            'message' => $message,
            'log_dir' => (string) \TypePhpSkeleton\Config\Repository::get('log.path', 'runtime/logs'),
            'flush_bytes' => (int) \TypePhpSkeleton\Config\Repository::get('log.flush_bytes', 8192),
        ]);
    }

    /**
     * GET /api/test/config?key=app.debug：A7 验收用——经 Repository 读一个配置键。
     *
     * 未知键不报错，返回 `found=false` + 调用方默认值，符合「配置错误不 500」的约定。
     */
    public function config(Request $request): Response
    {
        $key = (string) $request->queryParam('key', 'app.debug');
        $found = \TypePhpSkeleton\Config\Repository::has($key);
        $value = \TypePhpSkeleton\Config\Repository::get($key);

        return Response::json([
            'key' => $key,
            'found' => $found,
            'value' => $value,
            'type' => gettype($value),
            'env_name' => \TypePhpSkeleton\Config\Repository::envName($key),
            'registered' => count(\TypePhpSkeleton\Config\Repository::all()),
        ]);
    }

    /**
     * GET /api/test/slow-sql?ms=150：B2 验收用——跑一条可控耗时的 SQL，验证慢查询日志。
     *
     * 阈值来自 `database.slow_query_ms`（默认 100ms，可被 `TYPEPHP_SKELETON_DATABASE_SLOW_QUERY_MS` 覆盖）。
     * 超过阈值会在 `runtime/logs/sql-YYYY-MM-DD.log` 留一条 warning。
     */
    public function slowSql(Request $request): Response
    {
        $ms = max(0, (int) $request->queryParam('ms', '150'));
        $start = microtime(true);
        $rows = \TypePhpSkeleton\Database\DB::select(
            'SELECT SLEEP(:seconds) AS slept',
            ['seconds' => (float) $ms / 1000.0]
        );

        return Response::json([
            'requested_ms' => $ms,
            'elapsed_ms' => round((microtime(true) - $start) * 1000.0, 2),
            'slow_threshold_ms' => (int) \TypePhpSkeleton\Config\Repository::get('database.slow_query_ms', 100),
            'rows' => $rows,
        ]);
    }

    /**
     * GET /api/test/model：ORM 端到端验收入口。
     *
     * 走 `Model::paginate()` 而不是直接发 SQL，这样一次请求同时压到
     * 「late static binding（new static / static::）→ Builder → 连接池 → MySQL」整条链。
     * AOT 下如果 `new static()` 失效，这里会直接 500，不会静默。
     */
    public function modelList(Request $request): Response
    {
        $page = max(1, (int) $request->queryParam('page', '1'));
        $pageSize = min(50, max(1, (int) $request->queryParam('pageSize', '3')));

        $paginator = \App\Model\Admin::paginate($page, $pageSize);

        return Response::json([
            'orm' => 'Model::paginate',
            'table' => \App\Model\Admin::qualifiedTable(),
            'page' => $paginator->toArray(),
        ]);
    }

    /**
     * GET /api/test/aot：AOT 兼容探针。
     *
     * 探针本身是一段普通 PHP（`Support\AotCompat`），同一份代码在 Zend（PHPUnit）
     * 和 .bin 里各跑一遍：Zend 侧断言「语义正确」，二进制侧断言「语义没变」。
     * 只要 `required_failed > 0`，`ok` 就是 false —— 这一条失败比 100 条普通单测失败更值钱。
     */
    public function aotCompat(Request $request): Response
    {
        $cases = \Support\AotCompat::run();
        $summary = \Support\AotCompat::summarize($cases);

        return Response::json([
            'probe' => 'aot-compat',
            'summary' => $summary,
            'checks' => $cases,
        ]);
    }

    /**
     * GET /api/test/cms?page=1&pageSize=5：B7 验收——跨库模型 + 真实 CMS 结构 + 关联。
     *
     * 三件事一次验完：
     * 1. `News::$database = 'typephp_cms'` 生效（表名补成 `typephp_cms.news`，不依赖 default_database）；
     * 2. 真实 CMS 字段能穿过 `fromRow`（`is_show` / `platform` / `lang` 这些不是演示表那种简单列）；
     * 3. `news → news_cate` 关联拿到分类名（`News::cate()`，belongsTo 单条查询）。
     */
    public function cmsNews(Request $request): Response
    {
        $page = max(1, (int) $request->queryParam('page', '1'));
        $pageSize = min(20, max(1, (int) $request->queryParam('pageSize', '5')));

        $paginator = \App\Model\Cms\News::paginate($page, $pageSize);

        $firstCate = null;
        $first = \App\Model\Cms\News::first();
        if ($first !== null) {
            $cate = $first->cate()->getResults();
            if ($cate !== null) {
                $firstCate = $cate->toRow();
            }
        }

        return Response::json([
            'table' => \App\Model\Cms\News::qualifiedTable(),
            'table_of_cate' => \App\Model\Cms\NewsCate::qualifiedTable(),
            'page' => $paginator->toArray(),
            'first_news' => $first === null ? null : $first->toRow(),
            'first_news_cate' => $firstCate,
            'permission_roots' => count(\App\Model\Cms\AdminPermission::menuTree()),
        ]);
    }

    /**
     * GET /api/test/redis：C1 验收——协程连接池 + RESP2 客户端打通真实 Redis。
     *
     * 走一遍就能同时验证四件事：
     * 1. 协程内走 `Swoole\Coroutine\Client`，能连上 compose 里的 redis（容器内 host 名 `redis:6379`）；
     * 2. 连接池能借出 / 归还（`stats()` 的 borrowed 归零，说明 try/finally 的 put 生效）；
     * 3. 五种常用类型（string / counter / hash / list / set）编解码都对；
     * 4. 键前缀生效（`config/Redis.php` 的 KEY_PREFIX，抓现场时不会和别的业务相互污染）。
     */
    public function redis(Request $request): Response
    {
        $started = microtime(true);
        $suffix = (string) random_int(100000, 999999);
        $key = 'probe:' . $suffix;

        \TypePhpSkeleton\Redis\Redis::set($key, 'v', 30);
        $value = \TypePhpSkeleton\Redis\Redis::get($key);
        $ttl = \TypePhpSkeleton\Redis\Redis::ttl($key);

        $counter = \TypePhpSkeleton\Redis\Redis::incr($key . ':n', 5);
        \TypePhpSkeleton\Redis\Redis::hSet($key . ':h', ['a' => '1', 'b' => '2']);
        $hash = \TypePhpSkeleton\Redis\Redis::hGetAll($key . ':h');
        \TypePhpSkeleton\Redis\Redis::rPush($key . ':l', ['a', 'b']);
        \TypePhpSkeleton\Redis\Redis::lPush($key . ':l', ['z']);
        $list = \TypePhpSkeleton\Redis\Redis::lRange($key . ':l');
        \TypePhpSkeleton\Redis\Redis::sAdd($key . ':s', ['x']);
        $isMember = \TypePhpSkeleton\Redis\Redis::sIsMember($key . ':s', 'x');

        $deleted = \TypePhpSkeleton\Redis\Redis::del([
            $key, $key . ':n', $key . ':h', $key . ':l', $key . ':s',
        ]);

        $stats = \TypePhpSkeleton\Redis\Redis::stats();

        return Response::json([
            'probe' => 'redis',
            'ping' => \TypePhpSkeleton\Redis\Redis::ping(),
            'key' => $key,
            'string' => ['value' => $value, 'ttl' => $ttl],
            'counter' => $counter,
            'hash' => $hash,
            'list' => $list,
            'set_contains_x' => $isMember,
            'deleted_keys' => $deleted,
            // 这里取的是「全部归还之后」的快照：borrowed 应回到 0，in_use 亦为 0
            'pool' => $stats,
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ]);
    }

    /**
     * GET /api/test/cache：C2 验收——三种存储同一套语义。
     *
     * 一次请求验完四件事：
     * 1. 类型往返：数组里混着 int / string（中文）/ float / bool / null，取回来类型与值都不能走样；
     * 2. 计数器：`increment` / `decrement` 在三种存储上结果一致（Redis 走 INCRBY，严格原子）；
     * 3. 文件存储真落盘：写入后 `has()` 为真、删除后为假（相对路径按运行根解析）；
     * 4. Redis 不可达时**降级为 skipped 而不是 500**——缓存是加速层，挂了不该拖垮接口。
     */
    public function cache(Request $request): Response
    {
        $started = microtime(true);
        $suffix = (string) random_int(100000, 999999);
        $key = 'probe:' . $suffix;
        $counterKey = $key . ':n';

        $array = \TypePhpSkeleton\Cache\Cache::store('array');
        $array->set($key, ['a' => 1, 'b' => '中文', 'c' => 1.5, 'd' => true, 'e' => null], 60);
        $arrayValue = $array->get($key);
        $arrayIncr = $array->increment($counterKey, 5);
        $arrayDecr = $array->decrement($counterKey, 2);
        $array->delete($key);
        $array->delete($counterKey);

        $file = \TypePhpSkeleton\Cache\Cache::store('file');
        $file->set($key, 'file-value', 30);
        $fileValue = $file->get($key);
        $fileHas = $file->has($key);
        $fileDeleted = $file->delete($key);
        $fileHasAfter = $file->has($key);

        $redis = [
            'skipped' => true,
            'reason' => '',
            'value' => null,
            'counter' => null,
        ];
        try {
            $redisStore = \TypePhpSkeleton\Cache\Cache::store('redis');
            $redisStore->set($key, ['k' => 'v', 'n' => 2], 30);
            $redis['skipped'] = false;
            $redis['value'] = $redisStore->get($key);
            $redis['counter'] = $redisStore->increment($counterKey, 3);
            $redisStore->delete($key);
            $redisStore->delete($counterKey);
        } catch (\TypePhpSkeleton\Redis\Exception\RedisException $e) {
            $redis['reason'] = $e->getMessage();
        }

        return Response::json([
            'probe' => 'cache',
            'array' => [
                'value' => $arrayValue,
                'increment_5' => $arrayIncr,
                'decrement_2' => $arrayDecr,
            ],
            'file' => [
                'value' => $fileValue,
                'has_before_delete' => $fileHas,
                'deleted' => $fileDeleted,
                'has_after_delete' => $fileHasAfter,
            ],
            'redis' => $redis,
            'stores' => \TypePhpSkeleton\Cache\Cache::stores(),
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ]);
    }

    /**
     * GET /api/test/session：C3 验收——cookie 解析 / 下发、会话读写、跨请求复用。
     *
     * 验法（curl 带 cookie jar 连打两次）：
     * 1. 第一次没有 cookie → 新会话，响应带 `Set-Cookie`；
     * 2. 第二次带上 cookie → 同一个 ID，`visits` 递增，且不再下发 `Set-Cookie`；
     * 3. `store` 字段显示当前 handler（默认 file，容器内可切 redis）。
     */
    public function session(Request $request): Response
    {
        $started = microtime(true);

        $session = \TypePhpSkeleton\Session\SessionManager::start($request);
        $fresh = $session->isFresh();
        $visits = (int) $session->get('visits', 0) + 1;
        $session->set('visits', $visits);
        $session->set('last_seen', date('Y-m-d H:i:s'));

        $response = Response::json([
            'probe' => 'session',
            'id' => $session->id(),
            'fresh' => $fresh,
            'visits' => $visits,
            'data' => $session->all(),
            'store' => (string) \TypePhpSkeleton\Config\Repository::get('session.store', 'file'),
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ]);

        return \TypePhpSkeleton\Session\SessionManager::commit($session, $response);
    }

    /**
     * GET /api/test/ratelimit：C6 验收——默认 3 次 / 10 秒，`?key=` 可切换桶。
     *
     * 连打 4 次：前 3 次 allowed=true、remaining 递减，第 4 次 allowed=false + retry_after>0。
     */
    public function ratelimit(Request $request): Response
    {
        $started = microtime(true);
        $key = (string) ($request->query['key'] ?? 'demo');
        $result = \Support\RateLimits::attempt($key);

        return Response::json([
            'probe' => 'ratelimit',
            'driver' => (string) \TypePhpSkeleton\Config\Repository::get('rate_limiter.driver', 'inprocess'),
            'key' => $key,
            'result' => $result->toArray(),
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ], $result->allowed ? 200 : 429);
    }

    /**
     * GET /api/test/captcha：C7 验收——生成验证码。
     *
     * 默认 SVG 字符验证码（`?type=arithmetic` 切算术题）；`?debug=1` 会把答案一并回填，
     * 只为了让 curl 冒烟能自动校验，业务侧永远不要带这个参数。
     */
    public function captcha(Request $request): Response
    {
        $started = microtime(true);
        $type = (string) ($request->query['type'] ?? 'svg');
        $debug = (string) ($request->query['debug'] ?? '') === '1';

        $challenge = \Support\Captchas::make()->generate($type, $debug);
        $payload = ['probe' => 'captcha'] + $challenge->toArray();
        $payload['svg_bytes'] = strlen($challenge->svg);
        $payload['elapsed_ms'] = round((microtime(true) - $started) * 1000, 3);

        return Response::json($payload);
    }

    /**
     * GET /api/test/sse/push?channel=room&msg=hello：D5 验收——往 SSE 频道推一条。
     *
     * `sent` = 当前副本直接命中的连接数；`relayed` = 是否已发到 Redis 中继（D5.1，其它副本会各自转发）。
     * 多副本下想看「所有人都收到」，看订阅端输出，别看 sent。
     */
    public function ssePush(Request $request): Response
    {
        $channel = (string) ($request->query['channel'] ?? 'default');
        $message = (string) ($request->query['msg'] ?? '');
        if ($message === '') {
            return Response::json(['code' => 400, 'msg' => 'msg 不能为空'], 400);
        }

        $registry = \TypePhpSkeleton\Server\Connection\RegistryHolder::get();
        if ($registry === null) {
            return Response::json(['code' => 503, 'msg' => '连接注册表未初始化'], 503);
        }

        // 本副本直投 + Redis 中继（启用时）：多副本下每个副本都会再投给它的本地订阅者
        $result = \TypePhpSkeleton\Server\Connection\RegistryHolder::broadcast(\Config\Sse::CHANNEL_PREFIX . $channel, $message);

        return Response::json([
            'probe' => 'sse',
            'pid' => getmypid(),
            'channel' => $channel,
            'sent' => $result['local'],
            'relayed' => $result['relayed'],
        ]);
    }

    /**
     * GET /api/test/ws/push?uid=u1&msg=hello：E 验收——往 WS 连接推一条。
     *
     * 带 `uid` 定向投给该用户的所有连接，不带则广播给全部 WS 连接。
     * `sent` = 当前副本直接命中的连接数；`relayed` = 是否已发到 Redis 中继（其它副本各自转发给本地连接）。
     * 多副本下想看「远端副本的客户端也收到」，看客户端输出，别看 sent。
     */
    public function wsPush(Request $request): Response
    {
        $message = (string) ($request->query['msg'] ?? '');
        if ($message === '') {
            return Response::json(['code' => 400, 'msg' => 'msg 不能为空'], 400);
        }

        $registry = \TypePhpSkeleton\Server\Connection\RegistryHolder::get();
        if ($registry === null) {
            return Response::json(['code' => 503, 'msg' => '连接注册表未初始化'], 503);
        }

        $uid = (string) ($request->query['uid'] ?? '');
        if ($uid !== '') {
            $result = \TypePhpSkeleton\Server\Connection\RegistryHolder::sendToUid($uid, $message);
            $target = ['type' => 'uid', 'value' => $uid];
        } else {
            $result = \TypePhpSkeleton\Server\Connection\RegistryHolder::broadcastAll($message);
            $target = ['type' => 'all', 'value' => ''];
        }

        return Response::json([
            'probe' => 'ws',
            'pid' => getmypid(),
            'target' => $target,
            'sent' => $result['local'],
            'relayed' => $result['relayed'],
            'connections' => $registry->count(),
        ]);
    }

    /**
     * GET /api/test/timer：D4 验收——进程内定时任务是否在跑、异常是否隔离。
     *
     * 计数器是进程内的（多副本时每个副本各一份），所以响应带 pid；
     * `ticks` 应随 uptime 增长，`once_ran` 最多 1，`boom_runs` 增长但 ticks 不受影响。
     */
    public function timer(Request $request): Response
    {
        return Response::json(['probe' => 'timer'] + \App\Timer\DemoTimers::snapshot());
    }

    /**
     * GET /api/test/captcha/verify：C7 验收——一次性校验。
     *
     * 正确返回 200；错误/过期/重放统一 422，`reason` 区分具体原因。
     */
    public function captchaVerify(Request $request): Response
    {
        $started = microtime(true);
        $key = (string) ($request->query['key'] ?? '');
        $code = (string) ($request->query['code'] ?? '');

        if ($key === '' || $code === '') {
            return Response::json([
                'probe' => 'captcha.verify',
                'error' => 'key and code are required',
                'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
            ], 422);
        }

        $verdict = \Support\Captchas::make()->verify($key, $code);

        return Response::json([
            'probe' => 'captcha.verify',
            'verdict' => $verdict->toArray(),
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ], $verdict->valid ? 200 : 422);
    }

    /**
     * GET /api/test/event：C5 验收——类型化事件 + 3 个监听器，`?blocked=1` 演示停止传播。
     */
    public function event(Request $request): Response
    {
        $started = microtime(true);
        $blocked = (string) ($request->query['blocked'] ?? '') === '1';
        $email = $blocked ? 'user@blocked.test' : 'user@example.com';

        $event = new \App\Event\UserRegistered(42, $email);
        \Support\Events::dispatch($event);

        return Response::json([
            'probe' => 'event',
            'id' => $event->userId,
            'email' => $event->email,
            'handled_by' => $event->handledBy,
            'stopped' => $event->isPropagationStopped(),
            'listeners' => \Support\Events::dispatcher()->listenersFor(\App\Event\UserRegistered::class),
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ]);
    }

    /**
     * GET /api/test/validation：C4 验收——同一套规则跑「全合法」与「全非法」两组数据。
     *
     * 可用 query 覆盖 `name`（`?name=` 传空串可看 required 生效）。
     */
    public function validation(Request $request): Response
    {
        $started = microtime(true);

        $rules = [
            'name' => 'required|string|between:2,10',
            'email' => 'required|email',
            'age' => 'nullable|integer|between:1,120',
            'role' => 'required|in:admin,editor',
            'password' => 'required|string|min:6|confirmed',
            'profile.homepage' => 'nullable|url',
            'tags' => 'nullable|array|max:3',
        ];
        $attributes = ['name' => '姓名', 'email' => '邮箱', 'password' => '密码'];
        $messages = ['password.confirmed' => '两次输入的密码不一致'];

        $validPayload = [
            'name' => $request->query['name'] ?? '张三',
            'email' => 'zhangsan@example.com',
            'age' => '28',
            'role' => 'editor',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'profile' => ['homepage' => 'https://example.com'],
            'tags' => ['php', 'swoole'],
            'unlisted' => '会被丢弃',
        ];
        $invalidPayload = [
            'name' => '',
            'email' => 'not-an-email',
            'age' => '200',
            'role' => 'root',
            'password' => '123',
            'password_confirmation' => '456',
        ];

        $valid = ['ok' => true];
        try {
            $valid['data'] = \TypePhpSkeleton\Validation\Validator::make($validPayload, $rules, $messages, $attributes)->validate();
        } catch (\TypePhpSkeleton\Validation\Exception\ValidationException $e) {
            $valid = ['ok' => false, 'errors' => $e->errors()];
        }

        $invalid = ['ok' => true];
        try {
            \TypePhpSkeleton\Validation\Validator::make($invalidPayload, $rules, $messages, $attributes)->validate();
        } catch (\TypePhpSkeleton\Validation\Exception\ValidationException $e) {
            $invalid = ['ok' => false, 'errors' => $e->errors(), 'first' => $e->first()];
        }

        return Response::json([
            'probe' => 'validation',
            'rules' => \TypePhpSkeleton\Validation\RuleRegistry::names(),
            'valid' => $valid,
            'invalid' => $invalid,
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ]);
    }
}
