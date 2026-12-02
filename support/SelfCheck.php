<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Kernel\App;
use TypePhpSkeleton\Kernel\Router;
use TypePhpSkeleton\Route\UrlGenerator;

/**
 * 骨架自检（A9 起）：把原来 `tests/run.php` 里的临时断言收拢成可复用的一等公民。
 *
 * 为什么还要留着它（而不是全塞进 PHPUnit）：
 * - PHPUnit 依赖 Composer autoload；这个自检是**只用 `support/Autoload.php`** 就能跑的，
 *   在没装 vendor 的干净机器 / 排障现场仍可用；`php tests/run.php` 一行出结果。
 * - 断言逻辑与 `tests/SelfCheckTest.php` 共用同一份，避免两套检查各自漂移。
 */
final class SelfCheck
{
    /**
     * @return array<int, array{name: string, ok: bool, detail: string}>
     */
    public static function run(): array
    {
        $cases = [];
        $check = static function (string $name, bool $ok, string $detail = '') use (&$cases): void {
            $cases[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        // 1. 路由命中（走完整 App 管道，而不是只测 Router）
        $app = App::create();
        $response = $app->handle(new Request('GET', '/'));
        $check('GET / returns json', $response->status === 200 && str_contains($response->body, 'TypePhpSkeleton'), 'status=' . $response->status);

        // 2. 404
        $response = $app->handle(new Request('GET', '/nope'));
        $check('404 on unknown path', $response->status === 404, 'status=' . $response->status);

        // 3. /doctor 仍可用
        $response = $app->handle(new Request('GET', '/doctor'));
        $check('GET /doctor returns env info', $response->status === 200 && str_contains($response->body, 'sapi'), 'status=' . $response->status);

        // 4. 配置可读（经 Repository，覆盖测试会单独保证与常量一致）
        $servers = \TypePhpSkeleton\Config\Repository::get('database.servers', []);
        $check('config database.servers has >=3 profiles', is_array($servers) && count($servers) >= 3, 'count=' . count((array) $servers));
        $check(
            'collation is utf8mb4_general_ci',
            ($servers[1]['collation'] ?? '') === 'utf8mb4_general_ci',
            'collation=' . (string) ($servers[1]['collation'] ?? '')
        );

        // 5. 405 带 Allow
        $response = $app->handle(new Request('POST', '/doctor'));
        $check(
            'POST /doctor -> 405 + Allow: GET, HEAD',
            $response->status === 405 && ($response->headers['Allow'] ?? '') === 'GET, HEAD',
            'status=' . $response->status . ' allow=' . (string) ($response->headers['Allow'] ?? '')
        );

        // 6. HEAD 回落 GET
        $response = $app->handle(new Request('HEAD', '/doctor'));
        $check('HEAD /doctor falls back to GET', $response->status === 200, 'status=' . $response->status);

        // 7. URL 反查（含可选段）
        $collector = Router::make()->collector();
        $collector->get('/demo/{id:\d+}[/{tab}]', [\App\Controller\TestController::class, 'echoRequest'], 'demo.show');
        $generator = UrlGenerator::fromCollector($collector);
        $check('UrlGenerator route()', $generator->route('demo.show', ['id' => 9]) === '/demo/9', (string) $generator->route('demo.show', ['id' => 9]));
        $check(
            'UrlGenerator optional segment',
            $generator->route('demo.show', ['id' => 9, 'tab' => 'sql']) === '/demo/9/sql',
            (string) $generator->route('demo.show', ['id' => 9, 'tab' => 'sql'])
        );

        // 8. A9 新增：路径参数注入（{id} -> int $id），且会被路由前/全局中间件正常穿过
        $response = $app->handle(new Request('GET', '/api/server/database/2'));
        $check(
            'GET /api/server/database/2 injects int id',
            $response->status === 200 && str_contains($response->body, '"id_type":"integer"'),
            'status=' . $response->status
        );
        $response = $app->handle(new Request('GET', '/api/server/database/99'));
        $check('unknown server id -> 404', $response->status === 404, 'status=' . $response->status);

        // 9. CORS 预检（路由前中间件必须早于 405）
        $preflight = $app->handle(new Request('OPTIONS', '/api/test/echo', headers: [
            'origin' => 'https://selfcheck.example',
            'access-control-request-method' => 'POST',
        ]));
        $check(
            'OPTIONS preflight -> 204 + Allow-Origin',
            $preflight->status === 204 && ($preflight->headers['Access-Control-Allow-Origin'] ?? '') !== '',
            'status=' . $preflight->status
        );

        // 10. AOT 兼容探针：必要项必须全绿。
        // 这里跑在 Zend 上，只能防「探针写错」；真正的门禁是编进 .bin 后打 GET /api/test/aot。
        $summary = \Support\AotCompat::summarize(\Support\AotCompat::run());
        $check(
            'AOT compat probe (required checks)',
            $summary['ok'],
            'required=' . $summary['required'] . ' required_failed=' . $summary['required_failed'] . ' total=' . $summary['total']
        );

        // 11. RESP2 编解码（纯函数，不连 Redis）
        // 只验三件最容易写错的事：① 编码长度按字节而非字符；② 解码能吃下「简单串 / 整数 / 批量串 / 数组」；
        // ③ 半条回复必须抛 IncompleteReply 而不是解析出脏值（增量读的基础契约）。
        $encoded = \TypePhpSkeleton\Redis\Resp::encode(['SET', 'k', 'v']);
        $multibyte = \TypePhpSkeleton\Redis\Resp::encode(['键']);
        $simple = (new \TypePhpSkeleton\Redis\RespReader("+OK\r\n"))->read();
        $array = (new \TypePhpSkeleton\Redis\RespReader("*2\r\n$3\r\nfoo\r\n:7\r\n"))->read();
        $incomplete = false;
        try {
            (new \TypePhpSkeleton\Redis\RespReader('$5' . "\r\n" . 'abc' . "\r\n"))->read();
        } catch (\TypePhpSkeleton\Redis\Exception\IncompleteReply) {
            $incomplete = true;
        }
        $check(
            'RESP2 codec (byte length + 4 reply types + partial reply)',
            $encoded === "*3\r\n$3\r\nSET\r\n$1\r\nk\r\n$1\r\nv\r\n"
                && $multibyte === "*1\r\n$3\r\n键\r\n"
                && $simple === 'OK'
                && $array === ['foo', 7]
                && $incomplete,
            'encoded=' . strlen($encoded) . 'B multibyte=' . strlen($multibyte) . 'B array=' . count($array)
        );

        // 12. 缓存三存储共有的语义（array + file；redis 由 /api/test/cache 与 PHPUnit 覆盖）
        // 只验最容易在存储之间走样的三点：数组往返、计数器基准、文件存储真落盘。
        $arrayCache = new \TypePhpSkeleton\Cache\ArrayStore('self:');
        $arrayCache->set('k', ['a' => 1, 'b' => '中文'], 60);
        $arrayIncr = $arrayCache->increment('n', 3);
        $selfDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-selfcheck-' . bin2hex(random_bytes(4));
        $fileCache = new \TypePhpSkeleton\Cache\FileStore($selfDir, 'self:');
        $fileCache->set('k', 'v', 60);
        $fileRead = $fileCache->get('k');
        $fileCache->clear();
        @rmdir($selfDir);
        $check(
            'cache stores (array roundtrip + counter + file persistence)',
            $arrayCache->get('k') === ['a' => 1, 'b' => '中文'] && $arrayIncr === 3 && $fileRead === 'v',
            'array=' . $arrayIncr . ' file=' . var_export($fileRead, true)
        );

        // 13. 会话基础语义（file handler，纯本地）：换 ID 后旧 ID 失效、数据保留
        $sessDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-selfcheck-sess-' . bin2hex(random_bytes(4));
        $sessHandler = new \TypePhpSkeleton\Session\FileSessionHandler($sessDir);
        $sess = new \TypePhpSkeleton\Session\Session($sessHandler, \TypePhpSkeleton\Session\Session::newId(), 60, true);
        $sess->set('uid', 42);
        $sess->save();
        $oldId = $sess->id();
        $newId = $sess->regenerate();
        $sess->save();
        $reloadedSession = new \TypePhpSkeleton\Session\Session($sessHandler, $newId, 60);
        $check(
            'session (file handler + regenerate invalidates old id)',
            $oldId !== $newId
                && $reloadedSession->get('uid') === 42
                && $sessHandler->read($oldId) === '',
            'old=' . substr($oldId, 0, 6) . ' new=' . substr($newId, 0, 6) . ' uid=' . var_export($reloadedSession->get('uid'), true)
        );
        $sessHandler->gc(0);
        foreach (glob($sessDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($sessDir);

        // 14. 校验器（C4）：合法子集裁剪 + 非法报错文案
        $rules = [
            'name' => 'required|string|between:2,10',
            'email' => 'required|email',
            'age' => 'nullable|integer|between:1,120',
            'role' => 'required|in:admin,editor',
        ];
        $validated = \TypePhpSkeleton\Validation\Validator::make(
            ['name' => '张三', 'email' => 'a@b.com', 'age' => null, 'role' => 'editor', 'extra' => 1],
            $rules
        )->validate();
        $invalidErrors = \TypePhpSkeleton\Validation\Validator::make(
            ['name' => '', 'email' => 'bad', 'age' => '200', 'role' => 'root'],
            $rules
        )->errors();
        $check(
            'validation (18 rules, nullable, subset output)',
            $validated === ['name' => '张三', 'email' => 'a@b.com', 'age' => null, 'role' => 'editor']
                && count($invalidErrors) === 4
                && str_contains($invalidErrors['email'][0] ?? '', '邮箱'),
            'validated=' . count($validated) . ' errors=' . count($invalidErrors)
        );

        // 15. 事件（C5）：3 个监听器按序执行；@blocked.test 触发停止传播
        \Support\Events::reset();
        $plain = new \App\Event\UserRegistered(42, 'user@example.com');
        \Support\Events::dispatch($plain);
        $blockedEvent = new \App\Event\UserRegistered(43, 'user@blocked.test');
        \Support\Events::dispatch($blockedEvent);
        $check(
            'event (3 listeners in order + stopPropagation)',
            $plain->handledBy === ['AssignDefaultRole', 'SendWelcomeMail', 'WriteAuditLog']
                && $blockedEvent->handledBy === ['AssignDefaultRole', 'SendWelcomeMail']
                && $blockedEvent->isPropagationStopped(),
            'plain=' . implode(',', $plain->handledBy) . ' blocked=' . implode(',', $blockedEvent->handledBy)
        );
        \Support\Events::reset();

        // 16. 限流（C6）：进程内存储 3 次额度，第 4 次拒绝且 retry_after > 0
        $limiter = new \TypePhpSkeleton\RateLimiter\RateLimiter(
            new \TypePhpSkeleton\RateLimiter\InProcessStore(),
            3,
            10,
            'selfcheck:'
        );
        $allowed = 0;
        for ($i = 0; $i < 3; $i++) {
            if ($limiter->attempt('k')->allowed) {
                $allowed++;
            }
        }
        $denied = $limiter->attempt('k');
        $check(
            'rate limiter (3 allowed, 4th denied with retry_after)',
            $allowed === 3 && $denied->allowed === false && $denied->retryAfter > 0 && $denied->count === 4,
            'allowed=' . $allowed . ' 4th=' . var_export($denied->allowed, true) . ' retry=' . $denied->retryAfter
        );

        // 17. 验证码（C7）：SVG 出图 + 算术题，答对即消费，重放被拒
        \Support\Captchas::reset();
        $captcha = \Support\Captchas::make();
        $svgChallenge = $captcha->generate('svg', true);
        $svgFirst = $captcha->verify($svgChallenge->key, (string) $svgChallenge->answer);
        $svgReplay = $captcha->verify($svgChallenge->key, (string) $svgChallenge->answer);
        $mathChallenge = $captcha->generate('arithmetic', true);
        $mathVerdict = $captcha->verify($mathChallenge->key, (string) $mathChallenge->answer);
        $check(
            'captcha (svg + arithmetic, one-shot verify, replay rejected)',
            str_starts_with($svgChallenge->svg, '<svg')
                && !str_contains($svgChallenge->svg, '<text')
                && $svgFirst->valid
                && !$svgReplay->valid
                && $svgReplay->reason === 'not_found_or_used'
                && $mathVerdict->valid,
            'svg=' . strlen($svgChallenge->svg) . 'B replay=' . $svgReplay->reason
        );
        \Support\Captchas::reset();

        return $cases;
    }

    /**
     * @param array<int, array{name: string, ok: bool, detail: string}> $cases
     */
    public static function failed(array $cases): int
    {
        $failed = 0;
        foreach ($cases as $case) {
            if (!$case['ok']) {
                $failed++;
            }
        }

        return $failed;
    }
}
