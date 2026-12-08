<?php

declare(strict_types=1);

namespace App\Controller;

use App\Socket\CommandMap;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Socket\Protocol\Command;
use TypePhpSkeleton\Socket\Protocol\Frame;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * gateway 内部回调入口：`POST /internal/socket/command`。
 *
 * 只做「解析 → 查命令表 → 统一成协议帧」，业务在 `App\Socket\ImHandler`。
 * 鉴权由 `InternalTokenMiddleware` 在路由层完成，这里不再判断身份。
 */
final class SocketInternalController
{
    public function command(Request $request): Response
    {
        $body = $request->jsonBody();
        if ($body === null) {
            return Response::error('json body required', 400);
        }

        $uid = is_string($body['uid'] ?? null) ? $body['uid'] : '';
        $cmd = is_string($body['cmd'] ?? null) ? $body['cmd'] : '';
        $reqId = is_string($body['req_id'] ?? null) ? $body['req_id'] : '';
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $node = is_string($body['node'] ?? null) ? $body['node'] : '';
        $connection = is_string($body['connection'] ?? null) ? $body['connection'] : '';

        if ($uid === '' || $cmd === '') {
            return Response::json(['frame' => Command::badRequest($reqId, 'uid and cmd required')->toArray()]);
        }

        $handler = CommandMap::router()->resolve($cmd);
        if ($handler === null) {
            return Response::json(['frame' => Command::notFound($reqId)->toArray()]);
        }

        try {
            $result = $handler($uid, $data, ['node' => $node, 'connection' => $connection]);
        } catch (\Throwable $e) {
            return Response::json(['frame' => Command::internal($reqId, $e->getMessage())->toArray()]);
        }

        $resultData = is_array($result) && is_array($result['data'] ?? null) ? $result['data'] : [];
        $code = is_array($result) && is_int($result['code'] ?? null) ? $result['code'] : Command::CODE_OK;
        $msg = is_array($result) && is_string($result['msg'] ?? null) ? $result['msg'] : '';

        $frame = Frame::reply($cmd, $reqId, $resultData, $code, $msg);

        return Response::json(['frame' => $frame->toArray()]);
    }

    /**
     * 网关运行指标汇总（`GET /internal/socket/metrics`，内部令牌保护）。
     *
     * 节点由各 worker 每 5s 写 Redis：节点键是存活证据，指标哈希是计数器。
     * 这里按 `socket:nodes` 集合遍历，跳过节点键已过期的强杀残留。
     */
    public function metrics(Request $request): Response
    {
        $fields = ['connections', 'commands', 'rate_limited', 'pushes', 'errors'];
        $totals = ['connections' => 0, 'commands' => 0, 'rate_limited' => 0, 'pushes' => 0, 'errors' => 0];
        $nodes = [];

        foreach (Redis::sMembers(SocketKeys::nodes()) as $nodeId) {
            $meta = Redis::get(SocketKeys::node($nodeId));
            if ($meta === null) {
                continue;
            }
            $decoded = json_decode($meta, true);
            $counters = Redis::hGetAll(SocketKeys::metrics($nodeId));

            $row = ['node' => $nodeId];
            foreach ($fields as $field) {
                $raw = $counters[$field] ?? '';
                $row[$field] = is_string($raw) && $raw !== '' ? (int) $raw : 0;
            }
            if ($row['connections'] === 0 && is_array($decoded) && is_int($decoded['connections'] ?? null)) {
                $row['connections'] = $decoded['connections'];
            }
            $row['pid'] = is_array($decoded) && is_int($decoded['pid'] ?? null) ? $decoded['pid'] : 0;
            $row['updated_at'] = is_array($decoded) && is_int($decoded['updated_at'] ?? null) ? $decoded['updated_at'] : 0;

            $nodes[] = $row;
            foreach ($fields as $field) {
                $totals[$field] += $row[$field];
            }
        }

        $totals['nodes'] = count($nodes);

        return Response::json(['nodes' => $nodes, 'totals' => $totals]);
    }
}
