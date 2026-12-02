# Swoole 多核与进程模型

> 起因：C 阶段压测发现三个接口的服务端核占用恒定在 1.1 核，16 核宿主有 15 核闲置。
> 本文回答「Swoole 能不能跑满多核、怎么跑、代价是什么」，是后续扩容改动的决策依据。
> 实测数据见 [`测试与压测手册.md`](./测试与压测手册.md) §4.5 与 `.doubao/perf/REPORT.md`。

## 一、结论先行

**能跑满多核，但靠的是多进程，不是协程。**

协程是并发模型，不是并行模型。一事件循环跑在一线程上，协程切得再快也只在一个核上轮转。
当前的 `Swoole\Coroutine\Http\Server` + `Co\run` 就是这种形态——单进程、单事件循环，
所以 random/admin 无论 QPS 从 10k 涨到 36k，核占用都钉在 1.08–1.12 核。

这不是配置没调对，是模型上限。`Config\Server::WORKER_COUNT=4` 之所以无效，是因为
该字段没有接到任何派生 worker 的逻辑上——`HttpServer` 里根本没有 `worker_num` 这个概念。

## 二、四条能吃多核的路径

| 路径 | 多核机制 | 状态共享 | 适用判断 |
|---|---|---|---|
| `Swoole\Coroutine\Http\Server`（现状） | 不能，单进程 | 全共享，最省心 | 只适合低流量、或作为前置网关 |
| `Swoole\Http\Server` + `worker_num` | master 统一 accept，分发到 N 个 worker 进程 | 每 worker 独立内存 | **推荐**，框架内改动，最彻底 |
| 多副本 + `SO_REUSEPORT` | 每副本独立监听同端口，内核哈希分流 | 完全隔离，靠 Redis | 不动代码，当天能验证扩容比；有 keep-alive 粘性坑 |
| `Swoole\Thread`（6.0+） | 真多线程、共享内存 | 共享，需加锁 | 需 ZTS，AOT 与扩展兼容风险大，暂不碰 |

## 三、`Swoole\Http\Server` 落地要点

### 3.1 进程模型

master 进程负责 accept 与信号，manager 负责拉起/回收 worker，worker 才是跑业务协程的地方。
`worker_num` 个 worker 各自持有一个事件循环和协程调度器，因此能真正并行到多核。

```php
$server = new \Swoole\Http\Server('0.0.0.0', 8080);
$server->set([
    'worker_num'      => 8,        // 先 8，留余量给同机压测端
    'max_coroutine'   => 100000,
    'max_conn'        => 10000,
    'enable_coroutine'=> true,     // 让 onRequest 跑在协程里
    'http_compression'=> false,    // 小 JSON 不压，省 CPU
]);
```

### 3.2 worker_num 怎么定

- PHP + IO 密集的常规取值是 **核数**；MySQL/Redis 往返多的场景可以到核数 × 1.5，但收益递减。
- 容器内 `nproc` 才是准的（本项目 Docker Desktop 报 16）。
- **不要超过核数太多**：worker 之间是进程级上下文切换，超过物理并行度只会增加调度开销。

### 3.3 连接池与 `max_connections`

worker 之间不共享内存，连接池必须在每个 worker 启动时各建一份：

```
MySQL 实际连接数 ≈ worker_num × pool_size
```

8 worker × 8 连接 = 64，加上其它服务，确认 MySQL `max_connections` 有余量。
池子若原来按「单进程」估算容量，扩 worker 后要同步放大，否则会在池上排队而不是在 DB 上排队。

### 3.4 共享状态

- 只读配置：每 worker 各加载一份，无所谓。
- 计数器/限流/会话：不能放进程内变量，走 Redis，或 `Swoole\Table`（共享内存，注意容量固定）。
- 现有 `InProcessStore` 这类内存实现，在多 worker 下会退化成「每 worker 一份独立配额」，
  限流阈值实际变成 `LIMIT × worker_num`。**这是最容易漏的语义变化。**

### 3.5 定时器与 cron 去重

每个 worker 都会执行 `onWorkerStart`，里面注册的 `Timer::tick` 会变成 N 份并行跑。
做法：只在 `worker_id === 0` 注册，或用 `Swoole\Lock` / Redis 锁去重。

### 3.6 AOT + fork 必须单独验证

本项目跑的是 `typephp-skeleton.bin`（AOT 产物），不是解释器。Swoole Server 依赖 fork
与多进程，以下必须在二进制上实测，**不能只在 `php` 下验证就上线**：

1. `ps -ef` 能看到 1 master + 1 manager + N worker；
2. 每个 worker PID 独立、RSS 各自一份（不是共享成一份）；
3. 请求均匀落到各 worker（临时在响应里带 `getmypid()` 或看访问日志的 pid 分布）；
4. 连接池在每个 worker 内独立复用，不出现跨进程句柄；
5. `SIGTERM` 下在途请求能排空（现有 `DrainTrigger` 的轮询逻辑要改成 master 广播）；
6. 定时任务只执行一次；
7. 无 `Cannot redeclare`、无 opcache/类加载异常——AOT 下 fork 后的符号表行为要在启动日志里确认。

### 3.7 优雅停机的改动面

现在是「单进程 + 标记文件轮询」；多 worker 后需要 master 收到信号 → 通知各 worker
停止 accept → 各 worker 排空在途协程 → 退出。在途计数从进程内变量变成「每 worker 一份 + 汇总」。

## 四、多副本 + `SO_REUSEPORT` 的坑

不动代码，起 N 个容器监听同一端口，内核按四元组哈希分流。优点是当天能验证扩容比，缺点是：

- **哈希是连接级的，不是请求级。** keep-alive 下一条连接会一直粘在同一个副本，
  压测时容易出现「某个副本 100%、其它闲着」。要么客户端每请求新建连接（成本高），
  要么接受分布不均。
- 副本之间完全隔离：会话、限流、缓存都得外置。
- 端口冲突在 Docker 端口映射下要额外处理，通常得走 host 网络或独立端口 + 前置代理。

## 五、`task_worker_num` 不要拿来接 HTTP

task worker 是给异步任务用的，请求要经过一次 IPC + 序列化才能投递过去，
比直接在 worker 里处理更慢。它的正确用途是发邮件、写审计日志这类「可以不占请求协程」的活。

## 六、本项目实测支撑

| 接口 | 峰值 QPS | 服务端核 | 说明 |
|---|---|---|---|
| `/api/test/random` | 35,919 | 1.12 | 纯计算，单核效率最高 |
| `/api/test/admin` | 13,640 | 1.08 | 含 MySQL 往返，MySQL 侧仅 1.6–1.8 核 |
| `/api/test/static` | 12,261 | 1.85 | 文件 IO + 压缩协商，多出的核是 reactor 线程 |

三个接口都在 1–1.9 核之间封顶，宿主 16 核，扩容空间明确。

## 七、扩到 N worker 的预期与瓶颈迁移

| 阶段 | random | admin | 真正瓶颈 |
|---|---|---|---|
| 现状（1 进程） | 36k | 13.6k | app 单核 |
| 8 worker | ~200k+ | 60–80k | admin 转向 MySQL |
| 16 worker | 线性但收益递减 | 受 MySQL 限制 | 网络栈 / MySQL / 压测端 |

**注意顺序**：扩 worker 之前先确认 MySQL 的 `max_connections` 与慢查询，
否则 admin 的瓶颈只是从 app 换到 DB，QPS 不会按预期涨。

## 八、怎么证明真的用上了多核

```bash
# 1) 进程数：应为 1 master + 1 manager + N worker
docker exec typephp-skeleton-app ps -ef

# 2) 总核占用：压测前后取差值
docker exec typephp-skeleton-app cat /sys/fs/cgroup/cpu.stat   # usage_usec

# 3) 每 worker 的 CPU（容器内 pid 与宿主不同，用容器内 /proc）
docker exec typephp-skeleton-app sh -c 'for p in /proc/[0-9]*; do \
  awk "{print \$14+\$15}" $p/stat 2>/dev/null | xargs -I{} echo "$p {}"; done'
```

判据：总核占用应随 `worker_num` 上升（8 worker 压满时接近 8 核），
且单 worker 不超过 1 核——超过说明统计口径错了。

## 九、决策与待办

1. 先在 `Swoole\Http\Server` 上开 8 worker，跑同一套 5 档阶梯，量出真实扩容曲线；
2. 同步验证 §3.6 的 7 项 AOT + fork 检查；
3. 把限流/会话/缓存里依赖「进程内状态」的实现逐个过一遍（`InProcessStore` 首当其冲）；
4. 压测端挪到另一台机器，否则 16 核里有一部分被客户端吃掉，曲线会失真；
5. 决策点：8 worker 后 admin 若被 MySQL 卡住，再评估读写分离或连接池扩容，不要盲目加 worker。
