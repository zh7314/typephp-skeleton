<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Config;

/**
 * 配置键注册表：`dot.key` → 取值闭包。
 *
 * 为什么是「一张静态表」而不是 `new ('Config\\' . ucfirst($seg))` 拼接：
 * TypePHP AOT 只认编译期可静态解析的类名，动态字符串拼接出的类名编译器看不见，
 * 会直接漏编。所以这里把映射写成字面量表，值用箭头函数直接读常量——
 * 常量在编译期即被折叠成字面量，运行时零反射、零字符串拼接。
 *
 * 新增 `Config\*` 常量后必须在此登记，`RegistryCoverageTest` 会做双向校验
 * （表里的键都指向真实常量、类里的常量都在表里），漏登记会直接红。
 */
final class Registry
{
    /**
     * @return array<string, \Closure(): mixed>
     */
    public static function providers(): array
    {
        return [
            // config/App.php
            'app.name' => static fn (): string => \Config\App::NAME,
            'app.version' => static fn (): string => \Config\App::VERSION,
            'app.debug' => static fn (): bool => \Config\App::DEBUG,
            'app.timezone' => static fn (): string => \Config\App::TIMEZONE,
            'app.error_reporting' => static fn (): int => \Config\App::ERROR_REPORTING,

            // config/Server.php
'server.mode' => static fn (): string => \Config\Server::MODE,
            'server.listen_host' => static fn (): string => \Config\Server::LISTEN_HOST,
            'server.listen_port' => static fn (): int => \Config\Server::LISTEN_PORT,
            'server.reuse_port' => static fn (): bool => \Config\Server::REUSE_PORT,
            'server.public_path' => static fn (): string => \Config\Server::PUBLIC_PATH,
            'server.runtime_path' => static fn (): string => \Config\Server::RUNTIME_PATH,
            'server.http_compression' => static fn (): bool => \Config\Server::HTTP_COMPRESSION,
            'server.max_coroutine' => static fn (): int => \Config\Server::MAX_COROUTINE,
            'server.max_conn' => static fn (): int => \Config\Server::MAX_CONN,
            'server.backlog' => static fn (): int => \Config\Server::BACKLOG,
            'server.max_idle_time' => static fn (): int => \Config\Server::MAX_IDLE_TIME,
            'server.package_max_length' => static fn (): int => \Config\Server::PACKAGE_MAX_LENGTH,
            'server.buffer_output_size' => static fn (): int => \Config\Server::BUFFER_OUTPUT_SIZE,
            'server.max_request' => static fn (): int => \Config\Server::MAX_REQUEST,
            'server.graceful_timeout' => static fn (): int => \Config\Server::GRACEFUL_TIMEOUT,
'server.master_max_wait_time' => static fn (): int => \Config\Server::MASTER_MAX_WAIT_TIME,
            'server.drain_flag_file' => static fn (): string => \Config\Server::DRAIN_FLAG_FILE,
            'server.websocket_path' => static fn (): string => \Config\Server::WEBSOCKET_PATH,
            'server.websocket_heartbeat_seconds' => static fn (): float => \Config\Server::WEBSOCKET_HEARTBEAT_SECONDS,
            'server.websocket_relay_enabled' => static fn (): bool => \Config\Server::WEBSOCKET_RELAY_ENABLED,
            'server.websocket_relay_channel' => static fn (): string => \Config\Server::WEBSOCKET_RELAY_CHANNEL,

            // config/Timer.php
            'timer.enabled' => static fn (): bool => \Config\Timer::ENABLED,
            'timer.sweep_seconds' => static fn (): float => \Config\Timer::SWEEP_SECONDS,

            // config/Sse.php
            'sse.path' => static fn (): string => \Config\Sse::PATH,
            'sse.heartbeat_seconds' => static fn (): float => \Config\Sse::HEARTBEAT_SECONDS,
            'sse.queue_size' => static fn (): int => \Config\Sse::QUEUE_SIZE,
            'sse.channel_prefix' => static fn (): string => \Config\Sse::CHANNEL_PREFIX,
            'sse.relay_enabled' => static fn (): bool => \Config\Sse::RELAY_ENABLED,
            'sse.relay_channel' => static fn (): string => \Config\Sse::RELAY_CHANNEL,

            // config/Tcp.php
            'tcp.enabled' => static fn (): bool => \Config\Tcp::ENABLED,
            'tcp.host' => static fn (): string => \Config\Tcp::HOST,
            'tcp.port' => static fn (): int => \Config\Tcp::PORT,
            'tcp.protocol' => static fn (): string => \Config\Tcp::PROTOCOL,
            'tcp.max_frame' => static fn (): int => \Config\Tcp::MAX_FRAME,

            // config/Socket.php
            'socket.enabled' => static fn (): bool => \Config\Socket::ENABLED,
            'socket.host' => static fn (): string => \Config\Socket::HOST,
            'socket.port' => static fn (): int => \Config\Socket::PORT,
            'socket.path' => static fn (): string => \Config\Socket::PATH,
            'socket.worker_num' => static fn (): int => \Config\Socket::WORKER_NUM,
            'socket.max_frame' => static fn (): int => \Config\Socket::MAX_FRAME,
            'socket.heartbeat_seconds' => static fn (): float => \Config\Socket::HEARTBEAT_SECONDS,
            'socket.auth_timeout' => static fn (): float => \Config\Socket::AUTH_TIMEOUT,
            'socket.ticket_secret' => static fn (): string => \Config\Socket::TICKET_SECRET,
            'socket.ticket_ttl' => static fn (): int => \Config\Socket::TICKET_TTL,
            'socket.ticket_issue_token' => static fn (): string => \Config\Socket::TICKET_ISSUE_TOKEN,
            'socket.node_id' => static fn (): string => \Config\Socket::NODE_ID,
            'socket.internal_urls' => static fn (): array => \Config\Socket::INTERNAL_URLS,
            'socket.internal_token' => static fn (): string => \Config\Socket::INTERNAL_TOKEN,
            'socket.internal_timeout' => static fn (): float => \Config\Socket::INTERNAL_TIMEOUT,
            'socket.presence_ttl' => static fn (): int => \Config\Socket::PRESENCE_TTL,
            'socket.offline_queue_max' => static fn (): int => \Config\Socket::OFFLINE_QUEUE_MAX,
            'socket.offline_queue_ttl' => static fn (): int => \Config\Socket::OFFLINE_QUEUE_TTL,
            'socket.rate_limit' => static fn (): int => \Config\Socket::RATE_LIMIT,
            'socket.rate_window' => static fn (): float => \Config\Socket::RATE_WINDOW,

            // config/Snowflake.php
            'snowflake.epoch_ms' => static fn (): int => \Config\Snowflake::EPOCH_MS,
            'snowflake.worker_id' => static fn (): int => \Config\Snowflake::WORKER_ID,

            // config/Sensitive.php
            'sensitive.words' => static fn (): array => \Config\Sensitive::WORDS,
            'sensitive.replacement' => static fn (): string => \Config\Sensitive::REPLACEMENT,

            // config/Database.php
            'database.servers' => static fn (): array => \Config\Database::SERVERS,
            'database.default_server' => static fn (): int => \Config\Database::DEFAULT_SERVER,
    'database.default_database' => static fn (): string => \Config\Database::DEFAULT_DATABASE,
            'database.pool_min' => static fn (): int => \Config\Database::POOL_MIN,
            'database.pool_max' => static fn (): int => \Config\Database::POOL_MAX,
            'database.pool_probe_seconds' => static fn (): int => \Config\Database::POOL_PROBE_SECONDS,
            'database.pool_max_idle_seconds' => static fn (): int => \Config\Database::POOL_MAX_IDLE_SECONDS,
            'database.timeout_seconds' => static fn (): int => \Config\Database::TIMEOUT_SECONDS,
            'database.slow_query_ms' => static fn (): int => \Config\Database::SLOW_QUERY_MS,
            'database.log_queries' => static fn (): bool => \Config\Database::LOG_QUERIES,

            // config/Log.php
            'log.path' => static fn (): string => \Config\Log::PATH,
            'log.level' => static fn (): string => \Config\Log::LEVEL,
            'log.format' => static fn (): string => \Config\Log::FORMAT,
            'log.flush_bytes' => static fn (): int => \Config\Log::FLUSH_BYTES,
            'log.stdout' => static fn (): bool => \Config\Log::STDOUT,
            'log.http_access_log' => static fn (): bool => \Config\Log::HTTP_ACCESS_LOG,

            // config/Cors.php
            'cors.enabled' => static fn (): bool => \Config\Cors::ENABLED,
            'cors.origins' => static fn (): array => \Config\Cors::ORIGINS,
            'cors.methods' => static fn (): array => \Config\Cors::METHODS,
            'cors.headers' => static fn (): array => \Config\Cors::HEADERS,
            'cors.expose_headers' => static fn (): array => \Config\Cors::EXPOSE_HEADERS,
            'cors.credentials' => static fn (): bool => \Config\Cors::CREDENTIALS,
            'cors.max_age' => static fn (): int => \Config\Cors::MAX_AGE,

            // config/Redis.php（C1）
            'redis.host' => static fn (): string => \Config\Redis::HOST,
            'redis.port' => static fn (): int => \Config\Redis::PORT,
            'redis.password' => static fn (): string => \Config\Redis::PASSWORD,
            'redis.database' => static fn (): int => \Config\Redis::DATABASE,
            'redis.timeout' => static fn (): int => \Config\Redis::TIMEOUT,
            'redis.pool_min' => static fn (): int => \Config\Redis::POOL_MIN,
            'redis.pool_max' => static fn (): int => \Config\Redis::POOL_MAX,
            'redis.pool_probe_seconds' => static fn (): int => \Config\Redis::POOL_PROBE_SECONDS,
            'redis.pool_max_idle_seconds' => static fn (): int => \Config\Redis::POOL_MAX_IDLE_SECONDS,
            'redis.key_prefix' => static fn (): string => \Config\Redis::KEY_PREFIX,

            // config/Cache.php（C2）
            'cache.store' => static fn (): string => \Config\Cache::STORE,
            'cache.path' => static fn (): string => \Config\Cache::PATH,
            'cache.prefix' => static fn (): string => \Config\Cache::PREFIX,

            // config/Session.php（C3）
            'session.store' => static fn (): string => \Config\Session::STORE,
            'session.cookie_name' => static fn (): string => \Config\Session::COOKIE_NAME,
            'session.lifetime' => static fn (): int => \Config\Session::LIFETIME,
            'session.path' => static fn (): string => \Config\Session::PATH,
            'session.domain' => static fn (): string => \Config\Session::DOMAIN,
            'session.secure' => static fn (): bool => \Config\Session::SECURE,
            'session.http_only' => static fn (): bool => \Config\Session::HTTP_ONLY,
            'session.same_site' => static fn (): string => \Config\Session::SAME_SITE,
            'session.file_path' => static fn (): string => \Config\Session::FILE_PATH,
            'session.redis_prefix' => static fn (): string => \Config\Session::REDIS_PREFIX,

            // config/Event.php
            'event.listeners' => static fn (): array => \Config\Event::LISTENERS,

            // config/RateLimiter.php
            'rate_limiter.driver' => static fn (): string => \Config\RateLimiter::DRIVER,
            'rate_limiter.limit' => static fn (): int => \Config\RateLimiter::LIMIT,
            'rate_limiter.window' => static fn (): int => \Config\RateLimiter::WINDOW,
            'rate_limiter.prefix' => static fn (): string => \Config\RateLimiter::PREFIX,

            // config/Captcha.php（C7）
            'captcha.length' => static fn (): int => \Config\Captcha::LENGTH,
            'captcha.ttl' => static fn (): int => \Config\Captcha::TTL,
            'captcha.max_attempts' => static fn (): int => \Config\Captcha::MAX_ATTEMPTS,
            'captcha.prefix' => static fn (): string => \Config\Captcha::PREFIX,
            'captcha.charset' => static fn (): string => \Config\Captcha::CHARSET,
            'captcha.width' => static fn (): int => \Config\Captcha::WIDTH,
            'captcha.height' => static fn (): int => \Config\Captcha::HEIGHT,
        ];
    }

    /**
     * 键 → 所属配置类（`app.debug` → `Config\App`），供自检/诊断展示用。
     */
    public static function classes(): array
    {
        return [
            'app' => \Config\App::class,
            'server' => \Config\Server::class,
            'database' => \Config\Database::class,
            'log' => \Config\Log::class,
            'cors' => \Config\Cors::class,
            'redis' => \Config\Redis::class,
            'cache' => \Config\Cache::class,
            'session' => \Config\Session::class,
            'event' => \Config\Event::class,
            'rate_limiter' => \Config\RateLimiter::class,
            'captcha' => \Config\Captcha::class,
            'timer' => \Config\Timer::class,
            'sse' => \Config\Sse::class,
            'tcp' => \Config\Tcp::class,
            'socket' => \Config\Socket::class,
            'snowflake' => \Config\Snowflake::class,
            'sensitive' => \Config\Sensitive::class,
        ];
    }
}
