<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Service\Cms\LogPruner;
use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 前台开放接口的请求日志（对齐 webman 的 `app/middleware/ApiLog.php`）。
 *
 * webman 只把它挂在 `/api/open/*`、`/api/message/feedback` 这几条前台路由上，
 * 后台 `/api/admin/*` 走的是另一套 `AdminLog`（见 `AdminLogService`）。
 *
 * 只挂前台是有意的：后台请求量比前台大一个量级，两套日志各写一份等于翻倍。
 * 写失败只记 error_log，绝不影响业务响应。
 *
 * 为什么从「两次写」改成「一次写」：
 * 原实现是请求进来 `INSERT` 拿自增 id（为了在响应后 `UPDATE` 能定位行），
 * 每请求两次 DB 往返，且两次都带 `prepare + execute`。现在请求侧只在内存里攒快照，
 * 响应回来时一次 `INSERT` 写完整行（params / data / return_at / duration_ms 一起写），
 * 往返直接砍半，也不再需要「先 INSERT 再 UPDATE」这种写法。
 *
 * 为什么不用协程 defer 把写库推到响应之后：AOT 下 `Swoole\Coroutine::defer()`
 * 会让进程静默退出（rc=255，与 `Swoole\Timer::tick` 是同一类问题，实测复现）。
 * 真要彻底移出响应路径，只能走 Redis 缓冲 + TimerService 批量落库。
 */
final class ApiLogMiddleware implements MiddlewareInterface
{
    /** 响应体入库上限（mediumtext 装得下，但没必要存整个列表页） */
    private const MAX_BODY = 60000;

    public function process(Request $request, callable $handler): Response
    {
        $startedAt = microtime(true);
        $snapshot = $this->snapshot($request);

        $response = $handler($request);

        $this->writeOnce($snapshot, $response, $startedAt);

        return $response;
    }

    /**
     * 请求侧快照：纯内存，不碰数据库。
     *
     * @return array{method: string, ip: string, url: string, params: string, header: string}
     */
    private function snapshot(Request $request): array
    {
        $params = $request->post;
        if ($params === [] && $request->rawBody !== '') {
            // body 的解析结果缓存在 Request 上（见 flattenedJsonBody/jsonBody），这里拿原始结构
            $params = $request->jsonBody() ?? [];
        }

        $header = [];
        foreach (['referer', 'authorization', 'x-real-ip', 'x-forwarded-for'] as $name) {
            $value = $request->header($name);
            if ($value !== '') {
                $header[$name] = $value;
            }
        }

        return [
            'method' => substr($request->method, 0, 10),
            'ip' => substr($request->clientIp, 0, 15),
            'url' => substr($request->path, 0, 500),
            'params' => substr((string) json_encode($params, JSON_UNESCAPED_UNICODE), 0, self::MAX_BODY),
            'header' => substr((string) json_encode($header, JSON_UNESCAPED_UNICODE), 0, 60000),
        ];
    }

    /**
     * 响应回来后一次写完整行。
     *
     * @param array{method: string, ip: string, url: string, params: string, header: string} $snapshot
     */
    private function writeOnce(array $snapshot, Response $response, float $startedAt): void
    {
        try {
            $body = $response->body;
            // 与 webman 一致：成功响应去掉 data 业务体，只留 code/msg，避免把列表整页塞进日志表
            if ($response->status === 200) {
                $decoded = json_decode($body, true);
                if (is_array($decoded)) {
                    unset($decoded['data']);
                    $body = (string) json_encode($decoded, JSON_UNESCAPED_UNICODE);
                }
            }

            // 耗时在这里算好落列：慢请求查询不再对请求行做 TIMESTAMPDIFF（函数列走不了索引）
            $durationMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));
            $now = date('Y-m-d H:i:s');

            (new Builder())->table('typephp_cms.request_log')->insert([
                'method' => $snapshot['method'],
                'ip' => $snapshot['ip'],
                'url' => $snapshot['url'],
                'params' => $snapshot['params'],
                'header' => $snapshot['header'],
                'data' => substr($body, 0, self::MAX_BODY),
                'create_at' => $now,
                'update_at' => $now,
                'return_at' => $now,
                'duration_ms' => $durationMs,
            ]);

            // 水位清理：常驻服务里由 MaintenanceTimers 每分钟扫一次，这里只是 timer 关闭时的兜底
            LogPruner::maybePrune();
        } catch (\Throwable $e) {
            error_log('[api-log] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
}
