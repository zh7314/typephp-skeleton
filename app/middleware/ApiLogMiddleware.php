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
 * 为什么必须「进一次、出一次」两次写：后台「监控 → 慢请求」用的就是
 * `request_log.return_at - create_at`，只写请求不写返回，慢请求列表永远是空的。
 *
 * 只挂前台是有意的：后台请求量比前台大一个量级，两套日志各写一份等于翻倍。
 * 写失败只记 error_log，绝不影响业务响应。
 */
final class ApiLogMiddleware implements MiddlewareInterface
{
    /** 响应体入库上限（mediumtext 装得下，但没必要存整个列表页） */
    private const MAX_BODY = 60000;

    public function process(Request $request, callable $handler): Response
    {
        $logId = $this->begin($request);

        $response = $handler($request);

        if ($logId > 0) {
            $this->finish($logId, $response);
        }

        return $response;
    }

    private function begin(Request $request): int
    {
        try {
            $params = $request->post;
            if ($params === [] && $request->rawBody !== '') {
                $decoded = json_decode($request->rawBody, true);
                $params = is_array($decoded) ? $decoded : [];
            }

            $header = [];
            foreach (['referer', 'authorization', 'x-real-ip', 'x-forwarded-for'] as $name) {
                $value = $request->header($name);
                if ($value !== '') {
                    $header[$name] = $value;
                }
            }

            $now = date('Y-m-d H:i:s');

            return (new Builder())->table('typephp_cms.request_log')->insert([
                'method' => substr($request->method, 0, 10),
                'ip' => substr($request->clientIp, 0, 15),
                'url' => substr($request->path, 0, 500),
                'params' => substr((string) json_encode($params, JSON_UNESCAPED_UNICODE), 0, 60000),
                'header' => substr((string) json_encode($header, JSON_UNESCAPED_UNICODE), 0, 60000),
                'create_at' => $now,
                'update_at' => $now,
            ]);
        } catch (\Throwable $e) {
            error_log('[api-log] begin ' . get_class($e) . ': ' . $e->getMessage());

            return 0;
        }
    }

    private function finish(int $logId, Response $response): void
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

            (new Builder())->table('typephp_cms.request_log')->where('id', $logId)->update([
                'data' => substr($body, 0, self::MAX_BODY),
                'return_at' => date('Y-m-d H:i:s'),
            ]);

            // 水位清理与后台日志共用一套（见 LogPruner）：1/200 概率，表不大什么都不做
            LogPruner::maybePrune();
        } catch (\Throwable $e) {
            error_log('[api-log] finish ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
}
