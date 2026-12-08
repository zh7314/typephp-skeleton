<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\InternalApi\InternalClient;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Timer\TimerService;
use TypePhpSkeleton\Socket\Auth\Ticket;
use TypePhpSkeleton\Socket\Protocol\Command;
use TypePhpSkeleton\Socket\Protocol\Frame;
use TypePhpSkeleton\Socket\SocketConfig;

/**
 * 单个 gateway worker：连接表 + 鉴权 + 心跳 + 推送订阅。
 *
 * 进程模型与 app 的 master/worker 一致：Swoole 自己 fork，每个 worker 一个事件循环。
 * 每个 worker 有独立 nodeId（`{prefix}#{workerId}`），因此推送频道与在线状态都能精确寻址。
 */
final class GatewayWorker
{
    private static ?GatewayWorker $current = null;

    /** @var array<int, SocketConnection> */
    private array $connections = [];

    private readonly ConnectionRegistry $registry;

    private readonly PresenceStore $presence;

    private readonly Ticket $ticket;

    private readonly InternalClient $client;

    private readonly NodeRegistry $nodeRegistry;

    private readonly PushConsumer $pushConsumer;

    private readonly RateLimiter $rateLimiter;

    private readonly GatewayMetrics $metrics;

    private ?TimerService $timers = null;

    private bool $draining = false;

    private function __construct(
        private readonly \Swoole\WebSocket\Server $server,
        private readonly SocketConfig $config,
        private readonly string $nodeId,
    ) {
        $this->registry = new ConnectionRegistry();
        $this->presence = PresenceStore::fromConfig();
        $this->ticket = Ticket::fromConfig();
        $this->client = InternalClient::fromConfig();
        $this->nodeRegistry = NodeRegistry::fromConfig();
        $this->metrics = new GatewayMetrics();
        $this->pushConsumer = new PushConsumer($this->nodeId, $this->registry, $this->metrics);
        $this->rateLimiter = new RateLimiter($config->rateLimit, $config->rateWindow);
    }

    public static function boot(\Swoole\WebSocket\Server $server, int $workerId, SocketConfig $config): void
    {
        $nodeId = SocketConfig::nodeIdFor($config->nodeId, $workerId);
        $worker = new GatewayWorker($server, $config, $nodeId);
        self::$current = $worker;
        $worker->start();
    }

    public static function handleOpen(\Swoole\WebSocket\Server $server, \Swoole\Http\Request $request): void
    {
        self::$current?->open($server, $request);
    }

    public static function handleMessage(\Swoole\WebSocket\Server $server, \Swoole\WebSocket\Frame $frame): void
    {
        self::$current?->message($frame);
    }

    public static function handleClose(int $fd): void
    {
        self::$current?->close($fd);
    }

    public static function shutdown(): void
    {
        self::$current?->stop();
    }

    private function start(): void
    {
        $this->nodeRegistry->register($this->nodeId, 0, $this->metrics->snapshot(0));
        $this->pushConsumer->start();

        $this->timers = new TimerService(
            0.05,
            null,
            static function (string $name, \Throwable $e): void {
                echo 'gateway: timer failed name=' . $name . ' ' . $e->getMessage() . "\n";
            },
        );

        $this->timers->tick(
            'gateway.heartbeat',
            max(2.0, $this->config->heartbeatSeconds / 2.0),
            function (): void {
                $this->heartbeat();
            },
        );

        // 节点心跳 + 指标落 Redis：5s 一次，既能让运维接口快速看到计数，
        // 也不会在连接数大时形成明显的 Redis 写压力。
        $this->timers->tick('gateway.node', 5.0, function (): void {
            $this->nodeRegistry->heartbeat(
                $this->nodeId,
                $this->registry->count(),
                $this->metrics->snapshot($this->registry->count()),
            );
        });

        // 排水标记：AOT 产物没有可靠的信号回调，入口脚本捕获 SIGTERM 后落文件，
        // 网关 200ms 轮询到就主动发 server.drain 并关闭，抢在 Swoole 强杀之前完成。
        $this->timers->tick('gateway.drain', 0.2, function (): void {
            $this->checkDrainFlag();
        });

        $this->timers->start();

        echo 'gateway: worker started node=' . $this->nodeId
            . ' pid=' . getmypid()
            . ' listen=' . $this->config->host . ':' . $this->config->port
            . ' connections=' . $this->registry->count() . "\n";
    }

    /**
     * 停机排水：给每条连接发一帧 server.drain，再带 1012（服务重启）关闭。
     * 客户端收到后应重连其它节点；重复调用安全（已关闭的连接会跳过）。
     */
    private function drain(): void
    {
        $drain = Frame::reply(Command::SERVER_DRAIN, '', [
            'node' => $this->nodeId,
            'reason' => 'server restart',
        ])->encode();

        $sent = 0;
        $failed = 0;
        foreach (array_keys($this->connections) as $fd) {
            $connection = $this->connections[$fd] ?? null;
            if ($connection === null) {
                continue;
            }
            if ($connection->send($drain)) {
                $sent++;
            } else {
                $failed++;
            }
            $connection->closeWith(1012, 'server restart');
            $this->close($fd);
        }
        echo 'gateway: drain sent=' . $sent . ' failed=' . $failed . ' node=' . $this->nodeId . "\n";
    }

    /**
     * 轮询排水标记：入口脚本捕获 SIGTERM 后落文件，这里主动排水再关服务器。
     * 必须赶在 Swoole `max_wait_time` 超时强杀 reactor 之前完成。
     */
    private function checkDrainFlag(): void
    {
        if ($this->draining) {
            return;
        }
        $flag = (string) Repository::get('server.drain_flag_file', 'runtime/drain.flag');
        if ($flag === '' || !is_file($flag)) {
            return;
        }

        $this->draining = true;
        echo 'gateway: drain flag detected node=' . $this->nodeId . "\n";
        $this->drain();

        // 先让常驻协程自己退出，再关服务器；否则 reactor 退出时会把它们判定成死锁。
        $this->timers?->stop();
        $this->pushConsumer->stop();
        if (\Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep(0.2);
        }

        try {
            $this->server->shutdown();
        } catch (\Throwable $e) {
            echo 'gateway: shutdown failed: ' . $e->getMessage() . "\n";
        }
    }

    private function stop(): void
    {
        // workerStop 兜底：正常信号路径走不到这里排水（reactor 已停），
        // 真正的排水在 checkDrainFlag()。
        $this->timers?->stop();
        $this->pushConsumer->stop();
        $this->unregister();

        echo 'gateway: worker stopped node=' . $this->nodeId . "\n";
    }

    private function unregister(): void
    {
        try {
            $this->nodeRegistry->unregister($this->nodeId);
        } catch (\Throwable $e) {
            echo 'gateway: unregister failed: ' . $e->getMessage() . "\n";
        }
    }

    private function open(\Swoole\WebSocket\Server $server, \Swoole\Http\Request $request): void
    {
        $fd = $request->fd;
        $uri = (string) ($request->server['request_uri'] ?? '');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $expected = $this->config->path === '' ? '/' : $this->config->path;
        if ($path !== $expected) {
            $server->disconnect($fd, 1008, 'invalid path');
            echo 'gateway: reject fd=' . $fd . ' path=' . $path . "\n";

            return;
        }

        $ip = (string) ($request->server['remote_addr'] ?? '');
        $connection = new SocketConnection($server, $fd, $this->nodeId, $ip);
        $this->connections[$fd] = $connection;
        $this->registry->add($connection);
    }

    private function message(\Swoole\WebSocket\Frame $frame): void
    {
        $fd = $frame->fd;
        $connection = $this->connections[$fd] ?? null;
        if ($connection === null || $connection->isClosed()) {
            return;
        }
        $connection->touch();

        $opcode = (int) $frame->opcode;
        if ($opcode === 10) {
            return; // pong：活动时间已在上面刷新
        }

        $payload = Frame::decode((string) $frame->data);
        if ($payload === null) {
            $connection->send(Command::badRequest('', 'invalid frame')->encode());

            return;
        }

        if ($payload->cmd === Command::PING) {
            $connection->send((new Frame(Command::PONG, $payload->reqId))->encode());

            return;
        }

        $this->metrics->command();

        // ping 不占配额；鉴权与业务帧统一按连接限速，挡住异常客户端的突发流量。
        if (!$this->rateLimiter->allow((string) $fd)) {
            $this->metrics->rateLimited();
            $connection->send(Command::rateLimited($payload->reqId)->encode());

            return;
        }

        if ($payload->cmd === Command::AUTH_LOGIN) {
            $this->login($connection, $payload);

            return;
        }

        if (!$connection->authenticated()) {
            $connection->send(Command::unauthorized($payload->reqId, 'auth.login required')->encode());

            return;
        }

        $this->forward($connection, $payload);
    }

    private function login(SocketConnection $connection, Frame $frame): void
    {
        if ($connection->authenticated()) {
            $connection->send(Command::ack($frame->reqId)->encode());

            return;
        }

        $ticket = $frame->data['ticket'] ?? null;
        if (!is_string($ticket) || $ticket === '') {
            $connection->send(Command::badRequest($frame->reqId, 'ticket required')->encode());

            return;
        }

        $consumed = $this->ticket->consume($ticket);
        if ($consumed === null) {
            $this->metrics->error();
            $connection->send(Command::unauthorized($frame->reqId, 'invalid or used ticket')->encode());
            $connection->close();

            return;
        }

        $uid = $consumed['uid'];
        $connection->authenticate($uid);
        $this->registry->bindUid($connection->id(), $uid);
        $this->presence->add($uid, $this->nodeId);

        $connection->send(Frame::reply(Command::AUTH_LOGIN, $frame->reqId, [
            'uid' => $uid,
            'node' => $this->nodeId,
        ])->encode());
    }

    private function forward(SocketConnection $connection, Frame $frame): void
    {
        $uid = $connection->uid();
        if ($uid === null) {
            $connection->send(Command::unauthorized($frame->reqId)->encode());

            return;
        }

        $response = $this->client->post('/internal/socket/command', [
            'uid' => $uid,
            'node' => $this->nodeId,
            'connection' => $connection->id(),
            'cmd' => $frame->cmd,
            'req_id' => $frame->reqId,
            'data' => $frame->data,
        ]);

        if ($response === null) {
            $this->metrics->error();
            $connection->send(Command::internal($frame->reqId)->encode());

            return;
        }

        // app 侧统一走 `Response::json()`：真实载荷在 `data` 下。
        // 同时兼容未来直接把 frame 放在顶层的实现。
        $payload = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $rawFrame = $payload['frame'] ?? null;
        if (is_array($rawFrame)) {
            $encoded = json_encode($rawFrame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $connection->send(is_string($encoded) ? $encoded : Command::internal($frame->reqId)->encode());

            return;
        }

        $code = $payload['code'] ?? 0;
        $msg = $payload['msg'] ?? '';
        $data = $payload['data'] ?? [];

        $connection->send(Frame::reply(
            cmd: $frame->cmd,
            reqId: $frame->reqId,
            data: is_array($data) ? $data : [],
            code: is_int($code) ? $code : Command::CODE_INTERNAL,
            msg: is_string($msg) ? $msg : '',
        )->encode());
    }

    private function close(int $fd): void
    {
        $connection = $this->connections[$fd] ?? null;
        if ($connection === null) {
            return;
        }
        unset($this->connections[$fd]);
        $this->rateLimiter->forget((string) $fd);

        $uid = $this->registry->uidOf($connection->id());
        $this->registry->remove($connection->id());

        if ($uid !== null && $this->registry->idsOfUid($uid) === []) {
            $this->presence->remove($uid, $this->nodeId);
        }
    }

    private function heartbeat(): void
    {
        $now = microtime(true);
        $expired = [];

        foreach ($this->connections as $fd => $connection) {
            if ($connection->isClosed()) {
                $expired[] = $fd;
                continue;
            }
            if (!$connection->authenticated()) {
                if ($now - $connection->connectedAt() > $this->config->authTimeout) {
                    $expired[] = $fd;
                }
                continue;
            }
            if ($now - $connection->lastSeen() > $this->config->heartbeatSeconds * 2.0) {
                $expired[] = $fd;
                continue;
            }

            $uid = $connection->uid();
            if ($uid !== null) {
                $this->presence->touch($uid, $this->nodeId);
            }
            $connection->send((new Frame(Command::PING))->encode());
        }

        foreach ($expired as $fd) {
            $connection = $this->connections[$fd] ?? null;
            $connection?->close();
            $this->close($fd);
        }
    }
}
