# Swoole 多核与进程模型

> 起因：C 阶段压测发现三个接口的服务端核占用恒定在 1.1 核，16 核宿主有 15 核闲置。
> 本文回答「Swoole 能不能跑满多核、怎么跑、代价是什么」，是后续扩容改动的决策依据。
> 实测数据见 [`测试与压测手册.md`](./测试与压测手册.md) §4.5 与 `.doubao/perf/REPORT.md`。
>
> **现状（2026-12-04）**：已按「多副本 + `SO_REUSEPORT`」落地并实测（§十）；
> `Swoole\Http\Server` + `worker_num` 也已在 §十三 完成原型并实测（`TYPEPHP_SERVER_MODE=master`）；
> 第十四节做跨语言对照，第十五节回答「能不能改成每核一线程」。

## 一、结论先行

**能跑满多核，但靠的是多进程，不是协程。**

协程是并发模型，不是并行模型。一事件循环跑在一线程上，协程切得再快也只在一个核上轮转。
当前的 `Swoole\Coroutine\Http\Server` + `Co\run` 就是这种形态——单进程、单事件循环，
所以 random/admin 无论 QPS 从 10k 涨到 36k，核占用都钉在 1.08–1.12 核。

这不是配置没调对，是模型上限。当时那个 `Config\Server::WORKER_COUNT=4` 之所以无效，是因为
该字段没有接到任何派生 worker 的逻辑上——`HttpServer` 里根本没有 `worker_num` 这个概念。
（该常量已在 3.5 删除：副本数只由 shell 层 `TYPEPHP_SERVER_WORKERS` / `_MAX` 决定，不再留设了不生效的开关。）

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

## 十、已落地：多副本 + `SO_REUSEPORT`（2026-12-02）

### 10.1 为什么先走这条路

AOT 二进制里 fork 的代价太大：`Swoole\Process::signal()` 返回 true 但回调永不执行，
`pcntl` 只静态编在 builder 的 PHP 里、dist 没有 `pcntl.so`。也就是说「在二进制里 fork 出 worker
并靠信号管理」这条路要先解决运行时缺能力的问题。

多副本方案把进程管理交给容器 entrypoint（shell 的信号是可靠的），每个副本是一个完整的
「一进程一事件循环」，由内核用 `SO_REUSEPORT` 按连接分流。代码改动小、当天可验证扩容比，
且不依赖 AOT 的 fork 行为。

```php
// 已生效：reuse_port 是 Coroutine\Http\Server 构造第 4 参（Swoole 6.3.1-dev 反射确认）
$server = new \Swoole\Coroutine\Http\Server($host, $port, false, $config->reusePort);
```

### 10.2 实现面

| 位置 | 改动 |
|---|---|
| `config/Server.php` | 新增 `REUSE_PORT`（默认 false），`WORKER_COUNT` 降级为「给 entrypoint 的参考值」，不再假装是 Swoole worker 数 |
| `server/src/ListenConfig.php` | 新增 `reusePort`，`fromConfig()` 读 `server.reuse_port` |
| `server/src/HttpServer.php` | 把 `reuse_port` 传给构造器；启动日志打 `pid` 与 `reuse_port: on/off` |
| `docker/entrypoint.sh` | 读 `TYPEPHP_SERVER_WORKERS`，>1 时自动导出 `TYPEPHP_SKELETON_SERVER_REUSE_PORT=1`，循环拉起 N 个 `./start.sh &`，trap 后 touch 标记文件并 wait 全部 pid |
| `docker-compose.yml` | app 服务加 `TYPEPHP_SERVER_WORKERS=${TYPEPHP_SERVER_WORKERS:-1}` |

两个变量别混：

- `TYPEPHP_SERVER_WORKERS`：**shell 层**，副本数，默认 1。
- `TYPEPHP_SKELETON_SERVER_REUSE_PORT`：**PHP 层**，`server.reuse_port` 的 env 映射，entrypoint 在多副本时自动设。

### 10.3 一个必须记住的坑：停机标记文件不能删

`DrainTrigger::poll()` 原来在触发后 `@unlink($flag)`。单进程下没问题，4 副本下第一个醒来的进程
删掉文件，其余 3 个永远看不到信号——首次实测 `docker stop` 卡满 15s 被 SIGKILL（exit 137），
日志里只有 1 条 `shutdown: drained`。

修法：worker 只置 `fired`、不删文件；清理归 entrypoint（它启动时 `rm -f`）。
单测从 `testFiresOnceAndRemovesFlag` 改为 `testFiresOnceAndKeepsFlagForSiblings`，
显式断言「兄弟副本仍能读到同一个 flag」。

修完实测：`docker stop` **0.4s**、exit 0、4 条 `draining/drained`；
带负载停机同样 0.37s 退出（在途请求排空，连接被拒的计数属预期）。

### 10.4 实测：1 副本 vs 4 副本

环境：同一台 16 核机器，app 与压测端同机（`loadgen.php` 跑在独立容器），10s + 2s 预热，
核占用取 app 容器 cgroup `usage_usec` 差分。

| 接口 | 并发 | 1 副本 QPS | 4 副本 QPS | 倍数 | 4 副本核占用 |
|---|---|---|---|---|---|
| `/api/test/random` | 100 | 36,450 | 96,338 | 2.64× | 3.18 |
| `/api/test/random` | 200 | 36,047 | 108,632 | 3.01× | 3.11 |
| `/api/test/random` | 300 | — | 96,674 | 回落 | — |
| `/api/test/admin` | 100 | 13,254 | 18,058 | 1.36× | 3.20 |
| `/api/test/static` | 100 | 11,885 | 22,169 | 1.87× | 4.76 |

内存：4 副本整容器 `memory.current` ≈ **77 MB**（约 19 MB/副本），可忽略。

**上限验证（8 副本，c=200）**：

| 接口（c=200） | 1 副本 | 4 副本 | 8 副本 |
|---|---|---|---|
| random | 36,047 | 111,786 | 84,096 |
| admin | — | 24,444 | 31,038 |

random 8 副本核占用只有 4.31、QPS 反降 25%——同机压测端先饱和，多出的副本只增加调度开销；
admin 8 副本核占用 5.02、QPS +27%，因为 DB 往返可以叠加，但 8×32=256 连接已超 MySQL
`max_connections` 151。**结论：纯计算 4 副本到顶；IO 型可上 8，前提是先扩 DB 连接数。**

怎么读这张表：

- **random 是真扩容**：3 核用满换来 3 倍吞吐；但单副本效率从 36k 掉到 ~27k，
  因为压测端也在抢同一批核，且 `SO_REUSEPORT` 按连接哈希会让副本间略不均。
  c=300 回落到 96k，说明瓶颈已经不在 app（客户端先饱和）。
- **admin 只涨 1.36×**：MySQL 单实例 + 4 份连接池互相争抢，瓶颈按预期迁到 DB。
  再多副本也不会线性涨，先看慢查询和 `max_connections`。
- **static 1.87× 但核占用 4.76**：文件 IO/压缩协商让每副本吃的核更多，效率不如纯计算。

### 10.5 上线口径与注意事项

```bash
# 默认 auto：min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)，上限默认 4
TYPEPHP_SERVER_WORKERS=4 docker compose up -d app
TYPEPHP_SERVER_WORKERS_MAX=8 docker compose up -d app    # 放宽 auto 上限

# 验证：auto 决策日志 + 副本进程 + reuse_port
docker logs typephp-skeleton-app | grep 'auto workers'   # auto workers: nproc=16 cap=4 -> 4
docker exec typephp-skeleton-app ps -ef | grep typephp-skeleton.bin
docker logs typephp-skeleton-app | grep 'reuse_port'
```

- 默认 **auto**：`min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)`，上限默认 4
  （只有这一处事实源；PHP 侧不再有 `server.worker_count` 这类会漂移的副本数开关）；`TYPEPHP_SERVER_WORKERS=1` 可退回单进程。
- `nproc` 看的是 CPU 亲和性，**不认 `--cpus` 配额**；用 cgroup 限核时请显式传副本数。
- **连接数要重算**：每副本独立连接池，4 副本 × `pool_max` 32 = 128，MySQL 默认
  `max_connections` 151 已经偏紧；再往上加副本必须同步调 DB 或调小池子。
- **进程内状态按副本翻倍**：限流、计数、`InProcessStore` 会变成 N 份独立配额；
  需要全局语义的一律外置到 Redis。
- **keep-alive 会粘副本**：这是连接级哈希的固有行为，不是 bug；用短连接压测才会看到均匀分布。
- entrypoint 做副本崩溃自动重启（窗口 3 次/60s，超预算 exit 1 交给 restart policy）；
  新镜像链路的落地与实测见 §十一。


## 十一、新镜像链路（2026-12-04）：三阶段 Dockerfile 里的多副本

三阶段 Dockerfile（`toolchain → builder → runtime`）落地的运行镜像 `typephp-skeleton:latest` 一开始是**单进程**：
`runtime-entrypoint.sh` 无参 `exec` 一个二进制，compose 也没有副本开关。本轮把 §十 的 supervisor 逻辑
搬进新入口，形态不变、代码重写：

| 项 | 旧 `docker/entrypoint.sh`（dist 便携包） | 新 `docker/scripts/runtime-entrypoint.sh`（镜像 PID 1） |
|---|---|---|
| 子进程 | `./start.sh "$@"`（dist 生成的 bash 启动器） | 直接 `"${app_bin}" "$@"`，`/app` 就是 WORKDIR |
| 单副本 | 也进 supervisor 循环 | 直接 `exec`，PID 1 = 二进制，信号路径不变 |
| 副本数 | `TYPEPHP_SERVER_WORKERS`（默认 auto） | 同左，`auto = min(nproc, TYPEPHP_SERVER_WORKERS_MAX=4)` |
| 自愈 | 窗口 3 次/60s，超预算 exit 1 | 同左；rc=0 记 `recycles`，不计崩溃预算 |
| 状态文件 | `runtime/worker-status.json` | 同左，`Support\WorkerStatus` 读给 `/doctor` 的 `workers` 字段 |
| 排水 | `touch runtime/drain.flag` | 同左（AOT 下无信号回调，只能走文件） |

**一个必须记住的坑**：起子进程取 pid 不能用 `pids="$pids $slot:$(spawn)"`——命令替换会等子进程关闭 stdout，
容器直接卡死在一行日志上；而且后台进程会变成子 shell 的孩子，后面的 `wait` 也管不到。
正确写法是在当前 shell 里 `"$bin" &` 之后立刻取 `$!`。

实测（容器 nproc=4，cap=4）：

```
[entrypoint] auto workers: nproc=4 cap=4 -> 4
serve: listening on 0.0.0.0:9501 (pid: 16/17/18/19, reuse_port: on, ...)
runtime/worker-status.json = {"workers":4,"alive":4,"restarts":0,"recycles":0,...}
kill -9 一个副本 → ERROR rc=137 → worker #1 restarted (1/3 in 60s window)，alive 回到 4
docker compose stop → shutdown: drained (inflight=0) → Exited (0)
```

## 十二、路线二：`Swoole\Http\Server` + `worker_num` 与现状的对比

> 结论：**能力上更彻底，代价是换掉服务实现并重新验证 AOT+fork**。当前不落地，留给"确实要单机更高吞吐"时再动。

### 12.1 两种模型在进程结构上的差别

```
现状（多副本 + SO_REUSEPORT）                路线二（master + worker_num）
─────────────────────────────              ─────────────────────────────
entrypoint(PID1) shell                      master 进程（C，accept + 信号）
 ├─ 副本1: libphp.so + Co\run → listen:9501   ├─ manager（拉起/回收 worker）
 ├─ 副本2: 同上（SO_REUSEPORT 共享端口）      ├─ worker0: onWorkerStart → 协程 HTTP
 ├─ 副本3: 同上                              ├─ worker1: ...
 └─ 副本4: 同上                              └─ workerN: ...
内核按连接 4 元组哈希分流                     master accept 后 round-robin 派发给 worker
进程间零共享，状态靠 Redis                    worker 间同样不共享内存，但归同一个 master 管
```

### 12.2 逐项对比

| 维度 | 现状：多副本 + reuse_port | 路线二：`Swoole\Http\Server` + `worker_num` |
|---|---|---|
| 多核 | 靠 N 个 OS 进程，实测 4 副本吃 4 核 | 靠 N 个 fork 出来的 worker，同样吃满 |
| 负载均衡 | 内核按连接哈希（**连接级**，keep-alive 会粘） | master 派发（连接级，同样有粘性；可用 `dispatch_mode` 调） |
| 崩溃影响 | 单个副本挂，entrypoint 补位，其余照常 | worker 挂，manager 自动重建（Swoole 内建，更及时） |
| 优雅重启 | 排水标记 + 进程退出 + 补位（本仓库已实现） | `$server->reload()`，master 拉起新 worker、旧 worker 排空退出 |
| 全局定时器 | 每个副本都会跑，必须 Redis 锁去重 | `onWorkerStart` 里判 `worker_id === 0`，同样是 N 份，仍需去重 |
| 进程内状态 | N 份独立 | N 份独立（同样要外置） |
| 代码改动 | 无 | 要把 `Co\run` + `Coroutine\Http\Server` 换成 `Http\Server` + 回调，路由/中间件/WS/SSE 全部重接 |
| AOT 风险 | 已验证可用 | **fork 必须单独验证**：AOT 产物是 C++ 生成的代码 + embed SAPI，fork 后子进程的 opcache/协程调度/连接池句柄能否正确重建未知 |
| 运维可见性 | `worker-status.json` + `/doctor.workers` | Swoole 自带 `stats()`，但要自己做 expose 端点 |
| 落地成本 | 0（已完成） | 估计 1–2 天改造 + 1 天 AOT 验证，且失败要能回滚 |

### 12.3 如果真要上路线二，改动清单（按顺序）

1. `serve` 命令改成 `new \Swoole\Http\Server(...)`，`set()` 里给 `worker_num`、`max_coroutine`、`enable_coroutine`；
2. `onRequest` 里接现有 Kernel（请求上下文、中间件、路由分层不动，只换入口）；
3. WS 走 `onOpen/onMessage/onClose`，SSE 走 `onRequest` 里的 chunk 写出，`sendfile` 静态文件保留；
4. 定时器/排水/prune 全部搬进 `onWorkerStart`，用 `worker_id === 0` 或 Redis 锁去重；
5. `max_request` 从"进程自杀"改成 `$server->set(['max_request' => N])`（Swoole 原生支持）；
6. entrypoint 退回单进程直跑（master 自己管 worker），`TYPEPHP_SERVER_WORKERS` 改成注入 `worker_num`；
7. **先做 AOT+fork 试验**：最小 `Http\Server` 编成 AOT 二进制，验证 fork 后 worker 能正常 accept
   并且 opcache 不崩；这一条不过，后面全都白改。

### 12.4 什么时候值得动

- 单机 QPS 被"每副本一个事件循环"卡住，且副本数已经到核数上限；
- 需要 `reload` 级热更新（改配置不发新版镜像）；
- 需要 Swoole 的 `dispatch_mode`、`task worker`、`Table` 共享内存这些原生能力。

否则维持现状：多副本 + 自愈 + 排水，已经覆盖"吃多核 + 单个挂了不影响整体 + 滚动发布"这三件事。

---

## 十三、路线二原型实测（`TYPEPHP_SERVER_MODE=master`）

按 §12.3 做了最小可用原型，**只换监听器，不动路由/中间件/容器**：

- `app/Server/MasterHttpServer.php`：`new \Swoole\Http\Server()` + `worker_num`，`onRequest` 里走
  `SwooleRequestAdapter` → `RouterHandler::make()` → `SwooleResponseWriter`，与协程版同一套适配层；
- handler（含 DB/Redis 连接池）在 `onWorkerStart` 里建，**不在 fork 前建**，避免子进程共用父进程的 fd；
- `max_request` 交给 `$server->set(['max_request' => N])`，由 Swoole 自己回收 worker；
- `main.php` 只加一个开关：`TYPEPHP_SERVER_MODE=master` 且命令是 `serve` 才走新类，默认仍是协程版。

原型**未覆盖** WS / SSE / TCP / 定时任务 / drain 标记 / worker-status.json，只用于纯 HTTP 性能对比。
跑 master 模式时要把 `TYPEPHP_SERVER_WORKERS=1`（副本数交给 Swoole 的 worker_num，别再叠 supervisor）。

### 13.1 AOT + fork 结论：可用

tpc 编译通过，二进制起来后 master fork 4 个 worker 全部正常 accept，`/doctor` 报
`sapi=embed`、`pdo_mysql=true`，`/api/test/admin` 能查库（说明 worker 内建的连接池工作正常），
`docker compose stop` 后 `Exited (0)`，1 秒内退出。

### 13.2 压测对比（同一个 4 vCPU Docker VM，wrk 与容器同 netns）

| 形态 | 命令 | QPS | p50 | p75 | p90 | p99 |
|---|---|---|---|---|---|---|
| 协程 ×4 副本 | wrk -t2 -c64 | 66 200 | 0.82ms | 4.86ms | — | 63ms |
| master ×4 worker | wrk -t2 -c64 | **74 702 / 75 436** | **0.75ms** | **1.13ms** | 1.71ms | **4.38ms / 3.44ms** |
| 协程 ×4 副本 | wrk -t4 -c128 | 68 134 | 1.58ms | 60.7ms | — | 795ms |
| master ×4 worker | wrk -t4 -c128 | 70 863 | 1.65ms | 2.09ms | 2.63ms | **4.80ms** |

- 平均吞吐只涨 5%~13%，**尾部延迟降了一个数量级**（p99 795ms → 4.8ms）。原生 accept + 内核派发
  没有 4 个进程抢同一个 listen socket 的抖动，wrk 自己也不再被副本调度打断；
- 每 worker CPU ≈ 0.62 / 0.77 / 0.96 / 0.96 核，合计约 3.3 核（协程 ×4 副本时是 3.4 核），
  单请求成本基本持平，收益全在分布上。

### 13.3 原生回收 vs 自杀式回收

`TYPEPHP_SERVER_MAX_REQUEST=2000`、2 worker、wrk -t2 -c32 -d8s：

| 形态 | QPS | p99 | 现象 |
|---|---|---|---|
| 协程 ×4 副本（自实现 drain + exit(0)） | 8 130 | — | `write` 错误 119 万，连接被断 |
| master ×2 worker（Swoole 原生 max_request） | **16 380** | **3.88ms** | worker 静默换 pid，无错误 |

同样 2000 请求一回收，原生回收几乎不影响客户端 —— 这是 master/worker 相比现状最实际的收益。

### 13.4 要真正切过去还缺什么

1. WS（`onOpen/onMessage/onClose`）、SSE（`onRequest` 里 chunk 写）、TCP（`onReceive`）重接；
2. 定时器与 prune 搬进 `onWorkerStart`，用 `worker_id === 0` 去重（现在 4 个 worker 会各跑一遍 demo 任务）；
3. `worker-status.json` / `/doctor.workers` 换成读 Swoole 的 worker 统计；
4. drain：SIGTERM 时 `$server->shutdown()` + 等在途，替代 entrypoint 的 flag 文件轮询；
5. 入口固定 `TYPEPHP_SERVER_WORKERS=1`，`worker_num` 从 `TYPEPHP_MASTER_WORKER_NUM` 或 nproc 推导。

---

## 十四、跨语言对照：谁最快、为什么都是同一个模型

> 目的：确认「master/worker」不是 PHP 的无奈之举，而是所有高性能服务端收敛到的同一形态；
> 也用来判断下一刀该往哪切（进程 → 线程？还是补功能？）。

### 14.1 各语言里跑得最快的组合

| 语言 | 最快一档 | 背后的进程/并发模型 |
|---|---|---|
| C / C++ | h2o、nginx | 事件循环，每核一线程，epoll |
| Rust | actix-web、axum | tokio 多线程 runtime，work-stealing，几乎无跨线程共享 |
| Go | 标准库 `net/http` + Gin/Echo（或 Fiber/fasthttp） | 单进程，GOMAXPROCS 个 P 调度 goroutine，不 fork |
| Java / Kotlin | Vert.x、Netty、Jooby；JDK21 虚拟线程 | 每核一个 event loop（Vert.x）/ 线程 per core + 虚拟线程 |
| C# | ASP.NET Core Kestrel | 每核一个 IO 线程 + 线程池，几乎无共享 |
| Node.js | Fastify | 单线程事件循环 + cluster/PM2 按核起进程 |
| PHP | Swoole、FrankenPHP worker、Workerman/Webman、RoadRunner | prefork master/worker 或 Go 侧线程池，常驻内存 |
| Python | Uvicorn + uvloop + FastAPI（`--workers=nproc`） | 每核一个进程，各自一个 asyncio 事件循环 |

TechEmpower 的榜单印证了这一点：前排放的是 h2o（C）、vertx（JVM）、aspnetcore（.NET）、
chi-prefork（Go 的 prefork 版），全是「每核一个循环、没有跨核共享」的形态。

### 14.2 进程模型按推荐度排序

| 模型 | 代表 | 优点 | 代价 |
|---|---|---|---|
| **每核一个进程/线程 + 内核分发**（master/worker、SO_REUSEPORT、GOMAXPROCS） | Swoole、Workerman、Gunicorn/Uvicorn、Go runtime、Vert.x | 无跨核锁竞争；单个单元可静默重启；毛刺最小 | 内存翻倍（每单元一套池）；共享状态要走 Redis |
| **单进程 + 多线程 work-stealing** | Go、tokio、Kestrel | 负载自动均衡，核多时最省心 | 要线程安全；GC/锁抖动会放大 p99 |
| **thread-per-request + 大线程池** | 传统 Servlet、Spring MVC | 编程模型简单 | 上下文切换与内存开销大 |
| 单进程单循环 | 裸 Uvicorn、Node 单实例、裸 Workerman | 最简单 | 只吃 1 核 |

### 14.3 两组能说明问题的数字

同一份应用、同一台机器、只换运行时（PHP 8.5、Yii3 API、32 线程）：

| 运行时 | req/s | 说明 |
|---|---|---|
| Workerman | 64 510 | 多进程 + 每进程事件循环 |
| Swoole | 61 279 | 同上，协程调度更多 |
| ePHPm worker | 58 101 | 线程 per core |
| FrankenPHP worker | 34 667 | PHP 嵌 Go，进程边界在 Go 侧 |
| RoadRunner | 19 430 | Go 进程池 + PHP worker，IPC 最重 |

同样是「常驻 worker」，最好与最差差 3 倍，差异全在进程模型与进程间通信开销上，
不是框架代码写得快慢。

另一组（Laravel Octane，16 核、100 并发）排名会反转：Swoole 38.5k > FrankenPHP 32.7k > RoadRunner 28.1k，
单请求延迟又是 FrankenPHP 最低。**结论不是「谁第一」，而是：选哪个 server 差 20%~50%，
而「要不要常驻 worker、进程模型对不对」差 3~10 倍。**

Python 侧同一个故事：同一份 FastAPI 代码，从 1 个 uvicorn worker 改成
`--workers=$(nproc)` + 每 worker 独立连接池，维度压测从垫底变第一，扩了 6 倍，框架一行没改。

> 数据来源：luth.io 的 PHP worker mode 对照（2026-10）、Pi Stack 的 Octane 实测汇总（2026-06）、
> npgsqlrest 的 FastAPI 维度压测（2026-07）、TechEmpower Round 16 榜单。

### 14.4 对本项目的三条结论

1. 我们的 `Http\Server` + `worker_num` 就是表里第一档的形态，已经站在正确的位置上；
   §十三 的实测（p99 795ms → 4.8ms）不是调参调出来的，是模型对了。
2. 下一步不该再在「进程 vs 线程」上折腾，收益在内存与 IPC 而非吞吐（见 §十五）；
3. 要继续涨，只能往「单请求成本」和「卸载 CPU 密集任务」上做：task worker、共享内存 Table 换 Redis 热点读、
   少一层中间件/序列化，而不是换调度模型。

---

## 十五、能不能改成「每核一线程 + epoll」（`SWOOLE_THREAD`）

**能，但对无状态 HTTP 服务不划算。** 三层理由：

### 15.1 现状已是性能等价物

nginx / h2o / Vert.x 的「每核一线程 + epoll」，与 Swoole master/worker 的「每核一进程 + epoll」，
内核侧完全一样：每个单元各自的 epoll 实例与事件循环，连接由内核或 master 分发，单元间不共享可变状态。
差别只在隔离边界：

| | 每核一进程（现状） | 每核一线程 |
|---|---|---|
| event loop / epoll | 各自一份 | 各自一份（等价） |
| 内存 | 每进程一份 PHP 堆 + opcache | 共享堆，省 N-1 份 |
| 崩溃影响 | 只挂一个副本 | 整进程退出 |
| 跨单元通信 | Redis / Table / IPC | 共享内存 Map / Queue，快 |
| 调试 | 按 pid 逐个 attach | 单进程多线程，gdb 友好 |

Swoole 官方在介绍 v6 多线程时自己给了结论：ZTS + 锁有额外开销，性能可能比 NTS 多进程差 10% 左右，
**无状态服务仍建议用 NTS 多进程**。

### 15.2 PHP 里要真做只有 Swoole 6 的线程模式

- 前提：PHP 必须是 ZTS，且 Swoole 编译时加 `--enable-swoole-thread`（Swoole 6.0 起支持）；
- 写法：`new Swoole\Http\Server($host, $port, SWOOLE_THREAD)`，`worker_num` 语义不变，
  Event Worker / Task Worker 全部变线程，跑在同一个进程空间；
- 我们这边：基础镜像 `phpswoole/swoole:6.3-php8.4` 与自编 `/opt/php` 都是 ZTS，
  **待确认的是 `.so` 有没有编进线程支持**（`php --ri swoole` 可查），
  以及 AOT（tpc 生成代码 + embed SAPI）在 TSRM 多线程下是否安全——后者是比「AOT + fork」更高的风险，
  embed SAPI 的全局状态默认假设单线程。

### 15.3 什么情况下才值得动

- 长连接/游戏服这类需要共享内存堆栈、且希望单进程调试的场景；
- 内存成为硬约束（4 副本 × PHP 堆装不下），且已确认省下的内存能换成部署密度；
- 已有线程安全的 AOT 验证（tpc 侧支持 TSRM，或改为 NTS 单线程 + 多进程）。

否则维持 NTS 多进程 master/worker：p99 的收益已经拿到，线程模式只会带来崩溃半径变大与未知的 AOT 兼容风险。

### 15.4 实测（2026-12-04）：线程模式本身可用，AOT 产物不行

先把 swoole 扩展按 `--enable-swoole-thread` 重编（`docker/scripts/enable-extensions.sh` 已加该参数），
确认 `SWOOLE_THREAD` 常量存在（值 3），然后做了一组对照实验：

| 实验 | 结果 |
|---|---|
| 同镜像、纯 PHP 脚本 `new Http\Server(..., SWOOLE_THREAD)` + `worker_num=4` | **正常**：4 个 worker 线程，`pid=1`、tid 各不相同，请求返回正常 |
| AOT 二进制 `TYPEPHP_SERVER_MODE=thread`（无 bootstrap） | 打印 listening 后立刻 `zend_mm_heap corrupted`，容器反复重启 |
| AOT 二进制 + `TYPEPHP_THREAD_BOOTSTRAP=/app/bootstrap.php` | 同样 `zend_mm_heap corrupted`，退出码 139（SIGSEGV） |

崩点在 worker 线程启动阶段：`onWorkerStart` 一次都没打印，说明不是业务代码的问题。

原因：线程 worker 会在**同一进程**里为每个线程新建一个 Zend 执行上下文，再执行引导脚本、
回调主线程注册的闭包；而 tpc 的 AOT 产物假设只有一个 Zend 堆（embed SAPI 在主线程初始化），
闭包指向的是已编译的 C 代码与主堆上的对象，跨线程访问直接踩堆。

**结论**：Swoole 6 线程模式不是「配一下就能开」的开关，在 AOT 架构下是硬冲突。
根因（ZendMM 每线程堆 vs AOT 单 VM）与两组反证见 **§二十**。
要真的用上「每核一线程 + epoll」，只有两条路：

1. 放弃 AOT 单二进制，回到「源码 + 常驻 PHP worker」（Hyperf / Webman / FrankenPHP worker 那类形态）；
2. 换 FrankenPHP 那种「Go 进程 + 每线程嵌 PHP 解释器」的实现——它把线程边界放在 Go 侧，
   PHP 每个 worker 仍是独立 ZTS 上下文。

对本项目：维持 NTS 多进程 master/worker（§十三），线程模式代码留在
`app/Server/ThreadHttpServer.php` 作为复测入口，默认不启用。

---

## 十六、master/worker 改造完成 + 一轮压测（2026-12-04）

### 16.1 这一轮补了什么

§十三 的原型只能跑通纯 HTTP，这轮把它补成「可以当生产形态用」：

| 项 | 改动 |
|---|---|
| 定时任务 | 搬进 `onWorkerStart`：连接池收缩每 worker 一份，业务定时器（`App\Timer\DemoTimers`）只在 `worker_id === 0` 启动，避免 N 份重复执行 |
| 优雅停机 | 由 shell 的 `drain.flag` 轮询改为 Swoole 原生：`max_wait_time = graceful_timeout`，SIGTERM 时等在途请求结束 |
| 进程级兜底 | 补上 `LoggerFactory::flushAll()`、`Repository::setLogger()`、`DB::setQueryLogger()`，与协程版 `serve` 对齐 |
| 长连接通道 | 明确不支持：`/ws`、`/events` 命中直接回 **501 + 原因**，不再静默 404；启动日志也会提示 |
| 入口 | `runtime-entrypoint.sh`：`TYPEPHP_SERVER_MODE != coroutine` 时强制 `workers=1`，避免「N 副本 × M worker」抢端口 |
| 派发策略 | 新增 `TYPEPHP_MASTER_DISPATCH_MODE`（1–4，默认交给 Swoole） |

启动方式（WS/SSE 不可用时才用）：

```bash
TYPEPHP_SERVER_MODE=master TYPEPHP_MASTER_WORKER_NUM=4 docker compose up -d --force-recreate app
```

### 16.2 一轮压测（4 vCPU Docker VM，wrk 与容器同 netns）

同一时段内交替跑，先 master 三组、再 coroutine 三组，取中位数：

| 形态 | 命令 | QPS（三次） | 中位数 | p99 |
|---|---|---|---|---|
| master 4 worker | wrk -t2 -c64 | 71 355 / 67 317 / 61 988 | **67 317** | 2.62 / 5.24 / 4.48ms |
| 协程 4 副本 | wrk -t2 -c64 | 62 646 / 61 113 / 55 300 | 61 113 | 51.8 / 72.4 / 60.0ms |
| master 4 worker | wrk -t4 -c128 | 63 027 / 60 352 | 61 690 | 6.37 / 5.74ms |
| 协程 4 副本 | wrk -t4 -c128 | 62 690 / 52 580 | 57 635 | **1.32s / 1.22s** |
| master 4 worker | wrk -t1 -c32（客户端不饱和） | 57 054 / 53 156 | 55 105 | 3.84 / 4.29ms |
| 协程 4 副本 | wrk -t1 -c32 | 52 661 / 54 898 | 53 780 | 5.78 / 4.44ms |

结论：

1. **吞吐**：客户端吃满时 master 高 8%~11%；客户端不饱和时两者打平（差 2.5%，在噪声内）。
   说明单请求成本没变，master 赢在「4 个副本抢同一个 listen socket」的调度损耗。
2. **尾延迟**：`-t4 -c128` 下协程版 p99 是 **1.2–1.3 秒**，master 是 **5–6 毫秒**，差 200 倍；
   `-t2 -c64` 下也是 60ms vs 4ms。这是这一轮最值钱的数字。
3. **`dispatch_mode=3`（抢占）不能开**：同样条件下 42–54k、p99 8–11ms，比默认的 2（fd 固定）差，
   跨 worker 转交请求的代价盖过了均衡收益。要用只在「连接数长期严重不均衡」时再试。

### 16.3 测量的噪声说明

这轮压测后半段宿主机明显被抢：Docker VM 内 `loadavg` 从 2 涨到 5–10，
同一份 master 配置从 67k 掉到 21–47k、p99 从 5ms 涨到 77ms。
所以**只看同一时段内相邻两组**的相对值，跨时段绝对值不可比；
要拿干净上限，压测端必须挪到 VM 外面（宿主机直跑或另一台机器）。

### 16.4 下一个瓶颈在哪

- 4 worker 合计只能吃到约 3.3 核（`-t2 -c64`），且出现过某个 worker 0 连接的情况（fd 取模偏斜）；
- 再往上要么加核（Docker Desktop 的 vCPU 4 → 8），要么把 CPU 密集路径拆到 `task_worker_num`；
- 长连接（WS/SSE）目前只能留在协程版，若要单形态统一，需要按 §13.4 把 onOpen/onMessage 重写一遍。

### 16.5 换 `tests/go-stress-testing-win.exe` 复测（客户端在 Windows 侧）

参数：`-c 512 -n 400 -k -cpuNumber 4`（共 204 800 请求，长连接），目标 `http://127.0.0.1:9501/api/test/random`，
每种形态跑两轮：

| 形态 | 轮次 | 总耗时 | QPS | tp90 | tp99 | 容器 CPU |
|---|---|---|---|---|---|---|
| 协程 ×4 副本 | 1 | 14.93s | 13 714 | 55ms | 137ms | 184% |
| 协程 ×4 副本 | 2 | 14.83s | 13 810 | 61ms | 129ms | — |
| master ×4 worker | 1 | 12.80s | **16 003** | **47ms** | **90ms** | 206% |
| master ×4 worker | 2 | 13.63s | **15 028** | **50ms** | **103ms** | — |

读法（重要）：

- 这个客户端从 Windows 经 Docker 端口映射打过来的天花板约 **15–16k QPS**，
  两种形态时容器 CPU 都只用到 1.8–2.1 核（共 4 核），说明**瓶颈在客户端**，不是服务端；
- 在这个负载区间，master 仍然快 9%~17%，尾延迟低 25%~35%（tp99 90–103ms vs 129–137ms），
  方向与容器内 wrk 的结论一致；
- 绝对值不要和 §16.2 的 wrk 数据横向比：wrk 在容器 netns 内、能压到 60k+，
  这把工具走宿主机→端口映射，单请求成本高一个数量级。

复跑命令：

```powershell
.\tests\go-stress-testing-win.exe -c 512 -n 400 -k -cpuNumber 4 `
  -u "http://127.0.0.1:9501/api/test/random" -format md -o .doubao\perf\gst.md
```

## 十七、三形态同一时间窗口复测（2026-12-04 夜）

### 17.1 先说一个被误判的事实

上一轮（§15.4）只证明了「**AOT 二进制** + `SWOOLE_THREAD` 必崩」，没有证明线程模式本身不可用。
这轮把线程模式的入口从 AOT 二进制换回 **php 源码模式**（`php thread-src.php`，`require vendor/autoload.php`），
容器里跑通：4 个线程、同 pid 不同 tid、`/api/test/random`、`/doctor`、**`/api/test/admin`（走 MySQL）** 全部 200。

中间出现过一次 `SQLSTATE[HY000] [2002] getaddrinfo for mysql80 failed`，排查后确认是**宿主机 Docker 引擎重启**
把 `mysql80` / `redis` 容器一起停掉了（`Exited (255)` / `Exited (137)`），与线程模式无关；把依赖栈拉起来即恢复。
教训：看到 `getaddrinfo` 失败先 `docker ps -a`，不要往代码上套。

### 17.2 三形态同窗口数据

机器 4 vCPU Docker VM，wrk 与目标容器同 netns，`/api/test/random`，每组现跑：

| 形态 | wrk -t2 -c64 | wrk -t4 -c128 | go-stress-testing（-c512 -n400） |
|---|---|---|---|
| 协程 ×4 副本（AOT） | 58 222 / p99 74.6ms | — | — |
| AOT master ×4 worker | 71 605 / p99 4.36ms | — | 24.8k / tp99 43ms / 289 失败 |
| **源码 + 线程模式 ×4 线程** | **180 404 / p99 5.25ms** | **137 182 / p99 4.70ms** | **30.9k / tp99 34ms / 0 失败** |

复跑：

```powershell
# 线程模式（源码），入口与 compose 见 docker/thread/
docker compose -f docker\thread\docker-compose.yml -p typephp-thread up -d
docker run --rm --network container:typephp-thread-src-thread-1 hub.rat.dev/skandyla/wrk:latest `
  -t2 -c64 -d15s --latency http://127.0.0.1:9602/api/test/random
```

读法：

- 线程模式在容器内网口径是 master 的 **2.5 倍**，走 Windows 端口映射口径是 **1.25 倍且零失败**；
- `-t2 -c64` 比 `-t4 -c128` 还高（180k vs 137k），说明 4 线程已吃满 4 核、再加并发只是在排队；
- 线程模式 p99 与 master 同档（4.7–5.3ms），远好于协程 4 副本的 60–75ms（`-t4 -c128` 下协程版更是 1.2s 级）。

### 17.3 但它现在还不能直接替换，卡两条硬约束

1. **AOT 单二进制进不了线程模式。** §15.4 的崩溃是跨线程踩 Zend 堆（主线程初始化 embed SAPI，线程 worker 另建 VM 后回调主线程注册的闭包），
   `TYPEPHP_THREAD_BOOTSTRAP` 引导也救不回来。要用线程模式，runtime 镜像必须带**源码 + vendor**，
   即放弃「一个 `.bin` 文件部署」的形态，镜像会变大。
2. **线程/master 都没有 WS/SSE/TCP。** 删掉 coroutine 模式，`/ws`、`/events`、9502 TCP 就一起没了（当前两者明确回 501）。

所以「直接改成线程模式、去掉协程 ×4」这一步需要先定：
是接受源码镜像（放弃 AOT），还是保留 AOT master 作生产形态、线程模式只留作性能上限参考。
在这两条定下来之前，`TYPEPHP_SERVER_MODE=thread` 在 AOT 镜像里**不要开**——会崩。

### 17.4 一个已知小问题

源码线程容器的 `/api/test/static` 仍 404：容器 `working_dir=/src`，而静态目录按 `/app/public` 解析。
真要上源码模式，静态根要改成相对 `base_path()`，或把 cwd 固定为镜像内的 `/app`。

## 十八、三个测试接口的基线与被 MySQL 卡住的 `admin`（2026-12-04 夜）

### 18.1 基线（`TYPEPHP_SERVER_MODE=master`，4 worker，wrk 同 netns，`-t2 -c64 -d20s`）

| 接口 | 链路 | 第一轮 | 第二轮 | p50 | p99 |
|---|---|---|---|---|---|
| `/api/test/random` | 路由 → 控制器 → JSON | 65 169 | 67 907 | 0.87–1.00ms | 5.2–17.1ms |
| `/api/test/static` | `sendfile` 直出 615B | 50 296 | 49 868 | 1.16–1.19ms | 4.7–5.4ms |
| `/api/test/admin` | 连接池 → PDO → MySQL 单行 | 11 853 | 11 916 | 4.58–4.90ms | 22.3–26.0ms |

`random` 单请求 14.7µs、`static` 20µs、`admin` 84µs——**`admin` 比纯路由贵 5.7 倍**，且 p99 是 p50 的 5 倍，是典型的排队曲线。

### 18.2 钱花在哪：一次往返，不是 SQL 复杂度

在容器里对同一条物理连接做单线程微基准（每条 2000 次取均值）：

| 语句 | µs/次 |
|---|---|
| `SELECT 1` | 74 |
| `SELECT id,username FROM ... LIMIT 1` | 108 |
| `... ORDER BY RAND() LIMIT 1` | 151 |
| `... WHERE id >= FLOOR(1+RAND()*16) ORDER BY id LIMIT 1` | 144 |

两个结论：

1. **空往返就是 74µs**（docker bridge + MySQL 8 解析），SQL 本身只占 30–77µs；
2. `ORDER BY RAND()` 比等价的点查贵约 40µs，因为它每条请求都建临时表 + filesort（`EXPLAIN` 里 `Using temporary; Using filesort`，表只有 16 行）。

压测中采样（`-c64`）：`app` 135% CPU、`mysql80` 122% CPU，4 核里两个进程一起吃满约 2.5 核——
**MySQL 是并列瓶颈**，继续加 worker 不会让 `admin` 变快。

### 18.3 最终形态：只改 SQL，不做任何结果缓存

| 改动 | 文件 | 效果 |
|---|---|---|
| `ORDER BY RAND()` → 主键区间点查（`WHERE id >= random` + `ORDER BY id LIMIT 1`）；主键上界按 60s TTL 缓存在进程内（只缓存 `MAX(id)` 这个统计量，不缓存行） | `app/Service/AdminRepository.php` | 去掉临时表 + filesort；单请求省 7–40µs，属于「写法正确」而非「性能翻倍」 |

**这个接口的语义固定为「每条请求都真打一次 MySQL」**：不缓存结果、不做整表快照。
理由很直接——它的职责是冒烟「连接池 → PDO → 序列化」整条链路，一旦缓存，
链路里有问题也测不出来。想测缓存收益，请在自己的业务项目里另开接口。

### 18.4 验证：确实是每条请求一次查询

用 MySQL 的 `Questions` 计数器对账（同一 60 秒窗口内，`MAX(id)` 只查一次）：

```
200 次 GET /api/test/admin（全部 200）
Questions 增量 = 205
```

205 ≈ 200 条点查 + 1 次 `SELECT MAX(id)` + 监控连接自身的几条，
可以确认没有发生「缓存吞掉请求」的情况。

无缓存下的吞吐（`-t2 -c64 -d20s`，两轮）：

| 轮次 | QPS | p50 | p90 | p99 |
|---|---|---|---|---|
| 1 | 12 042 | 4.77ms | 15.4ms | 29.5ms |
| 2 | 9 314 | 5.81ms | 17.2ms | 36.9ms |

波动来自宿主机噪声（同期 `random` 也在 ±5% 内晃），中位数按 **11–12k** 记。
它就是这个接口的上限：每条请求一次往返，MySQL 自己吃掉 1.2 核。

### 18.5 顺带测过的方案（已移除，仅留数据参考）

中间试过「整表快照缓存 5 秒」：QPS 66 193 / 69 168、p99 2.7ms，是 5.7 倍，
直接顶到 `random` 的天花板。数据留着，但代码已删——因为它违背了这个接口的冒烟语义。
真实业务里「十几行、只读、允许秒级陈旧」的表（权限、字典、分类、配置）确实该这么做，
TTL 取 1–5 秒，不必上 Redis；那是业务接口的选择，不是骨架测试接口的选择。

### 18.6 结论

- 这个接口慢不是「SQL 写得烂」，是「每条请求都要一次 74µs 的 MySQL 往返」；
  4 核机器上 MySQL 吃 1.2 核、app 吃 1.35 核，两边一起顶住 4 核里的 2.5 核，天花板 ≈ 12k。
- 所以再优化只能动架构（换 unix socket / 同机复用 / 读写分离都改变不了单次往返成本），
  或者改接口语义（缓存）——后者被这一轮的定位明确排除了。
- `ORDER BY RAND()` 这种写法要清掉，但它只占这条链路成本的 1/4，别指望它救吞吐。

复跑命令：

```powershell
$env:TYPEPHP_SERVER_MODE='master'
docker compose up -d --force-recreate app

docker run --rm --network container:typephp-skeleton-app-1 hub.rat.dev/skandyla/wrk:latest `
  -t2 -c64 -d20s --latency http://127.0.0.1:9501/api/test/admin
```

## 十九、删掉「协程 ×4 副本」，唯一形态改为源码 + 线程模式（2026-12-05）

### 19.1 删了什么

| 删除项 | 位置 | 原因 |
|---|---|---|
| 多副本 supervisor（约 200 行：`WORKERS`/`MAX_WORKERS` 推导、崩溃补位、`drain.flag`、`worker-status.json`） | `docker/scripts/runtime-entrypoint.sh` | 线程模式在进程内吃满多核，外面再叠 N 副本就是 N×M 抢同一个端口 |
| `TYPEPHP_SERVER_WORKERS` / `TYPEPHP_SERVER_WORKERS_MAX` / `TYPEPHP_SERVER_MODE` / `TYPEPHP_SKELETON_SERVER_MAX_REQUEST` 等副本相关注入 | `docker-compose.yml` | 单进程形态下没有意义 |
| `App\Server\ThreadHttpServer`（AOT 二进制里的线程入口） | `app/Server/` | AOT + `SWOOLE_THREAD` 必崩（§15.4），留着是死代码 |
| `main.php` 里的 `thread` 分支 | `main.php` | 同上；AOT 产物已不放进运行镜像 |

`Kernel::main` 的协程 serve 仍在 vendor 里（`typephp-skeleton-core`），但本项目不再调用它。

### 19.2 新的运行面

Dockerfile 的 runtime 阶段不再拷贝 AOT 产物，改为带源码：

```
COPY --from=builder /src/app /app/app
COPY --from=builder /src/config /app/config
COPY --from=builder /src/vendor /app/vendor
COPY --from=builder /src/public /app/public
COPY --from=builder /src/docker/thread /app/docker/thread
```

entrypoint 只剩三行有效逻辑：设 `LD_LIBRARY_PATH` → 首参是可执行命令就 `exec -- "$@"` → 否则 `exec php /app/docker/thread/server.php`。
镜像 ENTRYPOINT 不变，`docker compose up -d` 起来就是 4 线程、`THREAD_PORT=9501`。

### 19.3 顺手踩到的两个真 bug

换成源码运行后，容器第一次启动所有请求都是空响应，日志里是：

```
Fatal error: Uncaught Error: Class "App\Controller\IndexController" not found
```

根因不是线程模式，是 **PSR-4 大小写**：目录叫 `app/controller`、`app/middleware`，命名空间是 `App\Controller`、`App\Middleware`。
AOT 靠 tpc 的类表，不看文件名；源码模式走 composer 的 PSR-4 映射，Linux 大小写敏感直接找不到类。
已用 `git mv` 改成 `app/Controller`、`app/Middleware`（Windows 上要分两步：先改 `_tmp` 再改目标名，否则 Git 认为没变化）。

第二个是线程模式特有的：**cwd 是每线程一份**（ZTS 的 virtual cwd 不继承主线程），
`working_dir: /app` 对主线程生效，worker 线程里 `is_file('public/test/demo.html')` 仍为 false，
于是 `/api/test/static` 404。修法是在 `workerStart` 里 `chdir(__DIR__ . '/../..')`，这也是 §17.4 那个「已知小问题」的真正原因。

### 19.4 唯一形态的实测（4 线程，wrk 同 netns，`-t2 -c64 -d20s`）

| 接口 | 第一轮 | 第二轮 | p50 | p99 |
|---|---|---|---|---|
| `/api/test/random` | **165 907** | 151 967 | 0.29–0.31ms | 4.3–5.1ms |
| `/api/test/static` | **93 108** | 90 712 | 0.53–0.56ms | 4.6–4.9ms |
| `/api/test/admin` | 7 831 | 8 013 | 7.6–7.7ms | 16.1–16.7ms |

对照（同机、同参数）：

| 形态 | random | static | admin |
|---|---|---|---|
| 协程 ×4 副本（AOT） | 63 309 | 48 153 | 11 490 |
| AOT master ×4 worker | 71 605 | 50 296 | 11 853 |
| **源码 + 线程 ×4（现在）** | **165 907** | **93 108** | 7 831 |

### 19.5 要认的两个代价

1. **`admin` 反而变慢了**（8.0k vs master 11.9k，p50 7.6ms vs 4.6ms）。
   线程模式下每个线程各自持连接池，4 个池 × 24 上限，对 MySQL 的并发压力更集中；
   而这条链路的成本本来就是一次往返（§18.2），线程化只优化了框架侧那 15µs，帮不上 MySQL。
   要压 DB 接口，仍然要靠 master 形态或减少往返次数。
2. **AOT 单二进制部署没了**，runtime 镜像带 `vendor`（镜像变大），
   并且 WS/SSE/TCP 在这个形态里依旧没有实现（只有协程版有，而协程版已删）——
   这部分能力在 `typephp-skeleton-new` 里由 master 模式的 `WebSocket\Server` 承担。

## 二十、为什么 AOT 二进制进不了线程模式（根因）

### 20.1 一句话

不是配置没开对，是 **Zend 内存管理器的堆归属**：线程模式要求「每线程一份堆」，
而 AOT 产物是按「单 VM、单堆、常驻」编译出来的，跨线程用到主线程分配的结构必然踩堆。

### 20.2 线程模式下 PHP 的真实结构

容器里核对过（`docker exec <app> php -i` / `php --ri swoole`）：

```
Thread Safety => enabled          # ZTS 构建，线程模式的前提
Version => 6.3.0
thread => enabled
coroutine => enabled with boost asm context
pthread_barrier => enabled
```

ZTS 下 ZendMM 的分配器状态是 `ZEND_TLS`（线程局部）：**每个线程有自己的 heap chunk 链表**，
`emalloc` / `efree` / GC 只认当前线程那份堆。Swoole 起 worker 线程时，每个线程要各自
`ts_resource` 初始化一份 Zend VM，然后才开始跑事件循环（epoll）。

### 20.3 AOT 产物做了什么

tpc 编译出的二进制把 libphp 静态链进去，启动时在主线程做一次 embed 式初始化：

- 类表、函数表、op_array 全部注册在这一份 VM 里；
- `on('request')` 的闭包（`zend_closure`）也创建在主线程；
- 之后所有请求复用这份常驻 VM —— 这正是 AOT 快的来源（零编译、零类加载）。

### 20.4 冲突点

线程 worker 回调这个在主线程注册的闭包时：

1. 闭包持有的是主线程 VM 里的 `zend_function` / op_array 指针；
2. 执行时参数、局部变量、返回值分配进**当前线程的堆**；
3. 但函数体、静态变量、常量、类常量仍挂在**主线程的堆**上，引用计数和 GC 跨堆操作；
4. 释放 / 扩容一路走到 `zend_mm_heap corrupted`，然后 SIGSEGV 139。

崩溃点在 `onWorkerStart` 之前就发生——线程刚起来、第一次碰共享的 zend 结构就炸，
所以日志里只有 `listening`，一条 `worker id=` 都打不出来。

加 `TYPEPHP_THREAD_BOOTSTRAP`（线程内重新 require 引导脚本）也无效：
二进制里的 op_array 和类表已经固化在主线程那份 VM 上，源码级引导改不了这个。

### 20.5 两组反证

| 组合 | 结果 | 说明 |
|---|---|---|
| AOT 二进制 + `SWOOLE_THREAD` | `zend_mm_heap corrupted` / 139 | 跨线程复用主线程 VM |
| AOT 二进制 + `SWOOLE_THREAD` + bootstrap | 同样崩 | 引导脚本只动源码层，动不了已固化的类表 |
| AOT 二进制 + fork（master/worker） | 正常，71.6k | fork 出的是独立进程，各自一份完整堆 |
| **源码 + `SWOOLE_THREAD`** | **正常，165.9k / p99 4.3ms** | 每个线程自己 require + 编译，各建一份 VM |

后两条正好把「线程堆」这个变量单独隔离出来：同一份业务代码，只要不跨线程复用 VM 就没事。

### 20.6 要让 AOT 支持线程模式，得改什么

不是 Dockerfile 参数，是 tpc 运行时的改造：

1. 每个线程独立 `php_embed_init`（现在只在主线程初始化一次）；
2. 类表 / 函数表 / op_array 每线程一份，不能是全局静态表；
3. 跨线程不传任何 `zend_string` / `zend_object`，闭包由各线程自行创建；
4. Swoole 侧要支持「embed SAPI 每线程实例化」，目前它默认假设线程自己引导 PHP。

工作量在编译器运行时那一层，属于「给 AOT 产物加 thread-local VM 引导」的工程，
不是开个 `--enable-xxx` 能解决的。

### 20.7 现在的分工（结论）

| 场景 | 形态 | 依据 |
|---|---|---|
| HTTP 服务（本项目） | 源码 + `SWOOLE_THREAD`，每核一线程 + epoll | random 165.9k / static 93.1k，p99 4–5ms（§19.4） |
| 单二进制、多核 | AOT + master/worker（fork） | 71.6k，且 `admin` 11.9k 优于线程模式的 8.0k（§19.5） |
| CLI / 一次性任务 | AOT 二进制 | `doctor` 这类单次执行，不涉及线程 |

一句话：**「每核一线程 + epoll」和「AOT 单二进制」在当前 tpc 版本里不能同时满足**，
要前者就得源码部署，要后者就只能 fork 多进程。

核对命令：

```powershell
docker exec typephp-skeleton-app-1 php -i | Select-String "Thread Safety"
docker exec typephp-skeleton-app-1 php --ri swoole | Select-String "thread|coroutine|Version"
docker logs typephp-skeleton-app-1 2>&1 | Select-String "worker id|listening"
```

## 二十一、参考 typephp-skeleton-new 移植 master/worker（2026-12-05）

### 21.1 结论先行

把 `typephp-skeleton-new` 的 master/worker 实现整体搬过来后，本项目现在有**两个可切换形态**：

| 形态 | 开关 | random | static | admin |
|---|---|---|---|---|
| **master（默认）** | `TYPEPHP_SERVER_MODE=master` | **131 647 / 147 128** | **73 530 / 82 785** | **14 374 / 13 918** |
| thread | `TYPEPHP_SERVER_MODE=thread` | 165 907 / 151 967 | 93 108 / 90 712 | 7 831 / 8 013 |
| （历史）AOT master | — | 71 605 | 50 296 | 11 853 |

意外收获：**源码模式的 master 比原来的 AOT master 快近一倍**（random 131–147k vs 71.6k），
`admin` 也从 11.9k 提到 14.0k。初步判断是 AOT embed 层的跨边界调用 + 没有 opcache 共享，
没有深入归因；但这意味着「为了性能保留 AOT」的理由已经不成立。

### 21.2 移植清单

| 文件 | 来源 | 说明 |
|---|---|---|
| `app/Server/MasterHttpServer.php` | new（400 行，替换旧 195 行版） | worker_num auto、dispatch_mode、WS/SSE/TCP 装配、每 worker 定时器、`max_wait_time` |
| `app/Server/MasterWebSocketListener.php` | new | `Swoole\WebSocket\Server` 的 onOpen/onMessage/onClose + 心跳 |
| `app/Server/MasterWebSocketConnection.php` | new | 用 `Server::push($fd)` 写帧 |
| `app/Server/MasterTcpListener.php` | new | `addListener` 独立 TCP 端口 |
| `vendor/typephp-skeleton-core/kernel/src/Kernel.php` | new | `serverMode()` 分派：非 coroutine 走 `MasterHttpServer::run()` |
| `vendor/typephp-skeleton-core/server/src/Timer/TimerService.php`、`TimerTask.php` | new | master 模式的每 worker 定时器 |
| `support/WorkerStatus.php` | new | `/doctor` 的 workers 字段来源，新增 `write()` |
| `config/Server.php` | new | 新增 `MODE='master'`、`MASTER_MAX_WAIT_TIME=3` |

第一方组件全量对比结果：`vendor/typephp-skeleton-core` 共 0 处剩余差异，迁移后与 new 同源。

### 21.3 运行面

新增 `docker/serve.php` 作为源码模式统一入口：

```php
$mode = getenv('TYPEPHP_SERVER_MODE') ?: 'master';
if ($mode === 'thread') { require __DIR__ . '/thread/server.php'; return; }
\TypePhpSkeleton\Kernel\Kernel::main(2, ['serve-entry', 'serve']);
```

- Dockerfile 的 runtime 阶段补拷 `support/`（`WorkerStatus` 在这里，漏了会 `Class not found`）
- compose 恢复三项：`TYPEPHP_SKELETON_SERVER_LISTEN_PORT=9501`（否则监听 8080）、
  `TYPEPHP_SKELETON_SERVER_MAX_REQUEST=20000000`（20 万在 60k QPS 下三秒就回收一次，p99 直接爆）、
  `TYPEPHP_SERVER_MODE=master`

### 21.4 移植时踩的四个坑

1. **镜像缺 `support/`**：`MasterHttpServer::writeStatus()` 调 `Support\WorkerStatus`，Dockerfile 只拷了 app/config/vendor/public/docker → `Class "Support\WorkerStatus" not found`。
2. **`WorkerStatus::write()` 不存在**：旧版只有读写别的字段，方法签名不同 → `Call to undefined method`。
3. **监听端口变 8080**：`Config\Server::LISTEN_PORT` 默认 8080，AOT 时代靠 compose 注入的 `TYPEPHP_SKELETON_SERVER_LISTEN_PORT` 对齐到 9501，移植时把这行删了 → 容器内 9501 直接 connection refused。
4. **`max_request` 回到 20 万**：同上，注入项被删后走默认值，压测时每 worker 三秒回收一次，p99 会被连接重置拉爆。

### 21.5 功能验证

```bash
curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:9501/api/test/random     # 200
curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:9501/api/test/static     # 200
curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:9501/api/test/admin      # 200
curl -s -m 3 -o /dev/null -w "%{http_code} %{content_type}" http://127.0.0.1:9501/events
# 200 text/event-stream; charset=utf-8
```

WS 需要在协程里用 Swoole 客户端握手：

```php
Swoole\Coroutine\run(function () {
    $c = new Swoole\Coroutine\Http\Client('127.0.0.1', 9501);
    var_dump($c->upgrade('/ws'));      // true，状态码 101
    $c->push('hello');
    echo $c->recv(2)->data;            // {"type":"welcome","id":"393","pid":11,...}
});
```

启动日志确认四条通道都在：

```
serve: listening on 0.0.0.0:9501 (Swoole master/worker, master pid: 7, worker_num: 4,
  max_request: 20000000, max_coroutine: 200000, max_wait_time: 3s, reuse_port: off, ws: /ws, sse: /events)
```

### 21.6 怎么选

- **默认 master**：吞吐 131–147k、`admin` 最好（14k）、WS/SSE/TCP 全在，单进程 4 worker，运维最简单。
- **thread**：`random`/`static` 再快 15–25%，但 `admin` 掉到 8k，且没有 WS/SSE/TCP；只在纯计算型接口上值得切。
- 两者共用同一份源码镜像，`TYPEPHP_SERVER_MODE` 一个环境变量切换，不需要重新构建。

## 二十二、删掉所有非 master/worker 的东西（2026-12-05）

master/worker 成为唯一形态后，围绕另外两条路（协程多副本、Swoole 6 线程 + AOT）的代码全部删除。
仓库里现在只剩一条运行链路：`docker/serve.php → Kernel::serve() → MasterHttpServer::run()`。

### 22.1 删了什么

| 类别 | 删除内容 |
|---|---|
| 线程模式 | `docker/thread/`（独立 compose + 线程入口）、`docker/serve.php` 里的 `TYPEPHP_SERVER_MODE=thread` 分支、compose 的 `THREAD_PORT` / `TYPEPHP_SERVER_MODE` |
| 协程多副本 | `docker/entrypoint.sh`（约 260 行 supervisor：补位、崩溃预算、reuseport、drain 标记） |
| AOT 编译链 | `Dockerfile` 的 toolchain / builder 两个阶段、`docker/scripts/{build-php,build-phpx,build-phpy,install-tpc,enable-extensions,extension-mode,toolchain-entrypoint}.sh`、`project.yml`、`main.php` |
| AOT 运行面 | `docker/app-static/`、`docker/builder/`、`docker/builder-static/`、`docker/aot-spike/`、`docker/fixtures/`、`docker/swoole-demo/`、`docker/conf.d/10-opcache.ini` |
| AOT 语言级门禁 | `support/AotCompat.php`、`tests/AotCompatTest.php`、`/doctor?aot=1`、`/api/test/aot`、自检第 10 项、CI 里的 `aot` job |
| 相关脚本 | `gate.ps1` 的 `-SkipAot` 与 AOT 编译步骤；`accept.ps1` 的 AOT 措辞与旧镜像名 |

### 22.2 镜像变成什么样

`Dockerfile` 只剩一个 runtime 阶段：

```dockerfile
FROM phpswoole/swoole:6.3-php8.4@sha256:880cb...
COPY app config support vendor public composer.json docker/serve.php ...
```

- PHP / Swoole / opcache / pdo_mysql / redis 全部由官方镜像提供，不再自编 PHP ZTS+embed；
- vendor 随仓库提交，直接拷进镜像，不再构建期 `composer install`；
- **构建时间 9.6 秒**（原 toolchain 首次约 1 小时，有缓存也要几分钟），镜像 893MB。

### 22.3 精简后实测

环境：4 vCPU Docker VM，wrk `-t2 -c64 -d20s`，两轮。

| 接口 | 精简前（源码 master） | 精简后（官方镜像源码 master） |
|---|---|---|
| random | 131 647 / 147 128 | **163 693 / 150 760** |
| static | 73 530 / 82 785 | **89 339 / 76 821** |
| admin | 14 374 / 13 918 | 13 587 / 13 406 |

random/static 略快（官方镜像的 PHP 8.4.28 + opcache 配置更贴近生产），admin 在误差内。
四通道复验：`/doctor` 200、三接口 200、`/events` 200 `text/event-stream`、`/ws` 101 + welcome 帧。

### 22.4 顺带修掉的两个遗留问题

1. **`server.mode` / `server.master_max_wait_time` 未注册**：Kernel 的 `serverMode()` 和
   `MasterHttpServer` 读这两个键，但 `vendor/typephp-skeleton-core/config/src/Registry.php`
   里没有对应项，`generate.php --check` 直接 FAIL。两行补进 Registry（映射到 `Config\Server` 常量）。
2. **自检步骤编号**：删掉 AOT 探针后 11~21 顺序前移，注释与输出保持对齐（23 项全绿）。

### 22.5 现在的仓库边界

- 想要「换 worker 数 / 端口 / max_request」：改 compose 环境变量，`up -d` 即生效；
- 想要「加业务路由 / 控制器 / 定时器」：`Config\Route` + `App\Controller` + `App\Timer`，Wire 生成后提交；
- 想要「回滚到别的进程模型」：仓库里已经没有那条路，只能从 `31cb44f`、`b334716` 之前的提交里取。

## 二十三、把 AOT 二进制链以「可选」形式接回来（2026-12-05）

上一节把 AOT 全删了，但实际仍需要「能编出单个可执行文件」。这一节把它作为**独立可选链**接回来，
默认运行形态不变（源码 + master/worker）。

### 23.1 现在的四个 Docker target

| target | 用途 | 构建成本 |
|---|---|---|
| `toolchain` | PHP ZTS+embed、PHPX、phpy、tpc | 首次约 1 小时，之后命中缓存 |
| `builder` | composer install + tpc 编译，产物 `/out/typephp-app` | 命中 toolchain 缓存后约 44s |
| `runtime`（默认） | 源码 + Swoole 官方镜像，master/worker | **约 10s** |
| `runtime-aot` | 私有 PHP + AOT 二进制 | 命中 toolchain 缓存后约 55s |

compose 里对应四个服务：`app`（默认）、`dist`（只产二进制）、`app-aot`（跑二进制）、`toolchain`。

### 23.2 用法

```powershell
# 1) 编出二进制 → ./dist/typephp-app（5.8MB）
docker compose --profile aot run --rm dist

# 2) 跑二进制（宿主机 9503 → 容器 9501）
docker compose --profile aot up -d app-aot

# 3) 只想要编译器镜像，交互跑 tpc
docker compose --profile toolchain run --rm toolchain tpc --version
```

`main.php` 重新出现，是 tpc 的 bin 模式入口（必须有全局 `main(int $argc, array $argv)`），
内部只有一行 `Kernel::main($argc, $argv)`；`project.yml` 的 sources 覆盖
`vendor/typephp-skeleton-core`、`support`、`config`、`app`、`main.php`。

### 23.3 二进制形态实测

容器 `typephp-skeleton-app-aot-1`（9503 → 9501），`php` 报 `8.4.27 / sapi=embed`，
四通道复验：`/doctor` 200、三接口 200、`/events` 200 `text/event-stream`、`/ws` 101 + welcome 帧。

压测（wrk `-t2 -c64 -d20s`，两轮，压的时候另一个容器停掉）：

| 接口 | 源码 master | AOT master |
|---|---|---|
| random | 163 693 / 150 760 | 64 651 / 64 071 |
| static | 89 339 / 76 821 | 42 443 / 47 098 |
| admin | 13 587 / 13 406 | 11 225 / 11 124 |

**AOT 的 random 只有源码的 40% 左右**，与 §十七、§二十 的结论一致：embed SAPI 的跨边界调用
+ 没有 opcache 共享，抵消了「编译成机器码」的收益；`admin` 因为瓶颈在 MySQL，差距最小。

### 23.4 什么时候用哪个

- **默认用 `app`（源码）**：吞吐最高、构建 10 秒、热改代码只重建镜像，不做 AOT。
- **要交付单文件时用 `dist`**：产物 5.8MB，运行镜像自带 PHP，不依赖宿主环境；适合分发/离线部署。
- AOT 二进制**不能**进 Swoole 6 线程模式（`zend_mm_heap corrupted`，见 §二十），只能 master/worker。

## 二十四、AOT 运行镜像瘦身：1.13GB → 210MB（2026-12-05）

### 24.1 原来的钱花在哪

| 组成 | 大小 | 是否必要 |
|---|---|---|
| `phpswoole/swoole:6.3-php8.4` 基础层 | 844MB | 否——里面那套 `/usr/local` PHP 8.4 AOT 完全不用 |
| `/opt/php/bin/php` | 58MB | 否——entrypoint 只设 `LD_LIBRARY_PATH`，二进制自己链 `libphp.so` |
| `/opt/php/lib` | 128MB | 部分——`libphp.so` 55M、`swoole.so` 61M（未剥符号）、`opcache.so` 5.8M（embed 下无用） |
| 二进制 + `libphpx.so` | 7MB | 是 |

### 24.2 改法

1. **换基础镜像**：`runtime-aot` 从 `SWOOLE_IMAGE` 改成 `debian:trixie-slim`（74MB），由 `ARG AOT_BASE_IMAGE` 控制。
   必须和 `SWOOLE_IMAGE` 同发行版（当前都是 Debian 13 trixie），否则 glibc/openssl/curl 的符号版本对不上。
2. **依赖包按实测推导**，不靠猜：在旧容器里对 `typephp-app`、`libphp.so`、`libphpx.so`、所有扩展 `.so` 跑
   `ldd` → `readlink -f` → `dpkg -S`，得到 trixie 的 t64 包名清单（`libcurl4t64`、`libssl3t64`、
   `libreadline8t64`、`libpsl5t64`、`libssh2-1t64`、`libgnutls30t64`、`libnettle8t64` 等 39 个）。
   final 阶段仍保留 `ldd | grep "not found"` 断言，缺包直接构建失败，不会带病出镜像。
3. **新增 `phpslim` 中间阶段**：单独一层做裁剪，因为 `strip` 需要 binutils，放在 final 里装完再删会在层里留垃圾。
   这一层删 `build/`、头文件、`opcache.so` 与 `10-opcache.ini`、phpy 的 ini，并对所有 `.so` 执行
   `strip --strip-unneeded`，然后写入精简版 `php.ini`。
4. final 阶段只 `COPY --from=phpslim /opt/php/lib` 和 `/opt/phpx/lib`，不再拷 `/opt/php/bin`。

### 24.3 结果

| 指标 | 改前 | 改后 |
|---|---|---|
| 镜像大小 | 1.13GB | **210MB**（−81%） |
| `/opt/php/lib` | 128MB | 24MB |
| `/opt/php/bin` | 58MB | 不存在 |
| 扩展目录 | opcache + redis + swoole | redis + swoole |
| 构建时间（命中原缓存） | 1.9s | 37s（apt 下载依赖） |
| 容器内存（8 worker 空载） | 19~28MB | 28.6MB |

回归：`/doctor` 200（`8.4.27 / sapi=embed / workers:8 alive:8`）、三测试接口 200、`/events` 收到 `: connected`、
`scripts/ws-client.php` 全通（upgrade / welcome / ping-pong / whoami / echo / close）。
8 vCPU 下 AOT `random` = **109 027 req/s**（`wrk -t2 -c64 -d10s`，99% 3.39ms），比 4 vCPU 时代的 64.6k 提升 69%。

### 24.4 还没动的

- `typephp-skeleton-dist:latest` 仍是 1.97GB（builder 阶段产物镜像）。它只在编译时用，可以换成
  `docker buildx build --target builder --output type=local,dest=dist` 直接导出二进制，不落镜像，省 2GB 磁盘。
- 源码形态 `typephp-skeleton:latest` 仍是 893MB，基础镜像占 844MB，除换 Alpine 外没有别的空间（收益低、musl 风险高）。

## 二十五、toolchain 改用官方镜像自带的 libphp.so（2026-12-06）

`Dockerfile` 第 1 ~ 148 行换成 swoole/docker-swoole `dockerfiles/6.3.0/php8.4/cli/Dockerfile` 原文
（`php:8.4.28-cli` 起编，rootfilesystem 已 vendored 到 `docker/swoole-rootfs/`），AOT 工具链按官方文档重写。

### 25.1 关键发现：不用自编 PHP

`php:8.4.28-cli` 的 `configure` 选项里本来就带 `--enable-embed`，镜像里三件套齐全：

```
/usr/local/bin/php            /usr/local/bin/php-config       /usr/local/lib/libphp.so (20MB)
```

而 <https://www.swoole.com/aot/zh/docs/composer> 写明：`$PHP_HOME` 下这三样都在时，`tpc.php`
**直接进入项目编译**，不下载 PHP 源码、也不构建 PHPX。所以：

| 项 | 旧做法 | 现做法 |
|---|---|---|
| PHP | `build-php.sh` 自编 ZTS+embed 8.4.27（约 10 分钟） | 直接用镜像自带的 8.4.28 NTS |
| tpc | 下载预编译自举二进制 `tpc` + `TPC_SHA256_*` | `composer global require swoole/typephp:0.10.1` |
| phpx | `build-phpx.sh` 拉固定 commit 构建 | 用 composer 依赖里的 `swoole/phpx`，CMake 参数照文档 |
| phpy | `build-phpy.sh`（只为 tpc 服务） | 不再需要 |
| `PHP_HOME` | `/opt/php` | `/usr/local` |

`libphpx.so` 仍现编，CMake 参数与并行数照文档「手工构建 PHPX」：`-DCMAKE_BUILD_TYPE=Release`、
`-DBUILD_TESTS=OFF`、`-Dphp_dir=$PHP_HOME`、`--parallel min(CPU,8)`。旧文件里的 `-DBUILD_EXT=OFF`
删掉了——phpx 的 `CMakeLists.txt` 没有这个 option，传了只是未使用变量。

### 25.2 实测（本机 4 vCPU Docker VM）

| target | 结果 |
|---|---|
| `toolchain` | 5m15s 全冷构建（含 Swoole 6.3 编译 + `libphpx.so` + hello 冒烟） |
| `builder` | 42s，173 个 C++ 文件 / 26s 完成链接，产物 `/out/typephp-app` **6.0MB** |
| `runtime-aot` | **212MB**，`/doctor` 200（`8.4.28 / sapi=embed / workers:4`）、`/api/test/random` 200 |
| `runtime`（默认） | 906MB，`/doctor` 200（`8.4.28 / sapi=cli / workers:4`） |
| `docker compose --profile aot run --rm dist` | `./dist/typephp-app` 5.8MB |

`runtime-aot` 的 `ldd` 断言新增 4 个真实依赖：`libargon2-1`（libphp 的 password_argon2）、
`libpq5`（Swoole pgsql）、`libodbc2`（swoole-odbc）、`libc-ares2`（swoole-cares）。
旧清单没有它们是因为旧版 Swoole 编法不同，缺了会构建失败——这条断言保留。

### 25.3 顺带的变化

- `pcntl` 由 toolchain 阶段 `docker-php-ext-install` 补上（官方镜像默认没有，而 `project.yml`
  的 `ext-deps` 要求它）；`libphpx.so` 的构建不依赖它，`project.yml` 的校验依赖它。
- 只拷 `docker/conf.d/99-typephp.ini`，不再拷 `10-opcache.ini`：官方镜像已有
  `docker-php-ext-opcache.ini`，重复 `zend_extension` 会报 already loaded。
- `docker/scripts/aot-entrypoint.sh` 的 `LD_LIBRARY_PATH` 从 `/opt/php/lib` 改为 `/usr/local/lib`
  （产物本身带 `-Wl,-rpath`，这行只是兜底）。
- `docker/scripts/{build-php,build-phpx,build-phpy,install-tpc,enable-extensions,extension-mode}.sh`
  已不再被 Dockerfile 引用，可以删。
- `docker-compose.yml` 的 `MAKE_JOBS` / `TYPEPHP_EXTENSIONS` 构建参数现在无效（扩展改为用镜像自带的）。

## 二十六、运行面收敛成「只有二进制」（2026-12-06）

上一节的 runtime 还是「源码 + vendor + `php serve.php`」。按 <https://www.swoole.com/aot/zh/docs/compile>
的 `tpc project.yml -O2` 统一后，源码形态整条删掉：

| 改动 | 说明 |
|---|---|
| `ADD --checksum=sha256:…` | 三行都去掉校验（换 Swoole/PECL 版本时不用同步改摘要） |
| `runtime` 阶段 | 不再 `COPY app/ config/ support/ vendor/ public/ composer.json docker/serve.php`，只剩二进制 + `public/` |
| `runtime-aot` | 降级成 `FROM runtime AS runtime-aot` 的别名，供 compose 的 `app-aot` 沿用名字 |
| `builder` | `tpc "${TPC_INPUT}" ${TPC_ARGS} -o /out/${APP_BINARY}`，即 `tpc project.yml -O2` |
| compose `app` | 加 `command: ["serve"]`（二进制无参只打印 help）；去掉失效的 `MAKE_JOBS`/`TYPEPHP_EXTENSIONS` |
| compose `toolchain` | 去掉两个失效的 build args |

### 26.1 实测（全量重建后）

| 项 | 结果 |
|---|---|
| `docker compose build`（4 个服务） | 1m42s（缓存命中 toolchain） |
| `typephp-skeleton:latest`（默认 app） | **212MB**，`/app` 里只有 `typephp-app`、`public/`、`runtime/`；无 php CLI、无 vendor、无源码 |
| `up -d app` → `:9501/doctor` | 200，`8.4.28 / sapi=embed / workers:8 alive:8` |
| `app-aot` → `:9503/api/test/random` | 200 |
| `dist` | `./dist/typephp-app` 5.8MB |

### 26.2 composer require swoole/typephp 要不要装

要装——`tpc.php` 就是这个包提供的。但装在哪儿有两条路，两条都实测过：

| 方式 | 命令 | 结果 |
|---|---|---|
| 全局（当前用法） | `composer global require swoole/typephp:0.10.1` + `tpc project.yml -O2` | 通过；`/opt/tpc/vendor/bin/tpc.php` 即编译器 |
| 项目级（文档推荐给团队项目） | `composer require --dev swoole/typephp:^0.10` + `vendor/bin/tpc.php project.yml -O2` | **也通过**（173 文件，产物 6.0MB），但要求 builder 不能用 `composer install --no-dev`，且宿主 `composer.lock` 必须先同步，否则镜像里 install 会因 lock 不一致失败 |

当前 Dockerfile 取全局 + `TYPEPHP_VERSION` 钉版本：builder 保持 `--no-dev`，也不动项目的
`composer.json`/`composer.lock`。要换成项目级，改三处：composer.json 加 `require-dev`、
builder 的 `COMPOSER_FLAGS` 去掉 `--no-dev`、编译命令换 `vendor/bin/tpc.php`。

> 该结论已被 §二十七 推翻：最终采用**项目级**安装，全局安装整段删除。

### 26.3 现在没人引用的文件

`docker/serve.php`、`docker/scripts/runtime-entrypoint.sh`、`docker/conf.d/10-opcache.ini`
（以及 §25.3 列的 `build-php*.sh` 等）都不再被 Dockerfile 引用，可删；`main.php`、`project.yml`
仍在用（tpc 的入口）。

## 二十七、编译器改为项目级 dev 依赖（2026-12-06）

§二十六 用的是 `composer global require swoole/typephp`，编译器在 `/opt/tpc`，与项目依赖脱钩，
版本靠 `ARG TYPEPHP_VERSION` 手写。改成文档给的那条路：

```bash
composer require --dev swoole/typephp:^0.10     # 版本由 composer.lock 固定
php vendor/bin/tpc.php project.yml -O2
```

### 27.1 改了哪些地方

| 位置 | 改动 |
|---|---|
| `composer.json` | `require-dev` 增加 `swoole/typephp: ^0.10` |
| `composer.lock` | 新增 6 个包（typephp、phpx、league/climate、seld/cli-prompt、marcj/topsort、ajaxray/ansikit + symfony/yaml、var-dumper），共 +628 行，**现有依赖没有任何重解析** |
| Dockerfile A3 | 全局装 typephp 整段删除，改为「临时空项目里 require `swoole/phpx` 取 C++ 源码」 |
| Dockerfile A4 | libphpx.so 源码改从 `/tmp/phpx-src/vendor/swoole/phpx` 取，版本写进 `/opt/phpx/.phpx-version`，用完删临时目录 |
| Dockerfile builder | `COMPOSER_FLAGS` 去掉 `--no-dev`（否则没有 `vendor/bin/tpc.php`）；编译命令 `tpc` → `php vendor/bin/tpc.php`；hello 冒烟从 toolchain 挪到 builder（B2） |
| Dockerfile builder B1 | 新增 phpx 版本比对：项目 vendor 的 `swoole/phpx` 与镜像里编 libphpx 用的版本必须一致，否则直接失败并提示改 `PHPX_VERSION` |
| compose toolchain | `typephp-toolchain:0.10.1` → `typephp-toolchain:latest`（版本不再由镜像 tag 表示） |
| `toolchain-entrypoint.sh` | 不再假设镜像里有 `tpc`：发现 `./vendor/bin/tpc.php` 就在 `/tmp/tpc-bin` 造个 shim 接进 PATH；没有则提示 `composer require --dev swoole/typephp` |

`ARG TYPEPHP_VERSION` 已删除；保留 `ARG PHPX_VERSION=2.9.8`（只是 C++ 源码版本，无法从项目
composer.json 里读——那是 builder 阶段、toolchain 之后的事）。这里的漂移由 B1 的比对拦住。

### 27.2 为什么 builder 必须带 dev 依赖

`vendor/bin/tpc.php` 属于 `require-dev`，`composer install --no-dev` 不会生成它，编译器直接消失。
代价是 builder 层里多装 phpunit / php-cs-fixer（约几十 MB），但这层不进最终镜像，只影响构建时间。

### 27.3 实测

| 项 | 结果 |
|---|---|
| `composer require --dev swoole/typephp:^0.10`（PHP 8.4.28 容器内） | 装到 v0.10.1，`vendor/bin/tpc.php` 落地；`bin/tpc` 在包里不存在，composer 会给一条 skipped 警告，无害 |
| 宿主 vendor + 老镜像手工跑 `php vendor/bin/tpc.php project.yml -O2` | 173 文件、30s、产物 5.8MB |
| `docker compose --profile aot --profile toolchain build` 全量 | 1m59s；toolchain 里 phpx 编译 7s；`phpx: 项目 vendor=2.9.8 镜像 libphpx=2.9.8` |
| `up -d app` → `:9501/doctor` | 200，`8.4.28 / sapi=embed / workers:8 alive:8` |
| `app-aot` → `:9503/api/test/random` | 200 |
| `docker compose --profile toolchain run --rm toolchain tpc --version` | `TypePHP Compiler (AOT) v0.10.0`（shim 指向项目 vendor 的 tpc.php） |
| `--profile aot run --rm dist` | `./dist/typephp-app` 5.8MB |
| 镜像体积 | `typephp-skeleton:latest` 212MB、`typephp-skeleton-aot:latest` 212MB、`typephp-toolchain:latest` 1.02GB |

> 212MB 这套运行面已被 §二十八 换掉：现在运行镜像就是 `phpswoole/swoole:6.3-php8.4` 本身（856MB）。

升级 typephp 时只改 `composer.json`（或 `composer update swoole/typephp`）：lock 更新后，
若 swoole/phpx 也跟着换版本，B1 会失败并报出目标版本，把 Dockerfile 的 `PHPX_VERSION` 改成
那个版本、重建 toolchain 即可，编译器与 libphpx 始终成对。

## 二十八、基础镜像直接换成 phpswoole/swoole:6.3-php8.4（2026-12-06）

前两节的做法是「拿 `php:8.4.28-cli` + 官方 docker-swoole 的 Dockerfile 原文，把 Swoole 和 PECL
扩展在构建期重编一遍」。既然官方镜像已经编好了，没必要重来：现在**唯一**基础镜像就是
`phpswoole/swoole:6.3-php8.4`，编译组件叠在它上面，编出来的二进制也在这个镜像里跑。

### 28.1 为什么这个镜像够用（探测结果）

| 需要的东西 | 镜像现状 |
|---|---|
| `/usr/local/lib/libphp.so` | **有**，20MB，configure 里带 `--enable-embed` |
| `php-config` / `/usr/local/include/php` | 有（php:8.4 官方镜像本来就有，dockerswoole 没删） |
| `/usr/src/php.tar.xz` | 有 → `docker-php-source extract` 可用，能补编扩展 |
| composer | `/usr/bin/composer`（官方镜像自带） |
| gcc / g++ / make / autoconf / phpize | 有 |
| gmp/mpfr 头文件 libgmp-dev / libmpfr-dev | 没有（`libgmp.so.10`、`libmpfr.so.6` 运行库有，头文件需装） |
| cmake | 没有（需装） |
| pcntl | **没有**（官方不编） |
| swoole / redis / igbinary / pdo_mysql / sockets / sodium / opcache | 全部已编好并启用 |
| tini / supervisor / autoreload | 有 |
| 发行版 | Debian 13 trixie，PHP 8.4.28（tag 跟版本浮动，digest 见 Dockerfile 顶部） |

关键结论：**libphp.so 与 php-config、头文件同源**，所以 libphpx.so 直接拿镜像的 php-config 编
就能保证 PHP ABI 一致（文档「优先使用已有本地库」），不需要再编 PHP。

### 28.2 结构与体积

| target | 底座 | 加了什么 | 体积 |
|---|---|---|---|
| `toolchain` | `phpswoole/swoole:6.3-php8.4` | cmake+gmp 头文件、pcntl、现编 `libphpx.so` | 1.0GB |
| `builder` | toolchain | composer install + hello 冒烟 + `tpc.php project.yml -O2` | 1.58GB |
| `runtime` | **同一个 `phpswoole/swoole:6.3-php8.4`** | 只搬 pcntl.so + ini、`/opt/phpx/lib`、`/app/typephp-app` + `public/` | **856MB** |
| `runtime-aot` | runtime 别名 | — | 856MB |

运行面比原来的 212MB 大 4 倍，换来的是：PHP CLI、完整扩展、tini/supervisor、curl/ssl/odbc/pgsql
这些运行库全都在，排障可以直接 `docker exec ... php -v` / `composer`，不用另起一个调试容器；
也不再需要维护那份靠 `ldd` 反推出来、缺一个就失败三十多个运行库的 apt 清单。

### 28.3 运行镜像的改动细节

- **pcntl**：toolchain 里 `docker-php-ext-install pcntl`，runtime 把整个
  `/usr/local/lib/php/extensions` 目录从 toolchain 覆盖过来（内容与基础镜像一致，只多一个
  `pcntl.so`），再加一行 `docker-php-ext-pcntl.ini`。目录名带 PHP API 版本号（`no-debug-non-zts-20240924`），
  整目录 COPY 就不必写死它，换 PHP 版本也不用改。
- **opcache**：`rm -f docker-php-ext-opcache.ini`。embed SAPI 下不分配共享内存（docs §二十二），
  AOT 产物也用不到。镜像里 `pcntl=1 opcache=0`。
- **php.ini**：基础镜像只有 `php.ini-production/-development`，没有生效的 `php.ini`。运行期仍写
  `conf.d/99-runtime.ini`（memory_limit、错误进 stderr、zend.assertions=-1）。
- **ENTRYPOINT**：基础镜像是 `tini -s -- /entrypoint.sh`（supervisor 那套）。这里覆盖成
  `tini -s -- /usr/local/bin/entrypoint`（AOT 产物入口），tini 保留做僵尸回收。
- **不再需要的文件**：`docker/swoole-rootfs/`（21 个官方 rootfs 文件，43K）已删——基础镜像直接提供；
  Dockerfile 里那 148 行官方构建原文也整体删掉了。

### 28.4 实测

| 项 | 结果 |
|---|---|
| `docker compose --profile aot --profile toolchain build` 全量 | **1m49s**（pcntl 编 1s，phpx 编 7.9s，项目 173 文件 26s） |
| `phpx: 项目 vendor=2.9.8 镜像 libphpx=2.9.8` | 通过 |
| `up -d app` → `:9501/doctor` | 200，`8.4.28 / sapi=embed / workers:8 alive:8` |
| `app-aot` → `:9503/api/test/random` | 200 |
| 镜像内 `php -r` | `pcntl=1 opcache=0 memory_limit=512M`，`ldd` 无缺失 |
| `--profile aot run --rm dist` | `./dist/typephp-app` 5.8MB |
| `--profile toolchain run --rm toolchain tpc --version` | `TypePHP Compiler (AOT) v0.10.0`（项目 vendor 的 tpc.php） |

构建时间从上一版的 1m59s 降到 1m49s 不是重点（那版已经缓存了 Swoole）；真正的差别是**冷构建**：
原来要下 Swoole 6.3 源码 + 编 igbinary/redis/sockets/pdo_mysql（约 4 分钟），现在这些都在镜像里，
只剩 cmake 装包 + pcntl + phpx + 项目编译。

### 28.5 升级路径

- 换 PHP / Swoole：改 Dockerfile 顶部 `SWOOLE_IMAGE`（可钉 digest，注释里有 `docker inspect` 取法）。
  同一次构建里 libphp.so 与 libphpx.so 必然同源，不会有 ABI 分叉。
- 换编译器：`composer update swoole/typephp`。若 phpx 跟着换版本，builder 的 B1 会报出目标版本，
  改 `PHPX_VERSION` 重建 toolchain 即可。

## 二十九、去掉 hello 冒烟，改成「编译完跑一次真产物」（2026-12-06）

§二十七 在 builder 里加了 B2：先编一个 hello 并执行，用来提前拦住 PHPX/PHP 的 ABI 不合。
换成 §二十八 的单一基础镜像后，这一步的原始动机没有了：

- libphp.so、php-config、头文件、运行镜像全来自同一个 `phpswoole/swoole:6.3-php8.4`，
  libphpx.so 也用镜像自己的 php-config 编，ABI 分叉在结构上不成立；
- phpx 版本漂移仍有 B1 的显式比对兜底。

所以 hello 删掉，改为在编译命令之后直接**无参跑一次真产物**：

```sh
out="$( "/out/${APP_BINARY}" 2>&1 )" || { echo "${out}" >&2; exit 1; }
echo "${out}" | grep -q 'commands: serve'
```

它比 hello 更划算：不额外编译（省 2.6s），验的是交付物本身，并且覆盖的是 hello 唯一还有
价值的那部分——「能链接」不等于「能启动」（rpath 错、dlopen 缺符号都要到运行才暴露）。
无参运行输出 `TypePhpSkeleton v0.1.0 (TypePHP AOT)` + `commands: serve | doctor | help` 并 exit 0。

实测：builder 从 29s 降到 23s（含项目 173 文件编译），`up -d app` 后 `/doctor` 仍返回 200。

## 三十、镜像减半与构建提速（2026-12-06）

§二十八 把运行面定成「基础镜像 + 二进制」后，镜像 844MB。基础镜像为了能编 Swoole/PECL 扩展，
把整套编译工具留在了里面，AOT 产物运行时一点都用不到。这一节把它们删掉，顺带把编译链提速。

### 30.1 为什么要拍平（关键点）

在普通 `FROM` 里 `rm -rf` 只是「在新层里隐藏」，旧层的字节仍随镜像分发，`docker images` 不会变小。
所以剪裁必须是两步：

```dockerfile
FROM ${SWOOLE_IMAGE} AS runtime-full     # 原样 + 编译产物（排障用，854MB）
FROM runtime-full  AS runtime-pruned    # USER root + apt purge + rm -rf（约 388MB 树）
FROM scratch       AS runtime           # COPY --from=runtime-pruned / /  ← 删掉的字节真正消失
```

`COPY --from` 只搬文件不搬元数据，所以 `ENV / USER / WORKDIR / EXPOSE / STOPSIGNAL / ENTRYPOINT`
必须在最后这个 stage 重新声明；`/etc/passwd` 里有 typephp，`USER typephp` 才能解析。
空目录会被 COPY 丢掉，`/tmp`、`/var/tmp`、`/run` 用 `.keep` 占位保住（`/proc`、`/dev` 由容器运行时挂）。

### 30.2 删掉的东西（都在运行期无用）

| 项 | 省 |
|---|---|
| gcc / g++ / cpp / binutils / dpkg-dev / autoconf / make / pkg-config | `/usr/libexec/gcc` 101MB + `/usr/lib/gcc` 26MB + binutils |
| gcc 的 sanitizer 运行库 `libasan8 / libtsan2 / libubsan1 / libhwasan0 / liblsan0` | 约 28MB |
| python3 / python3.13 / supervisor / inotify-tools（基础镜像用它们跑 `entrypoint.sh`，我们不用） | 约 30MB |
| `/usr/src`（PHP 源码包）、`/usr/local/include`（PHP 头文件） | 22MB |
| `phpize` / `php-config` | — |
| `php-cgi` / `phpdbg` | 各 21MB |
| composer（`/usr/bin/composer` 与 `/usr/local/bin/composer`） | 4MB |
| `php.ini-production` / `php.ini-development`、`/usr/share/doc`、`/usr/share/man` | 4MB |

**保留**：`php` CLI（21MB，排障要用）、`libphp.so`、全部扩展、`tini`、`/usr/share/perl` 与
`libperl5.40`（49MB，`dpkg`/`apt` 依赖它，删了容器里就装不了任何东西）。要再省 49MB 可以连 perl
一起删，代价是 `apt` 彻底不可用。

### 30.3 编译链提速

| 改动 | 效果 |
|---|---|
| T1 的 apt 挂 `cache mount`（`/var/lib/apt/lists`、`/var/cache/apt`），不再 `rm -rf lists` | 索引与 .deb 不进镜像层，重建不重新下载 |
| B2 的 `tpc` 挂 `cache mount` 到 `/src/build` | 改一个文件重建：**25.6s → 7.0s**（170/173 命中 `[cache]`，只重编变动文件 + 链接） |
| 编译加 `--no-progress` | 日志干净，少几千行 |
| 产物 `strip --strip-unneeded` | 5.7MB → **5.0MB** |

tpc 的 C++ 缓存本来就在 `<项目>/build`，挂上去即可跨构建复用；缓存不进镜像层（`.dockerignore`
也早就排除了 `build/`）。

### 30.4 实测

| 项 | 结果 |
|---|---|
| `typephp-skeleton:latest`（默认，剪裁） | **399MB**（844 → 399，-53%） |
| `typephp-skeleton-aot:latest` | 399MB |
| `typephp-skeleton-full:latest`（debug profile，未剪裁） | 854MB |
| `typephp-skeleton-dist:latest`（builder，只导出二进制） | 1.31GB |
| 剪裁镜像内 | `php -v` 正常、39 个扩展、`gcc/composer/phpize/php-cgi/phpdbg` 全部不存在、`tini` 在 |
| `:9501/doctor` | 200，`sapi=embed / workers:8 alive:8` |
| `:9501/api/test/static` | 200（`/app/public` 在） |
| `:9503/api/test/random`（app-aot） | 200 |
| `:9505/doctor`（app-full，debug profile） | 200，容器里 `gcc`、`composer` 都在 |
| 改 1 个文件重建 | 24s（含 COPY/导出），其中编译 7.0s |

### 30.5 compose 侧

- 新增 `app-full`（profile `debug`，宿主 9505）：跑未剪裁的 `runtime-full`，剪裁镜像里出问题时用它排查。
- `app` / `app-aot` / `app-full` 的环境变量抽成 `x-app-env` 锚点，避免三处漂移。

`dist` 那 1.31GB 是 builder 镜像落在本地镜像库（导出二进制用的中间产物），交付无关；
嫌占空间可以 `docker image rm typephp-skeleton-dist:latest`，下次 `--profile aot run --rm dist` 再重建。

## 三十一、dist 改为现场编译 `tpc project.yml -O2`（2026-12-06）

§三十 之前的 `dist` 服务是「从 builder 镜像里 cp 产物」：

```yaml
entrypoint: ["/bin/sh", "-c"]
command: ["mkdir -p /dist && cp /out/typephp-app /dist/typephp-app"]
volumes: ["./dist:/dist"]
```

问题在于 `docker compose run` **不会自动重建镜像**（只有 `up --build` / `build` 才会）。
镜像已经存在时，`run --rm dist` 直接把旧层里那个二进制复制出来，源码改了也看不出来。

实测证据：把 `project.yml` 的 `version: 0.1.0` 改成 `0.1.9`，不重建镜像直接 `run --rm dist`：

```
dist/typephp-app  5.1M
grep 0.1.9 → 0 次    grep 0.1.0 → 4 次      ← 导出的仍是旧版本
```

### 31.1 改法

`dist` 改成在容器里现场执行文档那条命令，源码走挂载卷，镜像只是编译器底座：

```yaml
dist:
  profiles: ["aot"]
  image: ${TYPEPHP_TOOLCHAIN_IMAGE:-typephp-toolchain:latest}   # 与 toolchain 共用同一镜像
  build: {context: ., target: toolchain}
  working_dir: /src
  volumes: ["${SRC:-.}:/src"]
  command:
    - tpc
    - ${TPC_INPUT:-project.yml}
    - ${TPC_ARGS:--O2}
    - --no-progress
    - -o
    - dist/${APP_BINARY:-typephp-app}
```

- `tpc` 由 `toolchain-entrypoint.sh` 从挂载目录的 `vendor/bin/tpc.php` 接进 PATH（不做全局安装）；
- 产物写到 `/src/dist/`，即宿主 `./dist/typephp-app`；
- C++ 中间产物落在宿主 `./build`（`project.yml` 的 `build-dir`），第二次编译只重编改动文件；
- 不再单独占一个 1.3GB 的 `typephp-skeleton-dist` 镜像 —— 与 `toolchain` 共用 `typephp-toolchain:latest`（946MB），旧的 `typephp-skeleton-dist:latest` 已删。

### 31.2 实测

| 项 | 结果 |
|---|---|
| 改 `version` 为 0.1.9 → `run --rm dist` | 产物含 `0.1.9`（1 处），不含旧版本 → 跟随源码 |
| 还原 0.1.0 → 再跑 | 产物含 `0.1.0`（4 处），无 `0.1.9` |
| 冷编（宿主 `./build` 为空） | 34.2s，173 文件 |
| 热编（`./build` 已存在） | **9.4s** |
| `app`（镜像内编译那条路） | 不受影响：`docker compose build app` 后 `/doctor` 200，`sapi=embed / workers:8 alive:8` |
| `app-aot` | `:9503/api/test/random` 200 |

镜像维度不变：`app` 里的二进制仍是 builder 阶段用同一条 `tpc project.yml -O2` 编好并 `strip` 过的；
`dist` 只是把同一条命令搬到运行时跑，方便"改代码→立刻要一个二进制"。

### 31.3 两条需要注意的地方

1. `dist` 用宿主 `vendor/`：`vendor/bin/tpc.php` 必须在（`composer install` 过）。缺失时入口脚本
   会直接报「找不到编译器 tpc：项目需要装一次 `composer require --dev swoole/typephp`」。
   旧做法靠镜像构建期 `composer install`，新做法不再依赖镜像是否重建。
2. `dist` 产物没有 `strip`（tpc 无该选项，入口脚本的 `tpc` 分支还负责把 root 文件 chown 回宿主，
   换成 `sh -c` 就丢掉这一步）：6.0MB vs 镜像内 5.0MB，只是调试符号，功能一致。
   要等大就 `strip --strip-unneeded dist/typephp-app`。

## 三十二、怎么跑，以及三份 `typephp-app` 的关系（2026-12-06）

### 32.1 命令

| 目的 | 命令 |
|---|---|
| 起默认服务（宿主 9501） | `docker compose up -d --build` |
| 只为要一个二进制（→ `./dist/typephp-app`） | `docker compose --profile aot run --rm dist` |
| 再起一套（宿主 9503，跑镜像内那份） | `docker compose --profile aot up -d app-aot` |
| 交互式编译 / 排障底座 | `docker compose --profile toolchain run --rm toolchain tpc --version` |
| 未剪裁镜像排障（宿主 9505） | `docker compose --profile debug up -d app-full` |

`docker compose up -d` 不带源码内容变更检测：镜像已存在就**不重建**，容器里跑的还是旧二进制。
实测（把 `config/App.php` 的 `VERSION` 从 0.1.0 改成 0.1.9）：

```
docker compose up -d           → /doctor  "version":"0.1.0"   ← 旧
docker compose up -d --build   → /doctor  "version":"0.1.9"   ← 新
```

所以改完 PHP 源码一定带 `--build`（或用 `docker compose build app && docker compose up -d`）。

### 32.2 三份 `typephp-app`

| 位置 | 谁产出 | 大小 | 什么时候被替换 |
|---|---|---|---|
| `/out/typephp-app`（builder 层） | 镜像构建时 `tpc project.yml -O2` | 5.0MB（已 strip） | 每次 `build` |
| `/app/typephp-app`（运行镜像） | `COPY --from=builder` | 5.0MB | 重建镜像 + 容器重建（`up -d --build` / `--force-recreate`）；**容器不重建就一直跑旧的** |
| `./dist/typephp-app`（宿主） | `dist` 服务现场编译 | 6.0MB（未 strip） | **每次 `run --rm dist` 都按当前源码重编并覆盖同一个文件** |

三者互不联动：`dist` 导出的二进制不会自动进镜像，`app` 也不会去读 `./dist`。
要让代码改动反映到 9501/9503，得重建镜像；只想要一个交付二进制，用 `dist`。

`dist` 覆盖是原地替换（`g++ -o dist/typephp-app`），实测 0.1.9 → 0.1.0 的两次运行同一个路径、
内容随之变化；编译失败时不会动旧文件（链接步骤没执行），所以**务必看退出码**。

### 32.3 增量缓存的坑（实测）

`dist` 依赖 `<项目>/build` 的增量缓存（改 1 个文件 9.4s vs 冷编 34s）。但实测存在漏检：
把 `config/App.php` 的 `VERSION` 从 `'0.1.9'` 改回 `'0.1.0'`（长度相同、mtime 落在同一秒），
再跑 `dist` 仍打印 `[incremental] link cache`，产物里还是旧的 `0.1.9`；`touch` 也没让它失效。
加 `-f` 强制全量后恢复正常（`0.1.9` 消失）：

```bash
docker compose --profile aot run --rm dist \
  tpc project.yml -O2 --no-progress -f -o dist/typephp-app
```

所以：常规迭代用默认命令享受缓存；**要交付/发版时**加 `-f`，或先 `rm -rf build/`，
保证产物与源码严格一致。

## 三十三、产物带秒级时间戳 + 镜像内 BUILD-INFO（2026-12-06）

### 33.1 dist：`dist/typephp-app-<YYYYmmdd-HHMMSS>`

`dist/typephp-app` 固定名换成带编译时刻的名字，看文件名就知道是不是刚编的：

```
dist/typephp-app-20261206-231537     5.0MB
dist/typephp-app-20261206-231606     5.0MB
dist/LATEST                          → 最新产物的文件名
dist/BUILD-INFO.txt                  built_at / built_at_utc / args / force / size / sha256
```

关键实现点：**先编到固定名 `dist/typephp-app`，再 `mv`**。tpc 会把输出文件名写进生成的
C++ 单元名（`build/.../php_typephp_app_<时间戳>_vendor_..._class_constants.cc`），
直接 `-o dist/typephp-app-<ts>` 会让每个文件的增量缓存键都变：

| `-o` 的写法 | 无改动重跑 |
|---|---|
| `-o dist/typephp-app-<ts>`（带时间戳） | **32s**（全量重编，缓存全失效） |
| `-o dist/typephp-app` 后 `mv`（现做法） | **4.0s** |

实现落在 `docker/scripts/compile.sh`（compose 的 `dist` 用 `sh /src/docker/scripts/compile.sh`
调用，源码走挂载卷）。它同时保留入口脚本的 chown 逻辑、`strip`、sha256 统计。

时间戳按 `TZ` 取（compose 里 `TZ: ${TZ:-Asia/Shanghai}`，默认本地时间 `+0800`），
服务容器仍用 `TZ=UTC`，互不影响。

### 33.2 镜像内 `/app/BUILD-INFO.txt`

部署形态是镜像内的二进制，名字不能带时间戳（`ENTRYPOINT`/`command` 依赖它），
改成在 `runtime-full` 构建时写一份构建信息：

```
file=typephp-app
built_at=2026-12-06T15:17:48Z
sha256=f44f6fb7dfce2b50f6ec4929b5e71d9405e646338858c7ea221d05c6cb9cb17b
size_bytes=5275608
php=8.4.28  swoole=6.3.0  phpx=2.9.8
base_image=phpswoole/swoole:6.3-php8.4
```

`docker compose exec app cat /app/BUILD-INFO.txt` 即可判断容器里这份是不是刚构建的。
为了让 `phpx=` 有值，`/opt/phpx/.phpx-version` 也一并 COPY 进运行镜像了。

### 33.3 实测

| 项 | 结果 |
|---|---|
| `dist` 第一次（清空 `dist/`） | 29.1s，`typephp-app-20261206-231537`，5.0MB |
| `dist` 第二次（无改动） | **4.0s**，`typephp-app-20261206-231606`，sha256 与上一份相同（可复现） |
| `TPC_FORCE=1` | 命令变为 `tpc project.yml -O2 --no-progress -f -o dist/typephp-app`，32s |
| 产物冒烟（在 `typephp-skeleton` 镜像里跑） | `TypePhpSkeleton v0.1.0 (TypePHP AOT)` + `commands: serve` |
| `docker compose exec app cat /app/BUILD-INFO.txt` | 六行信息齐全，`phpx=2.9.8` |

README 已重写：编译三种方式、产物命名与校验、参数表、强制全量、耗时、故障排查。

## 三十四、清掉 docker/ 下的死代码（2026-12-06）

编译链一路收敛（§25 ~ §33），`docker/` 里堆了一批再没人引用的文件。这次按「是否被
Dockerfile / docker-compose.yml / 存活脚本引用」逐个核对后清理。

### 34.1 判定依据

全仓库只有 4 个文件仍被引用：

| 文件 | 引用方 |
|---|---|
| `docker/scripts/toolchain-entrypoint.sh` | `Dockerfile`（toolchain 的 ENTRYPOINT） |
| `docker/scripts/aot-entrypoint.sh` | `Dockerfile`（runtime 的 ENTRYPOINT） |
| `docker/scripts/compile.sh` | `docker-compose.yml` 的 `dist` 服务 |
| `docker/conf.d/99-typephp.ini` | `Dockerfile`（运行期 ini） |

### 34.2 删掉的 10 个

| 文件 | 为什么死了 |
|---|---|
| `docker/scripts/build-php.sh` | 旧链自编 ZTS+embed PHP；现在直接用镜像自带的 `libphp.so`（§25） |
| `docker/scripts/build-phpx.sh` | 旧链拉固定 commit 编 libphpx；现在 toolchain 里从 composer 源码现编 |
| `docker/scripts/build-phpy.sh` | 只为 tpc 服务的 phpy，改用 composer 后不再需要 |
| `docker/scripts/install-tpc.sh` | 装预编译 tpc 自举二进制；现在用项目 `vendor/bin/tpc.php`（§27） |
| `docker/scripts/enable-extensions.sh` | 重编 swoole 扩展 / 线程模式；已无源码形态 |
| `docker/scripts/extension-mode.sh` | 同上，扩展模式切换 |
| `docker/scripts/runtime-entrypoint.sh` | 源码形态的 PID 1 入口，只 `exec php /app/docker/serve.php` |
| `docker/serve.php` | 源码形态入口，只被上一个文件引用（连带死） |
| `docker/conf.d/10-opcache.ini` | 基础镜像已带 `docker-php-ext-opcache.ini`，重复加载会报 already loaded（§25.3） |
| `docker/runtime/{drain.flag,worker-status.json}` | 旧 supervisor 多副本运行期残留（untracked，0 字节 + 一条状态） |

注意 `runtime-entrypoint.sh` → `serve.php` 是**成对死的**：前者是后者唯一的引用方，
删前者后后者也失去引用，不能只看单个文件的入度。

### 34.3 保留的 4 个「可选资源」

compose 里已无 mysql / nginx 服务，但这几个文件是文档承诺随仓库提供的部署素材，
不属于死代码，保留：

| 文件 | 文档引用 |
|---|---|
| `docker/nginx/{nginx.conf,typephp.conf}` | `docs/nginx反向代理部署.md`（§8.3 挂载方式） |
| `docker/mysql80-init/01_admin.sql` | `docs/Docker运行说明.md`、`docs/框架说明-完整版.md` |
| `docker/bench/bench.php` | `docs/压测工具与结果.md`、`docs/测试与压测手册.md` |

### 34.4 删除后实测

| 项 | 结果 |
|---|---|
| `docker compose build app` | 9s（全缓存命中），`Built typephp-skeleton:latest` |
| `up -d --force-recreate` → `:9501/doctor` | 200 |
| `:9501/api/test/static` | 200（`/app/public` 在） |
| `--profile aot run --rm dist` | `dist/typephp-app-20261206-232440`，5.0MB，sha256 与 §33 那份完全相同（可复现） |
| `--profile toolchain run --rm toolchain tpc --version` | `TypePHP Compiler (AOT) v0.10.0` |

`docker/` 从 18 个文件降到 8 个：4 个在用 + 4 个可选资源。删除前把原始文件（含
未提交的本地改动）备份到了 `/tmp/docker-deadcode-backup/`，需要找回可从那里或 git 历史取。

### 34.5 历史文档里的旧路径

`docs/benchmark-report.md`、`docs/六框架压测白皮书.md`、`docs/TypephpSkeleton框架基础建设.md`
里还写着 `php docker/serve.php` —— 那是当时压测/基建的**历史记录**，带日期和上下文，
不作修订；描述当前形态的以本文件和 README 为准。

## 三十五、运行期到底需要哪些文件，public / runtime 该不该挂（2026-12-06）

AOT 产物跑起来以后，镜像里 `/app` 只有 `typephp-app`、`public/`、`runtime/`、`BUILD-INFO.txt`。
这一节把「哪些是必须的、哪些该挂载」用实测定下来。

### 35.1 必须项清单

| 必须项 | 来源 | 缺失后果 |
|---|---|---|
| **cwd = `/app`** | `WORKDIR /app` | `config/Server.php` 的 `PUBLIC_PATH='public'`、`RUNTIME_PATH='runtime'` 都是相对路径 |
| `/app/public` | 构建期 `COPY --from=builder /src/public` | 静态资源 404 |
| `/app/runtime` | `mkdir -p` + `chown typephp` | 日志/cache/session 写不进 |
| `/usr/local/lib/libphp.so` | 基础镜像 | 二进制起不来 |
| `/opt/phpx/lib/libphpx.so` | toolchain 现编后 COPY | 同上 |
| libgmp/mpfr/ssl/curl/sqlite3/onig/argon2/readline/xml2/z/std++/gcc_s/tinfo | 基础镜像 | 构建期 `ldd` 断言拦下 |

**不需要**：源码、`vendor/`、`config/`、composer、phpize。`strings` 里没有 `/src` 绝对路径（0 处），
说明 AOT 全部走相对路径 + 运行时 cwd，**编译机路径没有被固化进二进制**。

### 35.2 cwd 是硬前提（实测）

```bash
docker run -w / ... typephp-skeleton:latest serve
```

| 指标 | `-w /app`（正常） | `-w /`（错） |
|---|---|---|
| 启动 | 正常 | 正常，worker 全部起来 |
| `/doctor` | 200 | **200**（假象） |
| `/api/test/static` | 200 | **404** |

所以「服务起来了」不等于「路径对了」。上线自查要打静态资源接口，别只看 health。

### 35.3 public：默认不挂（构建期副本）

实测：宿主把 `public/test/demo.html` 末尾加 `<!-- PROBE-ABC123 -->` → 容器内 `grep` = 0，
HTTP 响应 = 0。镜像里那份是构建时 COPY 的**副本**，与宿主无关。

只读 bind 挂载后（`-v ./public:/app/public:ro`）：

| 项 | 结果 |
|---|---|
| 改宿主立即生效 | 是（HTTP 响应含 `BIND-PROBE-XYZ`） |
| 容器内可写 | 否（`touch: Read-only file system`） |
| 容器内属主 | 映射为 `typephp`，权限 777（Windows Docker Desktop 的 9p/virtiofs 映射） |

取舍：挂 = 改静态文件免重建（重建 + force-recreate 约 30~40s）；不挂 = 镜像自包含、可回滚。
默认不挂（`public/` 目前只有 2 个文件、615 字节，重建成本极低），compose 里留了注释行，
需要时取消注释即可。

### 35.4 runtime：必须挂，且每个实例一份

`runtime/` 下的东西全是**本实例**状态：`logs/`、`cache/`、`sessions/`、
`drain.flag`（优雅停机标记）、`worker-status.json`（worker 存活快照）。

| 挂法 | 可写 | 结论 |
|---|---|---|
| named volume（默认） | 是，属主自动 `typephp:10001` | ✅ 采用 |
| bind 容器内路径（`-v /tmp/x:/app/runtime`） | **否**，`Permission denied`（属主 root） | ❌ |
| bind Windows 宿主目录（`-v ./runtime:/app/runtime`） | 是，宿主能看到 `worker-status.json` | 可选（想直接看日志时） |

**坑：三个服务不能共用一个卷。** `app` 和 `app-aot` 同时跑时，共用一个卷会让
`worker-status.json`、`drain.flag` 互相覆盖（drain 一个会影响另一个）。compose 改为各挂一份：

| 服务 | 卷 |
|---|---|
| `app` | `typephp-skeleton-runtime` |
| `app-aot` | `typephp-skeleton-runtime-aot` |
| `app-full` | `typephp-skeleton-runtime-full` |

### 35.5 实测

| 项 | 结果 |
|---|---|
| `up -d` → `/doctor` | 200，`/app/runtime` 的 `df` 指向独立卷（`/dev/vda1`），属主 `typephp` |
| 卷内写 `.probe` → `down` → `up -d` | 标记仍在（`persist-test`），数据跨容器存活 |
| `app` + `app-aot` 同时跑 | 9501 / 9503 均 200；两份 `worker-status.json` 各自独立（`updated_at` 不同） |
| 卷清单 | `typephp-skeleton-runtime`、`typephp-skeleton-runtime-aot` 各自成卷 |

### 35.6 宿主 `./runtime` 的历史残留

项目根的 `runtime/`（含 `cache/`、`ui/`）是源码形态时期的产物，现在容器用的是命名卷，
不再读写它；`.dockerignore` 也排除了 `runtime/`，不会进镜像。可留可删。
