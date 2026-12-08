# TypephpSkeleton 框架基础建设文档

> 版本：3.9（2026-12-08）。3.9 修订：①新增 F 阶段 socket 长连接基础包：`jwt`（HS256）、`socket`（协议帧/命令表/一次性票据/Redis 键）、`internal-api`（服务间调用 + 内部令牌中间件）、`gateway`（独立 WS 网关）、`push`（在线定向推送 + 离线队列），见 §3.2/3.3；②contracts 新增 `SocketConnectionInterface` / `SocketSessionInterface` / `SocketHandlerInterface`；③`Config\Socket` 17 个常量全部登记进 Registry；④新增 `gateway` 子命令与 `POST /internal/socket/command`（内部令牌保护）、`POST /api/socket/ticket`（demo 票据）及 IM 最小命令 `echo/msg.send/msg.pull/conv.subscribe/conv.unsubscribe`；⑤门禁：`composer validate`、自检 24 checks、新增 5 个包 PHPUnit 用例全绿；⑥AOT 镜像构建通过，`--help` 已含 `gateway`；容器内 E2E 19 项断言全通过（取票/鉴权/echo/离线拉取/在线推送/会话广播）；⑦推送前用节点注册键做存活校验，剔除强杀节点留下的 presence 死项，避免“假投递、真丢消息”；⑧双 gateway 节点跨节点 E2E 15 项断言通过（定向推送 + 会话广播）；⑨新增 `public/socket-demo.html` 调试客户端（取票/鉴权/echo/拉离线/发消息/订阅会话）；⑩新增 `snowflake`（消息 ID）与 `sensitive`（敏感词掩码）两个基础包；⑪IM demo 打通 `msg.send` 落库 + `msg.pull` 增量历史 + `msg.read` / `msg.receipts` 已读回执；⑫`scripts/e2e.ps1 -Mode single|multi|persist` 固化三套容器内联调（单节点/双网关/持久化）；⑬`msg.send` 支持 `client_msg_id` 幂等键（`(from_uid, client_key)` 唯一索引，`client_key` 为空的生成列，重试返回原消息 ID 且不重复推送）；⑭gateway 增加单连接固定窗口限流（`socket.rate_limit` / `socket.rate_window`，默认 60 帧/10s，超限返回 42901，ping 不计）。
> 版本：3.8（2026-12-03）。3.8 修订：①T2 副本崩溃自愈落地（§10.60）：entrypoint 从串行 `wait` 改 1s 轮询，偶发崩溃按槽位补位、窗口内超 3 次排水后 `exit 1` 交给 compose；②修「僵尸进程被 `kill -0` 当活人」的判定缺陷（改读 `/proc/<pid>/status` 的 `State: Z`）；③`/doctor` 新增 `workers`（`Support\WorkerStatus`，缺失/损坏退化为 null），SelfCheck 24 条；④实测：kill 单副本 3s 内回 4/4、补位期间 200 请求 0 失败、连杀 4 次 `RestartCount=1` 后恢复、`docker stop` 0.9s 四副本 drained；⑤门禁 584 tests / 2835 assertions 双库、AOT 200 文件。
> 版本：3.7（2026-12-02）。3.7 修订：①D3 原生 TCP 落地（独立端口 9502、`line`/`length_prefix` 两套拆帧、`TcpHandlerInterface` 业务契约、`FrameDecoder` 半包/粘包/超限），见 §10.36；②多副本踩坑两条：TCP 端口必须透传 `SO_REUSEPORT`（否则只剩 1 个副本）、`Connection::recv` 带超时会把空闲连接当断开（改阻塞 recv）；③实测 line/length_prefix 各跑 ping→pong / hello→echo、空闲 6s 不断、`docker stop` 433ms 关连接。
> 版本：3.6（2026-12-02）。3.6 修订：①D5.1 SSE 跨副本中继落地（Redis pub/sub + origin 去重 + 断线重连 + 停机静默退出），见 §10.35；②新增 `Redis\RedisSubscriber`（订阅端独占连接、增量 RESP 解析）与 `Redis::publish()`；③实测 4 副本 8 客户端一次推送 8/8 收到、推送响应 `sent=0/relayed=true` 也能穿透到别的副本；④`RegistryHolder::broadcast()` 统一「本副本直投 + 中继」，`/api/test/sse/push` 增加 `relayed` 字段。
> 版本：3.5（2026-12-02）。3.5 修订：①D5 SSE 落地（`/events` 不经路由直接分流、每连接队列收敛写、心跳注释帧、停机 `closeAll()`），见 §10.34；②AOT 二进制实测双客户端收推送（`sent=2`）、无人频道 `sent=0`、心跳 2s、`docker stop` 444ms；③删除死配置 `Config\Server::WORKER_COUNT` 与 `server.worker_count`（副本数只由 shell 层 `TYPEPHP_SERVER_WORKERS[_MAX]` 决定）；④`gate.ps1 -DualDb` 自动拉起并等待 mysql57 healthy，不足时给可执行提示。
> 版本：3.4（2026-12-02）。3.4 修订：①D4 `TimerService` 落地（tick/after/命名取消/异常隔离/慢任务不补跑积压），9 用例 34 断言；②AOT 二进制实测：`/api/test/timer` 的 ticks 随 uptime 增长、`once_ran=1`、`boom_runs` 增长且不影响 ticks；③`Config\Timer`（ENABLED / SWEEP_SECONDS）与 `timer.*` 注册表键；④持连接下 `docker stop` 0.37s / exit 0。
> 版本：3.3（2026-12-02）。3.3 修订：①D1 `ConnectionRegistry`（connectionId / uid / group 三索引、断连自动摘除）落地，9 用例 131 断言；②D2 WebSocket 落地：同端口 `/ws` 升级 + 收帧循环 + 回声示例，AOT 二进制实测 upgrade/welcome/ping-pong/echo/close 全通过；③SP3 结论修正：`Swoole\Http\Response` 无 `on()`，WS 必须用阻塞 `recv()` 循环，每条连接占一个协程；④8 副本对照数据补入压测报告（random 回落、admin +27%）。
> 版本：3.2（2026-12-02）。3.2 修订：①多副本扩容落地（entrypoint 拉起 N 副本 + `SO_REUSEPORT`），副本数默认 `auto`=`min(nproc, 4)`，见 §10.31；②修 `DrainTrigger` 删标记文件导致多副本只有 1 个退出的缺陷（单测改为断言 flag 保留给兄弟副本）；③实测 1 vs 4 副本：random 2.6–3.0×、admin 1.36×、static 1.87×，`docker stop` 0.4s / exit 0；④7 道门禁 469 用例 × 双库全绿；⑤副本崩溃自愈列为 T2 待决策（用户要求先不处理）。
> 版本：3.1（2026-12-02）。3.1 修订：①E1 六道门禁脚本化（`scripts/gate.ps1`，`-DualDb` 双库）与 CI（`.github/workflows/ci.yml`：static / test 矩阵 / self-hosted AOT）落地，见 §10.30；②§10.1 补 E1 记录；③本地一次跑通 7 道门禁：468 用例 × 双库、AOT 155 文件、4 端点 200、`RestartCount=0`。
> 版本：3.0（2026-12-02）。3.0 修订：①**移除「复刻 phpMyAdmin 全功能」目标**，定位改为 TypePHP + Swoole 的 AOT 通用框架骨架（webman 对齐），原任务清单归档；②E3 双库矩阵落地：mysql57 走 `profiles: matrix`、共用初始化 SQL，5.7.44 与 8.0 各 468 用例 / 2,082 断言全绿，见 §10.29；③修两个把「常量值」当「生效值」的测试断言，并定下对应纪律。
> 版本：2.9（2026-12-02）。2.9 修订：①C7 `captcha` 包（纯 PHP SVG 位图字形、算术验证码、一次性校验、状态经 `Contracts\CacheInterface`）落地，见 §10.28；②§10.1 补 C7 完成记录；③全仓 468 用例 / 2011 断言、自检 20 checks、AOT 155 文件，`/api/test/captcha` 生成→校验→重放 200/200/422 实测通过；④C 阶段组件包全部收口（18 个）。
> 版本：2.8（2026-12-02）。2.8 修订：①C 阶段三接口压测（5 档 × 2 轮）落地并记录基线，见 §10.27；②确认服务端为单进程单事件循环，random/admin 卡在 1.1 核、宿主 16 核闲置，`WORKER_COUNT` 未参与运行；③新增文档《Swoole多核与进程模型.md》，给出 `Swoole\Http\Server` + `worker_num` 的落地清单与 AOT + fork 验证项。
> 版本：2.7（2026-12-02）。2.7 修订：①C6 `rate-limiter` 包（固定窗口、进程内 + Redis 存储、429 语义）落地，见 §10.26；②§10.1 补 C6 完成记录；③全仓 448 用例 / 1909 断言、自检 19 checks、AOT 147 文件，`/api/test/ratelimit` 连打 4 次 200/200/200/429 实测通过。
> 版本：2.6（2026-12-02）。2.6 修订：①C5 `event` 包（类型化事件、类监听器、停止传播、实例缓存）落地，见 §10.25；②§10.1 补 C5 完成记录；③全仓 434 用例 / 1842 断言、自检 18 checks、AOT 142 文件，`/api/test/event` 与 `?blocked=1` 两条链路实测通过。
> 版本：2.5（2026-12-02）。2.5 修订：①C4 `validation` 包（18 条内置规则、点号字段、ValidationException）落地，见 §10.24；②§10.1 补 C4 完成记录；③二进制实测抓到 3 个新 AOT 缺陷（引用变量重绑、游标变量类型锁死、联合类型实参分派），修复方式进 §10.24 与《开发与组件规范》T17；④全仓 422 用例 / 1814 断言、自检 17 checks、AOT 134 文件、`/api/test/validation` 实测通过。
> 版本：2.4（2026-12-02）。2.4 修订：①C3 `session` 包（Session/SessionManager/file+redis handler、cookie 下发、regenerate）落地，见 §10.23；②§10.1 补 C3 完成记录；③修 `Exception/SessionException.php` 命名空间漏写 `\Exception` 导致的重复声明，并把 `support/Autoload.php` 的 `require` 改 `require_once`（双 autoloader 下会重复加载）；④全仓 402 用例 / 1717 断言、AOT 112 文件、`/api/test/session` 两连击验收通过。
> 版本：2.3（2026-12-02）。2.3 修订：①补登 C0（compose Redis 服务）与 C1（RESP2 客户端 + 协程连接池），见 §10.21；②C2 `cache` 包（array/file/redis 三存储）落地，见 §10.22；③§10.1 补两行完成记录；④修 `RepositoryTest` 写死的 38 键断言（C1 起就与实际键数不一致，改为对齐 `Registry::providers()`）；⑤补跑 G3/G6：AOT 107 文件编译 + 镜像重建 + 端点冒烟，并在二进制里抓到 `private static ?self` 的 AOT 缺陷（已修，规则进 §9.2）；⑥测试支持 `TYPEPHP_SKELETON_TEST_REDIS_HOST/PORT` 覆盖，全仓 378 用例可在 compose 网络内一次跑绿。
> 版本：2.2（2026-12-01）。2.2 修订（任务拆解核对）：①3.1 中间件顺序按 webman 手册更正为「全局→应用→控制器→路由→方法」；②3.2 依赖图补 `schema` 包；③3.3 登记 `captcha → cache`，并明确 rate-limiter 的 Redis 实现归属本包；④`ConnectionInterface` 移入 contracts；⑤A0 补 PHPUnit 与其他包 version/branch-alias（否则 `^1.0` 约束装不上）；⑥新增 SP7（argon2id / 上传目录可写性）与 C0（Redis 服务前置）；⑦工期口径统一为串行 9 周、C 与 D 并行 8 周；⑧第九节红线同步《开发与组件规范》v2.3（`use varint_types`、switch 终止符、新增 T12–T14）。
> 2.1 修订：新增前提 4 与任务 A0（PSR 编码规范），SP6 增加纯接口包编译验证，G1 门禁并入 PSR-12 风格检查。逐条结论见《开发与组件规范》第九节。
> 定位：以 **TypePHP + Swoole** 为底座、参考 **webman 2.2.3** 的组件划分与官方手册接口形态，重写一套可被 AOT 编译成二进制的框架。基础能力（orm、路由、中间件、session 等）全部按 Composer 包标准开发，放在 `vendor/typephp-skeleton-core/<包名>/`，命名空间 `TypePhpSkeleton\<包名>`。
> 本文是任务拆解的唯一依据；《CMS骨架任务拆解.md》《TypephpSkeleton项目规划.md》已被本文取代，仅留档。
> 配套文档：`docs/开发与组件规范.md`（包规范）、`docs/Docker运行说明.md`（构建与运行）。
> **TypePHP 规则以官方文档为准**：`docs/skill/typephp-skill/SKILL.md`（官方文档提炼的规范）及其权威清单 `references/zh-cn/INCOMPATIBLE_PHP_FEATURES.md`。写代码一律照官方文档，本文第二节只说明每条官方规则在框架里的落点，不新增也不放宽规则。
> 约定：下表「webman 对标」指官方组件名或 `webman-framework` 内的对应能力，接口形态参照 webman 手册，实现全部重写。

---

> **目标调整（2026-12-02）**：已移除「复刻 phpMyAdmin 全功能」这一目标。本仓库定位为
> **TypePHP + Swoole 的 AOT 通用框架骨架**（调用习惯对齐 webman），能力按通用 Web / 后台 / CMS
> 业务需要推进，不再以 phpMyAdmin 的模块清单作为验收边界。
> 原《phpMyAdmin 开发任务清单》仅作参考归档，其中的 M1–M8、Z 阶段不再是必达里程碑。

## 一、四条不可动摇的前提

1. **可编译才算完成**：每个包的每次合并都要通过 builder 容器内 `tpc` 编译，并在编译出的二进制上跑通集成测试。只在解释器下能跑的代码不算交付。
2. **不复用 Eloquent**（已定）：ORM 由本项目的 `orm` 包重写，保留 webman 的调用习惯（`Model::find`、`Db::table()->where()`、`paginate`）。不直接引入 `illuminate/database` 的依据是官方规则：魔术方法、宏、动态属性属于动态调用，只能走 Zend 运行时回退，没有原生优化；参数按静态签名校验，不允许多传或少传；需要覆盖的继承关系必须在同一次编译内。
3. **包名锁定**：`vendor/typephp-skeleton-core/`、`TypePhpSkeleton\`、环境变量前缀 `TYPEPHP_SKELETON_`，不再更改。
4. **代码遵循 PSR 基础规范**：PSR-1、PSR-4、PSR-12 必须遵守；接口类 PSR（3/7/11/14/15/16）逐个决定是否采用，结论和依据见《开发与组件规范》第九节。

---

## 二、TypePHP 约束如何决定框架设计

框架里每个"和普通 PHP 框架不一样"的地方，都对应一条 TypePHP 约束。设计新组件时先查这张表。

| TypePHP 约束 | 对框架的影响 | 本项目的做法 |
|---|---|---|
| 全局作用域只能声明，不能有顶层可执行语句 | webman 的 `config/*.php`（`return []`）和 `config/route.php`（顶层调 `Route::get()`）都不能用 | 配置写成 `Config\*` 类常量；路由在 `Config\Route::routes(RouteCollector $r): void` 静态方法里注册 |
| 函数/方法内不能声明函数和类 | 控制器里动态创建类、匿名回调里定义辅助函数都不行 | 回调只引用已声明的类和方法 |
| 不支持 `Closure::bind/bindTo/call`；Closure 调用属于动态分派，引用参数须显式 `std::ref()`/`toRef()`；闭包按引用捕获 Native 对象或 std 容器会被编译期拒绝 | 闭包不能事后绑定到某个类的作用域；经闭包转发引用参数的写法要显式标注 | 路由分组的闭包回调照常使用（SP1 验证）；自定义验证规则、事件监听写成实现 contracts 接口的类，签名静态可知 |
| 动态属性链、动态方法名走 Zend 回退，无原生优化；Native 对象限制动态成员 | ORM 不能靠 `__get/__set/__call/__callStatic` 实现属性访问和查询转发 | 模型属性显式声明；查询入口显式写 `Model::query()`，不做魔术转发 |
| `extract()`、`get_defined_vars()` 不可用于局部变量 | 不能用"把数组解包成局部变量再 include 模板"的做法 | 模板渲染不进服务端，响应只输出 JSON |
| `include/require` 只执行独立代码，不继承调用者上下文 | 运行时 include 配置或插件拿不到调用者的变量和 `$this` | 插件机制在编译期完成注册，不做运行时 include |
| 按静态签名校验参数，不允许多传或少传 | 不能用 `$this->app['xx']->$method(...args)` 这种动态转发 | 接口方法签名固定，跨组件调用走 contracts 接口 |
| 严格类型恒开 | webman 里返回 `mixed` 的方法（`Config::get`、`session()->get`）要给出确定类型 | 用显式返回类型 + 默认值参数（`get(string $key, string $default = ''): string`、`getInt(string $key, int $default = 0): int`）；`@return` 泛型注解只作文档，不参与 AOT 类型推导 |
| 需要覆盖的继承关系必须在同一次编译内；Trait 必须在编译期可见 | 组件包不能预编译成扩展或二进制单独分发 | 19 个包一律以源码随项目一起进入 `tpc` 编译；业务模型继承 `orm` 的 Model 也在同一次编译内 |
| 性能热点可用 `std::vector/map` | 路由表、连接池、注册表等高频结构 | 路由静态索引、连接池空闲队列用强类型容器 |
| 鼓励：原生标量、编译期代码生成属性（`#[Getter]` `#[Setter]` `#[Immutable]` 等）、通用方法 | 减少手写样板，拿到原生优化 | ORM 模型的访问器用 `#[Getter]`/`#[Setter]` 代替手写 getter/setter |

> 本节只是官方规则在本项目的落点，**规则本身以官方文档为准**：`docs/skill/typephp-skill/SKILL.md` 第 3 节的自检清单，及其权威清单 `references/zh-cn/INCOMPATIBLE_PHP_FEATURES.md`。官方把规则分成两类，不要混为一谈：
> - **禁用特性**（编译期直接报错或语义不同）：`$$var`、`extract()`、`get_defined_vars()`、`Closure::bind/bindTo/call`、闭包按引用返回、`declare(ticks=...)` 等。
> - **行为差异**（能编译，但语义要注意）：`eval/require/include` 只执行独立代码，没有调用者上下文（拿不到调用者的 `$this`、局部变量、作用域、调用栈）。官方给出的唯一推荐互操作方式是"动态脚本返回 `static closure`，由 TypePHP 代码显式传参调用"。
>
> 本项目不用 `eval/include/require` 加载配置、路由和插件，原因是官方规则下它们拿不到调用者上下文，而配置文件本身又必须是纯声明。以后如果确实需要运行时脚本，只按官方推荐的那一种方式写。

---

## 三、总体架构

### 3.1 分层与请求管道

```
客户端 ──HTTP / WS / TCP / SSE──▶ server 包（Swoole 监听器，只管连接）
                                      │ http 包：Swoole 请求 → Request，Response → Swoole 响应
                                      ▼
                                 kernel 包（App 管道，组合根）
   ① 静态文件：命中 public/ 直接返回
   ② 全局中间件（Config\Middleware 的 '' 键，A5 提供 global() 只读访问器）
   ③ 路由匹配 ── 未命中 → fallback（可带中间件）→ 404
   ④               └─ 方法不符 → 405
   ⑤ 控制器中间件 ── ⑥ 路由中间件 ── ⑦ 方法中间件
   ⑧ 调用控制器：Request + 路由参数按声明顺序注入
   ⑨ 返回值归一化：Response 原样 / array → JSON / string → HTML
   ⑩ 异常处理器（按 debug 开关决定是否暴露详情）
                                      │
                                      ▼
                    app 层：Controller → Service → ORM → database 包 → MySQL
```

中间件执行顺序与 webman 手册一致：**全局 → 应用 → 控制器 → 路由 → 方法**，同层按配置顺序，洋葱模型由 kernel 统一驱动（依据 <https://www.workerman.net/doc/webman/middleware.html>「中间件执行顺序」）。注意控制器中间件在路由中间件之前，与 3.1 图 ⑤⑥ 一致。

### 3.2 包依赖图

```
contracts（值对象 + 接口，不依赖任何包）
   ▲
   ├─ http      ─ Swoole 请求/响应适配
   ├─ log       ─ 日志（LoggerFactory 经 config 读通道配置）
   ├─ config    ─ 配置仓库
   ├─ cors      ─ 跨域中间件（经 config 读 cors 配置）
   ├─ route     ─ 路由收集与分发
   ├─ validation / event      ─ 仅 contracts
   ├─ captcha     ─ cache（一次性校验状态）
   ├─ rate-limiter ─ redis（计数存储）
   ├─ jwt       ─ HS256 一次性票据（纯 PHP，无第一方依赖）
   ├─ socket    ─ jwt + redis + config（协议帧/命令表/票据/Redis 键约定）
   ├─ internal-api ─ config + log（服务间 HTTP 调用与内部令牌中间件）
   ├─ push      ─ socket + redis + config（按在线状态定向推送、离线队列）
   ├─ gateway   ─ socket + internal-api + server + redis + config（独立 WS 网关）
   ├─ server    ─ http（监听器用 http 包收发）+ config（监听/心跳配置）+ redis（SSE 跨副本中继）
   ├─ redis     ─ config（连接参数）
   ├─ cache     ─ redis（Redis 存储）+ config（默认 store / 前缀）
   ├─ session   ─ redis（Redis 会话存储）+ config（cookie / 过期策略）
   ├─ database  ─ PDO 连接池、事务、SQL 日志（profile 经 config 读取）
   ├─ orm       ─ database
   └─ schema    ─ database（元数据读取，供 make:model 与后台脚手架）
   ▲
   kernel（组合根，唯一可以依赖全部组件包的包）
   ▲
   console（命令入口，调用 kernel）
   ▲
   app（业务层：Controller / Middleware / Service / Model / Config 类）
```

规则：组件包默认只依赖 `contracts`。图中列出的包间依赖是全部例外（2026-12-02 依
`scripts/check-deps.ps1` 核对后定稿：`config` 是事实上的基础读配置面，`server` 因
SSE 跨副本中继新增 `redis`），新增例外必须先登记到 3.3 的依赖表，再由
`scripts/check-deps.ps1` 强制执行：composer.json 声明 ⊆ 允许表、src 的 use ⊆ 声明。

### 3.3 组件包总表

| 包 | 命名空间 | webman 对标 | 职责 | 允许依赖 | 阶段 |
|---|---|---|---|---|---|
| `contracts` | `TypePhpSkeleton\Contracts` | webman/middleware（接口） | Request/Response 值对象；Middleware、Connection、SessionHandler、Logger、Cache、EventDispatcher 接口 | 无 | A |
| `http` | `TypePhpSkeleton\Http` | framework 的 Http\Request/Response | Swoole 适配、Header/Cookie 解析与构造、上传文件、MIME 表 | contracts | A |
| `server` | `TypePhpSkeleton\Server` | workerman 本体 | HTTP/WS/TCP/SSE 监听器、Connection、连接注册表、Timer、优雅停机 | contracts, http, config, redis | A, D |
| `route` | `TypePhpSkeleton\Route` | webman/route | 路由收集、参数匹配、分组、命名、405/fallback、URL 生成 | contracts | A |
| `kernel` | `TypePhpSkeleton\Kernel` | webman-framework 的 App/Config/StaticFile/异常处理 | 请求管道、控制器调用、返回值归一化、异常处理 | 全部组件包 | A |
| `log` | `TypePhpSkeleton\Log` | monolog | Logger、Stream/File handler、通道 | contracts, config | A |
| `config` | `TypePhpSkeleton\Config` | framework 的 Config | `Config::get('a.b')` 点号访问，类常量 + 环境变量覆盖 | contracts | A |
| `cors` | `TypePhpSkeleton\Cors` | webman/cors | 跨域中间件，OPTIONS 直接 204 | contracts, config | A |
| `database` | `TypePhpSkeleton\Database` | webman/database | PDO 协程连接池、事务、多 profile、SQL 日志 | contracts, config, log | B |
| `orm` | `TypePhpSkeleton\Orm` | illuminate/database + illuminate/pagination | QueryBuilder、Model、关联、Paginator | contracts, database, config | B |
| `schema` | `TypePhpSkeleton\Schema` | —（现有 MetadataService 归位） | 库/表/列/索引元数据读取，供 `make:model` 和后台脚手架使用 | contracts, database | B |
| `redis` | `TypePhpSkeleton\Redis` | webman/redis | RESP 协议客户端（基于 Coroutine\Socket）、连接池 | contracts, config, log | C |
| `cache` | `TypePhpSkeleton\Cache` | webman/cache | Array/File/Redis 存储 | contracts, redis, config | C |
| `session` | `TypePhpSkeleton\Session` | webman/session | Session 管理、Cookie 策略、File 存储实现 | contracts, config, log, redis | C |
| `validation` | `TypePhpSkeleton\Validation` | webman/validation | 校验器、内置规则、可调用规则类 | contracts | C |
| `event` | `TypePhpSkeleton\Event` | webman/event | 事件分发，类型化事件对象 + 监听类 | contracts | C |
| `rate-limiter` | `TypePhpSkeleton\RateLimiter` | webman/rate-limiter | 限流计数器接口、进程内实现、Redis 实现（**实现在本包**，只调用 redis 包的客户端，不在 redis 包内反向实现） | contracts, redis | C |
| `captcha` | `TypePhpSkeleton\Captcha` | webman/captcha | SVG 图形/算术验证码（纯 PHP，不依赖 GD）；一次性校验状态经 contracts 的 Cache 接口存取 | contracts, cache | C |
| `console` | `TypePhpSkeleton\Console` | webman/console | serve / doctor / route:list / make:* 命令 | contracts, kernel | E |
| `jwt` | `TypePhpSkeleton\Jwt` | firebase/php-jwt（仅 HS256） | JWT 签发/校验/无校验解 claims/bearer 提取 | 无 | F |
| `socket` | `TypePhpSkeleton\Socket` | workerman/gateway-worker 的协议层 | JSON 协议帧、命令表、Redis 键约定、一次性连接票据、socket 配置快照 | contracts, jwt, redis, config | F |
| `internal-api` | `TypePhpSkeleton\InternalApi` | —（服务间调用） | 内部 HTTP 客户端（协程/curl 双通道、多地址、trace id）与内部令牌中间件 | contracts, config, log | F |
| `gateway` | `TypePhpSkeleton\Gateway` | workerman/gateway-worker | 独立 WS 网关：节点注册、在线状态、心跳、推送消费、鉴权与转发 | contracts, socket, internal-api, server, redis, config | F |
| `push` | `TypePhpSkeleton\Push` | —（推送门面） | 按 uid/会话定向推送到 gateway 节点，离线消息队列 | contracts, socket, redis, config | F |
| `snowflake` | `TypePhpSkeleton\Snowflake` | —（ID 生成） | 41+10+12 位 snowflake ID，进程级 worker 位自动避让 | config | F |
| `sensitive` | `TypePhpSkeleton\Sensitive` | —（内容安全） | 敏感词命中检测与等长掩码替换 | config | F |

共 26 个包。其中 `server` 对标的是 workerman 而非 webman 组件：webman 的连接管理建立在 workerman 之上，本项目这部分由 Swoole 承担，需要整体重写。

> F 阶段（socket 长连接）不引入 workerman：`gateway` 用 Swoole 原生 `WebSocket\Server` 重新实现
> Gateway/Worker 的职责划分，业务命令仍留在 app worker，网关通过 `internal-api` 回调。

---

## 四、分阶段任务拆解

每个任务的「关键约束」列写的是该任务在 TypePHP 下必须遵守的设计决定。任务编号即依赖追踪号。

### 阶段 0：技术验证（先于所有包开发，约 0.5 周）

这些点我没有验证过，而它们会改变包的设计。每个 spike 写一个最小程序，在 builder 容器里编译并运行，产出"通过/不通过 + 结论"的记录。SP7 是运行环境能力验证，SP1–SP6 是编译/语言能力验证。

| # | 验证点 | 如果通过 | 如果不通过 |
|---|---|---|---|
| SP1 | `Route::group('/x', function (RouteCollector $r) {...})` 这类闭包回调能否编译并正确执行 | 路由 API 可与 webman 保持一致 | 分组改为链式数组声明，不用闭包 |
| SP2 | 启动时用 Reflection 读取 AOT 类的 Attribute（`#[Get('/user/{id}')]`） | 二期开放注解路由 | 永久只用 `Config\Route::routes()` 注册 |
| SP3 | `Coroutine\Http\Server` 同端口 WS upgrade、多端口监听、SSE 分块写出 | **WS 已验证（2026-12-02）**：同端口 `/ws` upgrade 在 AOT 二进制里可用；`Response::on()` 不存在，帧必须 `recv()` 循环（每条连接一协程）；SSE 分块写出待 D5 | WS 不改进程模型；SSE 若阻塞协程需单独评估 |
| SP4 | 多个协程同时使用同一个 PDO 是否安全 | 结论决定连接池最小容量的计算方式 | 必须每协程独占连接，池是硬性前置 |
| SP5 | 基于 `Coroutine\Socket` 的 RESP 协议客户端连通 mysql80 同网络的 Redis | redis 包零扩展依赖 | 改用 ext redis，需同步 `ext-deps` 和 builder 镜像 |
| SP6 | 两件事：`project.yml` 的 `embedded-files` 打包第三方 vendor 后能否运行；纯接口包（`psr/log`、`psr/event-dispatcher`，只有接口没有实现代码）直接进 `sources` 编译能否通过 | 前者：log、console 可考虑薄封装现成库；后者：log、event 包直接 `implements` 对应的 PSR 接口 | 前者：全部自研（本文默认此结论）；后者：只保持方法签名一致，不依赖 psr/* 包 |
| SP7 | PHP 运行时能力：builder 镜像内 `defined('PASSWORD_ARGON2ID')` 与 `password_hash/password_verify` 往返；运行镜像 `/app/public` 目录可写性（上传落盘前提） | argon2id 可用 → F1 按 argon2id 设计；`public/uploads` 可写 → F9 只需挂 volume 做持久化 | argon2id 不可用 → builder Dockerfile 加 libargon2 并走 `--php-builder` 重建私有运行时；不想重建 → F1 降级 bcrypt（cost 12）并在文档标注 |

### 阶段 A：内核与 HTTP 主干（约 1.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| A0 | 全仓 | 工程基线：①根 `composer.json` 的 require-dev 加 `friendsofphp/php-cs-fixer` 与 `phpunit/phpunit`（后者是 G2 门禁从 A1 起就要用的工具）；②配置规则集 `@PSR12` 加 `declare_strict_types`，对现有代码跑一遍修复并单独提交；③给三个第一方包 composer.json 补 `version`（或根里配 `branch-alias`），再把根 `require` 的 `*` 收敛成明确约束 | `.php-cs-fixer.dist.php` + `phpunit.xml` + 修复后的现有代码 + 三个包与根的 `composer.json` | 顺序不可颠倒：**先定版本号再收紧约束**——path repo 装出来的版本是 `dev-master`，直接写 `^1.0` 会装不上；风格修复单独成一次提交，不与功能改动混在一起；修复前后必须编译和回归结果一致 | `php-cs-fixer fix --dry-run` 零差异；`composer validate` 无警告；`composer install` 可正常解析新约束；tpc 编译零报错；全部接口回归不变 | 无 |
| A1 | contracts | 修复依赖倒置：把 `Request`、`Response` 值对象从 kernel 下沉到 contracts；`MiddlewareInterface::handle` 改名为 `process`，签名 `(Request, callable $handler): Response`；新增 SessionHandler/Logger/Cache/EventDispatcher 接口 | `contracts/src/*` | 值对象全 readonly + 强类型；contracts 不得 import 任何第一方包；Logger、EventDispatcher 接口的方法签名与 PSR-3、PSR-14 保持一致 | 静态检查 contracts 的 use 语句只含 PHP 原生类 | 无 |
| A2 | http | `SwooleRequestAdapter`（Swoole 请求 → Request：method、path、query、post、headers、cookies、files、rawBody、clientIp）、`SwooleResponseWriter`（status/header/cookie/压缩后写出）、`MimeTypes`、`UploadedFile` | `http/src/*` + 集成测试 | Swoole 类型只出现在本包和 server 包 | 任意请求头/Cookie/上传文件往返无损 | A1 |
| A3 | server | 包骨架：`ServerManager`、`ListenConfig`、HTTP 监听器、SIGTERM 优雅停机（停 accept → 等在途协程排空 → 退出）；`Kernel::serve()` 改为装配 ServerManager | `server/src/*` + composer.json + 登记根 require | 回调对象由 kernel 注入，server 不认识路由和中间件 | 现有 7 个路由回归全绿；压测中 stop 不丢已接收的请求 | A2 |
| A4 | route | `RouteCollector`（add/any/get/post/put/patch/delete/head/options/group/resource/fallback/getRoutes）、`Route`（不可变：方法集、路径、名字、处理器、中间件）、`Dispatcher`（命中 / 405 带允许方法 / 未命中）、`UrlGenerator::route(name, params)` | `route/src/*` + 单测 | 路径语法与 webman 一致：`{id}`、`{id:\d+}`、可选段 `[/{name}]`；静态路由走精确索引，动态路由按注册顺序；正则在注册期编译 | 单测覆盖参数提取、正则约束、可选段、405、分组前缀、同名路由、5000 条路由下分发耗时 | A1 |
| A5 | kernel | `App` 管道（3.1 的 ①–⑩）、`MiddlewareChain`（洋葱）、`ControllerInvoker`（Request + 路由参数按序注入，按静态签名校验）、返回值归一化、`StaticFile`（public/ 直读 + 路径穿越防护 + 304）、`ExceptionHandler` | `kernel/src/*` + 集成测试 | 全局中间件表来自 `Config\Middleware::global()`；fallback 路由可挂中间件；404 默认不走中间件 | 全局 → 控制器 → 路由 → 方法 的中间件顺序断言；`../` 返回 404；控制器抛异常按 debug 开关输出 | A3, A4 |
| A6 | log | `Logger`（PSR-3 风格接口取自 contracts）、`StreamHandler`（stdout）、`FileHandler`（按日切割）、Line/JSON 格式化 | `log/src/*` | 常驻进程下文件句柄复用，协程内写入加协程锁 | 并发 100 协程写日志无交错断行 | A1 |
| A7 | config | `Repository::get('app.debug')`：按首段找到 app 层 `Config\*` 类，读取常量；`TYPEPHP_SKELETON_*` 环境变量覆盖集中在此处 | `config/src/*` | 类名到配置键的映射是一张静态表，不做类名拼接 | 未知键返回显式默认值并记 warning | A1 |
| A8 | cors | `CorsMiddleware` | `cors/src/*` | 配置驱动：origin 列表、credentials、methods、headers、max-age | 预检 204；非白名单 origin 无 Allow-Origin 头 | A1 |
| A9 ✅ | 全仓 | 迁移与回归：`Config\Route::map()` 改为 `Config\Route::routes(RouteCollector $r)`；现有控制器签名加路由参数；`RequestLogMiddleware` 改 `process`；`tests/run.php` 改为 PHPUnit；新增一个带 `{id}` 参数的示例接口 | 迁移后的 app/、config/、tests/ | 迁移只改形不改业务 | `php tests/run.php` 等价物全绿；builder 编译零报错；镜像启动后全部接口 curl 通过 | A1–A8 |

### 阶段 B：数据层（约 1.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| B1 | database | `Connection`（单条 PDO 连接）、`ConnectionPool`（min/max、协程 Channel 空闲队列、取用超时、断线重连）、`ConnectionFactory`（按 `Config\Database` profile 建连）、`Transaction`（commit/rollBack + 异常自动回滚） | `database/src/*` + 集成测试 | 现有 `Connection::$instances` 是每 worker 一个 PDO 缓存，协程并发下共用一条连接不安全，必须由池取代（以 SP4 结论为准）；DSN 固定 `charset=utf8mb4` | 200 协程并发查询无串包、无"Commands out of sync"；池耗尽时按超时抛异常而非死锁 | A5, A6, SP4 |
| B2 ✅ | database | SQL 执行日志与慢查询：通过 contracts 的 Logger 接口输出，带耗时与绑定参数 | `database/src/QueryLogger.php` | 不在 database 包里直接依赖 log 包的具体类 | 慢查询阈值可配置，日志可见 | B1 |
| B3 ✅ | orm | `QueryBuilder`：table/select/where/whereOr/whereIn/whereNotIn/whereNull/whereNotNull/between/join/groupBy/having/orderBy/limit/offset/insert/update/delete/increment/decrement/first/get/value/count/exists | `orm/src/Query/Builder.php` + 单测 | 值一律参数绑定，列名走白名单转义；每个方法显式返回类型，不使用 `__call` | 生成的 SQL 与绑定值逐条单测快照；注入用例被拒 | B1 |
| B4 ✅ | orm | `Model` 基类：静态 `query()/find/findOrFail/first/all/paginate/create/updateById/deleteById`，`fromRow(array): static`、`toRow(): array`；`Paginator`（数组出参：page/pageSize/total/pages/items） | `orm/src/Model.php`、`orm/src/Paginator.php` + 单测 | 属性显式声明为 typed property，不做属性魔术方法；模型属性名与列名一致，不做 snake/camel 自动转换；`static::` 依赖 late static binding——**Model 及其子类不得标 `#[Native]`**（官方：Native Class 无运行时 `zend_class_entry`，不支持 LSB 与 `new static()`） | 每表一个模型类，CRUD + 分页单测全绿；tpc 编译零报错 | B3 |
| B5 ✅ | orm | 关联：belongsTo/hasOne/hasMany/belongsToMany，支持预加载 | `orm/src/Relations/*` | 关联方法在子类显式声明并返回 Relation 对象 | 预加载 SQL 条数断言（N+1 不出现） | B4 |
| B5.5 ✅ | support | AOT 兼容探针：把「语言级」差异做成可执行断言（12 必要 + 4 快照），编进二进制后由 `/api/test/aot` 输出；同时修掉 `func_num_args` 判参、`ceil` 上取整、多变量同名属性三处静默坑 | `support/AotCompat.php`、`app/Controller/TestController::aotCompat()`、`tests/AotCompatTest.php` | 每项必须分级并写 `why`；快照项不得参与门禁；探针不得引入 DB 依赖（要能在裸机二进制里跑） | 二进制内 `required_failed=0`；Zend 侧同一份断言全绿；分级缺失即单测失败 | B3, B4 |
| B6 ✅ | schema | 把现有 `database` 包里的 `MetadataService` 迁到 `schema` 包，收敛为库/表/列/索引/引擎的读取 | `schema/src/*` | 兼容 MySQL 5.7/8.0 的 information_schema 差异 | 对 mysql80 输出与现状一致 | B1 |
| B6.5 | 运维 | MySQL 9.x 接入：`config/Database.php` 追加 `3 => mysql90` profile、`docker-compose.yml` 补注释态 `mysql90` 服务（9.0 移除 `mysql_native_password`，不能再写 `--default-authentication-plugin`） | `config/Database.php`、`docker-compose.yml` | 9.x 元数据视图与 8.x 同构，差异只在认证插件；镜像需自行拉取 | `/api/server/database/3` 返回 200；9.x 实例上线后 `family=9.x` 且索引 `visible` 为布尔 | B6 |
| B7 ✅ | 全仓 | 真实 CMS 库接入：`.doubao/make-cms-init.php` 从 `docs/sql_bak/web_20261031_0205.sql` 生成 `docker/mysql80-init/02_cms.sql`（库 `typephp_cms`，24 表，utf8mb4_general_ci，不建外键），`app/Model/Cms/` 7 个模型 + `Model::$database` 跨库 | init SQL + `app/Model/Cms/*` + `tests/CmsModelTest.php` | SQL 不建外键；可空列必须声明成 `?T` | `/api/test/cms` 返回 total=24 + 分类名非空；模型属性集合 = 表列集合（7 张表逐张断言） | B4 |
| B8 ✅ | 全仓 | CMS 后台只读接口：`/api/cms/news`（筛选 / 关键字 / 白名单排序 / 列裁剪）、`/api/cms/news/{id}`、`/api/cms/cate/tree`；`Builder` 新增 `whereAnyLike()`（分组 + 通配符转义）；查询编排收敛到 `app/Service/Cms/NewsQuery.php` | `app/Service/Cms/NewsQuery.php`、`app/Controller/Cms/NewsController.php`、`tests/CmsNewsQueryTest.php` | 排序字段是标识符位，参数绑定保护不到，必须白名单 | `cate + keyword` 不越界、`keyword=%` 命中 0 条、`sortBy=evil` → 400 | B7 |

| B9 ✅ | 全仓 | CMS 写操作：`POST /api/cms/news`、`PUT /api/cms/news/{id}`、`DELETE /api/cms/news/{id}`；校验收敛到 `app/Service/Cms/NewsWrite.php`（字段白名单 / 字符长度 / 分类存在 / 枚举区间 / 时间格式）；写后回读真实行 | `app/Service/Cms/NewsWrite.php`、`app/Controller/Cms/NewsController.php`、`tests/CmsNewsWriteTest.php` | 库里没有外键，孤儿分类只能应用层挡；`create()` 返回值不是库里那一行 | 101 字标题 / 坏分类 / 未知字段一律 400；删两次 200 → 404 | B8 |
| T1 ⏳（最后做） | 工具 | TypePHP IDE Helper：生成 `.phpstorm.meta.php` 与模型属性 docblock，让 IDE 认识 `Config\*` 常量、`Model` 动态列、`Response::json()` 返回类型 | `tools/ide-helper/*` + `.phpstorm.meta.php` | 生成物进仓库但不参与编译；不改变运行时行为 | `php tools/ide-helper/generate.php` 可重复执行；IDE 不再对 `Config\Server::PORT`、`$news->title` 报未定义 | —— |
| Z ⏳（排在 T1 之后，最后一批） | 全仓 | CMS 接口对齐：把 `zx-webman-cms`（`D:\code\zx-webman-cms`）的 164 个 `/api/admin/**` 接口在 TypePHP 上复刻为兼容层，并接通 `admin_ui`（`C:\Users\zx\Desktop\phpmyadmin\admin_ui`） | `/api/admin/*` 路由 + `ApiResponse` + `AdminAuth` + 24 资源 CRUD 基类 | 前后端契约不能改：全 POST、`{code,msg,data}`、HTTP 恒 200、`X-Token` 鉴权 | admin_ui 登录 → 列表 → 新增/编辑/删除跑通；`curl` 断言 code 200/400/401 | T1 |

### 阶段 C：配套组件（约 1.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| C0 | 全仓 | compose 新增 `redis` 服务（`redis:7-alpine`，关闭持久化），并打通集成测试容器网络；CI 矩阵同步 | `docker-compose.yml` + CI 配置 | Redis 是 C1–C3、C6 集成测试的硬前置，**不能拖到 E3**；E3 只保留 mysql57 双代矩阵 | `docker compose up -d redis` 后容器内 `tcp://redis:6379` 可连 | A6 |
| C1 | redis | RESP 客户端：连接、连接池、`command(string $name, array $args)` 通用入口 + 常用命令的显式方法 | `redis/src/*` + 集成测试 | 以 SP5 结论为准；不提供 `__call` 动态命令；只提供协议客户端，不实现其他包的业务能力 | 与 mysql80 同 compose 网络内连 Redis 容器，常用命令往返 | SP5, A6, C0 |
| C2 | cache | `Cache::store(name)`：get/set/has/delete/increment/decrement/forever；Array/File/Redis 三个存储 | `cache/src/*` | 存储实现 contracts 的 Cache 接口 | 三个存储行为一致性单测 | A1, C1 |
| C3 | session | `Session`（get/set/put/pull/forget/flush/all/regenerate/save）、`SessionManager`（Cookie 名、HttpOnly、Secure、SameSite、TTL）、`FileSessionHandler` | `session/src/*` | 文件读写加协程锁；Redis 存储由 redis 包实现 contracts 的 SessionHandler 接口 | 并发请求下会话不串；Session 固定 ID 攻击场景 regenerate 生效 | A2, A5, A6 |
| C4 | validation | `Validator::make($data, $rules, $messages)`；规则：required/nullable/int/string/bool/float/array/min/max/length/in/notIn/regex/email/url/ip/date/before/after/confirmed/different；`ValidationException` | `validation/src/*` + 单测 | 自定义规则用可调用规则类，不用捕获 `$this` 的闭包 | 规则逐条单测；422 响应结构断言 | A5 |
| C5 | event | `EventDispatcher`：`listen(事件类, 监听类)`、`dispatch(事件对象)`、`stopListen`（`dispatch` 签名对齐 PSR-14） | `event/src/*` | 事件是类型化类对象；监听类实现 `handle(Event $event)` | 监听顺序与停止传播断言 | A1 |
| C6 | rate-limiter | `RateLimiter::attempt/tooManyAttempts/hit/clear`；进程内计数实现；Redis 实现**放在本包**（调用 redis 包客户端） | `rate-limiter/src/*` | 窗口计数接口取自 contracts，存储可替换；不在 redis 包内反向实现（避免 `redis → rate-limiter` 反向依赖） | 阈值触发 429；窗口过期后自动恢复 | A5, C1 |
| C7 | captcha | SVG 图形验证码、算术验证码、校验（一次性使用，状态经 contracts 的 Cache 接口存取） | `captcha/src/*` | 纯 PHP 生成 SVG，不依赖 GD；不直接依赖 cache 包具体类 | 图片可出、校验可过、重放被拒 | C2, C0 |

### 阶段 D：通讯基建（约 1 周，C 可与 D 并行）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| D1 | contracts + server | 在 contracts 定义 `ConnectionInterface`；server 实现 `ConnectionRegistry`：connectionId 分配、bindUid/bindGroup、sendToUid/sendToGroup/broadcast、断连自动摘除 | `contracts/src/ConnectionInterface.php`、`server/src/Connection/*` + 单测 | 接口按规范一律放 contracts；注册表操作在同一事件循环内，无需加锁 | 100 连接并发注册/广播无丢失；断连后 sendToUid 不报错 | A3, SP3 |
| D2 | server | WebSocket：同端口 `/ws` upgrade、帧收发、ping/pong 心跳、onOpen/onMessage/onClose | `server/src/Listener/WebSocket*` + echo 示例 | HTTP 路由与 WS 升级在同一监听器内按路径分流 | 回声测试通过；心跳超时断开；HTTP 接口不受影响 | D1 |
| D3 | server | 原生 TCP：accept 循环、`ProtocolInterface`、Line/LengthPrefix 两个内置协议 | `server/src/Listener/Tcp*`、`server/src/Protocol/*` + telnet 示例 | 解包缓冲区按连接独立 | 粘包、半包、超长包单测 | D1 |
| D4 | server | `TimerService`：tick/after、任务注册表、异常隔离、随 ServerManager 启停 | `server/src/Timer/*` + 单测 | 单个任务抛异常不影响其他任务 | 3 个 tick 并发，1 个抛异常，其余存活 | A3 |
| D5 | server | SSE：`/events` 监听、channel 订阅、心跳、复用 ConnectionRegistry 广播 | `server/src/Listener/Sse*` | 长连接写操作带超时，避免挂住协程 | 多客户端同时收到推送；HTTP/WS/TCP/SSE 四形态同进程 | D1 |

### 阶段 E：工程化（约 0.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| E1 | console | 命令：serve / doctor / route:list / make:controller / make:model / make:middleware；argv 解析 | `console/src/*` | make:model 读取 schema 包生成带 typed property 的模型类；生成器只在开发期用，产物入库 | make:model 对 B7 的五张表生成可编译的模型 | B6, A5 |
| E2 | 全仓 | CI 六道门禁（见第六节）+ 包依赖方向检查脚本 | `.github/workflows/ci.yml` + 脚本 | 依赖检查按 3.3 的表逐包核对 use 语句 | 违反依赖方向的 PR 被拦下 | 全部包 |
| E3 | 全仓 | compose 启用 mysql57（Redis 已由 C0 提前接入），全部集成测试对两个 MySQL 版本各跑一遍 | compose 改动 + CI 矩阵 | 方言差异记在 `schema` 包内 | 双库全绿 | B1, C0 |
| E4 | 全仓 | 验收包：种子数据、示例接口清单、`docs/` 更新 | init SQL + 文档 | — | 全新环境按文档一条命令跑起来 | 全部包 |

### 阶段 F：应用层（组件之上的 CMS 业务，约 2.5 周）

这一阶段不再写框架能力，全部业务基于上面的包。任务内容沿用原拆解，只做两处调整：所有日志走 `log` 包、所有数据访问走 `orm` 包。

| # | 任务 | 用到的包 | 验收 | 依赖 |
|---|---|---|---|---|
| F1 | 登录：密码散列、token 与过期、登录限速、验证码 | orm, session, rate-limiter, captcha, validation | 正确/错误密码、过期 token、停用账号、限速四类用例。**散列算法以 SP7 结论为准**：argon2id 可用则用 argon2id；不可用且不重建私有运行时，降级 bcrypt（cost 12）并在本文与 README 标注 | 阶段 C |
| F2 | 鉴权中间件 `AdminCheckMiddleware`（token 校验 + 权限点判定），挂 Admin 域路由中间件 | kernel, orm | 无 token 401、无权限 403 | F1 |
| F3 | 操作日志中间件 `AdminLogMiddleware` 落 admin_log；请求日志落 request_log | kernel, orm, log | Admin 域写操作全部留痕 | F2 |
| F4 | 控制器三域：`app/Controller/{Admin,Open,Web}`；Service 层规范 | — | 现有接口回归全绿 | F2 |
| F5 | 分类树基座（层级、排序、防环） | orm | 单测 | F4 |
| F6 | 内容模块：news / product / banner / video | orm, validation | CRUD 全链路 | F5 |
| F7 | 配置模块：config / seo / friendlink / lang / platform | orm, cache | CRUD 全链路 | F5 |
| F8 | 交互模块：message / feedback / joboffers（前台提交 + 后台管理） | orm, validation, event | 提交 → 列表 → 状态流转 | F5 |
| F9 | 文件上传：类型/大小白名单、`public/uploads/` 存储、文件记录表 | http, kernel(StaticFile), orm | 上传 → 外链可访问 → 删除。**必须同时改 compose**：给 app 服务挂 `./public/uploads:/app/public/uploads`（运行镜像只 `COPY dist/`，容器重建会丢文件）；如需多实例再评估对象存储 | F6 |
| F10 | 下载中心（含计数）、监控接口（服务器状态 + request_log 分页） | orm, server | 接口数据与容器实际一致 | F6 |

---

## 五、现有代码迁移映射

| 现有位置 | 迁往 | 处理 |
|---|---|---|
| `kernel/src/Request.php`、`Response.php` | `contracts` | A1 下沉，kernel 改为引用 contracts |
| `kernel/src/Router.php` | 删除 | 由 `route` 包的 Collector + Dispatcher 取代 |
| `kernel/src/Kernel.php` 的 `serve()`、`handleRequest()` | `server` + `kernel` | 监听与协议适配归 server，管道与控制器调用归 kernel |
| `kernel/src/Kernel.php` 的 `main()`、`doctor()` | `console` + `kernel` | 命令解析归 console |
| `contracts/src/MiddlewareInterface.php` | 留在 contracts | 删掉对 kernel 的 use，方法改名 `process` |
| `database/src/Connection.php` | `database` | 改造为池化的一个组成部件 |
| `database/src/MetadataService.php` | `schema` | B6 |
| `app/Middleware/RequestLogMiddleware.php` | `app/Middleware`（保留） | 改用 `log` 包，`handle` 改 `process` |
| `config/Route.php` | `config/Route.php`（改形） | `map()` 改 `routes(RouteCollector $r): void` |
| `tests/run.php` | `tests/`（改形） | 顶层脚本改为 PHPUnit |

---

## 六、工程规范（每个包的完成定义）

### 6.1 包的完成定义

一个包只有同时满足以下各条才算完成：

1. 目录齐全：`composer.json`、`src/`、`tests/`（PHPUnit，可独立运行）、`README.md`（职责、公开 API、边界）；`composer.json` 的 `autoload.psr-4` 按 PSR-4 映射到 `src/`，根 `require` 对该包不写 `*` 约束。**包的 `tests` 目录必须同时加进 `project.yml` 的 `ignore`**（tpc 的 ignore 只做前缀匹配、不支持 glob；漏了会编译 PHPUnit 测试并 fatal）
2. 已登记进根 `composer.json` 的 `require` 与 path repository
3. 公开 API 不出现 Swoole/PDO 原生类型（`http`、`server`、`database` 的适配层除外）
4. 用到新 PHP 扩展时，`project.yml` 的 `ext-deps`、`docker/builder/Dockerfile`、`composer.json` 三处同步
5. 通过六道门禁

### 6.2 六道门禁

| 门禁 | 内容 | 范围 |
|---|---|---|
| G1 | `php -l` 全仓库零错误，且 `php-cs-fixer fix --dry-run` 零风格差异（规则集 PSR-12） | 每次提交 |
| G2 | 每个包独立跑 PHPUnit | 每次提交 |
| G3 | builder 容器内 `tpc project.yml` 编译零报错 | 每次提交 |
| G4 | 每个包 `composer validate` 通过，并确认未被 composer 清理 | 每次提交 |
| G5 | 依赖方向检查：按 3.3 表核对每个包的 use 语句 | 每次提交 |
| G6 | `docker compose build app` 成功，启动后冒烟接口全部返回预期 | 合并前 |

### 6.3 测试分层

| 层 | 包 | 运行条件 |
|---|---|---|
| 纯逻辑单测 | route、orm 的 QueryBuilder、validation、config、event、cors | 无网络，毫秒级，开发时随手跑 |
| 集成测试 | database、orm 的 Model、schema、session、redis、cache、server、http | 在 compose 网络内的测试容器里跑，依赖 mysql80、mysql57、Redis |
| 端到端 | 全部 | 对编译出的二进制镜像跑 curl 脚本 |

---

## 七、执行顺序与工作量

```
阶段 0（spike）
   │  SP1、SP3、SP4、SP5 的结论决定 A3/A4/B1/C1 的设计
   │  SP7 的结论决定 F1 的散列算法与 F9 的落盘方式
   ▼
A1 contracts → A2 http → A3 server骨架 → A4 route → A5 kernel → A6 log / A7 config / A8 cors → A9 迁移回归
   （A0 工程基线先行）
   ▼
B1 database池 → B2 → B3 QueryBuilder → B4 Model/Paginator → B5 关联 → B6 schema → B7 CMS 表与模型
   ▼                      ↖ 可并行
C0 redis 服务 → C1 redis 客户端 → C2 cache → C6 rate-limiter     D1 Registry → D2 WebSocket → D3 TCP → D4 Timer → D5 SSE
C3 session / C4 validation / C5 event / C7 captcha
   ▼
E1 console / E2 CI / E3 双代联调 / E4 验收包
   ▼
F1 登录 → F2 鉴权 → F3 日志 → F4 三域 → F5 分类树 → F6–F10 业务模块
```

| 阶段 | 内容 | 预估（AI 辅助） | 出口标准 |
|---|---|---|---|
| 0 | 技术验证 | 0.5 周 | 7 个 spike 各有通过/不通过记录 |
| A | 内核与 HTTP 主干（10 个任务，8 个包） | 1.5 周 | 带路由参数的 HTTP 服务以二进制形态稳定运行，中间件管道顺序正确 |
| B | 数据层（7 个任务，3 个包） | 1.5 周 | 协程连接池 + ORM + 分页可用，并发查询无串包 |
| C | 配套组件（8 个任务，7 个包） | 1.5 周 | session/缓存/校验/限流/验证码各自单测与集成测试全绿 |
| D | 通讯基建（5 个任务） | 1 周 | HTTP/WS/TCP/SSE 四形态同进程运行 |
| E | 工程化（4 个任务） | 0.5 周 | 六道门禁全部自动执行，双代回归通过 |
| F | 应用层（10 个任务） | 2.5 周 | 登录到各业务模块的接口闭环 |
| **合计** | 19 个包 | **约 9 周**（串行；C 与 D 并行可压到 8 周） | |

与旧拆解（约 4 周）相比多出的时间来自：ORM 重写、redis/cache/session/validation/log 从无到有、以及阶段 0 的验证。

---

## 八、风险

| 风险 | 影响 | 应对 |
|---|---|---|
| SP2 不通过 | 永久没有注解路由，写路由比 webman 繁琐 | 可接受；可写 `route:list` 命令辅助核对 |
| SP3 不通过 | 阶段 D 需要改进程模型，工期至少 +1 周 | 阶段 0 最先验证；不通过则重新评估 D 阶段范围 |
| PDO 在协程下共享连接的行为不稳定 | B1 设计变更 | SP4 先行；池设计保留"每协程独占"的保守选项 |
| SP7 不通过（`PASSWORD_ARGON2ID` 不可用） | F1 需改算法或重建 builder 私有运行时 | 优先降级 bcrypt（cost 12）并文档标注；确有合规要求再改 builder Dockerfile + `--php-builder` |
| ORM 重写范围膨胀（关联、预加载、子查询、聚合） | 阶段 B 延期 | 第一版只做 B3–B5 列出的方法，其余按业务需要逐个加 |
| 19 个包的维护成本 | 每个包都要维护 composer.json、测试、README | 包内代码量过小（< 200 行且无独立扩展需求）时合并回相邻包，合并决定记录在本文 3.3 表 |
| TypePHP 版本升级引入新的不兼容项 | 全部包受影响 | 升级前跑六道门禁；版本锁定在 builder 镜像内 |

---

## 九、红线

### 9.1 官方规则（照《开发与组件规范》第四节 T1–T14，每次写码前后自检；与官方 `INCOMPATIBLE_PHP_FEATURES.md` 逐条对齐）

**程序结构**

- [ ] 全局作用域只允许声明（namespace/use/declare/常量/类型），可执行语句必须在函数或方法内
- [ ] bin 模式：全局唯一 `main()`，签名仅 `()` 或 `(int $argc, array $argv)`，返回 `void`
- [ ] 函数/方法内部禁止声明函数或具名类
- [ ] 所有源文件 UTF-8 编码
- [ ] 严格类型恒开：`declare(strict_types=1)` 可写但不生效，`strict_types=0` 直接拒绝编译

**禁用特性（编译期直接报错或语义不同）**

- [ ] 可变变量 `$$var`
- [ ] `extract()` / `get_defined_vars()`（AOT 代码内）
- [ ] `Closure::bind()` / `bindTo()` / `call()`
- [ ] 闭包/箭头函数按引用返回
- [ ] `declare(ticks=...)`、`declare(encoding)` 非 UTF-8、其他 declare 指令
- [ ] 闭包按引用捕获 Native Object / std 容器

**行为差异（能编译，语义要注意，按官方方式写）**

- [ ] `eval/require/include` 无调用者上下文；互操作只按"动态脚本返回 `static closure` + 显式传参"
- [ ] Generator 是 `FiberGenerator`：不写 `instanceof Generator`、不用 `ReflectionGenerator`、不按引用 yield、不支持引用参数与 variadic；WASI 目标不支持 Fiber
- [ ] native `int/float` 算术是 C++ 语义：除零/取模零 SIGFPE、有符号溢出不升 float、float 除零得 `inf`/`nan`；**需要 PHP 语义时在文件头写 `use varint_types;`**（不是 `var int` 类型声明），单个值用 `std::any()`
- [ ] `func_get_args()` 按固定形参计数（补齐默认值也计入），`func_get_arg()` 只接受字面量索引；控制器参数注入按声明顺序，不依赖它
- [ ] `switch` 非空 case 必须显式 `break/return/continue/exit/throw` 终止（`int/bool` native 路径仍可 fallthrough，项目统一显式终止）
- [ ] 固定类型属性未初始化是类型零值，`??` 依赖 uninitialized 的表达式可能不同；native 类型变量 `unset()` 无 PHP 删除语义
- [ ] 动态调用的引用参数必须显式 `std::ref()` / `toRef()`（只接受变量、数组元素、对象属性）
- [ ] **参数按静态签名校验**：不能缺必填、非 variadic 不接受额外参数；不要用 `func_get_args()` 绕签名
- [ ] **关键词方法保留**：`toAny/toRef/toObject/instanceOf/toStdList/toStdDict/toStream/toBigInt/toBigFloat/toDecimal` 普通类不可声明；`toInt/toFloat/toString/toBool/toArray` 可自行实现但必须 `public`、非 static、无参数、返回类型完全一致
- [ ] **对象模型**：需要覆盖的继承关系必须同一次编译；禁止同名 `private` 属性隐藏父类私有属性；`std::vector/map/orderedMap` 的 PHP 类型是 `box` 且 foreach 期间禁止结构性变更

### 9.2 项目补充（在官方规则之外，由本项目自己定）

1. 控制器、Service、ORM 不用 `__get/__set/__call/__callStatic`：它们不在禁用清单里，但属于动态回退，没有原生优化，且与静态签名校验冲突
2. SQL 一律 utf8mb4 + utf8mb4_general_ci，不建外键，值全部参数绑定
3. 每个任务合并前通过六道门禁（第六节）
4. **静态属性的类型不写 `?self` / `self`**：AOT 会把属性类型里的 `self` 解析成 `「当前命名空间\self」`，编译能过、运行时才抛「class ... is undefined」。写完整类名（`private static ?RedisPool $pool`）。2026-12-02 在 `RedisPool` 上踩到，`/api/test/redis` 与 `/api/test/cache` 在二进制里双双 500，而 Zend 全绿——这类差异只能靠「编进 `.bin` 再打接口」发现


## 十、实施进展（滚动更新）

### 10.1 已完成

| 任务 | 交付 | 验收证据 |
|---|---|---|
| A0 工程基线 | 根 `composer.json` 加 `require-dev`（PHPUnit 11.5 / php-cs-fixer 3.x）、`version: 1.0.0` 与 `^1.0` 约束；`.php-cs-fixer.dist.php`（@PSR12 + `declare_strict_types`）；`phpunit.xml`（suites: app / contracts / database） | `composer dump-autoload -o --strict-psr` 零告警；`php-cs-fixer --dry-run` 零差异 |
| A1 contracts 依赖倒置 | `Request`/`Response` 下沉 contracts；`MiddlewareInterface::process(Request, callable): Response`；新增 `SessionHandlerInterface`、`LoggerInterface`(PSR-3)、`CacheInterface`、`EventDispatcherInterface`、`EventListenerInterface` | contracts 19 用例（含反射锁方法集的 `ContractsTest`） |
| E1 六道门禁 | `scripts/gate.ps1`（composer / cs / 自检 / phpunit×双库 / AOT / 镜像冒烟，失败非零退出 + 汇总表）；`.github/workflows/ci.yml`（static、test 矩阵 8.0+5.7、self-hosted AOT 手动触发）；手册 §六 改为脚本入口 | 本地 `-DualDb` 一次跑通 **7 道门禁**：468 用例 ×2、AOT 155 文件、4 端点 200、`RestartCount=0`，约 55s（详见 §10.30） |
| E3 双库矩阵 | mysql57 改为 `profiles: ["matrix"]`（默认不启动）+ healthcheck + 复用同一份初始化 SQL；`TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2` 一键切库；修两个「拿常量当生效值」的测试断言 | 5.7.44 与 8.0 各 **468 用例 / 2,082 断言全绿**；5.7 初始化 24+1 表、字符集正确；AOT 二进制指向 5.7 时 `/api/test/admin` 与 `/api/server/status` 正常（详见 §10.29） |
| C7 captcha 包 | 新包 `captcha`：`Captcha`（generate/verify/discard，一次性消费、答错计次、可注入时钟）、`SvgRenderer`（5×7 位图逐格画 `<rect>`，无 `<text>`、无 GD）、`Glyphs`（40 字形表）、`CaptchaChallenge` / `CaptchaVerdict`；`config/Captcha.php` 7 常量 + Registry + `support/Captchas.php` 门面；`/api/test/captcha` 与 `/api/test/captcha/verify`、phpunit `captcha` suite、自检第 20 项 | captcha 19 用例 / 59 断言；全仓 468 用例 / 2011 断言 / 0 跳过；自检 20 checks；AOT 编译 155 文件；二进制实测 SVG 6.1KB、答对 200、重放 422、算术题通过（详见 §10.28） |
| C6 rate-limiter 包 | 新包 `rate-limiter`：`RateLimiter`（attempt/check/reset）、`RateLimitResult`、`InProcessStore`（可注入时钟）、`RedisStore`（INCR + EXPIRE）；`config/RateLimiter.php` 4 常量 + Registry + `support/RateLimits.php` 门面；`/api/test/ratelimit`（超限 429）、phpunit `rate-limiter` suite、自检第 19 项 | rate-limiter 13 用例 / 42 断言；全仓 448 用例 / 1909 断言 / 0 跳过；自检 19 checks；AOT 编译 147 文件；连打 4 次 200/200/200/429、retry_after=10（详见 §10.26） |
| C5 event 包 | 新包 `event`：`Event` 基类（stopPropagation）、`Dispatcher`（按事件类名索引、注册幂等、实例按类缓存、按序执行）、`InvalidListener`；`config/Event.php::LISTENERS` + Registry `event.listeners` + `support/Events.php` 门面；示例 `App\Event\UserRegistered` + 3 个监听器、`/api/test/event`、phpunit `event` suite、自检第 18 项 | event 11 用例 / 21 断言；全仓 434 用例 / 1842 断言 / 0 跳过；自检 18 checks；AOT 编译 142 文件；二进制实测顺序链路与 `?blocked=1` 停止传播（详见 §10.25） |
| C4 validation 包 | 新包 `validation`：`Validator`（规则串/数组解析、nullable/sometimes、点号字段、只回第一条错误）、`RuleRegistry`（18 条规则 `match` 显式分发）、`Rules/*` 18 个规则类、`Arr` 点号读写、`ValidationException`；新增 `/api/test/validation`、phpunit `validation` suite、自检第 17 项 | validation 19 用例 / 96 断言；全仓 422 用例 / 1814 断言 / 0 跳过；自检 17 checks；AOT 编译 134 文件；二进制实测合法子集裁剪 + 5 条中文错误文案（详见 §10.24） |
| C3 session 包 | 新包 `session`：`Session`（惰性 start、get/set/put/pull/forget/flush、regenerate 先毁旧再换 ID、只在脏/fresh 时写）、`SessionManager`（cookie 解析/下发、handler 按 store 选型）、`FileSessionHandler`（tmp+rename、ID 校验）、`RedisSessionHandler`（`SET EX`）；`config/Session.php` + Registry 10 键 + `TYPEPHP_SKELETON_SESSION_*`；`GET /api/test/session`、phpunit `session` suite、自检第 16 项；顺带修 Exception 命名空间漏段与 `require`→`require_once` | session 23 用例 / 84 断言；全仓 402 用例 / 1717 断言 / 0 跳过；自检 16 checks；AOT 编译 112 文件；cookie 两连击实测 fresh→非 fresh、visits 递增（详见 §10.23） |
| C2 cache 包 | 新包 `cache`：`Store` 基类（键前缀 / 类型编码 / 计数器 / `forever`）、`ArrayStore`、`FileStore`（sha1 文件名 + tmp/rename）、`RedisStore`（`INCRBY` 原子计数）、`Cache` 门面；`config/Cache.php` + Registry 3 键 + `TYPEPHP_SKELETON_CACHE_*`；新增 `/api/test/cache`、phpunit `cache` suite、自检第 15 项 | cache 30 用例 / 100 断言；非 DB 分组 217 用例 / 1063 断言 / 2 跳过全绿；自检 15 checks；AOT 编译 107 文件 + 镜像冒烟全绿（scripts 见 §10.22）；顺带修掉 C1 遗留的 `RepositoryTest` 写死键数 38（改为对齐 `Registry::providers()`）（详见 §10.22） |
| C0+C1 Redis | compose 增 `redis:7-alpine`（关持久化、256MB allkeys-lru、`16379:6379`）；新包 `redis`：`Resp`/`RespReader`/`RedisConnection`/`RedisPool`/`Redis` 门面（无 `__call`、显式命令、键前缀只在门面层）；`config/Redis.php` 8 键 + 环境变量覆盖；`/api/test/redis` 验收 | redis 20 用例 / 47 断言；自检 14 checks（新增 RESP2 编解码）；第一方包增至 12 个；AOT 编译 107 文件（详见 §10.21） |
| B9 CMS 写操作 | `app/Service/Cms/NewsWrite.php`（白名单 + 长度按字符 + 分类存在 + 枚举区间 + 时间格式 + 写后回读）；`NewsController` 增 `store/update/destroy` + `payload()`（JSON / 表单双支持）；3 条写路由 | 全仓 326 用例 / 1351 断言 / 2 跳过（CmsNewsWriteTest 12 条）；自检 13 checks；AOT 编译 96 文件；二进制实测 201/200/404 + 400 文案（详见 §10.20） |
| B8 CMS 只读接口 | `Builder::whereAnyLike()`（分组括号 + `% _ \` 转义）；`app/Service/Cms/NewsQuery.php`（排序白名单、筛选、列裁剪、详情 + 关联）；`app/Controller/Cms/NewsController.php` + 3 条 `/api/cms/*` 路由；`NewsCate::tree()` | 全仓 314 用例 / 1321 断言 / 2 跳过（CmsNewsQueryTest 10 条）；自检 13 checks；AOT 编译 94 文件；二进制实测 `cate=6` total=6、`sortBy=evil` 400、`/999999` 404、分类树 2 层（详见 §10.19） |
| B7 真实 CMS 库 | `.doubao/make-cms-init.php` 从 `docs/sql_bak/web_20261031_0205.sql` 生成 `docker/mysql80-init/02_cms.sql`（库 `typephp_cms`、24 表、`general_ci`、跳过 >60KB 的单条 INSERT）；`Model` 新增 `$database` + `qualify()` 三级回落；`app/Model/Cms/` 七个模型（含 `menuTree()`、`cate()`、`newsList()`）；新增 `/api/test/cms` | 全仓 304 用例 / 1279 断言 / 2 跳过（CmsModelTest 12 条，7 张表逐张断言「模型属性 = 表列」）；自检 13 checks；AOT 编译 91 文件；`/api/test/cms` 实测 total=24、分类名非空、`permission_roots=3`（详见 §10.18） |
| B6 schema 包 | 新包 `schema`：`ServerVersion`（版本解析 + 4 个能力位）、`SchemaReader`（库/表/表概要/列/索引/引擎 + 字段裁剪 + 出参归一化 + 索引聚合）；**删除** `database/src/MetadataService.php`；`StatusController` 的 `databases()` 改用 `SchemaReader`，新增 `/api/server/tables`、`/api/server/table/{db}/{table}`；`config/Database.php` 加 `mysql90` profile、compose 加注释态 `mysql90` | schema 32 用例 / 138 断言（25 纯函数 + 7 集成）；全仓 292 用例 / 1245 断言；自检 13 checks；AOT 编译 86 文件；二进制实测 `/api/server/table/typephp_test/admin` = 5 列 + 2 索引，`no_such_table` 404（详见 §10.17） |
| B5.5 AOT 兼容加固 | `support/AotCompat.php`（12 必要 + 4 快照，每项带 `level`/`why`）、`TestController::aotCompat()` + `/api/test/aot`、`tests/AotCompatTest.php`（分级校验 + 下限守卫）；修 `Builder::where/orWhere/having` 改变参（不再依赖 `func_num_args`）、`Paginator::pages` 改 `intdiv` 上取整、`EnvOverride::toBool` 更名 `parseBool`（保留关键词方法）；自检加第 13 项 | 二进制内 `summary={"ok":true,"total":16,"required":12,"required_failed":0}`；全仓 260 用例 / 1107 断言 / 2 跳过；自检 13 checks；AOT 编译 85 文件；探针第 13 项实测 `func_num_args()=3`、第 14 项实测 `16/15=1`（详见 §10.16） |
| B1 连接池 | `ConnectionFactory`（profile 建连 + env 覆盖）、`ConnectionPool`（Channel 空闲队列、min/max、超时抛 `PoolTimeoutException`、非协程退化直连）、`DB`（`run`/`transaction`/`pool`）；**删除** `Connection`；`MetadataService` 改 `withServer()`；`TestController`、`StatusController` 改用 `DB::run` | database 7 用例（2 单测 + 4 集成 + 1 env 覆盖）；`/api/test/admin` c=100 达 20,584 rps、c=400 达 18,281 rps 零失败，容器 `RestartCount` 0 |
| A4 route 层 | 新包 `route`：`RouteCompiler` / `Route` / `RouteCollector` / `Dispatcher` / `DispatchResult` / `UrlGenerator`；`Kernel\Router` 改为薄封装；`support/Autoload.php` 补 `TypePhpSkeleton\Route\` | route 39 用例 / 291 断言；全仓 97 用例绿；AOT 编译 41 文件；镜像后 `POST /doctor` → 405 + `Allow: GET, HEAD`、`HEAD /doctor` → 200；random c=100 88,528 rps（详见 §10.6） |
| A5 kernel 管道 | `App` 管道 ①–⑩、`MiddlewareChain`/`NextHandler`（非闭包洋葱）、`MiddlewareResolver`、`ControllerInvoker`（参数注入）、`ResponseNormalizer`、`StaticFile`（304/穿越防护）、`ExceptionHandler`；新增 `config/Middleware.php` | kernel 15 用例 / 47 断言；全仓 112 用例绿；AOT 编译 51 文件；`/api/test/param/42` 注入成 `int 42`、静态 304 与穿越 404 实测通过（详见 §10.7） |
| B5 关联与预加载 | `orm/src/Relations/`：`Relation`（基类）+ `BelongsTo`/`HasOne`/`HasMany`/`BelongsToMany`；`Model` 增加 `newQuery()/hydrateRows()/setRelation()/relation()/hasRelation()` 与四个 protected 工厂；`Model::qualify()` 统一表名补全（中间表也走它）；关联结果存私有 `relations` 数组并在 `toRow()/fill()` 中排除 | orm 61 用例 / 150 断言（关联 8 条集成，核心断言是查询条数：belongsTo/hasMany/hasOne 预加载 1 条、belongsToMany 预加载 2 条，与父记录数无关）；全仓 255 用例 / 1049 断言；AOT 编译 84 文件；15 路由回归通过、`RestartCount` 0（详见 §10.15） |
| B4 模型与分页 | `orm` 再补 `Model`（抽象基类：find/findOrFail/first/all/paginate/create/updateById/deleteById + fromRow/toRow + qualifiedTable）、`Paginator`、`ModelNotFoundException`；`Model::query()` 支持「只写表名、库名由 `database.default_database` 补全」；`Builder::paginate()` 先 count 再取页（不改动原 limit/offset）；新增 `Config\Database::DEFAULT_DATABASE`（Registry 38 键）与 `/api/test/model` 验收路由；新增 `app/Model/Admin.php` | orm 53 用例 / 121 断言（10 条无库单测 + 7 条集成，含中文往返）；全仓 247 用例 / 1020 断言；AOT 编译 79 文件、`/api/test/model` 实测返回分页；顺带修复 admin 种子 16 行 `display_name` 双重编码（详见 §10.14） |
| B3 查询构造器 | 新增 `orm` 包：`Query\Builder`（where/orWhere/whereIn/whereNotIn/whereNull/whereNotNull/between/join/leftJoin/groupBy/having/orderBy/limit/offset/insert/update/delete/increment/decrement/first/get/value/count/exists）+ `Query\Identifier`（标识符白名单）+ `Query\Compiled`（SQL 与绑定同体）；`DB` 增加 `insert()` 取 `lastInsertId()` | orm 32 用例（30 编译期快照 + 2 集成，含 12 条注入拒绝）；全仓 226 用例 / 951 断言；AOT 编译 76 文件；14 条路由回归通过、`RestartCount` 0（详见 §10.13） |
| B2 SQL 日志 | 新增 `QueryLogger`（阈值/全量开关、SQL 压行与按字符截断、敏感绑定打码）+ `DB::select()`/`DB::execute()` 计时；`Config\Database` 加 `SLOW_QUERY_MS`/`LOG_QUERIES`，kernel 启动注入 `LoggerFactory::make('sql')`；新增 `/api/test/slow-sql` | database 14 用例（新增 7 条 QueryLogger 用例）；全仓 194 用例绿；AOT 编译 72 文件；实测慢查询落 `sql` channel、快查询不记、阈值/全量开关可被环境变量覆盖（详见 §10.12） |
| A9 迁移与回归 | `Config\Route::map()` → `routes(RouteCollector)`（`Router::fromCollector`）；8 个包的 `\Config\*` 读取统一切到 `Repository`；自检断言抽到 `support/SelfCheck.php`（run.php 与 PHPUnit 共用）；新增 `GET /api/server/database/{id:\d+}` 示例接口 | 全仓 187 用例 / 858 断言绿；`php tests/run.php` 12 项全 PASS；AOT 编译 71 文件；14 条路由回归全绿（详见 §10.11） |
| A8 cors 层 | 新包 `cors`：`CorsPolicy`（origin 白名单/子域通配/凭据回显/预检头）+ `CorsMiddleware`；新增 `config/Cors.php` 与 kernel 的**路由前中间件阶段**（`RoutingCore` + `App::route()`） | cors 19 用例 / 51 断言；全仓 174 用例绿；AOT 编译 70 文件；预检 204、非白名单无 `Allow-Origin`、404 亦带头（详见 §10.10） |
| A7 config 层 | 新包 `config`：`Repository`（dot-key 读取 + 进程级缓存）、`Registry`（28 个键的静态表）、`EnvOverride`（`TYPEPHP_SKELETON_*` 覆盖 + 类型转换）；`App::create()`/`Kernel::serve()` 改为经 Repository 取值 | config 16 用例 / 207 断言（含双向覆盖校验）；全仓 152 用例绿；AOT 编译 66 文件；`/api/test/config` 实测取值与环境变量覆盖（详见 §10.9） |
| A6 log 层 | 新包 `log`：`Level`/`Record`/`LineFormatter`/`JsonFormatter`/`AbstractHandler`/`FileHandler`/`StreamHandler`/`CoroutineLock`/`Logger`/`LoggerFactory`；新增 `config/Log.php`；`RequestLogMiddleware` 改用 Logger | log 24 用例 / 52 断言（2 例并发用例无 Swoole 时 skip）；全仓 136 用例绿；AOT 编译 63 文件；`/api/test/log` 落盘、`docker stop` 后缓冲刷出（详见 §10.8） |

### 10.2 相对拆解的偏离（已落地，需同步后续任务）

1. **`Connection` 直接删除而非保留**：任务表原写「`Connection`（单条 PDO 连接）」，实际保留它会诱使业务代码继续共享连接，B1 后统一走 `DB::run()` 门面。
2. **`Transaction` 不做独立类**：并入 `DB::transaction()`（commit/rollback + 异常自动回滚），避免出现「事务对象可跨协程持有」的错误用法。
3. **新增 `TYPEPHP_DB_HOST` / `TYPEPHP_DB_PORT` 覆盖**：容器内用 compose DNS `mysql80`，宿主机跑 PHPUnit 时指向 `127.0.0.1:33068`；A7 的配置包收敛 env 时需一并收编。
4. **`project.yml` 的 `ignore` 必须逐包显式列出 `tests`**（不支持 glob），新增包的 `tests/` 目录记得补一行，否则单测类会被当源码编译并报 `inherits from a non-existent class`。

### 10.3 SP4 结论（可定稿）

单连接共享在 Swoole 协程下不安全：并发 ≥2 时 AOT 进程被直接终止，不是抛异常，`try/catch` 无效。
连接必须「每协程独占」，池上限不是越大越好——同机实测 `POOL_MAX` 16 / 32 / 64 对应 c=100 吞吐 20,584 / 19,036 / 18,304 rps，取 16。

### 10.4 A2 http 层（已完成）

| 交付 | 说明 |
|---|---|
| `http/src/SwooleRequestAdapter` | Swoole 请求 → `Contracts\Request`，覆盖 method/path/query/post/headers/cookies/files/rawBody/clientIp；嵌套参数压平为 `tags[0]` 键 |
| `http/src/SwooleResponseWriter` | Response → Swoole 响应：状态、头、Content-Length、gzip 协商、Cookie |
| `http/src/MimeTypes` | 扩展名 → MIME 静态表 + `withCharset()` + `isCompressible()` |
| `http/src/UploadedFile` | 实现新增的 `Contracts\UploadedFileInterface`，`moveTo()` 自动建目录、优先 `rename()` |
| 契约变更 | `contracts` 新增 `UploadedFileInterface`；`Request` 追加末尾可选的 `files` 与其访问器（向后兼容） |
| 验证接口 | `GET/POST /api/test/echo`（请求无损回显）、`POST /api/test/upload`（落盘 + sha1） |

验收实测（容器内 curl）：头全部小写回显、Cookie 解析正确、rawBody sha1 与本地一致、上传文件 sha1 一致、
1750B JSON 在 `Accept-Encoding: gzip` 下压到 235B（`Content-Encoding: gzip` + `Vary`）；9 个既有路由全部 200/404 正常，`RestartCount` 0。

**偏离与注意**

1. `files` 落在 **contracts 的 `Request`** 而非 http 包，否则 kernel/控制器无法在不依赖 http 包的前提下读上传文件。
2. `zlib` 已加入 `project.yml` 的 `ext-deps`（`gzencode` 需要），后续 E 阶段换构建环境时别丢。
3. `Response::headers` 是 `array<string,string>`，一条响应只能带一个 `Set-Cookie`；多 Cookie 走 `SwooleResponseWriter::cookie()`（A5 引入 Session 时必须用它）。
4. 上传落盘目录 `runtime/uploads` 需可写，A3 的 dist 便携包启动器要保证工作目录可写。

### 10.5 A3 server 层（已完成）

| 交付 | 说明 |
|---|---|
| `server/src/ListenConfig` | 不可变监听配置 + `fromConfig()` + `toServerSettings()` + `isValid()` |
| `server/src/HttpServer` | 协程 HTTP 监听器：`Coroutine\Http\Server` 装配、在途计数、drain 执行 |
| `server/src/InFlight` | 在途计数 + draining 标记 + `waitUntilIdle()`（sleep 可注入，便于单测） |
| `server/src/DrainTrigger` | 排水标记文件轮询（50ms 协程循环） |
| `server/src/ServerManager` | 生命周期门面，kernel 只调它 |
| `contracts/src/HttpHandlerInterface` | server 只认这个契约，不认识路由/中间件 |
| `kernel/src/RouterHandler` | 把 Router 包装成 HttpHandlerInterface |
| `docker/entrypoint.sh` + `stop_grace_period: 15s` | SIGTERM → 标记文件 → 服务端 drain 的桥接 |

验收实测：1.5s 慢请求进行到 400ms 时 `docker stop` → curl 拿到 `200` 与完整 body（`slept_ms=1498`）、
`docker stop` 耗时 1.41s、容器 `exit 0`、日志 `draining (inflight=1)` → `drained (inflight=0)`。
10 条路由回归全绿，压测 random c=100 95,591 rps、admin c=100 14,875 rps，`RestartCount` 0。

**偏离（相对原拆解）**

1. 停机信号**没有走** `Swoole\Process::signal`：AOT 下它返回 true 但回调永不执行，SIGTERM 直接杀进程（exit 255）。
2. 官方推荐 bin 模式用的 `pcntl` 也不行：dist 里不含 `pcntl.so`（只静态编进 builder 的 PHP），运行期取不到函数。
3. `Swoole\Timer::tick()` 在 AOT 里会让进程启动约 1 秒后静默 `exit 255`（crash loop），改协程 `while + Coroutine::sleep` 轮询。
4. 因此新增 `docker/entrypoint.sh`（PID 1 用 shell 捕获 SIGTERM → `touch runtime/drain.flag`），并把
   `Config\Server::DRAIN_FLAG_FILE` / `GRACEFUL_TIMEOUT` 纳入配置；`docker-compose.yml` 的 app 加 `stop_grace_period: 15s`。
5. drain 顺序必须是「先去在途 → 再等排空 → 最后 `shutdown()`」；先 shutdown 会掐断在途请求。

⚠️ 这些约束应在 A5/E 阶段重构时保留：**任何信号/Timer 需求先按上述结论验一遍再写码。**

### 10.6 A4 route 层（已完成）

| 交付 | 说明 |
|---|---|
| `route/src/RouteCompiler` | 模板 → 正则 + 变量表，**注册期编译一次**；支持 `{id}`、`{id:\d+}`、可选段 `[/{x}]` 与嵌套 |
| `route/src/Route` | 不可变：方法集、路径、处理器、名字、中间件、编译产物；`allows()` / `allowedMethods()`（GET 自动补 HEAD） |
| `route/src/RouteCollector` | `add/get/post/put/patch/delete/head/options/any/group/resource/fallback`；静态路由进精确索引，动态路由按注册顺序 |
| `route/src/Dispatcher` | 静态索引 → 动态路由 → 405（带 `Allow`）→ fallback/404；`HEAD` 回落 `GET`；路径尾斜杠归一化 |
| `route/src/DispatchResult` | 200/404/405 三态 + `params` + `allowed` |
| `route/src/UrlGenerator` | 具名路由反查，可选段按需省略，缺必填参数抛 `MissingRouteParameterException` |
| `kernel/src/Router` | 改为 `Route::map()` → `RouteCollector` → `Dispatcher` 的薄封装，对外 API 不变 |
| `support/Autoload.php` | 补 `TypePhpSkeleton\Route\` 前缀（自检脚本不走 Composer） |

**动态路由分桶（关键优化，实测撞出来的）**：初版按注册顺序线性 `preg_match` 扫全部动态路由，
5000 条路由下最坏分发 **28.1 ms/次**（5001 次正则 ≈ 36 QPS），完全不可用。改为按**首个静态段分桶**
（`/user/{id}` → 桶 `user`；`/{lang}/x` → 通配桶，两者按下标归并保序）后：

| 场景（5000 条动态路由 + 静态路由） | 线性扫描 | 分桶后 | 
|---|---|---|
| 静态路由命中 | — | 0.40 µs（248 万 QPS） |
| 动态命中（最后注册那条） | 28,109 µs | **1.03 µs**（97 万 QPS） |
| 动态命中（桶内最后一条） | 28,109 µs | 0.93 µs |
| 未命中 | — | 0.53 µs |

分桶把最坏情况降了 **2.7 万倍**，且不改变「先注册先命中」的语义（通配桶与业务桶按注册下标归并）。

**验收实测**：`phpunit` 97 用例 / 440 断言（route 新增 39 用例 / 291 断言）、`php tests/run.php` 9 项全 PASS、
AOT 编译 41 文件通过、镜像重建后 11 条路由全 200、`POST /doctor` → `405 + Allow: GET, HEAD`、`HEAD /doctor` → 200、
`GET /nope` → 404、`RestartCount` 0。压测 random c=100 **88,528 rps / P50 1.04ms**（路由从哈希表换成 Dispatcher 无回归）。

**偏离（相对原拆解）**

1. 新增 `DispatchResult` 值对象（原拆解只写「命中 / 405 / 未命中」，没有约定返回结构）。
2. 动态路由**按首段分桶**，不是简单的「按注册顺序全表扫描」——原拆解的性能验收项（5000 条路由）逼出来的。
3. `Route::handler` 声明为 `array` 而非 `callable`：TypePHP 对 `callable` 声明的 lowering 不完整，统一用数组保存。
4. 路由参数注入控制器形参**没有**在 A4 做，留给 A5 的 `ControllerInvoker`；A4 只保证命中判定与 `params` 提取正确。
5. `group()` 的回调依赖运行时闭包调用，A4 单测覆盖但没有 AOT 运行时用例——**A9 迁移 `Config\Route` 时必须在 AOT 下验一遍**。

### 10.7 A5 kernel App 管道（已完成）

| 交付 | 说明 |
|---|---|
| `kernel/src/App` | 组合根，按 3.1 的 ①–⑩ 串起：静态文件 → 全局中间件 → 路由 → 控制器/路由/方法中间件 → 调用 → 归一化 → 异常 |
| `kernel/src/MiddlewareChain` + `NextHandler` | 洋葱模型；**不用递归闭包**，用可调用对象持有「剩余中间件 + 下标」，AOT 可静态编译 |
| `kernel/src/MiddlewareResolver` | 类名 → 实例，进程内缓存（常驻服务下不重复 new） |
| `kernel/src/ControllerInvoker` | `Request` + 路由参数按形参名注入并按类型转换；签名按 `类::方法` 缓存；只有 `(Request)` 时走快路径 |
| `kernel/src/ResponseNormalizer` | `Response` 原样 / `array` → JSON / `string` → HTML |
| `kernel/src/StaticFile` | `public/` 直出 + 路径穿越防护 + `ETag`/`If-Modified-Since` 304 + `HEAD` 空体 |
| `kernel/src/ExceptionHandler` | debug 开关；`InvalidArgumentException`/`UnsupportedParameterException` → 400，其余 → 500 |
| `config/Middleware` | 新增：`global()` / `controllers()` / `methods()`，全局默认只挂 `RequestLogMiddleware` |
| `Router` | 新增 `resolve()`（返回 `DispatchResult`）与路由级中间件入参；`RouterHandler` 改为包 `App` |

**管道顺序**（webman 一致）：全局 → 控制器 → 路由 → 方法，同层按数组顺序，洋葱先入后出。404 **不走**中间件；
注册 fallback 才走 fallback 自己的中间件，且最终状态码仍被强制改写为 404。

**验收实测**：`phpunit` 112 用例 / 487 断言（kernel 新增 15 用例 / 47 断言，含中间件顺序 8 条日志断言、
短路、404 不过中间件、fallback 保持 404、参数注入类型转换、异常 debug 开关、静态 304/穿越/HEAD）；
AOT 编译 51 文件；镜像后 `GET /api/test/param/42` → `{"id":42,"id_type":"integer","name":"anonymous"}`、
`/param/43/bob` → `name=bob`、`/param/abc` → 404、`/test/demo.html` → 200 + `ETag`（带 `If-None-Match` 回 304）、
`/../secret` → 404、`RestartCount` 0。

**性能 A/B（同一环境连续测量，c=100，变体逐次重建镜像）**

| 变体 | random rps（3 次） | 相对直连 |
|---|---|---|
| 直连 `Router::dispatch`（旧路径） | 80,716 / 73,851 / 54,708 | 基准 |
| App 管道 + 全局中间件（初版） | 52,000 / 37,740 / 35,655 | −35% |
| App 管道 + 快路径 + 静态快速排除（当前） | 63,038 / 58,290 / 44,724 | −22% |

两处优化（都在链上，非业务）：
1. `RequestLogMiddleware` 在 `DEBUG=true` 下每请求 `error_log` 到 stderr，实测把 random 从 88.5k 压到 **33.3k**，
   因此 `Config\App::DEBUG` 默认改为 **false**（需要日志时手动改回），生产不该带 per-request stderr 写。
2. `StaticFile` 先做「末段有无扩展名」快速排除，避免所有 API 请求都吃一次 `realpath` + `stat`；
   `ControllerInvoker` 对 `(Request)` 签名走快路径、`MiddlewareChain` 单层时省掉 `NextHandler` 分配。

**偏离（相对原拆解）**

1. **无扩展名的静态文件不再直出**：快速排除是按「末段是否带 `.`」判断的，`public/foo` 这种会走路由（需要时显式注册）。
   换来的是每个 API 请求省掉一次 `realpath` + `stat`。
2. **kernel 新增对 http 包的依赖**（用 `MimeTypes` 做静态文件 `Content-Type`），依赖图里原本是同层兄弟；不构成环。
3. `Config\App::DEBUG` 默认从 `true` 改为 `false`：per-request 日志在压测下 −62%，不能作为默认。
4. 中间件**只支持类名字面量**（`['Class']`），不支持 webman 的 `['Class', $params]` 带参形式——参数化等 A7 容器。
5. 控制器形参只支持 `Request` + 标量（int/float/bool/string/array）；其它类型抛 `UnsupportedParameterException` → 400，
   依赖注入留给 A7。
6. `App::handle` 里 304/405 直接返回、不经过中间件（404 也是），与「404 默认不走中间件」保持一致；如需审计 405 请注册 fallback。

### 10.8 A6 log 层（已完成）

| 交付 | 说明 |
|---|---|
| `log/src/Level` | PSR-3 八级 + 数值阈值（debug 100 … emergency 600） |
| `log/src/Record` | 不可变记录，时间在**构造时**定格（`Y-m-d\TH:i:s.uP`） |
| `log/src/LineFormatter` / `JsonFormatter` | 人读单行 / 采集器 JSON；换行统一压成 `\n` 字面量，保证「一行一条」 |
| `log/src/AbstractHandler` | 阈值判断 + 字节缓冲（默认 8KB）+ 加锁钩子 |
| `log/src/FileHandler` | 按日切割 `runtime/logs/<channel>-YYYY-MM-DD.log`，句柄复用；跨天自动换文件 |
| `log/src/StreamHandler` | stdout/stderr（容器采集用），不缓冲 |
| `log/src/CoroutineLock` | `Coroutine\Channel(1)` 信号量；非协程/无扩展时降级为 no-op（`Swoole\Lock` 会阻塞整个事件循环，不能用） |
| `log/src/Logger` | PSR-3 方法集 + `{key}` 占位替换 + `Throwable` 描述（类: message @ file:line + 5 帧） |
| `log/src/LoggerFactory` | 按 `Config\Log` 组装并按 channel 缓存；`flushAll()` / `closeAll()` |
| `config/Log.php` | `PATH` / `LEVEL` / `FORMAT` / `FLUSH_BYTES=8192` / `STDOUT` / `HTTP_ACCESS_LOG` |
| `App\Middleware\RequestLogMiddleware` | 改为走 `Logger`（channel `http`），不再 `error_log` |

**为什么必须有缓冲**：A5 的教训是 `error_log()` 每请求一次 stderr 系统调用 → random c=100 从 88.5k 掉到 33.3k。
A6 把写日志变成「拼字符串 + 追加到 8KB 缓冲」，实测（同一环境连续测量，c=100，random）：

| 配置 | rps | 说明 |
|---|---|---|
| 无访问日志（`HTTP_ACCESS_LOG=false`，默认） | 56,264 / 32,828 | 与 A5 关闭日志后的区间一致（机器噪声大） |
| 访问日志开启（缓冲 8KB） | 29,284 / 29,992 | **稳定 -45%~-50%**，p99 从 3.8ms 抬到 77ms（刷盘抖动） |
| （对照）A5 直接 `error_log` | 33,300 | 系统调用逐条写 stderr |

结论：**逐请求访问日志在 60k QPS 级别不划算**，默认关闭；生产应交给网关/nginx 访问日志，应用内只记错误。
`FLUSH_BYTES=0`（每条落盘）只用于调试，别用于压测。

**优雅退出刷盘（实测）**：`Kernel::serve()` 注册 `register_shutdown_function(LoggerFactory::flushAll())`。
验证方式：请求 `/api/test/log?msg=shutdown-flush-probe`（只写缓冲、文件里还没有）→ `docker stop`
→ 重新 `docker start` 后 `tail runtime/logs/app-YYYY-MM-DD.log` 能看到该行。AOT 下 `register_shutdown_function` 可用。

**验收实测**：`phpunit` 136 用例 / 539 断言（log 新增 24 用例 / 52 断言，其中 2 例并发用例在无 Swoole 的 CLI 下 skip）；
AOT 编译 63 文件；镜像后 7 条路由全 200、`/api/test/log` 落盘、`docker stop` 后缓冲刷出、`RestartCount` 0。

**偏离（相对原拆解）**

1. `FormatterInterface` 放在 log 包而非 contracts：格式化器只被 log 包消费，放进 contracts 会让契约层无谓变大。
2. `Config\Log::HTTP_ACCESS_LOG` 默认 **false**：实测 -45%~-50%，不能作为默认。
3. `HandlerInterface` 的 `close()` 负责刷缓冲；`Logger::flush()` 供停机路径调用，二者分工不要混。
4. 协程并发用例（100 协程 × 20 行无交错）需要 Swoole 扩展，本机 PHP CLI 没有 → 自动 skip，需在 AOT 镜像内单独跑。
5. 时间渲染用 `DateTimeImmutable` 按时区解析：`strtotime()+date()` 会按进程时区重算（容器 UTC 与 CST 差 8 小时），测试直接暴露了这个问题。
6. 缓冲意味着**被 SIGKILL 时最多丢 8KB 尾部日志**；正常 `docker stop` 走 shutdown 刷盘不丢。

### 10.9 A7 config 层（已完成）

| 交付 | 说明 |
|---|---|
| `config/src/Repository` | `get($key, $default)` / `has` / `all` / `misses` / `envName` / `reset` / `setLogger`；首次读取把全部键算一遍后缓存（进程级快照） |
| `config/src/Registry` | 28 个键的**静态表**：`'app.debug' => static fn(): bool => \Config\App::DEBUG`，外加 `classes()` 键段 → 配置类映射 |
| `config/src/EnvOverride` | `TYPEPHP_SKELETON_<KEY>` 覆盖；按原值类型转换（bool/int/float/array-JSON/string） |
| `Config\*`（4 个类） | 未改动，仍是唯一的配置真源；`App::create()`、`Kernel::serve()` 改经 Repository 取值 |

**为什么是静态表**：`new ('Config\\' . ucfirst($seg))` 这种动态类名 AOT 编译器看不见、会漏编（与 A4/A5 同一类坑）。
表里的箭头函数直接读常量，编译期折叠成字面量，运行时零反射零拼接，`get()` 退化成一次数组查表。

**未知键策略**：返回调用方默认值 + 记 miss + **同进程只告警一次**（`$warned` 闸门）。
理由：配置笔误不该让线上请求 500；而每请求告警会把日志刷爆（A6 的教训）。

**防漂移（本阶段最有价值的一条测试）**：`RegistryCoverageTest` 双向校验
「`Config\*` 常量 ⊆ 注册表」与「注册表的每个键 → 真实存在且取值相等的常量」。
漏登记一个常量不再需要等到线上吃到默认值才发现。

**AOT 实测**
- CLI：`$env:TYPEPHP_SKELETON_APP_DEBUG=1` → `bool(true)`；清空后 → `bool(false)`。
- 二进制：`docker run -e TYPEPHP_SKELETON_APP_DEBUG=1 -e TYPEPHP_SKELETON_SERVER_MAX_CONN=8192 -e TYPEPHP_SKELETON_LOG_LEVEL=debug`
  → `/api/test/config` 依次返回 `true` / `8192` / `debug`，说明 `getenv()` 在 AOT 二进制里可用。
- 未知键告警落盘：请求 `?key=app.typo` 后 `docker stop` → `runtime/logs/config-2026-12-01.log` 出现
  `config.WARNING: config key not registered: app.typo {"key":"app.typo","known":28}`；再查 `server.nope` 不重复告警（闸门生效）。

**验收实测**：`phpunit` 152 用例 / 746 断言（config 16 用例 / 207 断言）、6 跳过；
AOT 编译 66 文件（63 + config 包 3 个）；镜像后 9 条路由全 200、`RestartCount` 0；风格 108 文件零差异。

**偏离（相对原拆解）**

1. 包命名空间取 `TypePhpSkeleton\Config`，与 app 层 `Config\*` 并存——已在 README 用一张两行表说清「谁是配置、谁是引擎」，避免混淆。
2. `Registry::classes()` 只列 4 个有常量的配置类；`Config\Route`（路由表）与 `Config\Middleware`（中间件表）是方法返回值，不进 Registry，仍走原有调用方式（A9 也不会改）。
3. 环境变量覆盖做在 `Registry` 取值之后、缓存之前，因此**热更新不支持**：改 env 必须重启（与 AOT 编译期配置的定位一致）。
4. kernel 的 composer.json 补了 `config`/`log` 两个依赖：此前 kernel 直接用 `\Config\Log::` 与 `\TypePhpSkeleton\Log\` 却没声明，靠路径仓库「碰巧可见」，属于隐性依赖。
5. 只接了 `server.public_path`/`app.debug`/`server.http_compression` 三处：其余仍读常量，留到 A9 迁移统一改，避免本阶段一次性动 8 个包的调用点。

### 10.10 A8 cors 层（已完成）

| 交付 | 说明 |
|---|---|
| `cors/src/CorsPolicy` | 纯计算策略：origin 白名单（精确 / `*.example.com` / `https://*.example.com`）、方法白名单、凭据模式下强制回显 origin、预检头组装；`fromConfig()` 走 Repository |
| `cors/src/CorsMiddleware` | 全局形态中间件：无 `Origin` 直接放行；预检回 204 短路；实际请求补头并**按 token 合并 `Vary`** |
| `config/Cors.php` | `ENABLED` / `ORIGINS` / `METHODS` / `HEADERS` / `EXPOSE_HEADERS` / `CREDENTIALS` / `MAX_AGE`（7 个常量进 Registry，双向覆盖测试自动校验） |
| `kernel/src/RoutingCore` + `App::route()` | 新增**路由前中间件阶段**：`App::handle()` 里静态文件之后、路由匹配之前 |

**撞出来的结构问题（本阶段主要收获）**：第一版把 CORS 挂 `Config\Middleware::global()`，实测预检返回
**405 Method Not Allowed 且没有 `Allow-Origin`**。根因是 A5 定的行为——405/404 在 `App::handle()` 里
`router->resolve()` 之后就 return 了，**根本不进全局中间件链**；而预检是 `OPTIONS`，路由表里没有 OPTIONS 方法，
必然 405。这不是 CORS 写错了，是「中间件链的起点在路由之后」这个结构缺陷。

修法：把路由阶段抽成 `App::route()`，加 `preRoutingMiddleware` 阶段（末环是 `RoutingCore`），
`Config\Middleware::preRouting()` 挂 CORS。**没有路由前中间件时不建链**，常规请求零额外分配。
A5 的「404/405 不走中间件」保持不变，只是多了一个「早于路由」的正式挂载点。

**实测（AOT 二进制）**

| 场景 | 结果 |
|---|---|
| `GET /api/test/random` + `Origin` | `200` + `Allow-Origin: *` + `Vary: Origin` + `Expose-Headers` |
| `OPTIONS /api/test/echo` + `Origin` + `ACRM: POST` | `204` + `Allow-Methods` / `Allow-Headers` / `Max-Age` / `Vary` |
| 无 `Origin` | `200`，**无任何 CORS 头**（零开销路径） |
| `GET /api/no/such/route` + `Origin` | `404` **也带** `Allow-Origin`（证明挂在路由前） |
| 白名单 `["https://a.example","https://*.example.com"]`（env 覆盖） | 精确 origin → 回显；子域 → 回显；`https://evil.example.org` → 无 `Allow-Origin`；其预检 → `204` 仅 `Vary` |

**验收实测**：`phpunit` 174 用例 / 844 断言（cors 19 用例 / 51 断言，kernel 18 用例）、6 跳过；
AOT 编译 70 文件；镜像后全部路由 200、预检 204、`RestartCount` 0；风格 114 文件零差异。

**偏离（相对原拆解）**

1. 新增「路由前中间件」阶段（拆解里 A8 只写了 `CorsMiddleware`）：不新增这一层，预检在 A5 的 404/405 早期返回下**不可能**拿到 204。
2. `Config\Cors::ORIGINS` 默认 `['*']` 且 `CREDENTIALS = false`：开发期开箱可用；两者互斥，生产要同改（文档已写）。
3. 非白名单预检回 **204 而不是 403**：不给未授权站点任何策略指纹，浏览器侧效果一致（无 `Allow-Origin` 即失败）。
4. `Vary` 用 token 合并而非直接覆盖：`StaticFile` 与压缩路径也会写 `Vary`，覆盖会让中间缓存串站。
5. CORS 只补头不做访问控制：真正的鉴权仍归鉴权中间件，避免「以为 CORS 能挡请求」的误解。

### 10.11 A9 全仓迁移与回归（已完成，A 阶段收口）

| 迁移项 | 之前 | 之后 | 影响面 |
|---|---|---|---|
| 路由表 | `Config\Route::map(): array`（`"METHOD /path" => handler`） | `Config\Route::routes(RouteCollector)` 声明式；`Router::fromCollector()` 新增，`fromRoutes()` 保留给测试 | `config/Route.php`、`kernel/Router.php` |
| 配置读取 | 各包直接 `\Config\X::CONST`（8 处包内 + 6 处 app） | 统一 `Repository::get('x.y', 默认值)` | `server/ListenConfig`、`log/LoggerFactory`、`database/{ConnectionFactory,ConnectionPool,DB}`、`app/{IndexController,TestController,StatusController,RequestLogMiddleware}` |
| 自检 | `tests/run.php` 里 9 条临时 `check()` | 断言搬进 `support/SelfCheck.php`（12 项），`run.php` 只打印；`tests/SelfCheckTest.php` 用 `#[DataProvider]` 逐条映射 | `support/`、`tests/` |
| 示例接口 | — | `GET /api/server/database/{id:\d+}` → 形参 `int $id` → Repository 取 profile（剔除 password） | `StatusController::database()` |

**为什么保留 `tests/run.php` 而不是删掉**：它只依赖 `support/Autoload.php`，在没有 Composer/vendor 的
机器或容器里仍能一条命令体检；但单测需要断言粒度。两套逻辑各写一份必然漂移，所以**断言只写一份**
（`SelfCheck`），`run.php` 打印、PHPUnit 断言，改一处两边同时生效。

**迁移期的两个判断**

1. `Config\Middleware`（结构表）与 `Config\Route`（路由表）**不进 Repository**：它们返回的是「类名数组/注册动作」，
   不是标量配置，套 `dot.key` 反而多一层间接。文档明确这条边界，避免后人以为漏迁。
2. `Router::fromRoutes()` 保留：kernel 的 15 条既有测试与 `Route` 包单测都用它，删掉只是自伤；
   但 `Router::make()` 已切到 `fromCollector()`，也就是说**生产路径只有一条**。

**验收实测（AOT 镜像）**：14 条路由全绿（`/api/server/database/1`、`/2` → 200，`/9` → 404，
`POST /api/test/echo` → 200）；`php tests/run.php` → `12 checks, 0 failed`；
`phpunit` 187 用例 / 858 断言、6 跳过；AOT 编译 71 文件；风格 116 文件零差异；`RestartCount` 0。
环境变量覆盖在二进制里确实生效：`TYPEPHP_SKELETON_LOG_LEVEL=debug` → `app.DEBUG: migrated-log-level` 落盘。

**压测**：random c=100 两轮 **46,944 / 47,831 rps**，p99 3.8–3.9ms，与 A8 同区间（Repository 读是进程级缓存，
热路径只有一次数组查表）。

**偏离（相对原拆解）**

1. 拆解写的「`RequestLogMiddleware` 改 `process`」在 A1/A6 已完成，本轮只把它内部的 `Config\Log` 换成 Repository，未重复改签名。
2. 拆解写的「`tests/run.php` 改为 PHPUnit」执行成「**断言共用、入口保留**」：直接删脚本会丢掉「无 Composer 环境自检」这个能力。
3. 「现有控制器签名加路由参数」不需要逐个改——A5 的 `ControllerInvoker` 已按形参名注入，本轮只补了一个真正用上它的接口。
4. `Config\Middleware`/`Config\Route` 明确不迁 Repository（见上），属于**有意保留**而非遗漏。
5. 迁移前先打了 git 提交 `e161893` 作回滚点，改动集中在「路由装配 + 配置读取点」，业务行为零变更（14 路由回归对照）。

### 10.12 B2 SQL 日志与慢查询（已完成）

| 交付 | 说明 |
|---|---|
| `database/src/QueryLogger` | `measure($sql, $bindings, $ms)`；`>= threshold` 记 warning，`log_queries=true` 时快查询也记 debug；`normalize()` 压成一行、按字符截断；`mask()` 给 `password/token/secret/key/credential` 打码 |
| `database/src/DB` | 新增 `setQueryLogger()`、`select()`、`execute()`；`timed()` 用 `finally` 计时，异常也记（否则最该看的慢 SQL 恰好漏掉） |
| `config/Database.php` | `SLOW_QUERY_MS = 100`、`LOG_QUERIES = false`（两个键进 Registry，双向覆盖测试自动校验） |
| `kernel/src/Kernel` | 组合根注入 `QueryLogger::fromConfig(LoggerFactory::make('sql'))`——database 包只认 `LoggerInterface` |
| `/api/test/slow-sql?ms=150` | 端到端验收入口：`SELECT SLEEP(:seconds)` |

**两个容易写错的地方**

1. **截断必须按字符**：`substr` 按字节切会把多字节字符劈成半个，`JsonFormatter` 里的 `json_encode` 直接抛错——日志组件自己崩掉，比不记更糟。改用 `mb_substr` 并在 `database/composer.json` 声明 `ext-mbstring`。
2. **计时放 `finally`**：SQL 抛异常（超时、死锁）恰恰是最需要日志的场景，写在 try 里会漏。

**实测（AOT 容器）**

| 场景 | 结果 |
|---|---|
| 默认阈值 100ms，请求 `?ms=150` | `sql-2026-12-01.log`：`sql.WARNING: slow sql 159.94ms: SELECT SLEEP(:seconds) AS slept {"ms":159.94,"bindings":{"seconds":0.15},"threshold_ms":100}` |
| `?ms=0` | 200，**不记**（只记慢查询） |
| `-e ..._SLOW_QUERY_MS=300 -e ..._LOG_QUERIES=1` | 156ms 那笔**无 WARNING**，只有 `sql.DEBUG`；`/api/test/config?key=database.slow_query_ms` 返回 `300` |

**验收实测**：194 用例 / 887 断言（database 14 用例 / 31 断言，其中 4 条需 MySQL 的连接用例 skip）；`php tests/run.php` 12 项全 PASS；AOT 编译 72 文件；14+1 条路由回归通过；`RestartCount` 0。

**顺带清理（方案 A 的落地）**：仓库里那份 `.env` 是**死文件**——没有任何代码或 compose 读它，且 4 个变量名全不符合
`Repository::envName()`（`TYPEPHP_SKELETON_DEBUG` vs `..._APP_DEBUG`、`..._DEFAULT_SERVER=mysql80` 还是主机名而非 profile id）。
按「参考 webman 把配置写在 PHP 文件」的方案处理：删 `.env`、`.gitignore` 补 `.env`、`.env.example` 重写成**覆盖清单**
（与 37 个键一一对应），compose 的 `environment:` 改成有效名字。配置真源仍是 `config/*.php` 的类常量。

**偏离（相对原拆解）**

1. 原拆解只要求「慢查询日志」，实际把 `DB::query` 换成了 `select()/execute()` 两个显式方法：`run()` 拿的是 `PDO`，外部无法知道 SQL 文本与绑定，否则记录只能靠 PDO 驱动日志，做不到「带绑定参数」。
2. `QueryLogger` 自己不做缓冲/落盘，只调 `LoggerInterface`：这是「不在 database 包依赖 log 具体类」的直接结果，缓冲留给 log 包统一处理。
3. 增加了 `log_queries` 全量开关（拆解只提阈值）：排障时经常需要看**非慢** SQL，没有开关就得改阈值到 0，等于全量记且无法与慢查询区分级别。
4. 未做 SQL 指纹聚合（同类 SQL 合并计数）：需要哈希与滑动窗口，属于 B3/监控范畴，本轮不掺进来。





### 10.13 B3 查询构造器（已完成）

| 交付 | 说明 |
|---|---|
| `orm/src/Query/Builder` | `table/select/where/orWhere/whereIn/whereNotIn/whereNull/whereNotNull/between/join/leftJoin/groupBy/having/orderBy/limit/offset` + `insert/update/delete/increment/decrement` + `first/get/value/count/exists`；`compile()/compileCount()/compileExists()/compileInsert()/compileUpdate()/compileDelete()/compileIncrement()` 返回可断言的 `Compiled` |
| `orm/src/Query/Identifier` | 标识符白名单：`^[A-Za-z_][A-Za-z0-9_]{0,63}$`，支持 `col` / `table.col` / `table.*` / `col as alias`，通过后加反引号 |
| `orm/src/Query/Compiled` | `sql` + 顺序 `bindings` 同体返回，单测可直接断言两者 |
| `database/src/DB::insert()` | 取 `lastInsertId()` 必须与 `execute()` 在同一条连接上，故单开方法（同样走 `timed()` 计时） |

**三个设计决定及理由**

1. **不用 `__call`**：AOT 下魔术方法在编译期看不见方法名，拼错只能运行时炸；显式签名让编译器看见全部调用面。
2. **不提供 `whereRaw()`**：原生片段一开，标识符白名单就形同虚设。复杂条件用组合方法或固定 SQL + `DB::select()`。
3. **`LIMIT/OFFSET` 内联整数**：`ATTR_EMULATE_PREPARES=false` 时 `LIMIT ?` 绑字符串会报错；`(int)` 强转后拼接不存在注入可能。

**本轮踩到并记录的坑**

| 坑 | 现象 | 解法 |
|---|---|---|
| `static fn` 里用了 `$this` | 集成测试 `Using $this when not in object context` | 改普通闭包 |
| DSN 不带 `dbname` | `table('admin')` → `SQLSTATE[3D000] 1046 No database selected` | 集成测试与探针统一写 `typephp_test.admin`（顺带验证 `table.col` 白名单） |
| `composer update` 卡住 | 前台上限 300s 被转后台，仍无输出 | `COMPOSER_DISABLE_NETWORK=1`（path repository 不需要外网，走本地缓存） |
| 空 `IN` | 直接拼会得到 `IN ()` 语法错 | 空数组生成 `0 = 1` / `1 = 1` 常量条件 |
| `value()` 空结果 | `$rows[0][...] ?? null` 先求值 `$rows[0]`，空数组下照样越界 | 先 `if ($rows === []) return null` |
| 文档批量 `Replace` | 同一行在文件里出现两次 → 插出重复表格行 | 改完必须回读目标行 |

**实测**

| 项 | 结果 |
|---|---|
| `phpunit --testsuite orm`（带 MySQL） | 32 用例 / 58 断言，0 跳过 |
| 同上（无 MySQL） | 30 用例，2 集成用例按 `markTestSkipped` 跳过 |
| 探针 `.doubao/orm-probe.php` | `get` 返回 3 行、`count=16`、`insert id=37`、`update=1`、`delete=1` |
| 注入拒绝 | 12 条用例全部在进库前抛 `InvalidArgumentException` |
| AOT 编译 | 76 文件（原 72，+Builder/Identifier/Compiled 等） |
| 路由回归 | 14 条全 200，`RestartCount` 0 |

**偏离（相对原拆解）**

1. 拆解只写 `join`，实现补了 `leftJoin`（phpMyAdmin 类查询里 LEFT JOIN 是刚需，留到 B5 关联再补会重复改接口）。
2. 拆解写「列名走白名单转义」，实现拆成 `Identifier` 独立类并被 `Builder` 与后续 `Model/Paginator` 共用，避免 B4 再复制一份。
3. 增加了 `onServer(int)`（B3 未要求）：集成测试与多 profile 场景需要显式指定连接，默认仍走 `database.default_server`。
4. `insert()` 走新增的 `DB::insert()` 而不是 `DB::execute()`：后者拿不到 `lastInsertId()`。

### 10.14 B4 模型与分页（已完成）

| 交付 | 说明 |
|---|---|
| `orm/src/Model` | 静态 `find/findOrFail/first/all/paginate/create/updateById/deleteById`，`fromRow(array): static`、`toRow(): array`、`getKey()`、`qualifiedTable()`；属性一律 typed property，名即列名 |
| `orm/src/Paginator` | `page/pageSize/total/pages/items` 五个字段；`pages = ceil(total/pageSize)`，`total=0` 时 `pages=0`；`toArray()` 把模型摊平成数组 |
| `orm/src/Exception/ModelNotFoundException` | `findOrFail` 专用，便于上层映射 404 |
| `orm/src/Query/Builder::paginate()` | 先 `count()` 再取当页，执行后**恢复**调用前的 limit/offset（Builder 是有状态的，不恢复会污染后续链式调用） |
| `Config\Database::DEFAULT_DATABASE` + Registry 键 | 38 个键；`Model::$table` 只写表名时用它补全成 `库.表` |
| `app/Model/Admin.php` + `/api/test/model` | 端到端验收：LSB → Builder → 连接池 → MySQL 一次打通 |

**四个设计决定**

1. **未知列处理不对称**：`fromRow()` 静默丢弃（查询宽于模型是常态），`create()/updateById()` 直接抛（写错字段名若静默丢弃 = 「成功但没写入」，最难查）。
2. **表名补全放 ORM 而不是改 DSN**：DSN 加 dbname 会让跨库查询（phpMyAdmin 的核心能力）没法做。
3. **不做属性魔术、不做 snake/camel 转换**：拼错字段当场炸，省掉隐式映射的排障成本。
4. **`Model` 及子类禁止 `#[Native]`**：`new static()`/`static::` 依赖 late static binding，Native Class 没有运行时 `zend_class_entry`。这条不靠注释保证——用 `/api/test/model` 在真二进制上跑通来验证。

**本轮踩到并记录的坑**

| 坑 | 现象 | 解法 |
|---|---|---|
| 设备中途离线 | `PaginatorTest.php` 写入结果未知 | 恢复后先 `Test-Path` 核对（该文件确实没写成），确认后再写，避免重复/丢内容 |
| 种子数据双重编码 | `/api/test/model` 返回 `超级管理员` 显示为 `è¶…çº§ç®¡ç†å‘˜` | HEX 核对确认是「UTF-8 字节当 latin1 又存一次」；先 mysqldump 备份，再 `CONVERT(BINARY(CONVERT(col USING latin1)) USING utf8mb4)` 原地修复 |
| 只测 ASCII 字段 | 上述编码问题一路测试全绿没人发现 | 补 `testChineseRoundTripStaysUtf8`：写中文再读回，比较字符串与 `mb_strlen` |
| 短表名在无 dbname 的 DSN 下报 1046 | `table('admin')` → `No database selected` | 引入 `database.default_database`，由 `Model::qualifiedTable()` 补全 |
| 文档锚点行不唯一 | `slow-sql` 在接口表和实测表各出现一次，按行插入插错位置 | 用 `StartsWith` 精确匹配 + 插入前判重 |

**实测**

| 项 | 结果 |
|---|---|
| `phpunit --testsuite orm` | 53 用例 / 121 断言，0 跳过 |
| 全仓 `phpunit` | 247 用例 / 1020 断言，2 跳过（log 并发用例缺 swoole 扩展） |
| 自检 | 12 checks, 0 failed |
| AOT 编译 | 79 文件（+Model/Paginator/ModelNotFoundException/Admin） |
| 接口 | `/api/test/model?pageSize=2` → `total=16, pages=8`，中文正常；15 条路由全 200，`RestartCount` 0 |

**偏离（相对原拆解）**

1. 拆解写 `paginate` 在 Model 上，实际把「count + 取页」下沉到 `Builder::paginate()`，`Model::paginate()` 只做行→模型映射：这样带条件的查询（B5 关联、后续列表页）也能直接用分页，不必绕回 Model。
2. 拆解未提「默认库」，实现新增 `database.default_database`：DSN 不带 dbname 是既定设计，模型必须能自己补全库名，否则每个模型都得硬编码测试库名。
3. 多做了一条 `app/Model/Admin.php` 与 `/api/test/model`：拆解把模型类放在 B7，但 B4 的验收项「tpc 编译零报错」不足以证明 LSB 在二进制里成立，必须有可跑的入口。

### 10.15 B5 关联与预加载（已完成）

| 交付 | 说明 |
|---|---|
| `orm/src/Relations/Relation` | 基类：持有 `parent`/`related`（**实例**）、`name`、`foreignKey`、`ownerKey`；`distinctValues()` 做 IN 键去重与空值过滤 |
| `BelongsTo` / `HasOne` / `HasMany` | 懒加载 1 条查询；`eagerLoad()` 1 条查询 + 内存分组回填 |
| `BelongsToMany` | 中间表直查（不建中间模型）；懒加载 2 条、预加载 2 条，与父记录数无关 |
| `Model` 增补 | `newQuery()`（实例级，避免 `new $class()`）、`hydrateRows()`、`setRelation()/relation()/hasRelation()`、四个 protected 工厂、`qualify()` |
| 数据隔离 | 关联结果存私有 `array $relations`，`toRow()` 与列白名单都排除它 |

**关键设计：关联传实例，不传类名。** `new $class()` 的动态类名在 AOT 编译期不可见，
编译器不会把目标类链进二进制；`new RelGroup()` 写在模型方法体里才是静态可见的。
这条不是风格偏好，是 AOT 的硬约束，也决定了子类关联方法的写法。

**本轮踩到并记录的坑**

| 坑 | 现象 | 解法 |
|---|---|---|
| 中间表没补库名 | `belongsToMany` 报 `1046 No database selected` | pivot 也走 `Model::qualify()`；`qualifiedTable()` 重构成调用 `qualify()`，一处规则两处用 |
| 计数起点算错 | 7 条关联用例集体「多一条查询」 | 取父记录本身也是一条查询；改用 `countQueries()` 前后相减，而不是清空 records（手动 reset 漏掉了 5 个用例） |
| PowerShell 批量替换改坏源码 | `RelGroup.php` 的 `HasOne` 被替换成命名空间内不存在的类，`TypeError` | 这类改写一律用 Edit 逐处改，改完 `php -l` + 回读 |
| 关联缓存混进列集合 | `get_object_vars($this)` 带出 `relations`，会被当成一列 | `toRow()`/`ownColumns()` 显式排除，并加用例 `testRelationStorageIsNotAColumn` 锁住 |

**实测**

| 项 | 结果 |
|---|---|
| `phpunit --testsuite orm` | 61 用例 / 150 断言，0 跳过 |
| 全仓 `phpunit` | 255 用例 / 1049 断言，2 跳过 |
| 自检 / 风格 | 12 checks 0 failed；141 文件零差异 |
| AOT 编译 | 84 文件（+Relations 5 个类） |
| 接口 | 15 条路由全 200，`/api/test/model` 中文正常，`RestartCount` 0 |

**偏离（相对原拆解）**

1. 拆解只要求「关联 + 预加载」，未定 API 形态。这里把预加载放在 `Relation::eagerLoad($models)` 而不是 `Builder::with()`：
   `with()` 需要 Builder 反过来知道模型与关联声明，会把 orm 的依赖绕成环；`eagerLoad` 由调用方显式触发，链路单向。
2. 关联结果用 `relation('name')` 读，而不是把关联做成同名属性：模型坚持 typed property，不做属性魔术（B4 的约定延续）。
3. 中间表用 Builder 直查，未建中间模型：两个整数列不值得一层映射，且中间表通常还要带额外列（时间、排序），后续真需要再加。

### 10.16 B5.5 AOT 兼容加固（已完成）

**动机**：A3 的两个坑（`Timer::tick` 静默退出、`$ms / 1000` 整除得 0）说明「PHPUnit 绿 ≠ 二进制对」。
B3/B4 的代码里又各埋了一处同类问题——单测永久绿、二进制必然错——所以把「语言级差异」做成一道可执行的门禁，
而不是继续靠踩坑后追查。

**做法**：`support/AotCompat.php` 里写一段**普通 PHP**，用两个入口各跑一遍：

| 入口 | 运行环境 | 回答的问题 | 失败含义 |
|---|---|---|---|
| `php vendor/bin/phpunit --testsuite app` | Zend 8.4 | 断言与期望值本身对不对 | 探针写错了（假绿灯） |
| `GET /api/test/aot` | `typephp-skeleton.bin` | 同一段代码编译后行为是否一致 | 真实缺陷 |

**必要项 12 条**（`level=必要`，失败即 `summary.ok=false`）：

| # | 检查 | 指向的真实路径 | 官方条款 |
|---|---|---|---|
| 1 | `where('id', 7)` → 条件 `id = ?`、绑定 `[7]` | B3 `Builder` | `INCOMPATIBLE_PHP_FEATURES.md` L48–52 |
| 2 | `where('id', '>', 7)` → 条件 `id > ?`、绑定 `[7]` | B3 `Builder` | 同上 |
| 3 | 非法运算符抛 `InvalidArgumentException` | B3 白名单 | L46 |
| 4 | `Paginator` 16/15=2、15/15=1、0=0 | B4 分页 | L94–96（native int = C++ 语义） |
| 5 | JSON 中文不转义且可解回 | 全部接口 | B4 教训 |
| 6 | `mb_substr` 截 500 后仍可 `json_encode` | B2 `QueryLogger` | 同上 |
| 7 | `preg` 白名单 + SQL 压行 | B3 `Identifier`、B2 | — |
| 8 | `(float) $ms / 1000.0` = 0.05 | A3 `DrainTrigger`、B2 计时 | L94–96 |
| 9 | `finally` 必跑 | `DB::timed()` | — |
| 10 | 闭包 `use` + `array_map` | A5 中间件链 | L27 / L56–68 |
| 11 | 构造器内校验抛异常 | B4 `Paginator` | — |
| 12 | `Registry` 键 ≥ 38 | A7 配置仓库 | A7 设计 |

**非必要 4 条**（`level=非必要`，永远 `ok=true`，只做排障对照）：
`func_num_args()` 计数（AOT 3 / Zend 1）、`16/15` 与 `ceil(16/15)`（AOT `1/1`、Zend `1.0667/2`）、`getenv`、`ReflectionMethod`。

**修掉的三个缺陷**

| # | 缺陷 | 改法 | 证据（二进制内实测） |
|---|---|---|---|
| 1 | `Builder::where/orWhere/having` 用 `func_num_args()` 判两参/三参，AOT 按固定形参计数得 3 → `where('id', 7)` 抛「运算符必须是字符串」 | 签名改 `where(string $column, mixed ...$rest)`，用 `count($rest)`；`addWhere()` 收数组 | 探针 #13 `func_num_args()=3`；改后 #1 生成 `id = ?` 且绑定 `[7]` |
| 2 | `Paginator::pages` 用 `(int) ceil($total / $pageSize)`，AOT 整除 → 16/15 得 1 页，最后一页永远翻不到 | 改 `intdiv($total + $pageSize - 1, $pageSize)` | 探针 #14 `16/15 = 1`、`ceil = 1`；改后 #4 `2 / 1 / 0` |
| 3 | `EnvOverride::toBool()` 撞 TypePHP 保留关键词方法（只允许 public/非 static/无参/返回 bool，其余签名编译报错） | 更名 `parseBool()` | 编译期规则见 L82–83，本次顺带消掉潜在雷 |
| 4 | （编译期）同一函数内**多个不同变量读同一类的同名属性** → 生成的属性符号互通失败 | 多实例统一走 `->toArray()` / 方法取值，不逐个 `->prop` | `AotCompat.cc:259 error: '_object_prop_even__pages' was not declared` |

**这一轮额外踩到的工具坑**（与代码无关，但会浪费半天）：

1. 构建日志写到项目目录（`.doubao/build-aot.log`）会让 builder 的 `tar` 同步失败：`tar: .: file changed as we read it`。日志一律写 `$env:TEMP`。
2. `docker compose run ... | Select-Object -First 30` 会让 PowerShell 提前关闭管道，**docker 容器跟着被杀**，但退出码仍是 0 —— 看起来像「构建没报错却没产物」。要么重定向到文件，要么别截断。
3. `support/` 下新增文件会使编译文件数从 84 涨到 85；探针改动后必须重跑 `builder-glibc` + `build app`，只重建镜像拿不到新二进制。

**门禁实测**

| 门禁 | 结果 |
|---|---|
| 单测 | 260 用例 / 1107 断言 / 2 跳过（缺 swoole 扩展的并发用例） |
| 自检 | 13 checks, 0 failed |
| 风格 | 143 文件零差异 |
| AOT 编译 | 85 文件，`Build successful` |
| 镜像 | `typephp-skeleton/app:0.1.0`，`RestartCount` 0 |
| 接口 | `GET /api/test/aot` → `{"ok":true,"total":16,"required":12,"required_failed":0,"failed":0}` |

**偏离（相对原拆解）**

1. 拆解里没有 B5.5。加它的理由是「验收要解决实际问题」：B3/B4 那两个缺陷不会被任何 Zend 侧用例发现，
   而它们一个会导致 500、一个会导致分页少一页，属于必须在 B6 之前堵住的类型。
2. 探针**不引入数据库依赖**：`/api/test/aot` 要能在裸机二进制（无 MySQL）里跑，所以只测语言层；
   带库的验收仍由 `/api/test/model`、`/api/test/slow-sql` 负责。
3. 没有把 `examples/error/` 那批「预期编译失败」的样例搬进来：它们考的是编译器自身，不是业务代码在 AOT 下对不对；
   边界记录见 `docs/AOT兼容性检查清单.md` 第七节。

**下一步**：B6（`schema` 包，迁 `MetadataService`）。迁移时按清单补两条必要探针：
`information_schema` 结果键名大小写口径、关闭 `ATTR_EMULATE_PREPARES` 后 `LIMIT ?` 的绑定类型。

### 10.17 B6 schema 包 + MySQL 9.x 接入（已完成）

**回滚点**：动手前打了 tag `pre-b6-b5.5`（= `d349302`，B5.5 收尾）。回滚命令：`git reset --hard pre-b6-b5.5`。

**迁移了什么**

| 原位置 | 新位置 | 处理 |
|---|---|---|
| `database/src/MetadataService.php` | `schema/src/SchemaReader.php` | `git rm` 旧文件；`withServer()` 语义保留，新增列/索引/概要/引擎四类读取 |
| —— | `schema/src/ServerVersion.php` | 新增：版本解析 + 能力位（列集合裁剪的唯一依据） |
| `StatusController::databases()` 里的裸 SQL | `SchemaReader::listDatabases()` | 同时补上 `charset` 与 `capabilities` |
| —— | `/api/server/tables`、`/api/server/table/{db}/{table}` | 新增两条验收路由（路由总数 15 → 17） |

**版本差异是怎么处理的（这是 B6 的实质）**

`information_schema` 的列集合随版本变化，多写一列就是 `1054`，所以不能「写死 SELECT 再 try/catch 兜」：

| 能力 | 起始版本 | 影响的列 | 裁剪点 |
|---|---|---|---|
| 索引可见性 | MySQL 8.0 | `STATISTICS.IS_VISIBLE` | `SchemaReader::indexColumnsSql()` |
| 函数索引表达式 | MySQL 8.0.13 | `STATISTICS.EXPRESSION` | 同上 |
| 空间列参考系 | MySQL 8.0.13 | `COLUMNS.SRS_ID` | `SchemaReader::columnFieldsSql()` |
| CHECK 约束 | MySQL 8.0.16 | `CHECK_CONSTRAINTS` 内容 | `ServerVersion::supportsCheckConstraints()` |

MariaDB 一律按不支持处理（10.x 起分叉，没有 `IS_VISIBLE / EXPRESSION`）。

**出参归一化**（PDO 全给字符串）：`rows / auto_increment / data_length / index_length` → int，
`nullable / unique / visible` → bool 或 null（5.7 无该列时是 `null`，**不能**伪造成 `false`，否则 UI 把索引全标成不可见），
`ENGINE` 为 NULL 的视图 → 空串而不是 `"null"`。

**索引聚合**：`STATISTICS` 是「一条索引列一行」，`groupIndexes()` 按 `INDEX_NAME` 聚组、按 `SEQ_IN_INDEX` 排序；
复合索引保留多列；前缀索引渲染 `username(8)`；函数索引在 8.0.13+ 里 `COLUMN_NAME` 为 NULL、
`EXPRESSION` 有值，渲染成 ((lower(`role`))) 这种双括号形式（直接 `(string) null` 会得到空列名，索引看着像坏的）。

**MySQL 9.x**

| 项 | 结论 |
|---|---|
| 元数据视图 | 与 8.x 同构，9.x 复用 8.x 能力位（已用 `9.0.1 / 9.3.0` 的版本串断言） |
| 真正的差异 | 连接层：9.0 **移除** `mysql_native_password`，`--default-authentication-plugin=mysql_native_password` 会让容器起不来；账号默认 `caching_sha2_password`，客户端需 PDO 7.4+（本机 8.4 满足） |
| 落地 | `config/Database.php` 加 `3 => mysql90` profile；`docker-compose.yml` 加注释态 `mysql90`（不写该参数，端口 33069）；`/api/server/database/3` 实测 200 |
| 未做 | 没有真跑 9.x 容器（镜像 tag 在本机加速节点 403）；版本串与 SQL 裁剪已由单测锁死，实例上线后只需看 `version.family` 与索引 `visible` |

**门禁实测**

| 门禁 | 结果 |
|---|---|
| 单测 | 292 用例 / 1245 断言 / 2 跳过（schema 32 条：25 纯函数 + 7 集成） |
| 自检 | 13 checks, 0 failed（`database.servers` 断言改为 `>=3`） |
| 风格 | 147 文件零差异 |
| AOT 编译 | 86 文件，`Build successful` |
| 镜像 | `typephp-skeleton/app:0.1.0`，`RestartCount` 0 |
| 接口 | `databases` 200（8.0.46，caps 全 true，5 个库）、`tables` 200（5 张表）、`table/admin` 200（5 列 2 索引）、`table/nope` 404、`api/test/aot` 16 项全绿 |

**踩到的坑**

1. `ServerVersion::parse()` 第一版取「最后一个三段版本」，被 `8.0.36-0ubuntu0.22.04.1` 里的 `0.22.04` 骗了；
   改为取第一个，仅对 MariaDB 的 `5.5.5-` 伪装前缀跳到第二个。既有用例当场抓到（`major: 8` vs `0`）。
2. 探针那节承诺的「information_schema 键名口径 / LIMIT 绑定类型」两条**没有**加进 `/api/test/aot`：
   探针必须保持无 DB 依赖（裸机二进制也能跑）。它们落到 `schema/tests/SchemaReaderIntegrationTest`，
   断言的是「出参键固定小写」与「`TABLE_SCHEMA = ?` 预处理绑定成立」。
3. 新增包的门禁四步都做了：`composer.json` 带 `version: 1.0.0` → `composer update`（`COMPOSER_DISABLE_NETWORK=1`）
   → `phpunit.xml` 加 suite/source → 根 `autoload-dev` 加 `Schema\Tests\`；`project.yml` 的 `ignore` 早已含 `schema/tests`。

**下一步**：B7（CMS 表：admin / admin_group / admin_permission / admin_log / request_log + 模型）。
`schema` 包的列读取正好可以用来校验建表 SQL 与模型属性一致（表结构一变，模型快照测试立刻红）。

---

### 10.18 B7 真实 CMS 库接入（已完成）

**素材**：`docs/sql_bak/web_20261031_0205.sql`（mysqldump 8.0.46，库名 `web`，24 张表，
db 级 `utf8mb4_unicode_ci`，多数表列是 `utf8mb4_general_ci`，`request_log` 是 unicode_ci，无外键）。

**为什么不直接导 dump**

| 冲突 | 后果 | 处理 |
|---|---|---|
| 库名是 `web` | `admin` 表会与 `typephp_test.admin` 抢名字 | 落到独立库 `typephp_cms` |
| 编码是 `utf8mb4_unicode_ci` | 违反「统一 general_ci、兼容 5.7/8.0」的项目约定 | 文本替换成 `general_ci` |
| `admin_log` 单条 INSERT 约 1MB / 5376 行 | 每次重建容器都要多导 1MB 日志数据 | 生成器跳过超过 60KB 的单条 INSERT |

**生成器** `.doubao/make-cms-init.php`：读 dump → 抽 `CREATE TABLE` 块 + `^INSERT INTO` 行 →
改排序规则 → 每表前置 `DROP TABLE IF EXISTS`（可重复执行）→ 写 `docker/mysql80-init/02_cms.sql`
（163.7 KB / 24 表 / 24 条 INSERT / `admin` 9 行 / `news` 24 行 / `admin_permission` 33 行 / `admin_log` 48 行）。
阈值单位是**字节**：第一版写成 20000「字符」，`news` 的 content 里全中文，判长偏大被整表跳过，改成 60000 字节后正常。

**跨库模型**

`orm/Model` 新增 `protected static string $database = ''`；`qualify()` 顺序变成「已写 `库.表` 直接用 →
模型 `$database` → `database.default_database`」。这样 B4 的 `App\Model\Admin`（不声明 `$database`）
行为完全不变，CMS 模型只需一行声明。中间表（belongsToMany 的 pivot）仍走 `Model::qualify()`，回落默认库。

**`app/Model/Cms/` 七个模型**：`Admin`（`groupIds()`）、`AdminGroup`（`permissionIds()`）、
`AdminPermission`（`menuTree()` 递归 + `children`）、`AdminLog`、`RequestLog`、
`News`（`cate()` belongsTo `news_cate_id`）、`NewsCate`（`newsList()` hasMany）。

**踩到的坑（B7 唯一的真缺陷）**

第一版模型把可空列都写成 `string $x = ''`，`News::first()` 直接抛：

```text
TypeError: Cannot assign null to property App\Model\Cms\News::$start_time of type string
```

根因不是框架 bug，而是 B4 的既定设计：`Model::castTo()` 对 `null` **不做兜底**（「建模错误早暴露」）。
真实 CMS 里 `news.start_time / end_time / content / seo_*`、`admin.email / avatar / token`、
`admin_log.create_at`、`request_log.*` 大量列可空。结论：**可空性照 DDL 抄**，写成 `?string = null`，
不要用空串假装非空——否则 `where('start_time', '=', null)` 与 `IS NULL` 的语义会在 ORM 层错位。
（工具核对方式：`SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE IS_NULLABLE='YES'`。）

**一致性用例 `tests/CmsModelTest.php`（12 用例 / 33 断言）**

| 用例 | 断言内容 |
|---|---|
| `testQualifiedTableUsesModelDatabase` | 四个 CMS 模型补全成 `typephp_cms.*`；`App\Model\Admin` 仍回落到 `typephp_test.admin` |
| `testModelColumnsMatchTable`（7 组数据提供者） | 模型 `toRow()` 键集合 **等于** `SchemaReader::listColumns()` 列集合，双向 |
| `testNewsPaginationOnRealData` | total ≥ 20、每页 5、`pages = ceil(total/5)`（B5.5 整除坑回归）、`platform = PC` |
| `testNewsBelongsToCate` | `news_cate_id > 0`、关联分类存在且 `name` 非空、`id` 对得上 |
| `testPermissionMenuTree` | 33 行种子 → 顶级菜单非空、每节点带 `children`、第一层 `parent_id = 0` |
| `testAdminGroupIdsParsing` | 种子管理员 `groupIds()` 非空且都是正整数 |

**门禁实测**

| 门禁 | 结果 |
|---|---|
| 单测 | 304 用例 / 1279 断言 / 2 跳过（新增 CmsModelTest 12 条） |
| 自检 | 13 checks, 0 failed |
| 风格 | 155 文件零差异 |
| AOT 编译 | 91 文件，`Build successful` |
| 镜像 | `typephp-skeleton/app:0.1.0`，`RestartCount` 0 |
| 接口 | `/api/test/cms` 200（`table=typephp_cms.news`、total=24、pages=12、`first_news_cate.name=公司动态`、`permission_roots=3`）；`databases` / `tables` / `admin` / `aot` 均 200，aot 16 项全绿 |

**判据**：B7 的价值不在「能查出行」，而在表结构漂移时立刻红。后续给 CMS 加列，先改 DDL 与模型，
`CmsModelTest` 就是那道闸。

**下一步**：B8（CMS 后台只读接口：列表筛选 / 排序 / 详情，全部走 `Builder`，禁止拼 SQL）。

---

### 10.19 B8 CMS 后台只读接口（已完成）

**三条路由**

| 路由 | 交付内容 |
|---|---|
| `GET /api/cms/news` | 列表：`cate / isShow / platform / lang / keyword` 筛选 + `sortBy / sortDir` 排序 + 分页 |
| `GET /api/cms/news/{id}` | 详情：整行 + `cate`（belongsTo 结果摊平），不存在 → 404 |
| `GET /api/cms/cate/tree` | 分类树：`parent_id` 自引用递归（`NewsCate::tree()`） |

**分层**：控制器只做参数解析与状态码，查询编排全在 `app/Service/Cms/NewsQuery.php`（可单测、可复用）；
SQL 结构一律由 `Builder` 产出，控制器与服务里**没有一行手写 SQL**。

**四个真问题的处理**（这是 B8 的实质，不是「把接口写出来」）

| 问题 | 现象 | 处理 |
|---|---|---|
| ORDER BY 注入面 | `ORDER BY` 是标识符位，`?` 绑定保护不到；`sortBy=create_at; DROP TABLE news` 直接拼进 SQL | `NewsQuery::SORTABLE` 白名单，不在里面抛 `InvalidArgumentException`，控制器转 **400** |
| 关键字 OR 越界 | `where('news_cate_id',6)->where('title','like',…)->orWhere('short_title','like',…)` 编译成 `… AND title LIKE ? OR short_title LIKE ?`；`AND` 优先级高于 `OR`，别的分类会漏进来 | 新增 `Builder::whereAnyLike(array $columns, string $keyword)`，产出 `(a LIKE ? OR b LIKE ?)` 带括号 |
| 通配符 | 用户输入 `%` 若被当通配符会「命中全部」 | `addcslashes($keyword, '%_\\')` 转义后再包 `%…%` |
| 列表拖大字段 | `content` 是 longtext、`seo_*` 冗余，列表页拖回来纯浪费 | `NewsQuery::LIST_COLUMNS` 15 列；详情才整行 |

另加一条稳定性约定：主排序之外固定 `id DESC` 次级排序，避免 `sort` 值相同（种子里大量是 1）时翻页顺序抖动。

**用例（`tests/CmsNewsQueryTest.php`，10 条 / 42 断言）**

| 用例 | 断言 |
|---|---|
| `testListReturnsTrimmedColumns` | 列表有 `title`、**没有** `content` / `seo_description` |
| `testFilterByCateOnlyReturnsThatCate` | `cate=6` 结果全部 `news_cate_id=6` |
| `testKeywordRespectsOtherFilters` | `cate=6 + 标题片段` 命中且不越界；`cate=999999 + 同关键字` 必须 0 条 |
| `testKeywordWildcardsAreEscaped` | `keyword=%`、`keyword=_` 均 0 条（未转义时 `%` 会命中 24 条） |
| `testSortWhitelistRejectsUnknownColumn` | `sortBy="id; DROP TABLE news"` 抛异常 |
| `testSortDirectionIsStrict` | `sortDir=sideways` 抛异常 |
| `testSortDescWorks` | `create_at DESC` 第一条不早于第二条 |
| `testDetailIncludesCateAndContent` / `testDetailMissingIdReturnsNull` | 详情含 `content` + `cate.name`；`999999` / `0` 返回 null |
| `testCateTreeHasChildrenKey` | 顶层 `parent_id=0`、每节点带 `children` |

**门禁实测**

| 门禁 | 结果 |
|---|---|
| 单测 | 314 用例 / 1321 断言 / 2 跳过（新增 CmsNewsQueryTest 10 条） |
| 自检 | 13 checks, 0 failed |
| 风格 | 158 文件零差异 |
| AOT 编译 | 94 文件，`Build successful`（`NewsQuery` / `NewsController` / `NewsCate::tree()` 均编进二进制） |
| 镜像 | `RestartCount` 0 |
| 接口 | 列表 `cate=6&sortBy=create_at&sortDir=desc` → total=6、pages=3、首条 `2026-10-29`；详情 `/1` 带 `cate.name=公司动态`；`sortBy=evil` → 400；`/999999` → 404；分类树 2 层（集团新闻 → 公司动态 / 荣誉资质） |

**下一步**：B9（写操作：新增 / 编辑 / 删除 + 表单校验，`create()/updateById()` 的未知列抛错正好当校验闸）。

---

### 10.20 B9 CMS 写操作（已完成）

**三条写路由**

| 路由 | 语义 | 状态码 |
|---|---|---|
| `POST /api/cms/news` | 新增（JSON 或表单体） | 201 + 整行；校验失败 400 |
| `PUT /api/cms/news/{id}` | 编辑，只动传入字段 | 200 + 整行；不存在 404；未知字段 400 |
| `DELETE /api/cms/news/{id}` | 删除 | 200；已不存在 404（幂等语义） |

**为什么要「模型层已经会抛」还要服务层再校验一遍**

| 场景 | 只靠模型会怎样 | 服务层处理 |
|---|---|---|
| 客户端多塞一个字段（拼错 / 老版本） | `1054 Unknown column` → HTTP 500，查错要翻 SQL 日志 | `EDITABLE` 白名单 → `未知字段：xxx` → 400 |
| `title` 写 101 个汉字 | 严格模式 `Data too long` → 500 | `mb_strlen` 按**字符**判（100 汉字是 100，不是 300 字节）→ 400 |
| `news_cate_id` 指向不存在的分类 | dump **没建外键**，库照收，前台出现孤儿文章 | 先查 `news_cate` → 400 |
| `is_show=30` / `sort=999` | `tinyint` 静默截断，语义错得无声 | 枚举 `{10,20}`、区间 `0–255` → 400 |
| `start_time=2026/01/01` | `datetime` 严格模式 500 | 正则 `YYYY-MM-DD HH:MM:SS`；空串 → `NULL` |

**踩到的坑：写接口的响应不是「库里那一行」**

`Model::create()` 返回「模型对象 + 回填主键」：没写进去的列是 PHP 默认值（`count = null`），
而库里是 DDL 默认值（`count int unsigned DEFAULT 0`，且 `create_at/update_at` 有
`DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`）。第一版直接把返回值当响应，
`POST` 回 `count: null`、下一次 `GET` 回 `count: 0`，客户端对不上。
处理：落库后 `find()` 回读再返回；编辑同样回读（顺便让 `update_at` 反映 MySQL 的 `ON UPDATE`）。
实测 `update_at` 从 `17:56:48` 变 `17:56:51`。

**用例（`tests/CmsNewsWriteTest.php`，12 条 / 30 断言）**

新增默认值（`platform=PC`、`lang=zh-CN`、`count=0`、`start_time=NULL`）、title 必填 / 超长、
未知字段、坏分类、`is_show=30`、坏时间格式、编辑只动传入字段、`start_time` 空串清成 NULL、
编辑不存在 id 返回 null、空更新抛错、删除后详情取不到且重复删除返回 false。

每条用例自造数据（标题前缀 `B9 测试`），`setUp/tearDown` 双向清理——共享库不能指望「跑之前是干净的」。

**门禁实测**

| 门禁 | 结果 |
|---|---|
| 单测 | 326 用例 / 1351 断言 / 2 跳过（新增 CmsNewsWriteTest 12 条） |
| 自检 | 13 checks, 0 failed |
| 风格 | 160 文件零差异 |
| AOT 编译 | 96 文件，`Build successful` |
| 镜像 | `RestartCount` 0 |
| 接口 | `POST` 201（响应与 `SELECT` 一致：`count=0 / admin_id=0 / create_at`）；`PUT` 改 `update_at`；坏分类与 101 字标题 → 400 + 中文文案；`DELETE` 200 → 再删 404 |

**任务顺序约定**：用户要求把 **T1（TypePHP IDE Helper）放到最后**（见 §11）。因此 B9 之后继续走
C 阶段（缓存 / 队列 / 事件等运行时组件），T1 在全部运行时任务收尾后再做——纯开发体验工具，
等框架 API 稳定再做，避免生成物反复过期。

### 10.21 C0 Redis 服务 + C1 RESP 客户端（已完成）

**C0：Redis 是 C 阶段的硬前置，不是「顺手加个服务」**

| 项 | 取值 | 为什么 |
|---|---|---|
| 镜像 | `redis:7-alpine` | 与 mysql80 同网络，容器内 `redis:6379` |
| 持久化 | `--save ""` + `--appendonly no` | 缓存/会话/验证码/限流全是「重启即失效才正确」的数据；落 RDB/AOF 只会让 CI 变慢 |
| 内存 | `--maxmemory 256mb` + `allkeys-lru` | 缓存写爆不该把宿主机 OOM，淘汰旧键即可 |
| 端口 | 宿主机 `16379` → 容器 `6379` | 避开开发机自带的 6379，`TYPEPHP_SKELETON_REDIS_PORT` 覆盖即用 |

**C1：为什么自己写 RESP 客户端**

phpredis 是扩展——builder 镜像要重编、`ext-deps` 要跟着加；predis 是纯 PHP，但异步 API 形状与 AOT 的「静态签名 + 编译期解析」不搭。自己实现只有五个类：`Resp`（编码/解码）、`RespReader`（增量读，半条回复抛 `IncompleteReply`）、`RedisConnection`（协程内 `Swoole\Coroutine\Client`，CLI 退化为 `stream_socket_client`）、`RedisPool`、`Redis` 门面。

**三条设计约束**

| 约束 | 做法 | 不这样做会怎样 |
|---|---|---|
| 不提供 `__call` | 每个命令一个显式方法 | 动态方法名 AOT 看不见；命令拼错只有运行时才炸 |
| 键前缀只在门面层加 | `command()` 原样下发 | 前缀叠两层后运维拿裸键排查对不上；cache/session 的前缀规则也会分叉 |
| 连接必须协程独占 | `RedisPool` + `try/finally` put/discard | RESP 是有状态的请求-响应协议，两协程共用一条连接会把回复串给对方 |

**配置**：`config/Redis.php` 8 个常量（HOST/PORT/PASSWORD/DATABASE/TIMEOUT/POOL_MIN/POOL_MAX/KEY_PREFIX）登记进 Registry，环境变量 `TYPEPHP_SKELETON_REDIS_*` 覆盖；容器内 host 是 `redis`，本机 CLI 用 `16379` 覆盖，不在代码里判断环境。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | redis 20 用例 / 47 断言（`RespTest` 纯函数 + `RedisIntegrationTest` 真连 16379；连不上自动 skip） |
| 自检 | 14 checks, 0 failed（新增 RESP2 编解码：字节长度、4 种回复、半包抛异常） |
| 接口 | `GET /api/test/redis`：string / counter / hash / list / set 全类型往返，池 `borrowed` 归零，键前缀生效 |
| 包数量 | 第一方包 12 个（新增 `redis`），根 `composer.json` require + autoload-dev + phpunit suite 全部登记 |
| AOT 编译 | 107 文件 `Build successful`（2026-12-02）；二进制内 `/api/test/redis` ping=true、五类型往返正常、池 `total=2 / idle=2` |

### 10.22 C2 cache 包（已完成）

**三个存储，一套语义**

| 存储 | 适用 | 关键实现 |
|---|---|---|
| `array` | 单测、脚手架演示、一次请求内多次读同一份配置 | 进程级数组，读取时判 TTL，`count()` 可查条数 |
| `file` | 开发默认、单机部署 | 一键一文件 `sha1(键).cache`，tmp + `rename()` 原子替换 |
| `redis` | 多实例共享、限流/验证码计数 | 直接落 `INCRBY`/`DECRBY`，三种存储里唯一严格原子的计数器 |

**值编码：为什么不用 `serialize()`**

AOT 下对象模型必须同一次编译才能还原，跨进程缓存回来的对象无法保证类型身份。所以缓存只收标量与数组，编码成带类型标记的字符串：`n`（null）/ `b:1` / `s:...` / `f:1.5` / `a:[...]`，**整数存裸十进制**。

裸整数不是为了省字节，是为了 Redis：`INCRBY` 只认纯整数串，值被 JSON 包一层后自增直接报错。对象与资源一律抛 `InvalidCacheValue`——要缓存聚合结果就缓存 `toRow()` 之后的数组。

**file 存储的并发取舍**：写入走 tmp + rename，读到的永远是完整文件；但 `increment()` 是读-改-写，**不是严格原子**。需要精确计数（限流、验证码重试次数）必须用 redis 存储。不加 `flock` 是因为 Swoole 钩子对它的协程化支持不保证，阻塞在锁上会拖住整个 worker。

**`clear()` 的边界**：file 只删本目录 `*.cache` / `*.tmp`；redis 只删 `redis.key_prefix + cache.prefix + *`（实现用 `KEYS`，仅限开发/自检，生产按业务键精确删）。

**接线**：`config/Cache.php` 3 个常量（STORE/PATH/PREFIX）→ Registry 登记 → `TYPEPHP_SKELETON_CACHE_*` 覆盖；根 composer 加 require 与 autoload-dev tests 路径；phpunit 新增 `cache` suite；`support/Autoload.php` 加前缀；`GET /api/test/cache` 做端到端验收（Redis 不可达时降级为 `skipped`，不返回 500——缓存是加速层，挂了不该拖垮接口）。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | cache 30 用例 / 100 断言（array 11 + file 9 + redis 6 + 门面 4；file/redis 各含一条真实等待的 TTL 用例） |
| 全仓单测 | compose 网络内 378 用例 / 1572 断言全绿、0 跳过（含 database / orm / schema / app-CMS 集成；命令见下） |
| 自检 | 15 checks, 0 failed（新增 array 往返 + 计数器 + file 真落盘） |
| 风格 | 186 文件零差异 |
| AOT 编译 | 107 文件，`Build successful`（2026-12-02，`docker compose run --rm builder-glibc`） |
| 镜像 | 重建 `typephp-skeleton/app:0.1.0` 后 `RestartCount` 0，日志无异常 |
| 接口 | `/api/test/cache` → `array` 类型往返正确、`file` 落盘/删除正确、`redis` 真读写（`{"k":"v","n":2}` + 计数 3），22.7ms；`/api/test/redis` ping=true、池 `total=2 / idle=2`；`/api/server/tables`、`/api/cms/news`、`/api/test/cms` 均 200 |

**在二进制里抓到的 AOT 缺陷（C2 落地时，值得单独记一笔）**

第一次 `docker compose up` 后 `/api/test/cache` 与 `/api/test/redis` 双双 500：

```
class 'TypePhpSkeleton\Redis\self' is undefined
```

排查路径：`Zend` 下全绿 → 说明不是逻辑问题；在 `dist/typephp-skeleton.bin` 的字符串表里搜 `\self`，只有一条
`TypePhpSkeleton\Redis\self`，位置紧挨 `127.0.0.1 / borrowed / makeConnection`，指向 `RedisPool::instance()`。
真因是属性类型写了 `private static ?self $pool = null;`——**AOT 把类型声明里的 `self` 当成了类名**。
改成 `private static ?RedisPool $pool` 后立即恢复。方法返回类型 `: self` 在 `Response::json()` 等大量代码里是正常的，
所以规则收窄为：**类型声明位置（属性/参数/返回）一律写完整类名**，不写 `self` / `static`。

**测试侧顺带修掉的两个环境坑**

| 坑 | 现象 | 处理 |
|---|---|---|
| PHPUnit 错误处理器 + 协程 | 容器里（有 swoole 扩展）`log` 套件的并发用例触发一条 `E_WARNING`，PHPUnit 抛 `NoTestCaseObjectOnCallStackException`，**整轮测试中断**（exit 255，无汇总） | 压测移到 `log/tests/fixtures/concurrency_runner.php` 子进程，父进程断言 `lines=2000 expected=2000 broken=0`；产品代码独立跑是 2000/2000，说明不是并发 bug。顺带修掉 `Coroutine::sleep(0.0005)`（Swoole 最小定时 1ms，低于它会发警告） |
| 测试写死宿主机端口 | `127.0.0.1:16379` 在 compose 网络内连不上，`redis`/`cache` 集成用例全红 | 两个测试类支持 `TYPEPHP_SKELETON_TEST_REDIS_HOST/PORT` 覆盖，默认仍是宿主机映射端口 |

**全仓单测在容器里怎么跑**（镜像自带 pdo_mysql，且能解析 `mysql80` / `redis`）：

```powershell
docker run --rm --network typephp-skeleton_default `
  -e TYPEPHP_SKELETON_TEST_REDIS_HOST=redis -e TYPEPHP_SKELETON_TEST_REDIS_PORT=6379 `
  -v "${PWD}:/app" -w /app phpswoole/swoole:php8.4-alpine php vendor/bin/phpunit --no-coverage
```

**E3 双库矩阵**仍未跑（mysql57 段在 compose 里是注释态）；G3/G6 本轮已补。

### 10.23 C3 session 包（已完成）

**一次请求内的会话对象**

| 角色 | 职责 | 关键决定 |
|---|---|---|
| `Session` | 惰性 start、`get/has/set/put/pull/forget/flush/all`、`regenerate()`、`save()`、`destroy()` | 惰性读取：只写不读的请求少一次 IO；`save()` 只在「脏」或「fresh」时写，纯读请求不产生写放大 |
| `SessionManager` | 静态门面：`start(Request)` / `commit(Session, Response)` / `destroy()` / `handler()` / `reset()` | 读 cookie 建会话，非法 ID 直接换新；`commit()` 在 fresh 时下发 `Set-Cookie`，`destroy()` 下发 `Max-Age=0` 过期 cookie |
| `FileSessionHandler` | 默认存储 | `sess_<id>` 文件、tmp + `rename()` 原子替换、ID 正则校验防路径穿越、目录懒创建、`gc()` 按 mtime 删 |
| `RedisSessionHandler` | 多实例共享 | 键 `prefix + id`、`SET EX` 带 lifetime、`gc()` 返回 0（Redis 自己过期） |

**为什么数据存 JSON**：和 cache 同一个理由——AOT 下对象模型不能跨进程还原，会话只收标量与数组；坏数据（非 JSON）按空会话处理，不让脏数据把请求打挂。

**`regenerate()` 的顺序不能反**：先 `destroy` 旧 ID，再换 `$this->id` 并置 fresh。反过来会在换 ID 后找不到旧记录，旧会话变成"永久有效"，固定会话攻击的防线就没了。ID 因此是可变属性（非 readonly），这一点和 `Request`/`Response` 的 readonly 风格不同。

**cookie 策略**：`Path` / `Domain` / `Max-Age` / `Expires` / `Secure` / `HttpOnly` / `SameSite` 全部由 `config/Session.php` 驱动，默认 `HttpOnly=true`、`SameSite=Lax`、`Secure=false`（本地 HTTP 调试）。生产上 HTTPS 必须把 `SESSION_SECURE` 打开。

**接线**：`config/Session.php` 10 个常量（STORE/COOKIE_NAME/LIFETIME/PATH/DOMAIN/SECURE/HTTP_ONLY/SAME_SITE/FILE_PATH/REDIS_PREFIX）→ Registry 登记 → `TYPEPHP_SKELETON_SESSION_*` 覆盖；根 composer 加 require 与 autoload-dev；phpunit 新增 `session` suite 与覆盖目录；`support/Autoload.php` 加前缀；`GET /api/test/session` 做端到端验收。

**本轮踩到并修掉的两个坑**

| 坑 | 现象 | 根因与处理 |
|---|---|---|
| 命名空间与目录不一致 | `phpunit --testsuite session` 跑到一半 `Cannot redeclare class TypePhpSkeleton\Session\SessionException` | `src/Exception/SessionException.php` 里写成了 `namespace TypePhpSkeleton\Session;`（漏 `\Exception`）。PSR-4 查 `Session\SessionException` 找不到（映射到不存在的 `src/SessionException.php`），而 `Session\Exception\SessionException` 又能加载同一文件，两条引用路径各 require 一次 → 重复声明。改成 `namespace TypePhpSkeleton\Session\Exception;` 后消失 |
| 双 autoloader 重复 require | 同上现象的另一半原因 | `support/Autoload.php` 用的是 `require` 而非 `require_once`；PHPUnit 下 Composer 与 Support 两个 loader 同时注册，同名文件可能被两边各加载一次。已改 `require_once` |

> 规则：**命名空间必须与目录逐段对应**（PSR-4 不是建议）；任何自定义 autoloader 只能 `require_once`。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | session 23 用例 / 84 断言（Session 9 + FileSessionHandler 4 + RedisSessionHandler 3 + SessionManager 7） |
| 全仓单测 | compose 网络内 **402 用例 / 1717 断言全绿、0 跳过**（含 session 与自检新增项） |
| 自检 | 16 checks, 0 failed（新增 file handler + regenerate 旧 ID 失效） |
| 风格 | 197 文件零差异 |
| AOT 编译 | 112 文件，`Build successful`（2026-12-02） |
| 镜像 | 重建 `typephp-skeleton/app:0.1.0` 后 `RestartCount` 0；`/api/test/cache`、`/api/test/redis`、`/api/server/tables`、`/api/cms/news`、`/api/test/cms` 均 200 |
| 接口 | `curl -c jar` 第一次：`fresh=true`、`visits=1`、响应带 `Set-Cookie: typephp_session=…; Max-Age=7200; HttpOnly; SameSite=Lax`；`curl -b jar` 第二次：同一 ID、`fresh=false`、`visits=2`、**无** `Set-Cookie` |

### 10.24 C4 validation 包（已完成）

**18 条内置规则，一套语义**

| 类别 | 规则 |
|---|---|
| 存在性 | `required`（null / 空串 / 空白串 / 空数组都算缺失，`0` 与 `false` 算有值） |
| 类型 | `string` / `integer` / `numeric` / `boolean` / `array`（不隐式转类型，`integer` 接受 `"12"` 但拒绝 `"12.5"`） |
| 格式 | `email` / `url` / `regex` / `date` / `alpha_dash` |
| 长度与数值 | `min` / `max` / `between` / `size`（数字按数值，字符串按 `mb_strlen`，数组按元素数；数字串按数值——与 Laravel 一致，避免 `"200"` 按长度 3 混过 `between:1,120`） |
| 集合 | `in:a,b,c`（严格比较） |
| 跨字段 | `confirmed`（比 `<field>_confirmation`）/ `same:other` |

`nullable` 与 `sometimes` 是**流程标记**不是规则类：前者在值为 null 时跳过后续规则，后者在字段不存在时整条跳过。非 `required` 字段缺失一律跳过，不会因为"没传"报类型错。

**结构化约定**

- 规则串 `'required|string|min:2'` 与数组 `['required', 'min:2']` 等价；`regex` 的模式整段保留，不按逗号切（`/^\d{3,4}$/`）。
- 字段支持点号路径（`user.name`），出参按点号路径写回；**每字段只报第一条错误**。
- `validate()` 只返回规则表里出现过的字段（未登记字段丢弃），失败抛 `ValidationException`，带 `errors()`（字段→文案数组）与 `first()`。
- 文案支持 `:attribute` / `:param` 占位符，自定义文案键为 `field.rule` 或 `rule`，字段显示名走 `attributes`。
- 规则名单在 `RuleRegistry::make()` 里是 **`match` 字面量**，不做类名拼接（AOT 看不见动态类名，和 cache 不用 `serialize()` 同源）。

**二进制里又抓到 3 个 AOT 缺陷（C4 落地时）**

| 现象 | 真因 | 处理 |
|---|---|---|
| **编译期** `Cannot rebind fixed or typed reference variable '$cursor'` | `Arr::set()` 用 `$cursor = &$data[...]` 逐层下钻 | 改成递归重建数组，不用引用 |
| 运行时 `parameter 1 must be 'array', got 'string'`（点号字段） | `Arr::get()` 里 `$cursor` 首次赋值是 array，后续被赋成 string；AOT 把变量类型锁死，再传给 array 形参就报错 | 改成 `self::get($data[$head], $rest)` 递归，游标变量彻底去掉 |
| 运行时同样报 `parameter 1 must be array`（校验入口） | `private function normalize(string\|array $definition)` 联合类型，AOT 对联合类型实参分派不稳，传 string 命中 array 分支 | 参数改 `mixed` + `is_array` / `is_string` 手动分派 |

**接线**：根 composer 加 require 与 autoload-dev；phpunit 新增 `validation` suite 与覆盖目录；`support/Autoload.php` 加前缀；`GET /api/test/validation` 做端到端验收。第一方包累计 **15 个**（contracts / http / server / route / kernel / log / config / cors / database / schema / orm / redis / cache / session / validation）。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | validation 19 用例 / 96 断言（18 条规则逐条 + nullable/sometimes + 自定义文案 + 点号路径 + 未知规则） |
| 全仓单测 | compose 网络内 **422 用例 / 1814 断言全绿、0 跳过** |
| 自检 | 17 checks, 0 failed（新增「18 规则 + nullable + 子集裁剪」） |
| 风格 | 221 文件零差异 |
| AOT 编译 | 134 文件，`Build successful` |
| 镜像 | 重建后 `RestartCount` 0；`/api/test/validation`、`/api/test/session`、`/api/test/cache`、`/api/test/redis`、`/api/server/tables`、`/api/cms/news` 均 200 |
| 接口 | `valid.ok=true` 且子集只含 7 个登记字段；`invalid.ok=false`，5 个字段各一条中文文案（`姓名 不能为空` / `邮箱 不是合法邮箱` / `age 必须在 1,120 之间` / `role 只能是 admin,editor 之一` / `两次输入的密码不一致`），耗时 0.6ms |

### 10.25 C5 event 包（已完成）

**键是事件类名，不是事件名字符串**

契约（`contracts/EventDispatcherInterface`）定的是 `dispatch(object): object` + `listen(class-string, class-string)`，所以索引直接用事件类：类型化事件 + 类名做键，编译期就能看出「谁监听谁」，不用维护一张 `'user.registered' => ...` 的字符串表。

| 角色 | 职责 |
|---|---|
| `Event`（抽象基类） | 只管 `stopPropagation()` / `isPropagationStopped()`；业务字段由子类声明为 readonly 属性 |
| `Dispatcher` | 注册（幂等、重复注册只保留一份）、`stopListen`、按注册顺序执行、监听器实例**按类缓存**、停止传播即中断后续 |
| `InvalidListener` | 注册期就拦下「没实现 `EventListenerInterface`」的类，不等 dispatch 才炸 |

**为什么监听器必须是类**：契约明确不做闭包监听——AOT 编译期看不见闭包里的调用目标，类监听器 `handle()` 是静态可解析的调用点。`new $listenerClass()` 与 kernel 的控制器实例化同款（`new $class()` 已在二进制里验证可用），监听器类都在 sources 内。

**接线**：`config/Event.php::LISTENERS`（类常量表，事件类 => 监听器类数组，**顺序即执行顺序**）→ Registry 登记 `event.listeners` → `support/Events.php` 门面懒加载单例（测试用 `reset()`）。新增事件三步：建 `App\Event\*`、写 `App\Listener\*`、登记配置。第一方包累计 **16 个**。

**示例链路**：`App\Event\UserRegistered` + 三个监听器（分配默认角色 → 发欢迎邮件 → 写审计）。`SendWelcomeMail` 在黑名单域名（`@blocked.test`）时 `stopPropagation()`，验证「第 3 个监听器不执行」。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | event 11 用例 / 21 断言（顺序、停止传播、幂等注册、stopListen、实例缓存、非法监听器、构造表注入、reset） |
| 全仓单测 | compose 网络内 **434 用例 / 1842 断言全绿、0 跳过** |
| 自检 | 18 checks, 0 failed（新增「3 监听器按序 + 停止传播」） |
| 风格 | 237 文件零差异 |
| AOT 编译 | 142 文件，`Build successful` |
| 镜像 | 重建后 `RestartCount` 0；7 个验收端点全 200 |
| 接口 | 普通请求 `handled_by=["AssignDefaultRole","SendWelcomeMail","WriteAuditLog"]`、`stopped=false`、0.028ms；`?blocked=1` 时只剩前两个、`stopped=true` |

### 10.26 C6 rate-limiter 包（已完成）

**固定窗口，两种存储一套判定**

| 角色 | 职责 |
|---|---|
| `RateLimiter` | `attempt(key)` 记一次并判定；`check(key)` 只读；`reset(key)` 清零。`remaining / retryAfter / resetAt` 只算一份 |
| `InProcessStore` | 进程内 `array` 桶，`hit/peek/clear`；时间源 `now()` 独立，测试用子类推进时钟 |
| `RedisStore` | `INCR` + 首次 `EXPIRE`，`peek` 读值与 TTL；`del` 清零 |
| `RateLimitResult` | 只读结果（allowed / limit / remaining / retry_after / reset_at / count），可直接 `toArray()` |

**为什么固定窗口**：内存 O(1)、实现简单；代价是窗口边界可能放过接近 2 倍流量。登录、发信、验证码这类「不需要绝对精确、只要拦住脚本」的场景够用；要平滑必须滑动窗口/令牌桶，C 阶段不做。

**进程内 vs Redis**：`InProcessStore` 每个 worker 各算各的、重启清零，只适合单机兜底；多实例精确限流必须 `redis` 驱动（`TYPEPHP_SKELETON_RATE_LIMITER_DRIVER=redis`）。

**Redis 的原子性取舍**：`INCR` 本身原子，「count == 1 才 EXPIRE」在极端并发下可能漏一次 EXPIRE，key 最多晚一个窗口过期，不会漏限流；严格原子要 Lua `EVAL`，redis 包暂不提供。与 cache 的 `INCRBY` 结论一致。

**接线**：`config/RateLimiter.php` 4 个常量（DRIVER/LIMIT/WINDOW/PREFIX）→ Registry 登记 → `support/RateLimits.php` 门面按驱动装配 → `GET /api/test/ratelimit`（超限返回 HTTP 429）。第一方包累计 **17 个**。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | rate-limiter 13 用例 / 42 断言（进程内 4 + 判定 6 + Redis 集成 3） |
| 全仓单测 | compose 网络内 **448 用例 / 1909 断言全绿、0 跳过** |
| 自检 | 19 checks, 0 failed（新增「3 次放行、第 4 次拒绝且 retry_after>0」） |
| 风格 | 248 文件零差异 |
| AOT 编译 | 147 文件，`Build successful` |
| 镜像 | 重建后 `RestartCount` 0 |
| 接口 | 同一 key 连打 4 次：`200 / 200 / 200 / 429`，`count` 1→4、`remaining` 2→0，第 4 次 `retry_after=10`、耗时 <0.1ms |

---

### 10.27 C 阶段接口压测与容量结论（已完成）

**方法**：自研协程压测器 `.doubao/perf/loadgen.php` + 阶梯跑批 `run.ps1`，1/10/50/100/200 五档并发、每档 2 轮（预热 2s + 计时 10s）取中位数；每轮读 app 容器 cgroup `usage_usec` 差分算服务端实际核数。客户端与服务端同机。

**结果**（2026-12-02，已暂停同宿主的 laravel-rust-demo 两容器）

| 接口 | 峰值 QPS | 档位 | 拐点 | 服务端核 |
|---|---|---|---|---|
| `/api/test/random` | 35,919 | c=100 | c≈20–50 | 1.12 |
| `/api/test/admin` | 13,640 | c=10 | c≈10–20 | 1.08 |
| `/api/test/static` | 12,261 | c=100 | c≈20–50 | 1.85 |

全部档位 `errors=0` / `non200=0`，`RestartCount=0`，内存稳定 ~125MiB。

**关键结论**：服务端只有**一个进程**（`Swoole\Coroutine\Http\Server` + `Co\run`，不派生 worker），三个接口都卡在 1 核天花板，宿主 16 核基本闲置；`Config\Server::WORKER_COUNT` 未参与运行。admin 的瓶颈不是 MySQL（其 CPU 仅 1.6–1.8 核），而是 app 单进程。过拐点后 QPS 不再涨、p50 线性抬升（admin 0.63ms → 16ms）。

**待办**：换 `Swoole\Http\Server` + `worker_num`（或多副本 + `SO_REUSEPORT`）；扩 worker 前先核 MySQL `max_connections`；限流/会话等进程内状态需改 Redis 或 `Swoole\Table`。原理与落地清单见 [`Swoole多核与进程模型.md`](./Swoole多核与进程模型.md)，数据见 [`测试与压测手册.md`](./测试与压测手册.md) §4.5。

---

### 10.28 C7 captcha 包（已完成）

**为什么不画 `<text>`**：SVG 里的文字节点能被 DOM 直接读走，等于把验证码明文放进响应。这里用 5×7 位图字形（40 个 `A–Z / 0–9 / + - = ?`），逐格画 `<rect>`，再叠干扰线与噪点；响应里没有可解析的语义。

**为什么不用 GD**：运行时只链了 `pdo_mysql / curl / mbstring / zlib / pcntl`，没有 gd，也不该为了验证码往二进制里塞字体。纯字符串拼 SVG，零依赖、零字体。

**一次性校验的语义**

| 情形 | 行为 | `reason` |
|---|---|---|
| 答对 | 立即删状态 | `ok` |
| 答错且未超次 | 计数 +1，按剩余 TTL 回写 | `mismatch` |
| 答错达到 `MAX_ATTEMPTS` | 删状态，后续一律失败 | `attempts_exhausted` |
| 超过 TTL | 删状态（读回时也由服务层复查 `expires_at`） | `expired` |
| 键不存在 / 已用过 | 直接失败（重放走这里） | `not_found_or_used` |

状态只经 `Contracts\CacheInterface` 存取，包内不认识 `FileStore`/`RedisStore`；`support/Captchas.php` 用 cache 包当前默认存储装配，所以 `TYPEPHP_SKELETON_CACHE_STORE=redis` 一开，验证码自然跟着多实例共享。

**接线**：`config/Captcha.php` 7 常量（LENGTH / TTL / MAX_ATTEMPTS / PREFIX / CHARSET / WIDTH / HEIGHT）→ Registry 7 键 → `Support\Captchas` 门面 → `GET /api/test/captcha`（`?type=arithmetic`、`?debug=1` 回填答案）与 `GET /api/test/captcha/verify`（失败统一 422）。第一方包累计 **18 个**。

**验收**

| 门禁 | 结果 |
|---|---|
| 单测 | captcha 19 用例 / 59 断言（生成 6 + 校验 8 + 渲染 5） |
| 全仓单测 | compose 网络内 **468 用例 / 2011 断言全绿、0 跳过** |
| 自检 | 20 checks, 0 failed（新增「SVG 出图 + 算术题 + 重放拒绝」） |
| 风格 | 259 文件零差异 |
| AOT 编译 | 155 文件，`Build successful` |
| 镜像 | 重建后 `RestartCount` 0，`/api/test/aot` 16 项 0 失败 |
| 接口 | SVG 6,114B、`answer=G9BB` → 校验 200 `ok` → 重放 422 `not_found_or_used`；算术题 `5` → 200 |

---

### 10.29 E3 双库矩阵：mysql57（已完成）

**怎么切**：`config/Database.php` 早就把 SERVERS 2 指向 `mysql57:3306`，缺的是实例与开关。mysql57 现在挂在 `profiles: ["matrix"]` 下，默认 `up` 不拉，避免平时白占一份 400MB 内存：

```powershell
docker compose --profile matrix up -d mysql57
docker run --rm --network typephp-skeleton_default -v "${PWD}:/app" -w /app `
  -e TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2 `
  -e TYPEPHP_SKELETON_TEST_REDIS_HOST=redis -e TYPEPHP_SKELETON_TEST_REDIS_PORT=6379 `
  phpswoole/swoole:php8.4-alpine php vendor/bin/phpunit
```

初始化 SQL 与 mysql80 共用同一份（`docker/mysql80-init`），这本身就是 SQL 层兼容性证明：同一份 DDL + 种子数据，5.7.44 起库无报错，`typephp_cms` 24 表、`typephp_test.admin` 就位，`@@character_set_server=utf8mb4` / `@@collation_server=utf8mb4_general_ci`。

**结果**

| 目标库 | 用例 | 断言 | 结论 |
|---|---|---|---|
| MySQL 8.0 | 468 | 2,082 | 全绿 |
| MySQL 5.7.44 | 468 | 2,082 | 全绿 |

AOT 二进制也单独验了一遍：容器 `-e TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2` 启动后，
`/api/test/admin` 返回 `audit_zhou`、`/api/server/status` 报 `5.7.44`，说明「连接 → 查询 → JSON」整链路不依赖 8.0 特性。

**顺带修掉两个测试自身的问题**（不是产品缺陷）：

1. `ConnectionFactoryTest::testUnknownServerFallsBackToDefault` 拿常量 `DEFAULT_SERVER` 做期望值，切库后必然不等——改为读 `Repository::get('database.default_server')` 的**生效值**。
2. `RegistryCoverageTest::testRegisteredValueEqualsConstant` 用 `Repository::get()` 比常量，环境变量覆盖会让它误报——改为直接调 provider 闭包，保持「键指向真实常量」的原意。

这两条也定下一条纪律：**断言「配置默认值」时必须区分「常量值」和「生效值」**，否则 CI 一旦注入环境变量就红。

---

### 10.30 E1 六道门禁脚本化 + CI（已完成）

**为什么必须脚本化**：这套判据散在文档里时，最容易漏的是第 5、6 道——解释器下全绿、AOT 二进制里 500 的情况，本项目已经踩过（`self` 类型、引用游标、联合类型实参）。脚本把顺序、判据、失败退出固定成一处事实源。

```
scripts/gate.ps1                  # 单库 + AOT + 镜像冒烟
scripts/gate.ps1 -DualDb          # 追加 mysql57 全量单测
scripts/gate.ps1 -SkipAot -SkipSmoke   # 改文档/测试时的快速档
```

| 门禁 | 判据 | 实现要点 |
|---|---|---|
| composer validate | `is valid` | — |
| php-cs-fixer | `Found 0 of N files` | `--dry-run --diff`，有差异直接失败并给出 diff |
| self-check | `N checks, 0 failed` | `php tests/run.php`，不依赖 DB |
| phpunit | `OK (N tests, M assertions)` | 在 `phpswoole/swoole:php8.4-alpine` 里跑，才有 compose DNS 与 redis；`-DualDb` 时 5.7/8.0 各一遍 |
| AOT compile | `Build successful` | `docker compose run --rm builder-glibc` |
| image + smoke | `/doctor` 200、`required_failed=0`、4 端点 200、`RestartCount=0` | 轮询 `/doctor` 最多 30s，避免容器没起就 curl |

**CI**（`.github/workflows/ci.yml`）：

| job | 位置 | 覆盖 |
|---|---|---|
| static | GitHub 托管 | composer / cs / self-check |
| test | GitHub 托管，容器 job + services | mysql 8.0、5.7 两档矩阵 + redis；先等初始化 SQL 跑完再测 |
| aot | self-hosted，`workflow_dispatch` | 编译引擎镜像 + AOT + 镜像 + 冒烟 |

AOT/镜像依赖私有 builder 镜像，托管 runner 拉不到，所以放 self-hosted 手动触发——**不假装它自动绿**。
新增门禁时两处都要改（`gate.ps1` 与 `ci.yml`），否则会出现“本地绿、CI 不绿”。

**验收**：本地 `pwsh -NoProfile -File scripts/gate.ps1 -DualDb` 一次跑通 **7 道门禁**（双库各一次单测），
总耗时约 55s（不含冷启动拉镜像）；AOT 155 文件、4 端点 200、`RestartCount=0`。

---

### 10.31 多副本扩容：SO_REUSEPORT（已完成）

从「单进程单核」推进到「可配置多副本」，是 C 阶段压测结论（1.1 核、16 核闲置）的直接回应。
方案取「entrypoint 拉起 N 个二进制副本 + `SO_REUSEPORT`」，不在 AOT 二进制里 fork——
`Swoole\Process::signal()` 在 AOT 下回调不执行、dist 无 `pcntl.so`，进程管理交给 shell 最稳。

| 改动 | 内容 |
|---|---|
| `config/Server.php` | 新增 `REUSE_PORT=false`；`WORKER_COUNT` 注释改为「给 entrypoint 的参考值」 |
| `ListenConfig` / `Registry` | 新增 `reusePort`，键 `server.reuse_port` → env `TYPEPHP_SKELETON_SERVER_REUSE_PORT` |
| `HttpServer` | `reuse_port` 传入 `Coroutine\Http\Server` 第 4 参；启动日志打 `pid` 与 `reuse_port` |
| `docker/entrypoint.sh` | `TYPEPHP_SERVER_WORKERS` 默认 `auto` = `min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)`（上限默认 4）；>1 自动开 reuse_port，循环拉起 N 副本，trap 后 touch flag 并 wait 全部 pid |
| `docker-compose.yml` | `TYPEPHP_SERVER_WORKERS=${TYPEPHP_SERVER_WORKERS:-auto}`、`TYPEPHP_SERVER_WORKERS_MAX=${...:-4}` |

**踩到的坑（写进纪律）**：`DrainTrigger::poll()` 触发后 `@unlink($flag)`，单进程无碍，
4 副本时第一个进程删文件、其余永远收不到信号，`docker stop` 卡满 15s 被 SIGKILL（exit 137），
日志只有 1 条 `drained`。改为「worker 只置 fired、不删文件，清理归 entrypoint」，单测同步改成
`testFiresOnceAndKeepsFlagForSiblings`。修后 `docker stop` 0.4s、exit 0、4 条 `draining/drained`。

**实测（同机 16 核，app 与压测端同容器网络，10s + 2s 预热，cgroup 差分）**：

| 接口 | 并发 | 1 副本 | 4 副本 | 倍数 |
|---|---|---|---|---|
| random | 100 | 36,450 | 96,338 | 2.64× |
| random | 200 | 36,047 | 108,632 | 3.01× |
| admin | 100 | 13,254 | 18,058 | 1.36× |
| static | 100 | 11,885 | 22,169 | 1.87× |

random 是线性扩容（3 核换 3 倍），admin 被单实例 MySQL 卡住（4×32=128 连接 vs `max_connections` 151 已偏紧），
static 每副本吃核更多、效率低于纯计算。4 副本整容器内存仅 77 MB。细节与运维口径见
[`Swoole多核与进程模型.md`](./Swoole多核与进程模型.md) §十。

**副本数默认值（已定）**：`TYPEPHP_SERVER_WORKERS=auto`，取 `min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)`，
上限默认 4（`TYPEPHP_SERVER_WORKERS_MAX`，唯一事实源；PHP 侧已删 `server.worker_count`）。16 核机器不配置即 4 副本；显式传数字可覆盖，`1` 退回单进程。

**待决策（用户 2026-12-02：先不处理，收尾时再定）**：副本崩溃自愈。当前 entrypoint 任一副本退出后
只继续 `wait` 其余副本，不重启（让崩溃先暴露）。是否需要「wait 循环重启」或交给 compose/K8s 的
restart policy，等整体收尾时再决定，见 §11 T2。

---

### 10.32 D1 连接注册表 + D2 WebSocket（已完成）

**D1：`ConnectionRegistry`**（`server/src/Connection/`，契约在 contracts）

三张索引同源维护，断连一次摘干净：

| 能力 | 方法 | 语义 |
|---|---|---|
| 注册 / 摘除 | `add($conn, ?$uid)` / `remove($id)` | 重复 id 覆盖注册；remove 同时清 uid、group 与反向索引 |
| 身份 | `bindUid` / `uidOf` / `idsOfUid` | 一个连接只绑一个 uid；一个 uid 可多连接（多端在线） |
| 分组 | `bindGroup` / `idsOfGroup` / `groupsOf` | 房间模型，断连自动退出所有组 |
| 发送 | `sendToId` / `sendToUid` / `sendToGroup` / `broadcast` | 返回成功条数；对端离线返回 0，不抛异常 |
| 停机 | `closeAll()` | 统一关长连接，避免 shutdown 被拖住 |

9 个用例 / 131 断言：100 连接全量广播不丢、uid 多端、断连摘索引、坏连接不打断广播、重绑 uid 清旧索引、重复注册不泄漏。

**D2：WebSocket**（同端口 `/ws`，`ServerManager::run` 增加可选 handler 参数）

```php
// 装配（Kernel 已完成）：null 表示关闭 WS
ServerManager::run($handler, $listenConfig, $compression, new EchoHandler(), '/ws');
```

- `WebSocketListener::matchesPath()` 纯字符串判路径与 `Upgrade` 头，单测可覆盖；
- 升级后分配 `connectionId`，`?uid=` 直接绑到注册表（真实业务应改成 token 解析）；
- 示例 `App\WebSocket\EchoHandler`：`ping→pong`、`whoami`、其它文本 `echo:` 前缀回显；
- 长连接不参与 `InFlight`，停机时 `closeAll()` 先关 WS 再 `shutdown()`。

**SP3 的关键修正（这是本轮最重要的坑）**：`Swoole\Http\Response` **没有 `on()` 方法**
（Swoole 6.3.1-dev 反射方法表只有 `upgrade/push/recv/ping/close/drain...`）。
`$response->on('message', ...)` 在解释器下直接 `Call to undefined method`，在 AOT 下表现为
「握手成功、收不到任何帧」。协程 HTTP Server 的 WS 只能：

```php
$response->upgrade();
\Swoole\Coroutine::create(function () use ($response) {
    while (true) {
        $frame = $response->recv(30.0);   // 阻塞；每连接一个协程
        if ($frame === false) { if (!$response->ping()) break; continue; }
        if ($frame === '') break;
        // Frame: opcode 1 文本 / 8 关闭 / 9 ping → 回 10 pong
    }
});
```

**二进制实测**（`TYPEPHP_SERVER_WORKERS=auto`，4 副本）：

| 步骤 | 结果 |
|---|---|
| `upgrade /ws?uid=42` | 101，收 `{"type":"welcome","pid":14,...}` |
| `ping` | `pong` |
| `whoami` | `{"type":"whoami","id":"157bb8a10f0bb11e"}` |
| `你好 WS` | `echo:你好 WS` |
| 客户端 close | 日志 `ws: close ... total=0`，注册表归零 |
| 持连接时 `docker stop` | 0.38s、exit 0，日志 `websocket closed=1`，客户端收到服务端主动关闭 |

**已知边界**：注册表是进程内的，4 副本下 `sendToUid/broadcast` 只覆盖本副本（跨副本要接 Redis 订阅）；
心跳超时策略目前是「recv 30s 超时 → ping 探活失败即断」，没有独立的 idle 计时器。

---

### 10.33 D4 进程内定时任务（已完成）

**为什么自己写**：`Swoole\Timer::tick` 在 AOT 下会让进程静默退出（exit 255，A3 阶段实测），
所以调度器是「一个协程 + 50ms 轮询 + 自己算到期时间」，不碰 Swoole 的 Timer。

| 能力 | 方法 | 说明 |
|---|---|---|
| 周期 | `tick(name, interval, callback)` | 同名覆盖注册 |
| 一次性 | `after(name, delay, callback)` | 触发后自动摘除 |
| 取消 | `cancel(name)` / `has` / `names` | 命名管理，返回 bool |
| 执行 | `runDue(?now)` | 纯逻辑，可喂假时间单测；返回本次触发条数 |
| 生命周期 | `start()` / `stop()` / `isRunning()` | 由 `HttpServer` 在 listen 前启动、drain 开始时停止 |
| 观测 | `stats()` | tasks / runs / errors / last_run_at / running |

三条关键语义：

1. **先推进 next 再执行回调**：回调抛异常、重入或耗时都不会造成同一周期连触发；
2. **慢任务不补跑积压**：落后时直接把 next 设到「now + interval」，避免卡顿后的雪崩；
3. **异常隔离**：每个任务独立 try/catch，错误计数 + 回调名上报，其它任务照常跑。

**二进制实测**（`/api/test/timer`，4 副本，各副本独立计数）：

```
uptime 9.98  ticks=9  once_ran=1 boom_runs=1
uptime 14.07 ticks=14 once_ran=1 boom_runs=2
uptime 17.16 ticks=17 once_ran=1 boom_runs=3
日志: timer: task failed name=demo.boom demo task failure (expected)
```

ticks ≈ uptime（1s 任务没被 5s 抛异常任务拖垮）、`once_ran` 恒为 1、`boom_runs` 正常增长——
三项一起证明「周期 / 一次性 / 异常隔离」都成立。停机 `docker stop` 0.37s、exit 0。

**配置**：`Config\Timer::ENABLED`（总开关，关闭时 Kernel 传 null，不注册任务也不起调度协程）、
`SWEEP_SECONDS`（默认 0.05）；注册表键 `timer.enabled` / `timer.sweep_seconds`，可用
`TYPEPHP_SKELETON_TIMER_ENABLED=0` 关闭。

**边界**：精度是 sweep 级（50ms），不适合毫秒级定时；任务跑在调度协程里，长阻塞任务会拖慢同进程其它任务
（要并行就自己 `Coroutine::create`）；计数器/状态是进程内的，多副本各一份。

### 10.34 D5 SSE 事件流（已完成）

**为什么不用路由**：SSE 是长连接，走 `RouterHandler` 会占着 `InFlight` 计数，停机时要等满 `GRACEFUL_TIMEOUT`；
所以在 `HttpServer::dispatch()` 里（WS 判断之后、`enter()` 之前）直接分流，`open()` 一直写、`finally` 里 `close()`。

| 部件 | 职责 |
|---|---|
| `Server\SseConfig` | 只读参数：`path` / `heartbeatSeconds` / `queueSize` / `channelPrefix`；`isEnabled()` |
| `Listener\SseListener` | `matchesPath()` 只认 `GET` + 路径精确匹配（去 query）；`open()` 写头（`text/event-stream`、`no-cache`、`X-Accel-Buffering: no`）→ `: connected` → 注册 + `bindGroup(prefix+channel)` → 循环 |
| `Connection\SseConnection` | 每连接一个 `Coroutine\Channel(QUEUE_SIZE)`；`send()` 非阻塞（0.05s），`next()` 返回 `''`=超时、`null`=关闭、其它=消息；`close()` 推哨兵 |
| `Connection\RegistryHolder` | 进程级静态引用，给普通 HTTP 控制器拿注册表（只在本副本有效） |
| `Config\Sse` | `PATH='/events'`、`HEARTBEAT_SECONDS=15.0`、`QUEUE_SIZE=64`、`CHANNEL_PREFIX='sse:'` |

四条设计取舍：

1. **收敛写**：推送方只入队，写由连接自己的协程做——慢客户端把队列写满后 `send()` 返 `false`，不会反压拖死业务；
2. **心跳用注释帧**：`": ping <time>\n\n"` 不触发 `EventSource.onmessage`，只为穿过中间层空闲超时；
3. **消息压成单行**：`data:` 里出现换行会截断事件，统一把 `\r\n`/`\n` 压成空格；
4. **停机统一收割**：`registry->closeAll()` 给每个连接推哨兵，连接协程收到 `null` 后 `$response->close()`。

**二进制实测**（`TYPEPHP_SERVER_WORKERS=1`、心跳临时调 2s，两个 `curl -N` 订阅 `room`）：

```
: connected            ← 建连即发
: ping 1796199431      ← 2s 一条，符合配置
event: message
data: hello-1          ← /api/test/sse/push?channel=room&msg=hello-1 → {"sent":2}
push channel=other     → {"sent":0}          ← 无人订阅
push 不带 msg          → 400 {"msg":"msg 不能为空"}
docker stop            → 444ms，日志 sse: close total=1 / total=0，exit 0
```

**配置**：注册表键 `sse.path` / `sse.heartbeat_seconds` / `sse.queue_size` / `sse.channel_prefix`，
容器里可用 `TYPEPHP_SKELETON_SSE_HEARTBEAT_SECONDS=2` 观察心跳；`sse.path=''` 即整体关闭（Kernel 传 null，不分流）。

**边界**：注册表是进程内的，多副本下推送只命中本副本（响应里 `pid` 是落点、`sent` 是命中数，可能为 0），
跨副本广播要接 Redis 中继（D5.1，未做）；`send()` 是「尽力送达」，断线重连不补发，需要断点续传得带 `Last-Event-ID`。

### 10.35 D5.1 SSE 跨副本中继（已完成）

**问题**：注册表是进程内的，4 副本下推送只会命中「处理这次 HTTP 请求的那个副本」，
连在别的副本上的客户端收不到（`sent` 常见 0）。

| 部件 | 职责 |
|---|---|
| `Redis\RedisSubscriber` | 独占一条 `Swoole\Coroutine\Client` 做 `SUBSCRIBE`；`feed()` 只吃字节吐完整回复（半包/粘包可测），`loop()` 读超时继续、断线 1s 退避重连、`stop()` 后静默退出（ECANCELED 不算错误） |
| `Redis::publish()` | 发布并返回接收端数量；频道名同样拼 `redis.key_prefix`，订阅端用同一个完整名 |
| `Server\Relay\SseRelay` | `format/parse` JSON `{origin,group,message}`；`publish()` 失败只打日志不抛；`accept()` 跳过自己发的、其余 `sendToGroup()`；`listen()` 在协程里跑订阅循环 |
| `RegistryHolder::broadcast()` | 业务唯一入口：先本副本直投，再发中继；返回 `{local, relayed}` |

**为什么带 origin 而不靠「订阅端别收自己的」**：Redis pub/sub 无法按发布者过滤，
所以消息里带 `host:pid`，订阅端收到自己的就丢——本副本已经直投过，否则会重复一条。

**实测**（4 副本、8 个 `curl -N` 订阅 `room`，连接分布在 3 个副本上）：

```
sse: open ... pid=12/13/14            ← 8 条连接落在 3 个副本
push → {"pid":14,"sent":2,"relayed":true}
relay: delivered=4 (pid 13) / delivered=2 (pid 12)
客户端命中：8 / 8                      ← 中继补齐另外 6 条
单客户端在别的副本：{"sent":0,"relayed":true} → 客户端仍然收到
docker stop：376ms，long connections closed=1，无 relay 报错
```

**配置**：`Config\Sse::RELAY_ENABLED`（默认 true）、`RELAY_CHANNEL='sse:relay'`；注册表键
`sse.relay_enabled` / `sse.relay_channel`，可用 `TYPEPHP_SKELETON_SSE_RELAY_ENABLED=0` 关闭。

**边界**：中继是「尽力送达」——订阅端断线重连的 1s 窗口内会丢消息，不补发；
Redis 本身不做持久化（compose 里 `--save "" --appendonly no`），重启即丢，适合通知类不适合事件溯源；
WS 还没接中继（`sendToGroup` 仍单副本），要接时复用 `RedisSubscriber` 即可。

### 10.36 D3 原生 TCP（已完成）

**定位**：给「非 HTTP 长连接」留一个正式入口（设备接入、内网 RPC、telnet 调试），
与 HTTP/WS/SSE 共进程、独立端口，业务只需实现一帧进一帧出的契约。

| 部件 | 职责 |
|---|---|
| `Config\Tcp` | ENABLED / HOST / PORT(9502) / PROTOCOL(line) / MAX_FRAME(64KB) |
| `Server\Tcp\TcpConfig` | 值对象 + `fromConfig(reusePort)`；port=0 或 enabled=false 即关闭 |
| `Server\Tcp\FrameDecoder` | `line`：`\n` 分帧、容忍 `\r\n`；`length_prefix`：4 字节大端长度头；半包留存、粘包一次切多帧、超限抛 `FrameTooLargeException`；`encode()` 按同协议回包 |
| `Server\Tcp\TcpListener` | `Swoole\Coroutine\Server` accept 循环，每连接一个协程；阻塞 `recv()` → 拆帧 → handler → 同协议编码回写；`stop()` 关监听 + 逐个 close |
| `Contracts\TcpHandlerInterface` | `handle(string $frame, string $connectionId): ?string`，null = 不回包 |
| `App\Tcp\EchoHandler` | 示例：`ping`→`pong`、`quit`→不回、其它→`echo:<帧>` |

**踩到的两个坑（都写进代码注释了）**：

1. **多副本必须 `SO_REUSEPORT`**：`Swoole\Coroutine\Server` 默认独占端口，4 副本里只有第 1 个 bind 成功，
   其余进程异常退出——日志只看到 1 条 `tcp: open`、`ps` 只剩 1 个进程。修法：`TcpConfig::fromConfig($listen->reusePort)`，
   构造时第 4 个参数透传；bind 失败也补了明确日志，不再静默少副本。
2. **`Connection::recv(1.0)` 超时返回 `false`**，与「对端关闭」不可区分，导致空闲连接 1s 后被误断。
   改成阻塞 `recv()`：空闲连接一直等，`stop()` 从别的协程 `close()` 能把它唤醒（探针实测 1.5s 时 false 返回）。

**实测**：

```
line:            ping -> pong / hello -> echo:hello / quit -> (no reply)
length_prefix:   同上（--protocol=length_prefix）
空闲连接：6s 不断（改阻塞 recv 之前 1s 就断）
停机：433ms，日志 tcp: stop (connections=1) → tcp: close total=0
```

**边界**：没有心跳/超时踢人（空闲连接会一直占一个协程），要的话在 handler 层加；
不做 TLS（需要时套 `Swoole\Coroutine\Server` 的 ssl 选项，或前面挂四层代理）；
帧上限 64KB，大报文分片协议得自己在上层定义。

---

### 10.37 E2 后半：包依赖方向检查 + 自检补 D 阶段（已完成）

**动机**（进度核对 2026-12-02 遗留的偏差 C / E2 后半）：

1. 「六道门禁」里没有包依赖方向检查——18 个包的 composer.json 各自演进，
   「组件包默认只依赖 contracts，例外必须先登记」这条规则全靠自觉；
2. 核对时发现**文档依赖表和代码现实已经分叉**：`Config\Repository` 是事实上的基础读配置面，
   cache / cors / database / log / orm / redis / session / server 八个包的 src 都在用它，
   但 3.2/3.3 只登记了 `redis→log`、`cache→redis` 这类旧例外，且 server 因 D5.1 的
   SSE 跨副本中继实际依赖 redis，文档也没记；database/log/orm/server 的 composer.json
   还欠声明（用了没写 require，靠根包全量安装掩盖）。

**处理**：按「先登记、后强制」收口，代码现实登记进 3.2/3.3（见 3.2 新规则说明），
再由新脚本强制，防止再次分叉：

| 交付物 | 内容 |
|---|---|
| `scripts/check-deps.ps1` | 两道判据：① composer.json 声明的包间依赖 ⊆ 3.3 允许表；② src 的 `use TypePhpSkeleton\X\...`（含 Contracts）必须已声明 require。任一违规非零退出 |
| gate.ps1 / CI | 第 1.5 道 `package deps` 接入门禁（`-DualDb` 时 8 步）；CI static job 加同名 step |
| composer.json × 4 | database 补 contracts+config、log 补 config、orm 补 config、server 补 config+redis（lock 已同步） |
| `support/SelfCheck.php` | 20 → 23 checks：补 TimerService 假时钟纯逻辑、ConnectionRegistry 桩连接索引维护、通讯类存在性 + FrameDecoder 半包切帧（偏差 C：解释器下自检对 D 阶段是盲区） |
| `support/FakeConnection.php` | 自检专用连接桩（不写匿名类——函数内声明类是红线，匿名类在 AOT 下无先例） |

**验收**：`scripts/check-deps.ps1` 全绿（18 包声明 ⊆ 允许表、src 使用 ⊆ 声明）；
`php tests/run.php` 23 checks / 0 failed；`composer validate` 通过。

---

### 10.38 D2/D5.2 WS 心跳统一 + 跨副本中继（已完成）

**动机**（进度核对 2026-12-02 遗留的偏差 D 与 E 剩余）：

1. **偏差 D：WS 心跳是硬编码**。`WebSocketListener` 里 `RECV_TIMEOUT = 30.0` 写死，
   `recv()` 超时后才 `ping()`；SSE 那边用的是 `SseConfig::heartbeatSeconds`（15s）走
   `SseConnection::next($heartbeat)`。两边语义完全一样（空闲满一个间隔就发心跳），
   却是两份独立实现，调参时容易只改一边。
2. **偏差 E 剩余：WS 只有本副本能力**。D5.1 已让 SSE 支持跨副本（Redis pub/sub + origin 去重），
   但 WS 的 `sendToUid()` / `broadcast()` 只覆盖当前进程——4 副本部署时，
   连在副本 B 的客户端收不到副本 A 发起的推送。

**处理**：

| 交付物 | 内容 |
|---|---|
| `server/src/Heartbeat.php` | 纯逻辑心跳计时（`interval` / `touch` / `idleFor` / `due`），可注入时钟；间隔必须是正数。SSE 与 WS 共用同一套「空闲满间隔即发心跳」语义 |
| `server/src/Listener/WebSocketListener.php` | 删掉 `RECV_TIMEOUT` 常量，构造新增 `float $heartbeatSeconds = 15.0`；收帧循环 `recv($heartbeat->interval())`，收到帧 `touch()`，超时先判 `due()` 再 `ping()`，ping 成功也 `touch()` |
| `server/src/Relay/RelayTarget.php` | 中继目标类型：`uid` / `group` / `all`（SSE 只有 group，WS 业务需要定向到人与全服） |
| `server/src/Relay/WsRelay.php` | 对齐 `SseRelay` 范式：`format`/`parse`（`JSON_UNESCAPED_UNICODE`，origin 必须非空，否则去重失效）、`publish`（Redis 挂了降级返回 false）、`accept`（跳过自己 origin，按 uid/group/all 分发）、`listen`/`stop`（频道名拼 `redis.key_prefix`） |
| `server/src/Connection/RegistryHolder.php` | 新增 `setWsRelay` / `wsRelay` / `sendToUid` / `broadcastAll`，均返回 `{local, relayed}`；`reset()` 一并清空 |
| `server/src/HttpServer.php` | 构造新增 `$webSocketHeartbeat` / `?WsRelay $wsRelay`；建注册表后起 WS 中继订阅协程（日志 `serve: ws relay on channel=...`）；WS 监听器传心跳秒数；停机时 `stop()` |
| `server/src/ServerManager.php` | `run()` 末尾追加 `float $webSocketHeartbeat = 15.0, ?WsRelay $wsRelay = null` 并透传 |
| `config/Server.php` + `config/src/Registry.php` | 新增 `WEBSOCKET_HEARTBEAT_SECONDS = 15.0` / `WEBSOCKET_RELAY_ENABLED = true` / `WEBSOCKET_RELAY_CHANNEL = 'ws:relay'`，并注册为 `server.websocket_*` |
| `kernel/src/Kernel.php` | `serve()` 里当 WS 开启且中继启用时构造 `WsRelay`，origin 用 `gethostname():pid`（与 SSE 同一约定，多副本互不误判），透传给 `ServerManager::run` |
| `app/controller/TestController.php` + `config/Route.php` | 新增 `GET /api/test/ws/push?uid=u1&msg=...`（缺 uid 则广播），返回 `{sent, relayed, connections, pid}` |
| `server/tests/HeartbeatTest.php` | 4 条：初始未到期、间隔边界（`1014.999` 否 / `1015.0` 是）、`touch` 重置、非正间隔抛异常 |
| `server/tests/WsRelayTest.php` | 6 条：format/parse 往返（中文不转义）、坏包六种全拒、`all` 允许空 value、自己 origin 跳过、uid/group/all 三路分发、无目标返回 0 不抛 |

**一次 `sendToUid()` 的完整路径**：

```
业务 → RegistryHolder::sendToUid('u1', $msg)
     ├─ 本副本 registry->sendToUid()          （低延迟；Redis 挂了也不影响单副本）
     └─ WsRelay::publish('uid', 'u1', $msg)   → Redis pub/sub「ws:relay」
              ↓（各副本订阅协程）
        accept()：origin === 自己 → 跳过（本副本已直投）
                 否则 registry->sendToUid() 投给本地连接
```

**验收**：

- `pwsh scripts/gate.ps1 -DualDb -SkipAot -SkipSmoke` 6 道门禁全绿：
  **519 用例 / 2,471 断言**（mysql80 与 mysql57 各一遍，新增 10 条）；
- 真 Redis 跨副本实测（一次性脚本，不进仓库）：
  `redis.host=redis` → `ws relay: delivered=1` → `received=["hello-cross"]` →
  `OK: cross-replica delivered`。证明「订阅端副本 + 发布端副本 origin 不同」时消息能落到订阅端本地连接；
- 手工验收：`GET /api/test/ws/push?uid=u1&msg=hello`，响应里 `sent` 是本副本命中数、
  `relayed=true` 表示已发中继；4 副本部署时看客户端输出，不看 `sent`。

**边界（刻意不做）**：

1. **不重构 `SseRelay`**：它已有 `RelayTest` 且 4 副本 8/8 实测通过，为「统一两个 relay」去动它，
   收益小于回归风险；两者共享的是消息纪律，不是代码。
2. **中继仍是至多一次**：Redis pub/sub 不持久化，订阅协程重连期间的窗口会丢消息，
   与 SSE 一致；要恰好一次得换 Stream + 消费组，不在 D/E 范围。
3. **`group` 目标只有库能力、没有业务入口**：`RelayTarget::GROUP` 与 `accept` 分发已实现并单测，
   但 `RegistryHolder` 暂只暴露 `sendToUid` / `broadcastAll`——WS 房间语义等 Z 阶段有真实用例再接。

---

### 10.39 E4 验收包：一条命令从零验到底（已完成）

**动机**：§4 里 E4 的定义是「种子数据、示例接口清单、`docs/` 更新，全新环境按文档一条命令跑起来」。
此前三种能力分散在三个地方：`docs/Docker运行说明.md` 写怎么起、README 贴了几个 curl、
`gate.ps1 -SkipAot` 只跑 CI 静态检查——没有一处能回答「这套东西现在到底是不是好的」。
另外 compose 项目从 `typephp-test` 改名成 `typephp-skeleton` 后，旧项目残留的同名容器
（`typephp-skeleton-app` 处于 exited）会直接挡住 `docker compose up`，报
`Conflict. The container name ... is already in use`，对「全新环境跑起来」是硬阻断。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `scripts/accept.ps1` | 六段式验收：docker 前置 → `compose up`（先清理「同名 + 已停止 + 非本项目」的残留容器）→ 轮询 `/doctor`（90s）→ 20 个 HTTP 端点逐个验 200 + 关键标记 → `/events` 2s 内收 `: connected` → WS 冒烟（`scripts/ws-client.php`，按退出码判定）+ TCP 9502 `ping → pong`。逐项 PASS/FAIL + 汇总表，失败退出码 1 |
| 四个开关 | 默认（不编译，最快回归）、`-Rebuild`（重编 AOT 镜像）、`-Fresh`（`down -v` + 重编，模拟全新环境）、`-SkipUp`（只验已起的实例，可指向远程 `-BaseUrl`） |
| `docs/Docker运行说明.md` | 新增 §0「一条命令验收」，补全示例接口清单（C 阶段 8 个组件端点、CMS 读写、`/api/test/ws/push`），多副本段落补 WS 中继 |

**断言口径**（为什么不是「有 200 就算过」）：每个端点除 200 外还要求响应非空，
关键项要求出现标记串——`/api/test/timer` 必须含 `"probe":"timer"`、`/api/test/ws/push` 必须含 `"probe":"ws"`、
`/api/test/sse/push` 必须含 `relayed` 字段（证明中继开关生效而不是静默降级）。
SSE 用 `curl -N --max-time 2` 抓首帧，WS 用真协程客户端跑完整剧本，TCP 用 `TcpClient` 直接对话——
都走真实网络栈，不 mock。

**验收**：`pwsh -NoProfile -File scripts/accept.ps1` → **27 项全绿**（2026-12-02，4 副本 AOT 二进制）。
启动日志同时出现 4 组：

```
serve: sse relay on channel=sse:relay origin=<host>:<pid>
serve: ws relay on channel=ws:relay origin=<host>:<pid>
serve: websocket on /ws (same port, heartbeat=15s)
serve: listening on 0.0.0.0:8080 (... reuse_port: on ...)
```

**边界（刻意不做）**：

1. **不把 accept 塞进门禁**：它要起 4 个容器、重建镜像，属于「交付前人工验收」，
   CI 里用 `gate.ps1` 的静态 + phpunit 双库矩阵即可；两条链路职责分开。
2. **不验证跨副本业务语义**：`/api/test/ws/push` 只证明「本副本命中 + 已发中继」，
   「远端副本的客户端真收到了」需要多客户端编排，已有 D5.1 的 4 副本实测与
   §10.38 的真 Redis 脚本覆盖，不重复做进 accept。
3. **`-Fresh` 会删数据卷**：脚本不弹二次确认（靠调用者显式传参表达意图），文档已标红说明。

---

### 10.40 T1 IDE Helper 第一阶段：配置键闭环（已完成）

**动机**：`Config\Repository::get('server.lisen_port')` 拼错一个字母**不会报错**，而是静默返回默认值。
线上表现是「配置改了不生效」，属于最难查的一类 bug；而配置类常量（`Config\Server::LISTEN_PORT`）
IDE 本来就能补全，真正的盲区是这些字符串键。全仓有 130 处 `Repository::get()` 调用。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `tools/ide-helper/generate.php` | ① 从 `config/src/Registry.php` 抽取已注册键（正则 `'xxx.yyy' =>`）；② 扫 `config/`、`app/`、`support/`、`vendor/typephp-skeleton-core/`（跳过 tests）里 `Repository::get('<key>')` 的**字面量**键；③ 未注册的键逐条列出（含前 3 个出现位置）并非零退出；④ 无 `--check` 时顺便生成 `.phpstorm.meta.php` |
| `.phpstorm.meta.php` | `expectedArguments(\TypePhpSkeleton\Config\Repository::get(), 0, <88 个键>)`，IDE 在第一个参数上补全；生成物入库，不进 `project.yml` sources |
| 门禁 | `gate.ps1` 第 1.6 道 `config keys`（`-DualDb` 时 7 步）；CI static job 同名 step |

**为什么只抓「字面量且带点」的键**：拼接键（`'server.' . $name`）的片段不含点，
用「键必须含 `.`」这一条就天然排除，不需要做 AST 解析；而注册键全部是 `域.字段` 形态，
这个约束不会漏报真实用法。

**为什么要 `--check` 模式**：门禁只需要判定，不该改工作区文件；
生成 `.phpstorm.meta.php` 是开发者本地动作（改了配置后跑一次），因此门禁用 `--check`、本地用默认模式。

**验收**：`php tools/ide-helper/generate.php` →
`配置键：注册 88 个，源码使用 85 个不同键` + `[PASS] 所有使用的配置键都已注册`；
`pwsh scripts/gate.ps1 -DualDb -SkipAot -SkipSmoke` 7 道全绿。

**边界（第二阶段，未做）**：

1. **模型属性 ↔ 表结构一致性**：`app/Model/**` 目前是手写 `public int $id` 这类声明
   （不是动态列），要校验得连 MySQL 读 `information_schema.columns` 再比对，
   且 Z 阶段模型还会变，等模型稳定再做；
2. **`Repository::get()` 返回类型不做 `override`**：配置值类型跨 `string/int/float/bool/array`，
   映射到具体键收益低、维护成本高；返回值处业务代码本来就有 `(int)` / `(string)` 显式转换。

---

### 10.41 Z1 契约层：ApiResponse + 后台分发骨架（已完成）

**动机**：Z 兼容层与框架原生 REST 是两套契约（§12.1）：原生用 HTTP 码表意、body 是 `{code:0,data}`；
后台前端要的是 **HTTP 恒 200 + `{code,msg,data}`**。两套必须并存，所以兼容层要有自己的响应构造与入口，
不能挪用 `Response::json()`。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `support/ApiResponse.php` | `ok / fail / page / notFound` 四个入口，body 固定 `{code,msg,data}`、HTTP 恒 200；分页体是 `{count,list}`；中文与斜杠都不转义；编码失败兜底成一条可读错误而不是空体 |
| `app/controller/Admin/AdminDispatchController.php` | 统一入口 `dispatch(Request, resource, action)`：先按 `resource` 走 `match`，Z3 起登记资源控制器；未知资源/动作回 `code=404`（HTTP 200）；`InvalidArgumentException → code=400`，其余异常 → `code=500` 并记 `error_log`，不漏到框架 ExceptionHandler |
| `config/Route.php` | 一条通配路由 `POST /api/admin/{resource:\w+}/{action:\w+}` |

**为什么用 match 而不是反射**：TypePHP AOT 要求调用目标静态可解析，`new $class` / `$obj->{$method}()`
这类动态分发编译期过不去。两层 `match`（resource → action）每个分支都是字面量表达式，
编译器能静态展开，后续 144 条动作也照这个形态生成。

**为什么不用框架的 404 fallback**：`App::route()` 对 fallback 会 `withStatus(404)` 强制改写状态码，
而兼容层要求未知端点也回 200——只能自己在控制器里接管。

**验收**：

- `tests/ApiResponseTest.php` 6 条（信封、失败仍 200、分页形状、404 语义、中文不转义）；
- AOT 二进制实测：

```bash
curl -s -X POST http://127.0.0.1:8080/api/admin/news/getList
# {"code":404,"msg":"未实现：news/getList","data":null}   ← HTTP 200
curl -s -X POST http://127.0.0.1:8080/api/admin/noSuch/action
# {"code":404,"msg":"未实现：noSuch/action","data":null}  ← HTTP 200
```

**顺带修掉的一个验收误判**：4 副本是逐个 `listen` 的，`/doctor` 第一次 200 只说明「至少一个副本就绪」，
此时立刻打别的请求约三成会落到尚未监听完的副本上直接超时（单副本复测 0/20，4 副本恢复后 0/20，
只在启动窗口内出现）。`accept.ps1` 的就绪判定因此改成**连续 3 次 200**。

> 注：Z3 起这个通配入口加了鉴权，未带 `X-Token` 时先回 `code=400 未登录或登录已过期`；
> 带有效 token 才是上面的语义（未实现资源/动作 `code=404`）。

---

### 10.42 Z2 后台鉴权：验证码 / 登录 / token / getInfo / changePwd（已完成）

**动机**：登录是后台一切的入口。Z1 只把「未实现」这件事做对了，Z2 要让它真的能进得去：
`admin_ui` 打开的第一屏就是「验证码 → 账号密码 → 拿 token → 后续每个请求带 `X-Token`」，
这条链路不通，Z3 之后写的 144 条 CRUD 一条都验证不了。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `support/AdminInput.php` | 兼容层唯一的入参入口：表单优先、**JSON 体兜底**，嵌套结构压平成 `where[status]` 这类键；`null` 视为未传，布尔压成 `1/0`；`group('where')` 只回非空项 |
| `app/service/Cms/AdminAuthService.php` | `login` / `logout` / `adminByToken` / `changePassword` / `hashPassword` / `tokenExpired`；密码沿用 `md5(md5(pwd + salt))`，token 32 位十六进制写回 `admin.token`，`token_time` 记签发时间 |
| `app/controller/Admin/AdminAuthController.php` | `captcha` / `login` / `logout` / `getInfo` / `changePwd` 五个动作，全部 `try/catch` 成 `ApiResponse`，异常不漏到框架 `ExceptionHandler` |
| `config/Route.php` | 五条显式路由：`GET /api/admin/getCaptcha`，`POST /api/admin/{login,logout,getInfo,changePwd}`（只有一段路径，进不了 Z1 的 `{resource}/{action}` 通配） |
| 测试 | `tests/AdminAuthServiceTest.php` 4 条（已知向量锁密码算法、salt 参与运算、过期边界、空/非法时间按过期）+ `tests/AdminInputTest.php` 5 条 |

**踩到并修掉的三个坑**：

1. **JSON 体根本读不到**。Swoole 只把 `application/x-www-form-urlencoded` / `multipart` 解析进
   `$request->post`，`application/json` 只落在 `rawBody`；而 `admin_ui` 的 axios 默认发 JSON。
   只读 `post` 的后果是「前端明明传了账号密码，后端一律当空」——报错还只会是「验证码错误」，
   极难定位。`support/AdminInput.php` 就是为此而生，Z3 的 144 条动作同样走它。
2. **新密码 6 位下限把自己锁死**。种子账号密码是 5 位 `admin`，加了 `strlen >= 6` 之后
   「admin 改回 admin」直接 400 `新密码至少 6 位`。文档对 `changePwd` 只有参数名约定、没有长度规则，
   于是改为「非空 + 不超过 64 位」，把长度策略留给前端表单（这才是参考实现的实际分工）。
3. **`?debug=1` 的边界**。验收脚本需要拿到验证码答案才能自动登录，而 `generate('svg', false)`
   不回答案。折中：仅当 `app.debug` 为真且显式带 `?debug=1` 时回填 `answer` 字段，
   生产 `APP_DEBUG=0` 时这段代码不生效；同时实测确认答案就在 `runtime/cache` 里，
   真实环境走「读缓存」而不是靠这个开关。

**token 校验顺序**（`adminByToken`，任一不过就 `code=400 未登录或登录已过期`）：
空 token → 查不到记录 → `token_time` 超 24 小时 → `status != 10`。

**实测（AOT 镜像，4 副本，`curl --noproxy '*'`）**：

| 场景 | 请求 | 结果 |
|---|---|---|
| 取验证码 | `GET /api/admin/getCaptcha` | `code=200`，`data.img` 为 `data:image/svg+xml;base64,...`，`data.key` 32 位 |
| 正确登录 | `POST /api/admin/login` `{name:admin,password:admin,captchaKey,code}` | `code=200`，回 `token` + `real_name` |
| 表单编码登录 | `POST -d "name=admin&password=admin&captchaKey=..&code=.."` | 同上（`AdminInput` 两条通道都通） |
| 验证码错 | 同 key 传错码 | `code=400 验证码错误` |
| 连续错码 | 同一 key 连错 4 次后再传正确答案 | 仍 `code=400`（尝试上限生效，key 已失效） |
| 密码错 / 账号不存在 | — | 均 `code=400 账号或密码错误`（不区分，防账号枚举） |
| 带 token 取信息 | `POST /api/admin/getInfo` + `X-Token` | `code=200 {name,avatar,introduction,roles}` |
| token 放 body | `POST {"X-Token":"..."}` | 同样通过 |
| 无 token / 登出后 | `POST /api/admin/getInfo` | `code=400 未登录或登录已过期` |
| 改密码 | `admin → admin2`，再用 `admin2` 登录，再改回 `admin` | 三次均 `code=200`，最终种子密码恢复为 `admin/admin` |
| 改密码失败路径 | 原密码错 / 两次不一致 | `code=400 原密码错误` / `code=400 两次输入的新密码不一致` |
| 登出 | `POST /api/admin/logout` + `X-Token` | `code=200`，随后同一 token 失效 |

**验收**：门禁七道全绿 **534 用例 / 2,503 断言**（较 Z1 增 9 条）；`scripts/accept.ps1` 27 项全绿。

---

### 10.43 Z3 通用 CRUD：24 资源 × 6 动作（已完成）

**动机**：Z2 打通了「进得来」，Z3 要让「用得起来」——后台 90% 的操作是列表、详情、增删改，
24 张表如果按 144 个动作逐个写，既写不完也无法维护。这里的赌注是：
**资源之间的差异是数据，不是逻辑**，所以用一张注册表驱动同一套执行代码。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `support/AdminResource.php` | 24 条资源定义：表名、可写列白名单（`columns`）、列表列（`list`，news/product 等裁掉 longtext）、精确过滤列（`filters`）、关键字列（`search`）、分类关联（`cate`）、时间戳列（`stamp`） |
| `app/Service/Cms/ResourceService.php` | 六个动作的实现：`getList/getAll/getOne/add/save/remove`。分页、过滤、排序、分类嵌套、时间戳、admin 密码哈希都在这里 |
| `app/controller/Admin/AdminResourceController.php` | 只有一个 `match ($action)` 的 6 分支 |
| `app/controller/Admin/AdminDispatchController.php` | 鉴权上移到这里；资源判定改为「注册表里有就交给通用控制器」，不再需要 24 个分支 |
| 测试 | `tests/ResourceServiceTest.php` 10 条（注册表完整性、分页形状、不分页、空过滤器、缺记录、白名单丢弃、生命周期、admin 密码哈希） |

**为什么不是「24 个薄子类」**：docs §12.6 最初写的是 24 个子类，但 TypePHP AOT 不允许
`$obj->{$method}()`，每个子类仍要自己写一遍 6 个动作的 `match`，144 个分支里 95% 是重复。
改成「注册表 + 6 个动作」后，控制器的分支数从 144 降到 6，且新增一个资源只需在注册表加一行。
代价是资源级特殊逻辑（目前只有 admin 的密码）需要显式判断，这一处代价远小于复制 24 遍。

**契约细节（与 docs §12.1 对齐，Z7 联调时以实际前端为准）**：

| 动作 | 入参 | 出参 `data` |
|---|---|---|
| `getList` | `page` / `pageSize`（省略或 0 = 不分页）、过滤列、`keyword` | `{count, list}`，每行附 `news_cate` 等分类对象 |
| `getAll` | 同上（忽略分页） | `{count, list}`（与 getList 同形，便于前端复用同一段渲染） |
| `getOne` | `id` | 单行（含分类对象） |
| `add` | 字段；带 `id` 直接报错 | `{id}` |
| `save` | `id` + 字段 | `{rows}` |
| `delete` | `id` | `{rows}`；删不到报「记录不存在或已删除」 |

**四条刻意的限制**：

1. **写入只认白名单**：`columns` 之外的键（`id`/`token`/`count`/`create_at`）全部丢弃。
   `count`、`view_count` 这类计数字段不进白名单——计数只能由业务逻辑递增，不能让前端随便写。
2. **空串不生效**：过滤与写入都跳过空串。前者保证「清空搜索框 = 不过滤」，后者避免
   「没填的字段把原值覆盖成空」。
3. **排序固定 `id DESC`**：后台列表不开放任意排序，也就不存在把用户串拼进 `ORDER BY` 的可能。
4. **鉴权在通配入口统一做**：未登录连「哪些资源存在」都不返回，新增资源不可能漏鉴权。

**实测（AOT 镜像，4 副本）**：

| 场景 | 结果 |
|---|---|
| 24 个资源 `getList`（`page=1&pageSize=2`） | 全部 `code=200`，`count` 与库内行数一致（news 24 / admin 9 / adminPermission 33 ...） |
| 列表形状 | news 返回 15 个列表列 + `news_cate` 对象，**不含 `content`** |
| 不分页 | `pageSize` 省略时返回全部 24 条，`count=24` |
| 过滤 | `news_cate_id=6` → 只含 6 分类的 6 条；`title=""` 被忽略 |
| 关键字 | `keyword=a` 走 `title/short_title` 的 `whereAnyLike` |
| 详情 | `id=1` 带 `content` 与 `news_cate`；不存在 → `code=400 记录不存在` |
| 新增 | 回 `id`；`admin_id` 自动填当前登录人（实测 5）；`create_at` 自动填 |
| 新增带 id | `code=400 新增不能带 id` |
| 保存 | `rows=1`，`update_at` 刷新，标题改后详情可读到 |
| 删除 | `rows=1`；再删同一条 → `code=400 记录不存在或已删除` |
| 未知动作 / 未知资源 | `code=404`，HTTP 200 |
| 无 token / 错 token | `code=400 未登录或登录已过期` |

**验收**：门禁七道全绿 **544 用例 / 2,551 断言**（较 Z2 增 10 条，`ResourceServiceTest` 在容器内连真库执行）。

---

### 10.44 Z4 菜单与下拉树：getMenu + 7 棵 get*Tree（已完成）

**动机**：登录后前端第一件事就是拉菜单。菜单不对，`admin_ui` 左侧栏是空的，后面所有页面都进不去。
7 棵下拉树则是各列表页「分类选择器」的数据源——它们和菜单共用同一套「自关联表折成树」的逻辑。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `app/Service/Cms/MenuService.php` | `menu($admin)`：`{dashboardGrid, permissions, menu}`；`tree($table)`：`id/parent_id` 折成带 `children` 的树；`permissionIds()`：管理员 → 组 → 逗号分隔权限 id |
| `app/controller/Admin/AdminMenuController.php` | `getMenu` + 7 个树方法（各一行转调 `tree($request, 表名)`，AOT 不能按字符串调方法） |
| `config/Route.php` | 8 条显式路由（单段路径，进不了 `{resource}/{action}` 通配） |
| 测试 | `tests/MenuServiceTest.php` 5 条（超管全集、受限组过滤、无组为空、菜单层级且不含接口级权限、分类树嵌套） |

**与 docs §12 的一处偏差（以数据为准）**：文档写「`is_admin=99` 跳过权限校验」，但库里只有
`admin` 是 `is_admin=10`（组 1，权限 id 覆盖全部 33 条），其余 4 个种子账号都是 `99`，
分属权限递减的组 2~5。若按 99 跳过，这 4 个组就形同虚设、权限体系等于不存在。
因此按 **`is_admin=10` 为超级管理员**实现；若 Z7 联调发现参考实现确实相反，改 `MenuService::IS_ADMIN` 一处即可。

**实现要点**：

- 菜单只取 `is_menu=10`（`20` 是接口级权限，进了 `permissions` 但不进 `menu`，否则侧边栏会多出四个假菜单）；
- `permissions` 进的是**全部 path**（含接口级），前端按钮级鉴权要用；
- 树节点只在有子节点时带 `children` 键，前端据此判断是否可展开；
- `dashboardGrid` 目前没有配置来源，回空数组（前端按「无卡片」渲染），Z7 时按实际需求补。

**实测（AOT 镜像）**：

| 场景 | 结果 |
|---|---|
| 超管 `getMenu` | `code=200`，3 个根菜单 `/home` / `/website` / `/system`，`/website` 下 17 个子项，`permissions` 33 条（含 `/api/admin/monitor/*`） |
| 7 棵 `get*Tree` | 全部 `code=200`：group 5 根、menu 3 根、newsCate 5 根、videoCate 3 根、productCate 5 根、downloadCate 5 根、bannerCate 3 根 |
| 无 token | `code=400 未登录或登录已过期` |

**验收**：门禁七道全绿 **549 用例 / 2,574 断言**（较 Z3 增 5 条）；`accept.ps1` 27 项全绿。

---

### 10.45 Z5 上传：uploadPic / uploadFile（已完成）

**动机**：后台几乎每个表单都有图片/附件字段（新闻封面、banner 图、下载包）。上传不通，
所有带图的模块都只能手填路径。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `app/controller/Admin/UploadController.php` | `pic` / `file` 两个动作；鉴权、扩展名白名单、图片内容嗅探、大小分档、随机重命名、写 `file` 台账 |
| `config/Route.php` | `POST /api/admin/uploadPic`、`POST /api/admin/uploadFile` |

**落盘与访问**：`public/upload/{pic|file}/YYYYMM/<YmdHis>_<8hex>.<ext>`，返回 `{url:"/upload/...", name, size}`。
`StaticFile` 本来就以 `Config\Server::PUBLIC_PATH` 为根，所以 URL 直接可访问，**不需要额外路由**；
4 副本共享同一容器内的 public 目录，上传完立刻能读到。

**四条安全边界**：

1. 扩展名白名单从**客户端文件名**取（不是 MIME）：图片 `jpg/jpeg/png/gif`，附件 `zip/rar/7z/tar/gz/doc(x)/xls(x)/ppt(x)/pdf/txt/csv/md/mp4/mp3/wav`；
2. 图片额外 `getimagesize()` 嗅探一次——`.jpg` 里装脚本会被这一层拦住（扩展名白名单挡不住改名）；
3. 大小分档：图片 5MB、附件 20MB；
4. 文件名完全重写（时间戳 + 随机串），客户端文件名只进 `file.file_name` 字段，不进路径，杜绝 `../` 与覆盖。

**踩到的一个 schema 坑（已修）**：`file.create_at` 是 `int unsigned` 时间戳，而其余 23 张表都是 `datetime`。
按统一逻辑写 `datetime` 串时 MySQL 抛 `Warning: 1265 Data truncated for column 'create_at'`（PDO 转异常），
台账写入失败但**上传本身成功**——因为台账写在 try/catch 里，只记 error_log。
修法：注册表新增 `stamp_int` 声明，`ResourceService::stamp()` 对这类列写 `time()`。
这是 T1 第二阶段（模型属性 ↔ 表结构一致性）要自动发现的问题类型，先手工记一笔。

**实测（AOT 镜像）**：

| 场景 | 结果 |
|---|---|
| 上传 png（70B） | `code=200`，`url=/upload/pic/202612/20261202234537_ed3406db.png` |
| 取回该 URL | `http=200 type=image/png size=70` |
| 用 txt 打 uploadPic | `code=400 不支持的文件类型：txt` |
| 用 txt 打 uploadFile | `code=200`，落 `/upload/file/...` |
| 无 token | `code=400 未登录或登录已过期` |
| `file` 台账 | 新增一行（`file_size=70`、`admin_id=5`、`create_at=1796226337` 为 unix 时间戳） |

**验收**：门禁七道全绿 **550 用例 / 2,577 断言**（较 Z4 增 1 条：`file` 时间戳类型回归）；`accept.ps1` 27 项全绿。

---

### 10.46 Z6 监控：overview / tableStatus / slowList / cleanSlow（已完成）

**动机**：后台「系统监控」页要能看到进程状态和慢请求。这不只是给运维看的——
Z7 联调时如果某个列表页卡住，`slowList` 是唯一能回答「慢在哪个 URL」的入口。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `app/Service/Cms/MonitorService.php` | `overview`（PHP/Swoole 版本、内存、uptime、负载、表数量与总行数）、`tableStatus`（`information_schema.TABLES`）、`slowList`（`request_log` 现算耗时）、`cleanSlow`（删「慢且旧」的日志） |
| `app/controller/Admin/MonitorController.php` | 4 个动作，走通配路由 |
| `AdminDispatchController` | `monitor` 资源分流（它不是表，不能进 AdminResource 注册表） |
| 测试 | `tests/MonitorServiceTest.php` 7 条（字段完整性、24 表且排序规则统一、阈值保底、pageSize 收敛、两处参数校验、安全参数可执行） |

**两个防误操作的保底**（写进代码而不是只写进文档）：

1. `slowList` 的 `minMs` 低于 100 会被抬到 100——否则传 1ms 就等于「列出全部请求」；
2. `cleanSlow` 拒绝 `minMs < 100` 与 `days < 1`——否则一次误点就是「清空请求日志」。删除条件同时要求「慢」和「旧」。

**为什么不用 Builder**：慢请求耗时是 `TIMESTAMPDIFF(create_at, return_at)` 的现算值，
Builder 明确不提供 `whereRaw`（开这个口子等于白名单失效），所以这四处用固定 SQL + 参数绑定；
`LIMIT/OFFSET` 由强转后的整数内联（PDO 原生预处理下绑定字符串会报错）。

**实测（AOT 镜像）**：

| 场景 | 结果 |
|---|---|
| `monitor/overview` | `php 8.4.26` / `swoole 6.3.0` / `memory 4MB` / `uptime 9596s` / `load [2.39,2.08,1.71]` / `table_count 24` / `table_rows 195` |
| `monitor/tableStatus` | `count=24`，首行 `admin rows=9 collation=utf8mb4_general_ci` |
| `monitor/slowList`（`minMs=1`） | `code=200`，`min_ms` 被抬到 **100**，`count=0`（种子日志耗时 0ms） |
| `monitor/cleanSlow`（`minMs=1`） | `code=400 清理阈值不能低于 100ms` |
| `monitor/cleanSlow`（`minMs=100,days=1`） | `code=200 清理完成 rows=0` |
| `monitor/nope` | `code=404` |
| 无 token | `code=400 未登录或登录已过期` |

**验收**：门禁七道全绿 **557 用例 / 2,621 断言**（较 Z5 增 7 条）；`accept.ps1` 27 项全绿。

---

### 10.47 Z7 前台开放接口 + getVersion + 收尾（已完成）

**动机**：后台 24 资源齐了，但 CMS 前台的留言/表单上传还没后端；`getVersion` 是登录页要显示版本号的
入口，不需要 token。另一方面 Z5 的 `UploadController` 里堆了三种扩展名白名单和落盘逻辑，前台要复用时
只能复制粘贴——所以 Z7 顺手把它抽成服务。

**交付物**：

| 交付物 | 内容 |
|---|---|
| `app/controller/Open/OpenController.php` | `GET /open/test`、`POST /open/uploadPic` / `uploadFile` / `messageUploadPic`、`POST /message/feedback` |
| `app/Service/Cms/UploadService.php` | 上传单一实现：`store(Request, $options)`，`PIC_EXTS`（jpg/jpeg/png/gif）/ `ADMIN_FILE_EXTS`（含音视频）/ `OPEN_FILE_EXTS`（doc/docx/xls/xlsx/pdf/zip/rar/txt），落 `public/upload/{pic\|file}/YYYYMM/<YmdHis>_<8hex>.<ext>`，写 `file` 台账失败只记日志不影响上传 |
| `app/controller/Admin/UploadController.php` | 精简为「鉴权 + 参数（PIC 5MB / FILE 20MB）+ 响应包装」，转调 UploadService |
| `AdminAuthController::getVersion` | `{name, version, php_version, swoole_version}`，**在鉴权之前返回**（登录页要用） |
| `Support\RateLimits::allow()` | fail-open 门面：存储异常时 `error_log` + 返回 `true`（前台公开表单可用性优先；登录/验证码类不得使用） |
| `docker-compose.yml` | app 增加 `TYPEPHP_SKELETON_RATE_LIMITER_DRIVER=${...:-redis}` |
| 测试 | `tests/OpenFeedbackTest.php` 2 条（空内容拒绝、成功写入且昵称按列宽截断） |

**踩到的两个坑（都改了代码，不是改文档）**：

1. **限流在 4 副本下等于不存在**：`OpenController` 一开始用 `RateLimits::attempt()` 走默认 inprocess 驱动，
   每个副本各算各的桶，连打 5 次反馈全部 `code=200`。改成 Redis 共享计数后，同一个 `clientIp` 的计数
   跨副本合并，实测「前 3 次 200，第 4/5 次 `code=400 提交太频繁`」。默认值放进 compose，
   单机跑（无 Redis）仍可回落 inprocess。
2. **字段长度没对齐 schema**：`feedback.nick_name` 是 `varchar(30)`，我按 50 字截断，容器里直接
   `SQLSTATE[22001] 1406 Data too long` → `code=500`。改成按列宽留余量（昵称 20 / 联系方式 30 /
   platform 10 / lang 10）。这正是 T1 第二阶段「模型属性 ↔ 表结构一致性校验」要自动挡住的错误。

**实测（AOT，4 副本）**：

| 场景 | 结果 |
|---|---|
| `GET /open/test` | HTTP 200 |
| `POST /message/feedback` | `code=200`，写入成功（id 9，测完已删） |
| `POST /message/feedback` 空内容 | `code=400 留言内容不能为空` |
| `POST /message/feedback` ×5（同一 IP） | 前 3 次 200，第 4/5 次 `code=400 提交太频繁`；Redis 键 `rate:rate:open:feedback:<ip>` |
| `POST /open/uploadPic`（png） | `code=200`，返回 `/upload/pic/202612/xxx.png`，可直接访问 |
| `POST /open/uploadFile`（txt） | `code=200` |
| `POST /open/uploadFile`（png 改名 .php） | `code=400 不支持的文件类型：php` |
| `POST /api/admin/getVersion`（无 token） | `{name, version:"0.1.0", php_version:"8.4.26", swoole_version:"6.3.0"}` |

**技术债（有意留着，不影响功能）**：限流键前缀重复一次（`RateLimits` 与 `RedisStore` 各带一个 `rate:`），
只影响键名可读性；要改得同时动配置默认值与既有键的过期策略，Z7 不做。

**验收**：门禁九道全绿 **559 用例 / 2,628 断言**（较 Z6 增 2 条）；`accept.ps1` 27 项全绿。

---

### 10.48 T1 第二阶段：模型属性 ↔ 表结构一致性（已完成，顺带修掉双库矩阵假绿）

**动机**：Z7 那个 `feedback.nick_name` 的 1406 错误就是活教材——模型/写入代码以为列宽 50，
库里是 30，报错发生在运行时。模型属性是手写的，`Model::toRow()/fill()` 只认声明的属性：
表里有列而模型漏声明 → 该列静默读写失败；模型多声明一个不存在的列 → `Unknown column` 直接 500。
这两类错误都不该靠「保存后看字段变没变」发现。

**交付物**：`tools/ide-helper/check-models.php`

| 检查项 | 级别 | 说明 |
|---|---|---|
| 表有列、模型缺属性 | ERROR | 该列读写都会被丢弃 |
| 模型有属性、表无此列 | ERROR | SQL 会 Unknown column |
| PHP 类型族 ↔ SQL 类型族 | ERROR | `int` ↔ `varchar` 这类错配；string 放宽到日期/枚举/小数（CMS 的日期就是字符串） |
| 列可空但属性不可空 | WARN | NULL 会被折成属性默认值 |
| 列 NOT NULL 无默认、属性却可空 | WARN | 写 null 直接 SQL 报错 |

用法：`php tools/ide-helper/check-models.php [--server=2] [--quiet] [--json]`，有 ERROR 非零退出。
需要连库（information_schema），所以门禁里跟 phpunit 一样在容器内跑，且**先于 phpunit**——报错信息比
SQL 的 `Unknown column` 直白得多。

**负向测试**（防止门禁是空的）：临时加一个 `TmpBadModel`（`news` 表、缺 20 个列、多一个 `not_a_column`、
`sort` 写成 string），脚本报 20 条差异、退出码 1；删掉后 0 差异、退出码 0。

**顺带修掉的真 bug：双库矩阵是假的**

E3 起文档一直宣称「mysql80 与 mysql57 各跑一遍」，实际上那两遍**都连的是 8.0**：

1. 切库开关是 env `TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER`，它只对 Registry 键
   `database.default_server` 生效（`EnvOverride`）。
2. 但测试写的是 `ConnectionFactory::make((int) \Config\Database::DEFAULT_SERVER)` —— 编译期常量恒为 1，
   读不到 env。
3. 证据：容器内 `-e TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2` 时打印出 `const DEFAULT_SERVER=1`，
   连上的是 `8.0.46`。

修复：

- app 层 7 个测试（CmsModel/CmsNewsQuery/CmsNewsWrite/MenuService/MonitorService/ResourceService/OpenFeedback）
  和 `check-models.php` 统一改读 `Repository::get('database.default_server', 1)`；
- `gate.ps1` 给每遍 phpunit 加一次版本探针，汇总里直接显示 `@ 8.0.46` / `@ 5.7.44`——以后谁再把测试改回常量，
  汇总一眼就看得出两遍是同一个版本。
- vendor 包内的集成测试仍读常量（vendor 不入库、改了会丢），所以双库「真实覆盖」以 app 层为准，文档已注明。

修复后 5.7 那遍**真的**连上 5.7.44 并跑完 559 用例全绿——这同时证明 24 张表、utf8mb4_general_ci、
`information_schema` 字段差异、慢查询 `TIMESTAMPDIFF` 这些在 5.7 上没有隐藏问题。

**门禁变化**：新增 `model schema @ mysql80` / `model schema @ mysql57` 两道；`-DualDb` 全量（含 AOT + 镜像冒烟）
从 9 道变为 **11 道**，全部通过。

---

### 10.49 修 D3 遗留：TCP 客户端断开后副本 CPU 空转（实测定位）

**怎么发现的**：T1 第二阶段跑完 `accept.ps1` 后随手看了一眼 `docker stats`，某个副本 CPU 一直
99%——日志里没有新内容、请求也还能回，但那个副本就是热的。重启后正常，再跑一次验收又出现，
说明是验收流程里某一步打出来的。

**二分定位**（每步跑完采样一次 `/proc/<pid>/stat` 的 utime+stime 增量）：

| 步骤 | 结果 |
|---|---|
| 19 个 HTTP 端点（含 `/events`、`/api/test/{sse,ws}/push`） | CPU 无变化 |
| WS 客户端（`scripts/ws-client.php` 走容器网络） | CPU 无变化 |
| SSE 长连接 curl 断开 | CPU 无变化 |
| **TCP 9502：发 `ping` 收 `pong` 后客户端正常关闭** | **该副本立刻 100%+，持续不退** |

日志证据：只有 `tcp: open id=... total=1`，**没有对应的 `tcp: close`**，连接协程一直留在 `while` 里。

**根因**：`TcpListener` 里写的是

```php
$chunk = $connection->recv();
if ($chunk === false) { break; }   // 以为 false = 对端关闭
if ($chunk === '') { continue; }   // 以为 '' = 空包
```

Swoole 6.3 在**对端正常关闭**时 `Connection::recv()` 返回的是 `''`，不是 `false`。
于是 `continue` → 下一轮 `recv()` 立刻又返回 `''` → 死循环，一个客户端断开就打满一个副本。
HTTP 还能用是因为忙的是 TCP 协程所在的副本事件循环之外的部分，但整体容量已经受损
（第一次失败时 `accept.ps1` 有 19 项超时，原因就在这里）。

**修复**：TCP 读到 0 字节就是 EOF，`false` 与 `''` 一律 `break`（`TcpListener` 里注释写清了这个版本行为）。

**回归测试**：`vendor/typephp-skeleton-core/server/tests/TcpListenerTest.php` —— 协程里真起监听、真连一次、
发 `ping` 断言 `pong`、**客户端关闭后断言 `count()` 在 2s 内回 0**。旧代码下这条会一直停在 1 并失败，
新代码 `tcp: open → tcp: close` 立刻成对出现。

**验证**：重建镜像后 `ping→pong` → `tcp: close id=... total=0`，`docker stats` 0.9%（修复前 99%）；
`accept.ps1` 25 项全绿且跑完 CPU 仍 0.9%。

**教训**：Swoole 的 `recv()` 在不同版本/不同对象上「关闭」的返回值不统一（WS 连接 `false`、协程 TCP `''`），
凡是 `while (recv())` 的循环都必须两种都判，且**必须有「连接关闭后协程退出」的测试**——
这种 bug 不会让接口报错，只会悄悄烧掉一个副本。

---

### 10.50 Z 阶段契约验收：`scripts/accept-cms.ps1`（54 项，一条命令）

**动机**：Z1–Z7 的验收一直是手工 `curl` 拼出来的，换台机器就得重来一遍。`accept.ps1`（E4）覆盖的是
框架能力，不碰 CMS 契约；这个脚本把这几天的手工验证固化成可重复的 54 项。

**覆盖**：

| 分组 | 项数 | 内容 |
|---|---|---|
| 前置与版本 | 2 | `/doctor`（读 `data.sapi`）、`getVersion` 免 token |
| 登录 | 3 | 取验证码 → 登录拿 token → `getInfo` → 错 token 必须拒绝 |
| 菜单与树 | 8 | `getMenu`（menu/permissions 非空）+ 7 棵 `get*Tree` |
| 24 资源 | 24 | 每个 `getList` 必须返回 `{count,list}` |
| news 全链路 | 3 | add → save（并回读确认标题变了）→ delete（并确认 `getOne` 拒绝） |
| 上传 | 5 | 后台 pic/file、前台 pic/file 均能取回；前台 `.php` 改名必须 400 |
| 监控 | 4 | overview / tableStatus / slowList（minMs 被抬到 100）/ cleanSlow（非法阈值拒绝） |
| 前台 | 3 | `/open/test`、`/message/feedback` 成功、空内容 400 |
| 限流 | 1 | 清 Redis 桶后连打 4 次，必须 `200,200,200,400` |
| 登出 | 1 | logout 后旧 token 失效 |
| 清理 | — | 删测试留言/新闻/上传文件、清 rate 键（`-SkipCleanup` 可跳过） |

**脚本化登录的关键**：生产口径 `APP_DEBUG=0`，`getCaptcha?debug=1` 不回答案；答案按需从 file 缓存里读，
缓存文件名 = `sha1("cache:captcha:<key>")`（与 `FileStore::pathFor()` 同一算法），正文是
`{"answer":"XXXX","attempts":0,"expires_at":...}`。这条路径也顺带证明「验证码确实落到了共享缓存」，
不是某个副本的内存态。

**实测**：54 项全绿，跑完 `docker stats` 仍 0.9%（顺带验证 §10.49 的修复）。

### 10.51 真实 admin_ui 前端联调：25 页 + 3 处出参契约修正

前面的验收都是「按 docs §12 推断出来的契约」，只能证明「我们自己和自己一致」。这一节换成真实前端
`zx-webman-cms/admin_ui`（Vue 3 + Element Plus + Vite），在浏览器里逐页点。结果很直接：**24 页一次通过，
监控页崩了**——推断的契约和前端实际消费方式不一致，这才是联调的价值。

**联调方式**：`omni_device_use` 的 CU 虚拟桌面在本机不可用（PiP 不可用、主桌面授权被拒），改用
**headless Edge + CDP**（`--remote-debugging-port=9222`）。脚本放 `.doubao/ui/`（已 gitignore）：
`login.mjs`（验证码 → 登录 → 校验跳转）、`pages.mjs`（遍历 25 个菜单路由，收表行数/分页 total/失败请求/console 错误）、
`write-news.mjs`（新增 → 列表出现 → 删除 → 列表消失）、`upload-ui.mjs`（DOM.setFileInputFiles 真上传）。
前端 dev server 跑 9030，`.env.development.local` 把 `VUE_APP_API_BASEURL` 指到 8080。

**第一处：CORS 预检漏了 `X-Token`**。浏览器对所有带 `X-Token` 的请求先发 OPTIONS，`Access-Control-Allow-Headers`
不含它就会被拦。`config/Cors.php::HEADERS` 补上后预检通过。这个问题纯 HTTP 验收永远发现不了。

**第二处：监控页三个出参形状**

| 端点 | 我们原来 | 前端实际要的 | 现象 |
|---|---|---|---|
| `overview` | 扁平字段（`php_version`/`table_count`…） | **嵌套**：`checked_at` + `app/mysql/redis/disk/business/slow` 六个块 | 页面 `Cannot read properties of undefined (reading 'news_today')` |
| `tableStatus` | `{count,list}` | **裸数组**（`this.tables = t.data` 直接喂 el-table） | 表容量面板空白 |
| `cleanSlow` | `{rows:n}` | `{deleted:n}` | 清理成功但提示「已清理 undefined 条」 |

`slowList` 反而是对的：前端 `scTable` 读 `parseData` 映射的 `data.list`/`data.count`，与我们的 `{count,list}` 一致；
但行字段要按表格列给（`create_at/method/path/duration_ms/level/ip/return_at`），`level` 由耗时算
（≥2×阈值「慢」、≥阈值「偏慢」、否则「正常」）。

重写 `MonitorService` 时顺带把数据来源补齐（照原版 webman 实现的口径）：MySQL 走 `SHOW GLOBAL STATUS` +
`SHOW VARIABLES`（QPS=Questions/Uptime、缓冲池命中率、慢查询开关），Redis 走 `INFO`（自研 RESP 客户端返回
bulk string，需自己按 `key:value` 解析）+ `DBSIZE`，磁盘走 `disk_total_space` + `runtime/{backup,logs}` 文件统计，
业务计数用**一条**带 11 个子查询的 SELECT（监控页每 30 秒自动刷新，不值得发 11 条）。任何一路异常只降级默认值，
页面必须能继续渲染。

**第三处：上传出参**。`scUpload` 的 `parseData` 读 `data.src` 与 `data.fileName`，我们原来只给 `url/name/size`，
上传成功后 `v-model` 拿到空、预览是占位图。`UploadService::store()` 现在同时返回
`id/src/fileName/path/url/name/size`，两套键各取所需。

**25 页遍历结果**（登录态有效、数据与库一致）：lang 2、platform 3、bannerCate 3、banner 8、downloadCate 5、
download 10/12、feedback 8、friendLink 8、jobOffers 6、newsCate 7、news 10/24、productCate 7、product 10/20、
seo 10/18、videoCate 3、video 9、message 10/12、monitor（修复后 22 行）、admin 9、permission 33、group 5、
config 4、log 10/48、apiLog 10/16——**25/25 全部 0 失败请求、0 console 错误**。

**写操作也在浏览器里点过**：新增新闻（真实 input 事件填标题 + 校验通过 + `POST news/add`）→ 列表首行出现 →
行内「删除」→ popconfirm 确认 → `POST news/delete` → 列表消失；封面上传走 `DOM.setFileInputFiles`，
后端 `200` 且 `form.pic` 拿到 `/upload/pic/202612/...png`（8080/9030 双端口实测 200）。

**两个联调坑**（比后端 bug 更容易浪费时间）：

1. `AdminAuthService::login` 每次登录覆盖 `admin.token`（单 token 设计）。如果先用 PowerShell 登一次、
   再用浏览器登一次，浏览器 cookie 里的旧 token 立刻失效，所有列表 `total=0`。正确顺序是「先浏览器登录，
   期间不要用别的客户端登」。
2. 操作 Vue 3 组件时要用 **`instance.proxy`**，不是 `instance.ctx`：`ctx.form` 与 `v-model`/el-form
   校验实际用的对象不是同一个，写进去看着值变了，`validate()` 依然报「请选择所属分类」。

改完 `accept-cms.ps1` 的监控 3 条断言（嵌套字段、裸数组、分页行字段），仍是 54 项全绿。

### 10.52 把 20 个「新增」表单真正提交一遍：修 1364，并揪出前端一个串接口的 bug

§10.51 只点透了新闻一条写链路，剩下的 19 个资源没人碰过。这轮补上，脚本三个层次：

| 脚本 | 做什么 | 结果 |
|---|---|---|
| `add-dialogs.mjs` | 逐页点「增加」，只开不提交，看弹窗加载是否 4xx/console 报错 | 20/20 干净（`/system/config` 无新增按钮，正常） |
| `add-submit.mjs` | 按前端 `rules` 自动填必填项 → 校验 → 点保存 → **回查 count 是否 +1** → 按 id 删掉 | 19/20 落库成功并清理 |
| `edit-flow.mjs` | 列表 → 编辑 → 改字段 → 保存 → 回读确认 → 改回 | news / banner 均通过，且已还原 |

**真 bug（已修）：`url` 是非必填，但库不让空**

`banner`、`video`、`productCate` 三个表单里，`url` 不在 `rules` 里（前端允许留空），
而表结构是 `varchar(200) NOT NULL` 且**没有默认值**，MySQL 严格模式直接
`1364 Field 'url' doesn't have a default value`。用户在弹窗里留空点保存，看到的是「服务异常」——
纯接口测试只要随手传个 url 就永远发现不了。

修法在兼容层，不改前端、不改表结构：`ResourceService::add()` 插入前用
`information_schema.COLUMNS` 查一遍「`IS_NULLABLE='NO'` 且 `COLUMN_DEFAULT IS NULL` 且非自增/生成列」的列，
参数里没有就补类型化默认值（数值 `0`、时间 `now`、其它 `''`），每张表的列清单进程内缓存。
新增 `testAddFillsNotNullColumnsWithoutDefault` 覆盖（banner 不传 url 也能 add，落库是空串）。

**前端自身的 bug：`productCate` 写的是新闻分类表**

`src/views/website/productCate/add.vue` 第 136 行调 `$API.website.newsCate.add`，第 127 行也拿
`newsCate.getTree`；`save.vue` 同样调 `newsCate.save`。也就是说「产品分类」页新增/编辑，
数据全进了 `news_cate` 表。后端 `productCate` 的 add/save 是好的（接口层面 `accept-cms` 已覆盖）。

已于 Z9.2 在联调副本改掉并实测（§10.59）；上游仓库不提交，见 §12.7 收口说明。

**巡检脚本自己的坑，值得记一笔**：第一版脚本用「下拉列表第一个选项」填 `platform`，
而上一轮脚本刚插进去的脏数据（`value='test-383031'`，11 字符）正好排在第一，
于是后续所有表单都把 11 字符写进 `varchar(10)` 的 `platform` 列，触发 1406 截断——**巡检脚本自己制造了脏数据**。
两个修正：选值加白名单（`PC/Mobile/H5`、`zh-CN/en-US`）并跳过超长值；判断落库不看响应体（CDP 事件里的 body 可能已释放），
改看「提交前后 `count` 是否 +1」，再按 id 删除。跑完逐表对了一遍 count，22 张表全部回到基线。

### 10.53 首页近 14 天趋势（`content_trend`）与个人中心改密联调

**一、dashboard 趋势图一直是空的**

首页「近 14 天内容发布」读 `overview.business.content_trend`，形状 `[{day, news, message}]`，
我们 `MonitorService::businessInfo()` 从来没返回这个键，前端拿 `undefined` → 永远显示
「近 14 天暂无新增内容」。这不是前端问题，是出参缺字段。

实现放在 `businessInfo()` 里追加 `contentTrend(int $days = 14)`：一条 `UNION ALL` 按
`DATE(create_at)` 分组，分别 `COUNT(*)` 出 `news`、`message`，再在 PHP 侧补齐 0 值成连续 14 天
（最后一天固定为今天，`day` 格式 `Y-m-d`）。一条 SQL 加一次补齐，比 14 次单日查询干净。
测试断言三项：长度 14、末项 `day` 等于今天、每项都有 `day/news/message` 三个键；
`accept-cms.ps1` 的 overview 断言也加了 `content_trend.Count -ne 14`。

**二、验证趋势图时踩的坑：同 hash 的 `Page.navigate` 不会重新加载**

`trend-check.mjs` 第一版流程是「插一条今天的新闻 → `Page.navigate` 回 dashboard → 数 canvas」，
结果反复是 `canvas=1 / stillEmpty=true`，看起来像后端没生效。实际是 SPA 的 hash 路由：
`Page.navigate` 到**与当前完全相同的 URL**（含 hash）时浏览器只做滚动，不触发重新挂载，
页面还是插数据之前那次 `mounted` 拉的旧 overview。改成 `location.reload()` 后立刻
`canvas=2 / stillEmpty=false`，网络失败 0、console 错误 0。

**结论**：这类「改完数据再看页面」的循环，一律用 `reload()`，不要用同 hash 的 navigate。

**三、个人中心「修改密码」全链路**

`src/views/home/userCenter/user/password.vue` 字段是 `userPassword` / `newPassword` /
`confirmNewPassword`，后端 `AdminAuthController::changePwd` 取的同名参数，收口到
`AdminAuthService::changePassword()`：只校验新密码非空 + ≤64、两次一致、旧密码
`md5(md5(old + salt))` 比对，写库用 `Admin::updateById(..., ['password' => ...])`，**不清 token**
（与 webman 版一致，改完密码当前会话仍然有效）。

实测（`change-pwd.mjs`）：左侧菜单文本是「密码」不是「修改密码」（第一版按后者匹配，`switched=false` 一直没人发现，
因为结果变量定义在 `try` 块内，`finally` 里 `typeof` 出来全是 `undefined`，被渲染成 `null` 掩盖掉了）。
跑通后：`changePwd` code 200 / msg「修改成功」、toast「修改成功」、弹窗「密码修改成功，是否跳转至登录页使用新密码登录」，
库里 hash 变化且等于 `md5(md5('admin123' + salt))`。

**改密的护栏**：种子账号 `admin` 密码是 5 位 `admin`、salt 是空串，改坏了明天就登不进后台。
脚本改成「先把 `(salt, password)` 备份，改完核对新 hash，最后用 SQL 写回原 hash」，`finally` 里无条件恢复，
不依赖「再用新密码改回去」。跑完 `restored=true`，登录态未受影响。

### 10.54 搜索、正文回显：三处「HTTP 200 但功能是坏的」

**先纠正一个前提：webman 后端源码就在本机**，`D:\php_code_finsh\zx-webman-cms\webman-2.2.3`
（`app/service/Admin/NewsService.php` 等）。Z 阶段一直只拿 `admin_ui` 当前端用、靠猜契约，
其实可以直接读参考实现逐字段核对。这一节的三处缺陷，全都能在对照 `NewsService` 时一眼看出来。

**缺陷 1：列表搜索完全失效（传 `title`，后端只认 `keyword`）**

`admin_ui` 各列表页的搜索框把字段名直接并进表格请求：`scTable.upData(this.search)` →
`Object.assign(reqData, this.tableParams)` → 请求体里是 `{page, pageSize, prop, order, title}`。
而兼容层 `filtered()` 只把 `filters` 白名单里的列当精确过滤、`search` 白名单只配合 `keyword` 做 LIKE，
**`title` 既不在 `filters` 里、也没有 `keyword`，于是被整个忽略**。

表现极其隐蔽：点搜索 → 请求发出 → HTTP 200 → 列表纹丝不动。`accept-cms.ps1` 测的是 `keyword`，
永远绿。同一个坑还有 `short_title`、`name`、`url`、`mobile` 等 20 多个搜索框。

修法：`filtered()` 改成三类条件——`filters` 精确、`search` 单列 LIKE、`keyword` 整组 OR LIKE。
`news` 的 `title` 因此变成模糊搜索。**这是相对原版的一处主动偏离**：原版
`NewsService::getList` 是 `where('title', $where['title'])` 精确匹配，前端搜「秋叶原」只能命中
标题恰好等于「秋叶原」的记录，实际不可用。兼容层按 LIKE 实现，精确值必然命中，不破坏旧调用方。

**缺陷 2：编辑弹窗正文一片空白（列表把 `content` 裁掉了）**

`news/save.vue` 不请求详情，`index.vue` 直接把列表行灌进去：`dialog.setData(row)` →
`Object.assign(this.form, data)`。原版 `getList` 返回整行（`get()->toArray()`，无字段裁剪），
我为了减包在 `AdminResource` 里给 `news`/`product`/`jobOffers` 写了 `list` 白名单，
把 `content`、`pics`、`seo_*`、`video_url` 裁了 → **编辑时正文和附图全是空的**，
用户以为内容丢了，实际是没给他看。

修法：删掉三处 `list` 裁剪，恢复「列表返回整行」。代价是每页多带几百字节到几 KB 的 longtext，
比「编辑看不见正文」划算得多。测试断言也跟着反过来：`testGetListShapeAndCateNesting`
从「不应返回 content」改成「必须返回 content」。

**缺陷 3：`select('*')` 把口令和登录态一起吐给前端**

`admin` 资源没有 `list` 白名单，一直走 `select(['*'])`，于是列表每行都带着
`password`（md5 双层）、`salt`、`token`、`token_time`。前端不显示，但它们就躺在响应体里，
任何人打开 devtools 都能拿到超管的 token。原版 `AdminService` 同样是整行返回（照抄的后果）。

修法：`ResourceService::stripSecret()` 在出参前统一 unset 这四列（`getList`/`getAll`/`getOne` 都过）。
副作用是编辑管理员时表单里没有 password → 提交空串 → 命中「空串不写入」→ 不改密码，正是想要的行为。

**顺手修掉的一处前端崩溃：`pics: null`**

`scUpload/multiple.vue` 的 `toArr()` 直接 `str.split(',')`，没有任何空值保护。库里
`news.pics` 是 `varchar(500) DEFAULT NULL`，种子数据这批全是 NULL，于是编辑弹窗一挂载就抛
`Cannot read properties of null (reading 'split')`。原版能跑，是因为它的库里 `pics` 恰好都写了空串。

修法在兼容层：`stripSecret()` 顺手把行内所有 NULL 抹成空串。数字列变 `''` 对 Element 表格/输入框
没有区别（都是空），但字符串列不再给前端塞 null。

**这轮的联合验收**（`search-editor.mjs`，一个脚本串完）：

| 步骤 | 结果 |
|---|---|
| 新增弹窗里用 TinyMCE API 写正文（`setContent` + `fire('input')`） | `form.content` 同步到 `<p>正文…</p>` |
| 保存 → 回查列表 | 新行出现，`content` 落库且含正文（接口侧 18 字符） |
| 搜索完整标题 | `共 1 条`（精确值） |
| 搜索标题前 4 字 | `共 1 条`（证明是 LIKE 不是精确） |
| 搜索不存在的词 | `共 0 条` |
| 清空搜索 | 恢复全量 |
| 点「编辑」 | 富文本编辑器回显 `<p>正文…</p>`（缺陷 2 修复的直接证据） |
| 删除 | 列表消失，`news` 回到 24 条基线 |
| 网络失败 / console 错误 | 0 / 0 |

**多图上传补测（`pics` 字段，`sc-upload-multiple`）**

之前只验证了「编辑弹窗挂载不崩」，这轮把选文件也走通（`upload-multi.mjs`）：
`DOM.setFileInputFiles` 一次塞两个文件 → 两次 `/api/admin/uploadPic` 都 code=200 →
`form.pics` 变成 `/upload/…/a.png,/upload/…/b.png` → 保存后库里 `pics` 两条 →
重开编辑弹窗，`sc-upload-multiple` 的 `modelValue` 两条、缩略图两张 → 删除后列表消失。

两个坑：

- 多图组件的 file input 是弹窗里的**第二个**（第 1 个是封面单图，`multiple=false`），
  按 `accept` 分辨不出来，得看 `el.multiple`。
- 校验「编辑是否回显」不要去猜父组件的方法名（`save` / `submit` 各家不同），
  直接读 `document.querySelector('.sc-upload-multiple').__vueParentComponent.props.modelValue`，
  这才是 `el-upload` 真正拿到的值。

**脚本自己的两个坑，记下来免得重复踩**：

1. `docker exec mysql -e "...WHERE title='中文'"` 在 Windows 上会因控制台编码把中文变成 `?`，
   查不到就以为「没落库」。换成 `CONVERT(0x<hex> USING utf8mb4)` 又撞上
   `1267 Illegal mix of collations (utf8mb4_general_ci vs utf8mb4_0900_ai_ci)`，还得补 `COLLATE`。
   最后一句话解决：**列表现在返回 content，直接用接口读**，根本不需要摸库。
2. 新开的 CDP target 未必带着有效 token。`accept-cms.ps1` 跑一次就会重新登录并覆盖
   `admin.token`（单 token 设计），浏览器里的旧 cookie 立刻失效，页面表现是「表格永远暂无数据」。
   顺序必须是：先跑接口验收，再跑 `login.mjs` 刷新浏览器登录态，最后跑 UI 脚本。

### 10.55 操作日志一直不写（`admin_log` 是死表）

webman 的 `app/middleware/AdminLog.php` 挂在后台路由组上：**每个 `/api/admin/*` 请求写一行
`admin_log`**，前端「操作日志」页读的就是这张表。兼容层从 Z1 到 Z8 都没实现这一层，
所以那个页面永远只有种子里的 48 条，用户改十条新闻也不会多出一条 —— 看起来像「日志功能坏了」。

新增 `app/Service/Cms/AdminLogService.php`，在三个位置接入：

| 位置 | 记什么 |
|---|---|
| `AdminDispatchController::resolve()` 鉴权之后 | 24 个资源的所有 action（含未实现的 → 顺手暴露「有人调了不存在的接口」） |
| `AdminAuthController::login()` 成功分支 | `admin/login`，`admin_id` 这时才知道 |
| `logout` / `changePwd` | 登出与改密是敏感操作，必须留痕 |

字段按 webman 对齐：`method` / `url` / `route_name`（`resource/action`）/ `path`（带 query）/
`request_ip` / `data`（请求体 JSON）/ `admin_id` / `admin_name` / `route_desc`。

**两处刻意偏离原版**：

1. **不记 `adminLog/*` 和 `monitor/*`**。原版会记，于是「操作日志」页每翻一页就多一条自己的日志，
   刷新几次表就涨几十行；监控页 5 秒轮询一次更是刷屏。这两个资源是纯读、纯旁路，跳过。
2. **`data` 里的口令打码**。原版把 `$request->all()` 整个 `json_encode` 进库，登录请求的明文密码
   就这么存进了 `admin_log.data`。这里对 `password` / `newPassword` / `oldPassword` /
   `userPassword` / `confirmNewPassword` / `token` 统一写 `***`。

`route_desc` 优先查 `admin_permission.path`（原版做法），查不到退化成「资源中文名 - 动作中文」
（`新闻 - 列表`）。种子权限表里只有 monitor 那 4 条是 API 路径，其余全是前端路由，
所以原版这一列其实大面积空白。

**验证**：`AdminLogServiceTest`（2 项）覆盖「写进去了 / 口令没明文 / 自身不记」；
接口实测 `news/getList` 后 `admin_log` 52 → 53，新行 `route_desc='新闻 - 列表'`、
`admin_name='超级管理员222'`、`request_ip=172.26.0.1`；`adminLog/getList` 前后 count 不变（不自激）。

前端页面是 `/system/log/index`（**不是** `/system/log`，后者会让守卫直接报「无权限或找不到页面」，
权限表 id=32 的 path 就是带 `/index` 的）。实测该页 `共 101 条`，每行显示
「留言 - 列表 · /api/admin/message/getList」，登录那条的请求参数是
`{"username":"admin","password":"***",...}` —— 打码在页面上直接可见。

**代价**：100 次 `news/getList` 顺序压测，平均 11.5 ms/请求（含 1 次 `insert`），
`admin_log` 增加正好 100 行。这个量级对后台够用；真到高并发再考虑异步队列落盘。

**压测时踩的假象**：第一次压测得到「100 次请求只写 32 条日志」，原因是那串 token 早已被
`accept-cms.ps1` 的 logout 清掉，请求全是 `code=400 未登录`——而鉴权在写日志之前，本来就不该记。
判断「日志有没有写」之前，先确认请求本身是 200 + `code=200`。

### 10.56 前台请求日志（`request_log`）与「慢请求」的数据源

`request_log` 一直只有种子的 16 条，因为它没有任何写入方：
`monitor/slowList` 是用 `return_at - create_at` 现算的，**没有 return_at 就永远是空列表**。
「请求日志」页和「监控 → 慢请求」两块因此都是死数据。

webman 的做法在 `config/route.php`：`$openMiddleware = [CrossDomain::class, ApiLog::class]`，
只挂在**前台 5 条路由**上（`/api/open/test`、三个上传、`/api/message/feedback`），
后台 `/api/admin/*` 走的是另一套 `AdminLog`。这个划分是对的，照抄：

新增 `App\Middleware\ApiLogMiddleware`，挂法用控制器级中间件：

```php
public static function controllers(): array
{
    return [
        \App\Controller\Open\OpenController::class => [\App\Middleware\ApiLogMiddleware::class],
    ];
}
```

**必须进一次、出一次两次写**：进来 `insert` 一行（method / ip / url / params / header / create_at），
拿到响应后 `update` 回写 `data` 与 `return_at`。只写请求不写返回，慢请求算不出来。
成功响应按 webman 的规矩把业务 `data` 摘掉再入库（`{"code":200,"msg":"success"}`），
响应体截断 60000 字符——`mediumtext` 装得下整页列表，但没这个必要。

**验证**：`/open/test` + `/message/feedback` 各打一次，`request_log` 16 → 18，
两行的 `return_at` 都有值、`data` 里没有 `data` 字段；`ApiLogMiddlewareTest`（1 项 6 断言）
断言「写了 / return_at 非空 / 业务 data 不落库」；门禁 567 tests 双库全绿；
`accept-cms.ps1` 54/54（前台 5 条端点反复跑，`request_log` 从 16 涨到 26，正是期望的行为）。

**单测的一个坑**：`TypePhpSkeleton\Contracts\Response::json($data)` 会把入参包成
`{"code":0,"data":...}`（框架自己的格式），和兼容层 `ApiResponse` 的 `{"code":200,"msg":...,"data":...}`
不是一回事。测中间件时要 `new Response(status: 200, body: '{"code":200,"msg":...}')` 手写响应体，
否则断言的「去掉 data 字段」会作用在一个完全不同的结构上。

### 10.57 接口级权限：token 只证明「你是谁」（Z9）

到 Z8 结束，`AdminDispatchController` 只做了一件事：拿 token 查出管理员，查不到就拒绝。
**背后没有任何权限判断** —— 任何一个后台账号（8 个种子普通管理员里任意一个）都能调 24 个资源的
全部动作，包括 `admin/add`（给自己建个超管）和 `adminGroup/save`（给自己所在的组加权限）。

前端不是没做权限：`getMenu` 返回的 `permissions` 数组会把没有的菜单和按钮藏掉。但那只防手滑 ——
请求是裸 HTTP，拿 `X-Token` 直接 POST 就进去了。参考实现的 `AdminCheck` 中间件正是在 HTTP 层堵这个口。

**规则（与 `CommonService::permissionCheck()` 一致，别自己发明）**：

1. `admin.is_admin = 10` 是超级管理员，直接放行。
   **注意方向**：种子里只有 `admin`(id=5) 是 10，其余 8 个账号是 99 且分属权限递减的组 2~5。
   如果照着「99 是超管」写，等于所有人都放行，权限体系形同不存在。
   `AdminAuthService::IS_ADMIN` 这个常量原来是 99（写反了，且没人用），已改成引用 `PermissionService::SUPER_ADMIN`。
2. 登录态公共接口走白名单：登录/登出/取菜单/7 棵分类树/上传/`monitor/overview`（照抄 `$allowUrl`）。
3. 其余请求：`管理员 → admin_group_ids → 组.permission_ids → admin_permission.path`，
   请求 path **直接命中**（接口级权限，种子里只有 monitor 那 4 条 `is_menu=20`）或
   **按模块前缀映射到菜单 path 后命中**，才算有权限。

**模块映射最容易写错的地方**：必须按「前缀 + `/`」判等且取最长前缀。否则
`/api/admin/adminLog/getList` 会被 `/api/admin/admin`（管理员）吞掉，变成「看操作日志的人需要有管理员权限」——
而实际意图恰恰相反：操作日志是给「不是管理员的人」审计用的。

**与参考实现的差异**：拒绝文案不用 `没有权限1/2/3`（原版的调试残留，前端直接弹给用户看），
改成「没有访问该模块的权限」/「当前账号未分配权限组，请联系超级管理员」。
另补了 `file` 资源的映射（原版没有这个资源，我们多出来一张上传记录表）。

**验证**（`.doubao/perm-check.ps1`，11 项全过）：

| 账号 | 请求 | 期望 | 实际 |
|---|---|---|---|
| admin(超管) | `news/getList`、`adminLog/getList`、`monitor/slowList` | 200 | 200 |
| zhangwei(组 2) | `news/getList`、`product/getList` | 200 | 200 |
| zhangwei | `admin/getList`、`adminGroup/getList`、`adminLog/getList`、`monitor/slowList` | 400 | 400 + 没有访问该模块的权限 |
| zhangwei | `monitor/overview`、`getMenu` | 200（白名单） | 200 |

`getMenu` 返回的菜单只剩 22 个 path（`/home*` + `/website*`），没有 `/system/*`；
浏览器里以 zhangwei 登录后直接访问 `#/system/admin/index`，前端守卫显示「无权限或找不到页面」，
与后端返回一致 —— 菜单过滤和接口拒绝用的是同一份权限数据。

**固化进验收**：`accept-cms.ps1` 从 54 项涨到 58 项，新增一节「接口级权限」：
超管 `admin/add` 建临时账号（组 4）→ 该账号登录 → `download`/`message` 放行、
`news`/`admin`/`monitor` 一律 400 → `finally` 里删账号。
**不用改种子账号的密码**（早先 `perm-check.ps1` 是直接改 zhangwei 的 hash 再写回，
一旦脚本中途被杀密码就留在临时值上；建号路线没有这个风险，且顺带验证了 `admin/add` 的密码 hash）。

**顺手修掉一个长期脏数据**：`accept-cms.ps1` 的上传测试只删了盘上的文件，没删 `file` 表记录，
从最早那版跑到今天，`file` 表从 8 条种子攒成 53 条（全是 `tmp-test.png/txt`）。
清理段补上按 `file_path` 删记录后，跑一遍验收前后都是 8 条。

单测 `PermissionServiceTest`（10 项 37 断言）覆盖超管、白名单、
逗号串解析、最长前缀、种子数据的两类账号；`MenuServiceTest` 等 11 项无回归。

**顺手清掉的两个巡检盲区**：

- `config` 页（`/system/config/index`）在早先的弹窗巡检里是「没有新增按钮」，其实按钮文案是
  **「新增配置」**，而脚本按「增加」找 —— 是脚本的漏采，不是页面缺陷。接口层补验
  `add/getOne/save/delete` 全通（value 从 v1 改到 v2 能读回，删完 `getOne` 回 400「记录不存在」），
  count 前后都是 4。
- 25 页全量巡检重跑（权限改动之后）：24 页 `rows > 0`、0 网络失败 0 console 错误，
  `config` 页这次也采到了（`rows=4 / 共 4 条`）。

**一次自我纠错（值得记）**：这里一度写着「`PERMISSIONS` 没有任何一处写入，前端的按钮级权限
从来没生效」。这是错的 —— 登录页 `src/views/login/components/passwordForm.vue` 在拿到 `getMenu`
之后就写了 `MENU` / `PERMISSIONS` / `DASHBOARDGRID` 三个键，`v-auth` 一直是有效的。
错因很蠢：扫描时用了 PowerShell 的 `-Path src\**\*.vue`，它**不跨目录递归**，漏掉了
`src/views/login/components/`。后来用 CDP 读 `localStorage.PERMISSIONS`，拿到 33 条完整 path，
当场证伪。教训：这个仓库里做「全量扫描」要用 `Get-ChildItem -Recurse` 或 Node 的
`fs.readdirSync` 自己递归，别指望 PowerShell 的通配符替你做递归。

**一个附带好处**：`permissionIds()` 每次请求直接查库（两条小结果集），没有进程内缓存，
所以后台改完某个组的权限**立刻生效**，不需要重启或等缓存过期。代价是每个后台请求多 1~2 次
覆盖索引查询，实测对 `news/getList` 的耗时没有可感知影响（日志页 100 次平均仍在 11~12 ms 量级）。

### 10.58 日志页的时间范围是死的（Z9 收尾）

把「搜索键对不上」这类问题系统扫了一遍（`.doubao/filter-diff.mjs`）：抽出 24 个页面里
所有 `v-model="search.xxx"`，逐个对照后端 `filters` / `search` 白名单。23 个页面对得上，
两处例外：

- **`adminLog` / `requestLog` 的日期范围**：前端把日期控件拆成 `start_time` / `end_time`
  两个字符串发（`apiLog/index.vue` 的 `upsearch()`），而**原版读的是 `time[]`**
  （`AdminLogController` 里 `$request->input('time', 'array')`），前端从来不发这个参数。
  于是「最近 1 小时 / 今天 / 最近 7 天」三个快捷项点下去毫无反应，而且是静默的 ——
  列表照样返回全部，用户只会以为「今天没操作」。
- **`seo` 页的搜索框**是「登录名 / 真实姓名」，传 `name` / `real_name`：整页是从管理员页
  复制粘贴来的（`name: 'admin'` 都还留着），属于前端 bug，原版同样无效，不改。

修法：注册表加 `'time_range' => 'create_at'`，只给 `adminLog` / `requestLog` 声明；
`filtered()` 读到就按 `create_at >= start_time AND create_at <= end_time` 过滤。

**为什么不给所有资源加**：`news` / `product` / `banner` 自己也有 `start_time` / `end_time`
（发布时间/活动时间），语义完全不同。一律当范围过滤会把列表筛空，而且很难查出原因。
`testBusinessStartTimeIsNotTreatedAsRange` 就是钉这条的。

**也没补原版的 `time[]`**：前端不发，加了是死代码。真要支持，等有调用方再说。

验证：`adminLog` 全量 331 → 宽窗口 331 → 2000 年窗口 0 → 最近 1 小时 1（刚登录那条）；
`requestLog` 56 / 56 / 0。单测两项，门禁 579 tests 双库全绿。

### 10.59 前端三个复制粘贴 bug + 日志水位清理（Z9.2）

这一节收的是那三条**只能在前端改**的，外加日志表的自动清理。

**1. 视频删除删的是新闻（数据破坏级）**

`video/index.vue` 的 `del()` 调的是 `$API.website.news.delete`。点视频删除 → 删掉同 id 的**新闻**，
视频还在、提示「删除成功」、列表刷新后那条视频没走 —— 用户会反复点，连删多条新闻。
这是本轮唯一会造成数据丢失的问题。

修复后走真实前端验证：造 `news 252 / video 11` 两条测试数据 → UI 打开视频页 → 点该行「删除」
→ 确认气泡 → 复查 `news/getOne` 仍 200、`video/getOne` 回 400（记录不存在），跑完清理测试行。

**2. `productCate` 页写的是 `news_cate` 表**

三个文件 6 处调用全是 `$API.website.newsCate.*`（`getTree` / `add` / `delete` / `getTree` / `save`）。
新增产品分类会静默种到新闻分类里：新闻分类页多一条，产品分类页什么都没有。全部改成 `productCate`。

**3. `seo` 页搜索框是复制管理员页的**

输入框绑 `search.name` / `search.real_name`（placeholder 还写着「登录名 / 真实姓名」），
而 `seo` 表根本没有这两列。改成 `title` / `keyword`，正好对上后端的 `search` 白名单。
接口实测：全量 18 条，`title~Choseal` 9 条、`keyword~Choseal` 8 条，过滤生效。

三处都不是后端能修的；改动落在 `admin_ui`（联调副本）。**上游仓库不提交**——2026-12-03 定下的：
那份副本只作联调基准，改动不再向上游推，`git diff` 另存 `.doubao/ui-fixes/admin-ui-z92.patch` 备查。
另外写了一个 `write-diff` 扫描（所有 `add/save/delete` 调用的资源 vs 页面主资源），
全量 67 处写操作，除 video 那条只有 `userCenter` 改自己资料一处误报（合理的跨资源写）。

**4. 日志水位清理**

`admin_log` / `request_log` 只增不减，原版没有清理，到百万行只是时间问题。

不用定时器：`Swoole\Timer::tick` 在 AOT 下不可用（早先结论），常驻任务也多一份生命周期要管。
改成「写日志时按 1/200 概率顺手看一眼」：先 `count`，超过 20000 行才按 `create_at` 删最老的、
单次最多 500 行。代价摊平到几乎为零，也不会有一次大 DELETE 卡住请求。

两张表补了 `idx_create_at`（种子 DDL 和现有两个库都已加），否则按时间删是全表扫。

保留 90 天；**低于 20000 行时什么都不做** —— 这条是为了不清空演示数据（种子日志是 2017 年的，
按天算早该删了）。清理失败只 `error_log`，绝不影响业务响应。

验证：`LogPrunerTest` 4 项（cutoff 算法、只删老行、拒绝白名单外的表、概率调用不抛异常）。
`prune()` 的 cutoff 做成显式参数就是为了可测：测试用很老的 cutoff，只命中它自己造的行。

---

## 11 后续任务

| # | 任务 | 为什么排最后 | 交付物 | 验收 |
|---|---|---|---|---|
| T1 | **TypePHP IDE Helper** | 纯开发体验工具，不影响运行时与门禁；等框架 API 稳定（C 阶段收尾）再做，避免生成物反复过期 | **已完成**：第一阶段 `tools/ide-helper/generate.php`（配置键校验 + `.phpstorm.meta.php`，见 §10.40）；第二阶段 `tools/ide-helper/check-models.php`（模型属性 ↔ 表结构一致性，见 §10.48）。第二阶段实际做的是**一致性校验**而不是 docblock 生成——`app/Model` 的属性本来就是显式声明，缺的是「声明与库对不对得上」这一环 | 可重复执行；IDE 不再对 `Config\Server::PORT`、`Config\Database::DEFAULTS`、`Response::json()` 返回值报未定义；门禁 `model schema @ mysql80/mysql57` 全绿 |
| T2 | **已完成（§10.60）** 副本崩溃自愈 | 原实现串行 `wait`，第二个副本崩了看不见、也不补位，属于静默降级（比 supervisor 掩盖更糟） | `docker/entrypoint.sh` 轮询 + 有限重启（窗口 60s / 上限 3）+ 超阈值 drain 后 exit 1；`Support\WorkerStatus` + `/doctor` 暴露 `workers` | kill -9 单副本 3s 内回 4/4、`restarts=1`；连杀 4 次 `FATAL` → exit 1 → compose RestartCount=1 后恢复；`docker stop` 0.9s、4 副本 drained；补位期间 200 请求 0 失败 |

T1 的已知难点（先记下来，做的时候少踩一遍）：

1. **配置类是常量不是数组**：`Config\*::XXX` 是类常量，`.phpstorm.meta.php` 的 `expectedArguments` 只能覆盖数组键。
2. **模型属性是动态数据的载体**：`Model::$database` + `toRow()` 决定列集合，docblock 得由脚本按
   `SchemaReader::listColumns()` 生成（正好复用 B6 的能力，`@property` 直接从 `information_schema` 抄）。
3. **生成物不能进编译**：`project.yml` 的 `sources` 只含 `vendor/typephp-skeleton-core`、`support`、`config`、`app`、`main.php`，
   `.phpstorm.meta.php` 放仓库根即可。

---

## 12 CMS 接口对齐（Z 阶段，排最后）

用户要求：**先看 `zx-webman-cms` 的 CMS 接口，按它把接口补齐，并接通 `admin_ui`；这批任务放在最后。**

| 项 | 值 |
|---|---|
| 参考实现（webman） | `D:\code\zx-webman-cms\webman-2.2.3`（webman 2.2.3 + 注解路由） |
| 前端（已就位） | `C:\Users\zx\Desktop\phpmyadmin\admin_ui`（Vue3 + Vite + Element Plus，接口层在 `src/api/model/*.js`） |
| 前端接口基址 | `VUE_APP_API_BASEURL`（当前 `http://127.0.0.1:8790` → 联调时改 `http://127.0.0.1:8080`），`VUE_APP_PROXY=false` 直连 |
| 目标 | TypePHP 上新增 `/api/admin/**` **兼容层**，行为与 webman 版一致；现有 `/api/cms/*`（B8/B9）保留为原生风格 |

### 12.1 统一契约（照抄，不能"改良"）

| 项 | webman 版实际行为 | 说明 |
|---|---|---|
| 方法 | **全部 POST**（连 `getList` / `getOne` / `delete` 也是 POST） | 前端 `http.post(url, params)`；改成 REST 会全线 404 |
| 路径 | `/api/admin/{resource}/{action}`，action ∈ `getList/getAll/getOne/add/save/delete` | 注解 `#[RouteGroup('/api/admin/news')] + #[Post('/getList')]` |
| 响应体 | `{"code":200,"msg":"success","data":...}`；失败 `{"code":400,"msg":"<异常文案>","data":"<文案或栈>"}` | `ResponseTrait::success/fail` + `GlobalCode::{CODE,MSG,DATA}` |
| HTTP 状态 | **成功失败都 200**（`fail($e)` 默认 status=200），只有 404 fallback 返回 code=404 | 前端只看 body.code；若按 HTTP 码判定会全军覆没 |
| 分页入参 | `page` / `pageSize`；**0 或省略 = 不分页**（全量） | 不是 1 基分页的"必填" |
| 分页出参 | `{"count": <总条数>, "list": [...]}`（**不是** `total/items/pages`） | 与现有 `Paginator` 出参不同，Z 层要转换 |
| 排序 | 服务层固定 `ORDER BY id DESC`，**不接受前端排序字段** | 现有 B8 的 `sortBy` 白名单在这里用不上 |
| 过滤 | 每个字段「**非空才生效 + 精确匹配 `=`**」（`title` 也是全等，不是 LIKE） | 复刻时别自作聪明改模糊，先一致再议 |
| 关联 | `getList` 用 `with(['news_cate'])`，列表项里带嵌套关系 | TypePHP 侧对应 `News::cate()` 预加载，字段名要保留 `news_cate` |
| getOne 缺记录 | 抛异常 → `code=400` + `msg` | **不是 404**，前端按 msg 提示 |
| add | 带 `id` 直接报错（`ADD_ID`）；不存在即插入 | 事务包裹 |
| save | `id` 必填、记录必须存在；只覆盖传入字段 | 事务包裹 |
| delete | **硬删除**（`$model->delete()`），不是 `status=99` 软删 | 与 `GlobalCode::DELETE=99` 的软删约定不一致，按现状复刻，另记一条技术债 |

### 12.2 鉴权与登录

| 项 | 行为 |
|---|---|
| Token | 请求头 `X-Token`（`GlobalCode::API_TOKEN`），也兼容 body 参数 `X-Token`（文件下载场景） |
| 存储 | `typephp_cms.admin.token` + `token_time`，有效期 `24 * 3600` 秒 |
| 校验顺序 | token 空 → token 不存在 → `token_time + 24h < now` → `status != 10`（停用） |
| 权限 | 通过后再调 `CommonService::permissionCheck($adminId, $path)`，按 `admin_permission.path` 判；`is_admin=99` 跳过 |
| 密码算法 | `md5(md5($password . $salt))` —— 存量 9 行数据就是这个格式，**必须照抄**（另记技术债：后续单独迁移 bcrypt） |
| 验证码 | `GET /api/admin/getCaptcha` → `{"img":"data:image/png;base64,...","key":"<随机key>"}`；答案存 **Redis**，校验后立即销毁 |
| 登录入参 | `username` / `password` / `code` / `captchaKey` |

### 12.3 端点清单

**A. 24 个资源 × 6 个动作 = 144 条**（结构完全相同，可用一份基类 + 每资源薄子类）

| 资源（路径段） | 表 | 备注 |
|---|---|---|
| `admin` | `admin` | 另接 `changePwd` |
| `adminGroup` | `admin_group` | 树：`getGroupTree` |
| `adminLog` | `admin_log` | 只读为主 |
| `adminPermission` | `admin_permission` | 树：`getMenuTree` |
| `banner` / `bannerCate` | `banner` / `banner_cate` | 树：`getBannerCateTree` |
| `config` | `config` | 前端另用 `getAll` |
| `download` / `downloadCate` | `download` / `download_cate` | 树：`getDownloadCateTree` |
| `feedback` | `feedback` | |
| `file` | `file` | 与上传落盘表同源 |
| `friendLink` | `friend_link` | |
| `jobOffers` | `job_offers` | |
| `lang` | `lang` | |
| `message` | `message` | |
| `news` / `newsCate` | `news` / `news_cate` | 树：`getNewsCateTree`；关系 `news_cate`；**B8/B9 已实现业务逻辑，Z 层只做契约转换** |
| `platform` | `platform` | |
| `product` / `productCate` | `product` / `product_cate` | 树：`getProductCateTree` |
| `requestLog` | `request_log` | 只读为主 |
| `seo` | `seo` | |
| `video` / `videoCate` | `video` / `video_cate` | 树：`getVideoCateTree` |

每资源 6 条：`POST /api/admin/{res}/getList|getAll|getOne|add|save|delete`。

**B. 公共接口 16 条**（`RouteGroup('/api/admin')`）

| 端点 | 用途 |
|---|---|
| `GET /api/admin/getCaptcha` | 图形验证码（返回 base64 + key） |
| `POST /api/admin/login` / `logout` | 登录 / 登出（登出清 token） |
| `POST /api/admin/getInfo` | 当前用户信息 → `{name, avatar, introduction, roles:['admin']}` |
| `POST /api/admin/getMenu` | 前端路由菜单 → `{dashboardGrid, permissions, menu:[...]}` |
| `POST /api/admin/getVersion` | 版本信息 |
| `POST /api/admin/changePwd` | 改密码（`userPassword/newPassword/confirmNewPassword`） |
| `POST /api/admin/uploadPic` / `uploadFile` | 图片 / 附件上传 |
| `POST /api/admin/getGroupTree` / `getMenuTree` / `getNewsCateTree` / `getVideoCateTree` / `getProductCateTree` / `getDownloadCateTree` / `getBannerCateTree` | 7 棵下拉树 |

**C. 监控 4 条**：`POST /api/admin/monitor/{overview|tableStatus|slowList|cleanSlow}`（`tableStatus` 直接接 B6 的 `SchemaReader`）。

**D. 前台开放接口 5 条**（不属于后台，Z 阶段可一并补，方便 CMS 前台回归）

| 端点 | 用途 |
|---|---|
| `POST /open/uploadPic` / `/open/uploadFile` / `/open/messageUploadPic` | 前台留言/表单上传（走 `CrossDomain` + `ApiLog`，不校验 admin token） |
| `POST /message/feedback` | 前台留言提交 |
| `GET /open/test` | 联调健康检查 |

合计 **164（后台）+ 5（前台）= 169**，与注解路由实际条数一致。

### 12.4 admin_ui 实际调用面（这才是验收口径）

`src/api/model/*.js` 里出现的 `config.API_URL + path` 去重后 **127** 条：

- **113 条有后端对应**（24 资源主要用 `getList/add/save/delete`，`admin`/`config` 另用 `getOne`/`getAll`，加 16 条公共接口 + 4 条监控）。
- **14 条无后端**：`/system/{app,dept,dic,log,role,table,tasks}/*`（10 条）、`/file/list`、`/file/menu`、`fileExport`、`fileImport`（4 条）——
  这些是 Vue 后台模板自带页面留下的调用，webman 版**没有实现**，`config/route.php` 里也搜不到。Z 阶段先不实现，等确认前端是否保留这些页面。

### 12.5 与现有 B8/B9 的关系（避免两套 SQL）

| 维度 | B8/B9（已实现） | Z 兼容层（待做） |
|---|---|---|
| 风格 | REST：`GET/PUT/DELETE /api/cms/news[/{id}]` | 全 POST：`/api/admin/news/{action}` |
| 出参 | `{code:0, data:{page:{page,pageSize,total,pages,items}}}` | `{code:200, msg, data:{count, list}}` |
| 错误 | HTTP 400/404 + 中文 message | 恒 200，`code=400` + msg |
| 排序 | `sortBy` 白名单 + `id DESC` | 固定 `id DESC` |
| 底层 | `NewsQuery` / `NewsWrite` → `Builder` | **复用** `NewsQuery`/`NewsWrite`（只做参数映射与出参转换） |

原则：**业务逻辑只有一份**（`NewsQuery` / `NewsWrite` / 后续同构的 `*Query` / `*Write`），Z 层是"契约适配器"，不写第二条查询路径。

### 12.6 任务拆分（按依赖排序，全部排在 T1 之后）

| # | 任务 | 交付物 | 验收 |
|---|---|---|---|
| Z1 | **已完成（§10.41）** 契约层：`support/ApiResponse.php`（`code/msg/data`、失败恒 200）+ 后台通配分发骨架 | `support/ApiResponse.php`、`app/controller/Admin/AdminDispatchController.php`、通配路由 | `curl -X POST /api/admin/news/getList` → HTTP 200 + `{"code":404,...}` |
| Z2 | **已完成（§10.42）** 鉴权：`support/AdminInput.php`（表单/JSON 双通道）+ `AdminAuthService`（md5(md5+salt)、token 24h、status 校验）+ 验证码（一次性、有尝试上限）+ `login/logout/getInfo/changePwd` | `app/service/Cms/AdminAuthService.php`、`app/controller/Admin/AdminAuthController.php`、`support/AdminInput.php` | 登录拿 token、带 token 调 `getInfo` 200；错 token → `code=400`；改密码全链路实测通过 |
| Z3 | **已完成（§10.43）** 通用 CRUD：`Support\AdminResource` 注册表（24 资源：表/列白名单/过滤列/搜索列/分类关联）+ `ResourceService`（分页/全量/详情/新增/保存/删除、空串不生效、固定 id desc、分类批量嵌套、admin 密码哈希）+ 鉴权上移到通配入口 | `support/AdminResource.php`、`app/Service/Cms/ResourceService.php`、`app/controller/Admin/AdminResourceController.php` | 24 资源 `getList` 均返回 `{count,list}`；`add/save/delete` 与 webman 版响应一致 |
| Z4 | **已完成（§10.44）** 树与菜单：`getMenu`（`admin_permission` → `{dashboardGrid,permissions,menu}`，按 `admin_group.permission_ids` 过滤）+ 7 棵 `get*Tree`；超管判定按数据改为 `is_admin=10`（文档原写 99） | `app/Service/Cms/MenuService.php`、`app/controller/Admin/AdminMenuController.php` | admin_ui 左侧菜单能渲染；受限组看不到越权菜单 |
| Z5 | **已完成（§10.45）** 上传：`uploadPic` / `uploadFile`（白名单 jpg/jpeg/png/gif + 附件白名单、`public/upload/` 落盘、随机重命名、`file` 台账、图片内容嗅探）+ 修 `file.create_at` 为 int 时间戳 | `app/controller/Admin/UploadController.php` | 上传后 `curl` 能取回文件；非法扩展名 400 |
| Z6 | **已完成（§10.46）** 监控：`monitor/{overview,tableStatus,slowList,cleanSlow}`（`tableStatus` 读 `information_schema.TABLES`，`slowList` 在 SQL 里现算 `return_at-create_at`，`cleanSlow` 有 100ms/1 天下限） | `app/Service/Cms/MonitorService.php`、`app/controller/Admin/MonitorController.php` | 四个端点均返回 code 200；tableStatus 与 `/api/server/tables` 数据一致 |
| Z7 | **已完成（§10.47）** 前台收尾：`OpenController`（`/open/test` + 3 个前台上传 + `/message/feedback`）、`UploadService` 抽取、`getVersion`、限流改 Redis 共享 + `RateLimits::allow()` fail-open | `app/controller/Open/OpenController.php`、`app/Service/Cms/UploadService.php`、`Support\RateLimits::allow()` | 前台 5 条端点实测通过；4 副本下限流真实生效（3 次后 400）；`getVersion` 无 token 可用。**admin_ui 浏览器联调未做**：前端目录不在本机，改用「契约自查 + 端到端 curl 覆盖」 |
| Z8 | **已完成（§10.51/§10.52）** 真实 admin_ui 联调：headless Edge + CDP 跑 25 页；修 3 处出参契约（`monitor/overview` 嵌套、`tableStatus` 裸数组、`cleanSlow` 返回 `deleted`、上传补 `src`/`fileName`）、CORS 补 `X-Token`；20 个新增弹窗真提交，修 1364（非空无默认列补默认值） | `.doubao/ui/*.mjs`（gitignore）、`MonitorService`、`UploadService`、`config/Cors.php`、`ResourceService::fillRequired()` | 25 页 24 通 1 崩（`/system/log` 路径写成 `/system/log/index` 才对）；20 个新增 19 落库 1 是前端串接口；22 张表 count 回基线 |
| Z8.2 | **已完成（§10.53）** dashboard 近 14 天趋势 `business.content_trend`；个人中心改密全链路（含 SQL 回滚护栏） | `MonitorService::contentTrend()`、`.doubao/ui/trend-check.mjs`、`change-pwd.mjs` | 趋势图 `canvas=2` 且空态消失；改密 code 200 + 库内 hash 变化 + `restored=true` |
| Z8.3 | **已完成（§10.54）** 对照 webman 参考实现修三处「HTTP 200 但功能坏了」：列表搜索（前端传列名，后端只认 keyword）、编辑弹窗正文空白（列表裁了 content）、`select('*')` 泄露 password/salt/token + `pics:null` 崩前端 | `ResourceService::filtered()/stripSecret()`、`AdminResource`（去掉 3 处 list 裁剪） | 搜索 exact/prefix/miss/clear 四态正确；TinyMCE 正文落库并在编辑弹窗回显；admin 行不再带口令列 |
| Z8.4 | **已完成（§10.55）** 后台操作日志 `admin_log`（对齐 AdminLog 中间件） | `app/Service/Cms/AdminLogService.php`、`AdminDispatchController`/`AdminAuthController` 接入 | `/system/log/index` 显示 101 条、登录行 password 打码、日志页自身不自激；100 次请求平均 11.5 ms |
| Z8.5 | **已完成（§10.56）** 前台请求日志 `request_log`（`monitor/slowList` 的数据源） | `app/middleware/ApiLogMiddleware.php`、`config/Middleware.php` | `/open/test` + `/message/feedback` 写入两行且 `return_at` 有值；门禁 567 tests 双绿 |
| Z9 | **已完成（§10.57）** 接口级权限：`is_admin=10` 超管 / 登录态白名单 / 组→权限 id→path（直接命中或模块前缀映射） | `app/Service/Cms/PermissionService.php`、`AdminDispatchController` 接入、`MenuService` 复用解析、`accept-cms.ps1` 新增 4 项 | 验收 58/58：临时低权账号（组 4）download/message 200、news/admin/monitor 全 400；UI 直接访问 `#/system/admin/index` 被守卫拦 |
| Z9.1 | **已完成（§10.58）** 日志页时间范围：前端发 `start_time`/`end_time`、原版读 `time[]`，「最近 7 天」点了没反应；按资源声明 `time_range` | `support/AdminResource.php`（adminLog/requestLog）、`ResourceService::filtered()` | 331→331→0→最近 1 小时 1；`news` 的 `start_time` 不受影响（单测钉住） |
| Z9.2 | **已完成（§10.59）** 三个前端错配 + 日志水位清理 + CDP 脚本入库 | `LogPruner.php`、`02_cms.sql`（`idx_create_at`）、`scripts/ui/*` | 25 页巡检 0 网络失败 0 console 错误；门禁 583 tests 双库；accept-cms 58/58 |

### 12.7 风险与已定结论

1. **密码算法**：`md5(md5(pwd + salt))` 是既成事实，兼容期只能照抄；单独排一条技术债，后续加 bcrypt 并双写迁移。
2. **硬删除**：`delete` 真删行，`GlobalCode::DELETE=99` 的软删约定在 webman 版没落地；照现状复刻，但要在文档里标明，避免以后误以为有回收站。
3. **过滤是精确匹配**：`filters` 白名单（`is_show`、`platform`、`news_cate_id`…）仍是精确匹配，
   这点保持不变。**搜索列已改为 LIKE**（§10.54）：前端把 `title`/`name` 这类列名直接并进表格请求，
   只认 `keyword` 会让搜索框静默失效，所以 `search` 白名单的列一律 `%值%` 模糊。
4. **验证码依赖 Redis**：C0 的 `redis` 服务是硬前置；Redis 不可用时 `getCaptcha` 必须明确报错，不能静默降级。
5. **14 条无后端的 `/system/*`、`/file*`**：已核实——这些路径在 `admin_permission` 里没有菜单项，
   前端进不去（直接敲 URL 会被路由守卫拦成「无权限或找不到页面」），不需要在兼容层凭空实现。
6. **关系命名**：webman 版 `with(['news_cate'])` 的键名会直接出现在接口里，TypePHP 侧 `News::cate()` 要映射成 `news_cate` 键，不能顺手改名。
7. **权限判定以 `is_admin=10` 为准**（§10.57）：库里只有 `admin` 是 10，其余种子账号是 99 且分属权限递减的组。
   不要被「99 像超管」的直觉骗到，也不要把 `is_admin` 当成 `status` 用（后者 10 才是启用）。

**遗留收口（Z9.2 全部关闭）**：

- **多图上传**：已补测（§10.54）：选两个文件 → 两次上传 → `pics` 逗号拼接 → 落库 → 编辑回显两张 → 删除。
- **`video` 删除删错表 / `productCate` 写 `news_cate` / `seo` 搜索栏**：三处都是 `admin_ui` 自身的 bug，
  已在联调副本改完并逐条实测（§10.59）。**上游仓库不提交**（2026-12-03 定：那份改动不再动），
  补丁另存 `.doubao/ui-fixes/`，将来要报上游可直接套。
- **`request_log` / `admin_log` 自动清理**：已做（§10.59 `LogPruner`），写日志时 1/200 概率检查，
  超 20000 行才按 `create_at` 删最老 500 行、保留 90 天；低于水位不动，避免清空演示数据。
- **CDP 巡检脚本入库**：`scripts/ui/`（`login.mjs` / `pages.mjs` / `eval.mjs` / `start-edge.ps1` / `README.md`），
  硬编码路径改成环境变量，结果落 `runtime/ui`。**有意不进 11 道门禁**：它要本机 Edge 和 Vue dev server，
  属于改完兼容层后的手动验收，与 `accept-cms.ps1`（纯接口）互补。

仍然挂着的只有两条技术债（`md5(md5+salt)` 待迁 bcrypt、`delete` 是硬删除），都是有意保留。
副本崩溃自愈原本挂在 §11 的 T2，已在 §10.60 落地。

### 10.60 副本崩溃自愈（T2）：把「静默降级」变成「偶发补位 + 连续必死」

**先说旧实现的两个问题**。原 entrypoint 收尾是：

```sh
for pid in $pids; do wait "$pid" || true; done
```

1. **`wait` 是串行阻塞的**。`wait 第一个pid` 会一直阻塞到它退出——第二个副本早崩了，
   entrypoint 也看不见。日志没有、补位没有，属于纯沉默。
2. **崩掉的副本永不补位**。`SO_REUSEPORT` 让内核把新连接分给活着的副本，于是 `/doctor` 照样 200、
   容器照样 healthy，只是吞吐掉了 25%。**静默降级**比被 supervisor 掩盖更糟：连暴露都没做到。

这里也解释了为什么自愈必须在 shell 层：二进制里 `Swoole\Process::signal()` 回调不执行（AOT 实测），
dist 里没有 pcntl；进程管理只能是 entrypoint 的事。

**新策略：偶发崩补位，连续崩退出。**

| 参数 | 默认 | 含义 |
|---|---|---|
| `TYPEPHP_WORKER_RESTART_MAX` | 3 | 窗口内允许的重启次数 |
| `TYPEPHP_WORKER_RESTART_WINDOW` | 60 | 计数窗口（秒） |
| `TYPEPHP_WORKER_RESTART_BACKOFF_MS` | 500 | 补位前等待（毫秒） |
| `TYPEPHP_WORKER_POLL_SECONDS` | 1 | 存活轮询间隔 |
| `TYPEPHP_WORKER_STATUS_FILE` | `runtime/worker-status.json` | 状态文件 |

- 每秒轮询一次，**不再串行 wait**：发现哪个槽位没了，`wait` 立刻回收退出码并打
  `ERROR: worker #N (pid P) exited rc=137`；
- 窗口内崩溃 ≤ 3 → 补一个同槽位副本（`worker #N restarted (1/3 in 60s window)`）；
- 超过 3 → `FATAL` → 排水 → `exit 1`，交给 compose 的 `restart: unless-stopped`。
  容器进入 Restarting，问题一定看得见，不会带着 3/4 残兵长期跑。

**一个容易踩的坑：僵尸进程**。子进程退出但还没被 `wait` 时，`kill -0` 仍然成功。
只用 `kill -0` 做存活判定，会把僵尸体当活人，永远发现不了崩溃。所以改读
`/proc/<pid>/status` 的 `State: Z`；`/proc` 不可读（非 Linux）才退回 `kill -0`，并打 WARN。

**可观测**：entrypoint 原子写 `worker-status.json`（先写 `.tmp` 再 `mv`），`/doctor` 读出来挂在
`workers` 字段：

```json
{"workers":4,"alive":4,"restarts":1,"last_exit_slot":1,"last_exit_rc":137,"updated_at":1796269822}
```

`Support\WorkerStatus::read()` 对缺失/损坏一律返回 `null`（单进程直跑、本机 CLI 就是这个值），
不会把探活接口打成 500；`SelfCheck` 第 21 条钉住了这三种情况。

**实测（4 副本，8.0.46 本机 compose）**：

| 用例 | 结果 |
|---|---|
| `kill -9` 一个副本 | 3s 内 `alive` 回 4、`restarts=1`、`last_exit_rc=137`，日志有 ERROR + restarted |
| 补位期间连打 200 请求 | 200/200 全是 200，无 5xx（连接落存活副本） |
| 60s 内连杀 4 次 | `FATAL: 4 crash(es) within 60s` → drain → exit 1 → compose `RestartCount=1` → 恢复 4/4、`restarts` 归零 |
| `docker stop` | 0.9s，4 个副本各一条 `drained`（排水语义未回归） |
| 假 worker 单测（`.doubao/t2-test.sh`） | 三用例：补位 / 超阈值 exit 1 / SIGTERM rc=0，全过 |

**已知边界**：

- 补位瞬间是 3/4，容量少一份；新副本重新 bind `SO_REUSEPORT`，已有连接不受影响。
- 如果崩溃原因是端口占用或二进制损坏，会三连崩后退出，表现为容器反复重启、日志变多——
  这是期望行为，用窗口 + 500ms backoff 控噪。
- 上 K8s 时更合适的做法是 `TYPEPHP_SERVER_WORKERS=1` + Deployment 副本数 + livenessProbe，
  本方案是给「单容器多副本」这个形态兜底的。

### 10.61 Socket 长连接基建：gateway / 推送 / IM 示例（已完成）

**目标**：把长连接从 app 进程里拆出来，形成「app 只处理业务 HTTP，gateway 只负责连接与投递」的两层结构，
为后续 IM、推送、在线状态提供可横向扩容的基础组件。组件全部在 `vendor/typephp-skeleton-core/`，可独立拆包；
业务示例留在 `app/`。

| 包 | 职责 |
|---|---|
| `contracts` | `SocketConnectionInterface` / `SocketSessionInterface` / `SocketHandlerInterface` |
| `jwt` | HS256 签名，一次性票据的签名/校验 |
| `socket` | 协议帧、命令表、票据消费、`SocketConfig` |
| `internal-api` | gateway → app worker 的内部 HTTP 调用与共享令牌中间件 |
| `gateway` | WebSocket 服务、连接注册表、presence、节点注册、推送订阅、单连接限流 |
| `push` | app 侧推送门面：按 uid/会话发到目标节点，离线入队 |
| `snowflake` | 消息 ID：41 位毫秒 + 10 位 worker + 12 位序列 |
| `sensitive` | 敏感词命中与等长掩码 |

**链路**：

```
客户端 --WS--> gateway(worker) --内部 HTTP--> app(serve) --业务处理--> MySQL/Redis
                    ^                                  |
                    +---- Redis PUBLISH socket:push:{node} ----+
```

- 在线状态：Redis SET `socket:presence:{uid}` 存 `uid → gateway 节点集合`；推送前用 `socket:node:{node}` 校验节点存活，顺手剔除强杀留下的死项。
- 推送：app 按目标节点 `PUBLISH socket:push:{node}`，该节点 `PushConsumer` 投本地连接；目标离线则写 `socket:offline:{uid}`。
- 节点 ID：`{NODE_ID 或 hostname}#{workerId}`；同一进程多 worker、多个 gateway 容器都能精确寻址。
- 鉴权：HTTP 取一次性票据 → WS `auth.login` → Redis `DEL` 原子消费；票据 60s 有效，重复使用直接断连。
  发券口可用 `socket.ticket_issue_token` 加一道 `X-Ticket-Token` 校验（空值 = 本地 demo 放行）。
- 停机排水：AOT 下 Swoole 信号回调不可靠，网关容器由入口脚本（PID 1）捕获 SIGTERM 后落
  `runtime/drain.flag`，各 worker 每 200ms 轮询到就主动发 `server.drain` 帧、以 1012（服务重启）关闭连接，
  再停止服务器；客户端收到后重连其它节点。
- 指标：每个 worker 每 5s 把 `connections / commands / rate_limited / pushes / errors` 写进
  Redis 哈希 `socket:metrics:{node}`，节点集合在 `socket:nodes`；`GET /internal/socket/metrics`（内部令牌保护）
  汇总返回，强杀残留的节点会因节点键过期被过滤。

**IM 示例命令**（`app/Socket/ImHandler.php`）：

| 命令 | 说明 |
|---|---|
| `msg.send` | 单聊 `to` 或会话 `conversation`；落库、脱敏、snowflake ID、可选 `client_msg_id` 幂等 |
| `msg.pull` | 带 `conversation` 按 `after_id` 增量读 MySQL 并推进已读；不带则从离线队列取 |
| `msg.read` | 推进已读位点并广播 `msg.read` |
| `msg.receipts` | 查询会话内所有人已读位点 |
| `conv.subscribe` / `conv.unsubscribe` | 会话成员/订阅集合维护 |

落库表：`typephp_test.im_messages`、`typephp_test.im_read_receipts`；单聊会话 ID 为 `dm:{较小uid}:{较大uid}`。
`client_msg_id` 走 `(from_uid, client_key)` 唯一索引，`client_key` 是 `NULLIF(client_msg_id,'')` 生成列，
空键不会互撞，重试返回原消息且不重复推送。

**关键配置**（`config/Socket.php`，全部在 Registry 登记，可用 `TYPEPHP_SKELETON_SOCKET_*` 覆盖）：

| 键 | 默认 | 说明 |
|---|---|---|
| `PORT` / `PATH` / `WORKER_NUM` | 9503 / `/socket` / 1 | 监听与 worker 数 |
| `TICKET_SECRET` / `TICKET_TTL` | dev 值 / 60 | 一次性票据 |
| `TICKET_ISSUE_TOKEN` | `''` | 发券接口 `X-Ticket-Token`；非空时缺头 401、错值 403 |
| `INTERNAL_URLS` / `INTERNAL_TOKEN` / `INTERNAL_TIMEOUT` | `127.0.0.1:9501` / dev 值 / 1.0 | gateway 回调 app |
| `PRESENCE_TTL` | 90 | 在线状态 TTL |
| `OFFLINE_QUEUE_MAX` / `OFFLINE_QUEUE_TTL` | 100 / 7 天 | 离线队列 |
| `RATE_LIMIT` / `RATE_WINDOW` | 60 / 10.0 | 单连接限流（不含 ping），超限返回 42901，0 关闭 |

**E2E 固化**（`scripts/e2e.ps1`，自动建网络、起 Redis/MySQL/app/gateway、初始化库、执行、清理）：

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode single   # 单 gateway + 发券鉴权/离线/会话/限流/指标 + AOT 探针
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode multi    # 两个 gateway 容器跨节点
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode workers  # 单 gateway 双 worker
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode persist  # 落库/历史/回执/脱敏/幂等
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode drain    # docker stop 触发 server.drain + 关闭
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode bench    # WS 压测（默认 100 连接 / 5s）
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode all      # 串行跑完 single/multi/workers/persist/drain 并汇总
```

最近一次全量结果：`single` 30 项、`multi` 15 项、`workers` 10 项、`persist` 22 项、`drain` 2 项全部 PASS；
`single` 内的 `/doctor?aot=1` 返回 `total=16, required_failed=0`，证明探针在 AOT 二进制里同样成立。

**客户端 SDK**（`public/socket-client.js`，调试页 `public/socket-demo.html` 已接入）：

| 能力 | 行为 |
|---|---|
| 断线重连 | 指数退避 + 50%~100% 抖动，上限 15s；`server.drain` 后照常重连其它节点 |
| 心跳 | 每 15s 发 app 层 `ping`；两个周期无入站帧则主动断开触发重连 |
| 重新鉴权 | 每次重连重新调用 `getTicket`（票据一次性） |
| 去重 | 按消息 `id` 去重（默认保留最近 2000 条），历史与推送重叠不会重复上屏 |
| 续拉 | `trackConversation()` 的会话在重连后自动 `msg.pull` + `after_id=lastId` |
| 重试 | `msg.send` 自动带 `client_msg_id`，超时重发由服务端幂等兜底 |

**压测**（`scripts/bench-socket.php`，由 `-Mode bench` 起 100 条常驻连接、关闭单连接限流）：

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode bench
# 可用环境变量覆盖：$env:BENCH_CONNECTIONS=200; $env:BENCH_DURATION=10
```

脚本只打 `echo` 链路（握手 → 鉴权 → 网关限流 → 内部 HTTP 回调），不碰 MySQL；
输出 QPS 与 p50/p95/p99/max，任一连接无响应即非零退出。

**压测基线**：

最近一次本机（Windows + Docker Desktop）压测：`BENCH connections=100 duration=5.00s total=15302 errors=0`，
3,060 QPS，avg 33.0ms，p50 19.4ms / p95 185.9ms / p99 196.8ms / max 206.7ms。
`echo` 每帧都会经过网关 → app 内部 HTTP 回调，所以尾延迟主要耗在内部 HTTP 与 100 连接争抢单 worker 的调度上；
纯广播/推送吞吐另测。数据仅作基线，换机器请重跑。

**已知边界**：

- `POST /api/socket/ticket` 仍是 demo 发券口：`socket.ticket_issue_token` 只是最外层的共享令牌，
  真实项目必须替换成自己的登录态/权限校验后再签发。
- 已有 MySQL 数据卷不会自动执行新增列；需手工跑 `docker/mysql80-init/02_im.sql` 末尾注释里的 `ALTER TABLE`。
- 客户端重连建议统一用 `msg.pull + after_id` 走历史；若无脑同时消费离线队列与会话历史，会看到重复消息
  （SDK 已按消息 id 去重，但服务端仍建议以历史为准）。
- 停机排水是 best-effort：进程被 `SIGKILL` 或宿主直接断电时不会有 `server.drain`，只能靠心跳/重连兜底。
