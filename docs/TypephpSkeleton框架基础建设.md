# TypephpSkeleton 框架基础建设文档

> 版本：2.1（2026-12-01）。2.1 修订：新增前提 4 与任务 A0（PSR 编码规范），SP6 增加纯接口包编译验证，G1 门禁并入 PSR-12 风格检查。逐条结论见《开发与组件规范》第九节。
> 定位：以 **TypePHP + Swoole** 为底座、参考 **webman 2.2.3** 的组件划分与官方手册接口形态，重写一套可被 AOT 编译成二进制的框架。基础能力（orm、路由、中间件、session 等）全部按 Composer 包标准开发，放在 `vendor/typephp-skeleton-core/<包名>/`，命名空间 `TypePhpSkeleton\<包名>`。
> 本文是任务拆解的唯一依据；《CMS骨架任务拆解.md》《TypephpSkeleton项目规划.md》已被本文取代，仅留档。
> 配套文档：`docs/开发与组件规范.md`（包规范）、`docs/Docker运行说明.md`（构建与运行）。
> **TypePHP 规则以官方文档为准**：`docs/skill/typephp-skill/SKILL.md`（官方文档提炼的规范）及其权威清单 `references/zh-cn/INCOMPATIBLE_PHP_FEATURES.md`。写代码一律照官方文档，本文第二节只说明每条官方规则在框架里的落点，不新增也不放宽规则。
> 约定：下表「webman 对标」指官方组件名或 `webman-framework` 内的对应能力，接口形态参照 webman 手册，实现全部重写。

---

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
| 严格类型恒开 | webman 里返回 `mixed` 的方法（`Config::get`、`session()->get`）要给出确定类型 | 用泛型注解 `@return T|null` 加显式 `string $default` |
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
   ② 全局中间件（Config\Middleware 的 '' 键）
   ③ 路由匹配 ── 未命中 → fallback（可带中间件）→ 404
   ④               └─ 方法不符 → 405
   ⑤ 路由中间件 ── ⑥ 控制器中间件 ── ⑦ 方法中间件
   ⑧ 调用控制器：Request + 路由参数按声明顺序注入
   ⑨ 返回值归一化：Response 原样 / array → JSON / string → HTML
   ⑩ 异常处理器（按 debug 开关决定是否暴露详情）
                                      │
                                      ▼
                    app 层：controller → service → orm → database 包 → MySQL
```

中间件执行顺序与 webman 手册一致：全局 → 应用 → 控制器 → 路由 → 方法，同层按配置顺序，洋葱模型由 kernel 统一驱动。

### 3.2 包依赖图

```
contracts（值对象 + 接口，不依赖任何包）
   ▲
   ├─ http      ─ Swoole 请求/响应适配
   ├─ log       ─ 日志
   ├─ config    ─ 配置仓库
   ├─ cors      ─ 跨域中间件
   ├─ route     ─ 路由收集与分发
   ├─ validation / event / captcha / rate-limiter
   ├─ server    ─ http（监听器用 http 包收发）
   ├─ redis     ─ log
   ├─ cache     ─ redis
   ├─ session   ─ log（Redis 会话存储由 redis 包实现 contracts 接口）
   ├─ database  ─ log（连接池、事务）
   └─ orm       ─ database
   ▲
   kernel（组合根，唯一可以依赖全部组件包的包）
   ▲
   console（命令入口，调用 kernel）
   ▲
   app（业务层：controller / middleware / service / model / Config 类）
```

规则：组件包默认只依赖 `contracts`。表中列出的包间依赖是全部例外，新增例外必须先登记到 3.3 的依赖表。

### 3.3 组件包总表

| 包 | 命名空间 | webman 对标 | 职责 | 允许依赖 | 阶段 |
|---|---|---|---|---|---|
| `contracts` | `TypePhpSkeleton\Contracts` | webman/middleware（接口） | Request/Response 值对象；Middleware、SessionHandler、Logger、Cache、EventDispatcher 接口 | 无 | A |
| `http` | `TypePhpSkeleton\Http` | framework 的 Http\Request/Response | Swoole 适配、Header/Cookie 解析与构造、上传文件、MIME 表 | contracts | A |
| `server` | `TypePhpSkeleton\Server` | workerman 本体 | HTTP/WS/TCP/SSE 监听器、Connection、连接注册表、Timer、优雅停机 | contracts, http | A, D |
| `route` | `TypePhpSkeleton\Route` | webman/route | 路由收集、参数匹配、分组、命名、405/fallback、URL 生成 | contracts | A |
| `kernel` | `TypePhpSkeleton\Kernel` | webman-framework 的 App/Config/StaticFile/异常处理 | 请求管道、控制器调用、返回值归一化、异常处理 | 全部组件包 | A |
| `log` | `TypePhpSkeleton\Log` | monolog | Logger、Stream/File handler、通道 | contracts | A |
| `config` | `TypePhpSkeleton\Config` | framework 的 Config | `Config::get('a.b')` 点号访问，类常量 + 环境变量覆盖 | contracts | A |
| `cors` | `TypePhpSkeleton\Cors` | webman/cors | 跨域中间件，OPTIONS 直接 204 | contracts | A |
| `database` | `TypePhpSkeleton\Database` | webman/database | PDO 协程连接池、事务、多 profile、SQL 日志 | contracts, log | B |
| `orm` | `TypePhpSkeleton\Orm` | illuminate/database + illuminate/pagination | QueryBuilder、Model、关联、Paginator | contracts, database | B |
| `schema` | `TypePhpSkeleton\Schema` | —（现有 MetadataService 归位） | 库/表/列/索引元数据读取，供 `make:model` 和后台脚手架使用 | contracts, database | B |
| `redis` | `TypePhpSkeleton\Redis` | webman/redis | RESP 协议客户端（基于 Coroutine\Socket）、连接池 | contracts, log | C |
| `cache` | `TypePhpSkeleton\Cache` | webman/cache | Array/File/Redis 存储 | contracts, redis | C |
| `session` | `TypePhpSkeleton\Session` | webman/session | Session 管理、Cookie 策略、File 存储实现 | contracts, log | C |
| `validation` | `TypePhpSkeleton\Validation` | webman/validation | 校验器、内置规则、可调用规则类 | contracts | C |
| `event` | `TypePhpSkeleton\Event` | webman/event | 事件分发，类型化事件对象 + 监听类 | contracts | C |
| `rate-limiter` | `TypePhpSkeleton\RateLimiter` | webman/rate-limiter | 限流计数器接口、进程内实现、Redis 实现 | contracts, redis | C |
| `captcha` | `TypePhpSkeleton\Captcha` | webman/captcha | SVG 图形/算术验证码（纯 PHP，不依赖 GD） | contracts | C |
| `console` | `TypePhpSkeleton\Console` | webman/console | serve / doctor / route:list / make:* 命令 | contracts, kernel | E |

共 19 个包。其中 `server` 对标的是 workerman 而非 webman 组件：webman 的连接管理建立在 workerman 之上，本项目这部分由 Swoole 承担，需要整体重写。

---

## 四、分阶段任务拆解

每个任务的「关键约束」列写的是该任务在 TypePHP 下必须遵守的设计决定。任务编号即依赖追踪号。

### 阶段 0：技术验证（先于所有包开发，约 0.5 周）

这些点我没有验证过，而它们会改变包的设计。每个 spike 写一个最小程序，在 builder 容器里编译并运行，产出"通过/不通过 + 结论"的记录。

| # | 验证点 | 如果通过 | 如果不通过 |
|---|---|---|---|
| SP1 | `Route::group('/x', function (RouteCollector $r) {...})` 这类闭包回调能否编译并正确执行 | 路由 API 可与 webman 保持一致 | 分组改为链式数组声明，不用闭包 |
| SP2 | 启动时用 Reflection 读取 AOT 类的 Attribute（`#[Get('/user/{id}')]`） | 二期开放注解路由 | 永久只用 `Config\Route::routes()` 注册 |
| SP3 | `Coroutine\Http\Server` 同端口 WS upgrade、多端口监听、SSE 分块写出 | server 包按原设计推进 | WS/SSE 改用 `Swoole\Http\Server` 进程模式，需要重估 D 阶段 |
| SP4 | 多个协程同时使用同一个 PDO 是否安全 | 结论决定连接池最小容量的计算方式 | 必须每协程独占连接，池是硬性前置 |
| SP5 | 基于 `Coroutine\Socket` 的 RESP 协议客户端连通 mysql80 同网络的 Redis | redis 包零扩展依赖 | 改用 ext redis，需同步 `ext-deps` 和 builder 镜像 |
| SP6 | 两件事：`project.yml` 的 `embedded-files` 打包第三方 vendor 后能否运行；纯接口包（`psr/log`、`psr/event-dispatcher`，只有接口没有实现代码）直接进 `sources` 编译能否通过 | 前者：log、console 可考虑薄封装现成库；后者：log、event 包直接 `implements` 对应的 PSR 接口 | 前者：全部自研（本文默认此结论）；后者：只保持方法签名一致，不依赖 psr/* 包 |

### 阶段 A：内核与 HTTP 主干（约 1.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| A0 | 全仓 | 编码风格基线（PSR-12）：根 `composer.json` 加 `friendsofphp/php-cs-fixer`（require-dev），配置规则集 `@PSR12` 加 `declare_strict_types`，对现有代码跑一遍修复并单独提交；根 `require` 里三个包的 `*` 改成明确约束 | `.php-cs-fixer.dist.php` + 修复后的现有代码 + `composer.json` | 风格修复单独成一次提交，不与功能改动混在一起；修复前后必须编译和回归结果一致 | `php-cs-fixer fix --dry-run` 零差异；`composer validate` 无警告；tpc 编译零报错；全部接口回归不变 | 无 |
| A1 | contracts | 修复依赖倒置：把 `Request`、`Response` 值对象从 kernel 下沉到 contracts；`MiddlewareInterface::handle` 改名为 `process`，签名 `(Request, callable $handler): Response`；新增 SessionHandler/Logger/Cache/EventDispatcher 接口 | `contracts/src/*` | 值对象全 readonly + 强类型；contracts 不得 import 任何第一方包；Logger、EventDispatcher 接口的方法签名与 PSR-3、PSR-14 保持一致 | 静态检查 contracts 的 use 语句只含 PHP 原生类 | 无 |
| A2 | http | `SwooleRequestAdapter`（Swoole 请求 → Request：method、path、query、post、headers、cookies、files、rawBody、clientIp）、`SwooleResponseWriter`（status/header/cookie/压缩后写出）、`MimeTypes`、`UploadedFile` | `http/src/*` + 集成测试 | Swoole 类型只出现在本包和 server 包 | 任意请求头/Cookie/上传文件往返无损 | A1 |
| A3 | server | 包骨架：`ServerManager`、`ListenConfig`、HTTP 监听器、SIGTERM 优雅停机（停 accept → 等在途协程排空 → 退出）；`Kernel::serve()` 改为装配 ServerManager | `server/src/*` + composer.json + 登记根 require | 回调对象由 kernel 注入，server 不认识路由和中间件 | 现有 7 个路由回归全绿；压测中 stop 不丢已接收的请求 | A2 |
| A4 | route | `RouteCollector`（add/any/get/post/put/patch/delete/head/options/group/resource/fallback/getRoutes）、`Route`（不可变：方法集、路径、名字、处理器、中间件）、`Dispatcher`（命中 / 405 带允许方法 / 未命中）、`UrlGenerator::route(name, params)` | `route/src/*` + 单测 | 路径语法与 webman 一致：`{id}`、`{id:\d+}`、可选段 `[/{name}]`；静态路由走精确索引，动态路由按注册顺序；正则在注册期编译 | 单测覆盖参数提取、正则约束、可选段、405、分组前缀、同名路由、5000 条路由下分发耗时 | A1 |
| A5 | kernel | `App` 管道（3.1 的 ①–⑩）、`MiddlewareChain`（洋葱）、`ControllerInvoker`（Request + 路由参数按序注入，按静态签名校验）、返回值归一化、`StaticFile`（public/ 直读 + 路径穿越防护 + 304）、`ExceptionHandler` | `kernel/src/*` + 集成测试 | 全局中间件表来自 `Config\Middleware::global()`；fallback 路由可挂中间件；404 默认不走中间件 | 全局 → 路由 → 方法中间件顺序断言；`../` 返回 404；控制器抛异常按 debug 开关输出 | A3, A4 |
| A6 | log | `Logger`（PSR-3 风格接口取自 contracts）、`StreamHandler`（stdout）、`FileHandler`（按日切割）、Line/JSON 格式化 | `log/src/*` | 常驻进程下文件句柄复用，协程内写入加协程锁 | 并发 100 协程写日志无交错断行 | A1 |
| A7 | config | `Repository::get('app.debug')`：按首段找到 app 层 `Config\*` 类，读取常量；`TYPEPHP_SKELETON_*` 环境变量覆盖集中在此处 | `config/src/*` | 类名到配置键的映射是一张静态表，不做类名拼接 | 未知键返回显式默认值并记 warning | A1 |
| A8 | cors | `CorsMiddleware` | `cors/src/*` | 配置驱动：origin 列表、credentials、methods、headers、max-age | 预检 204；非白名单 origin 无 Allow-Origin 头 | A1 |
| A9 | 全仓 | 迁移与回归：`Config\Route::map()` 改为 `Config\Route::routes(RouteCollector $r)`；现有控制器签名加路由参数；`RequestLogMiddleware` 改 `process`；`tests/run.php` 改为 PHPUnit；新增一个带 `{id}` 参数的示例接口 | 迁移后的 app/、config/、tests/ | 迁移只改形不改业务 | `php tests/run.php` 等价物全绿；builder 编译零报错；镜像启动后全部接口 curl 通过 | A1–A8 |

### 阶段 B：数据层（约 1.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| B1 | database | `Connection`（单条 PDO 连接）、`ConnectionPool`（min/max、协程 Channel 空闲队列、取用超时、断线重连）、`ConnectionFactory`（按 `Config\Database` profile 建连）、`Transaction`（commit/rollBack + 异常自动回滚） | `database/src/*` + 集成测试 | 现有 `Connection::$instances` 是每 worker 一个 PDO 缓存，协程并发下共用一条连接不安全，必须由池取代（以 SP4 结论为准）；DSN 固定 `charset=utf8mb4` | 200 协程并发查询无串包、无"Commands out of sync"；池耗尽时按超时抛异常而非死锁 | A5, A6, SP4 |
| B2 | database | SQL 执行日志与慢查询：通过 contracts 的 Logger 接口输出，带耗时与绑定参数 | `database/src/QueryLogger.php` | 不在 database 包里直接依赖 log 包的具体类 | 慢查询阈值可配置，日志可见 | B1 |
| B3 | orm | `QueryBuilder`：table/select/where/whereOr/whereIn/whereNotIn/whereNull/whereNotNull/between/join/groupBy/having/orderBy/limit/offset/insert/update/delete/increment/decrement/first/get/value/count/exists | `orm/src/Query/Builder.php` + 单测 | 值一律参数绑定，列名走白名单转义；每个方法显式返回类型，不使用 `__call` | 生成的 SQL 与绑定值逐条单测快照；注入用例被拒 | B1 |
| B4 | orm | `Model` 基类：静态 `query()/find/findOrFail/first/all/paginate/create/updateById/deleteById`，`fromRow(array): static`、`toRow(): array`；`Paginator`（数组出参：page/pageSize/total/pages/items） | `orm/src/Model.php`、`orm/src/Paginator.php` + 单测 | 属性显式声明为 typed property，不做属性魔术方法；模型属性名与列名一致，不做 snake/camel 自动转换；`static::` 依赖 late static binding | 每表一个模型类，CRUD + 分页单测全绿；tpc 编译零报错 | B3 |
| B5 | orm | 关联：belongsTo/hasOne/hasMany/belongsToMany，支持预加载 | `orm/src/Relations/*` | 关联方法在子类显式声明并返回 Relation 对象 | 预加载 SQL 条数断言（N+1 不出现） | B4 |
| B6 | schema | 把现有 `database` 包里的 `MetadataService` 迁到 `schema` 包，收敛为库/表/列/索引/引擎的读取 | `schema/src/*` | 兼容 MySQL 5.7/8.0 的 information_schema 差异 | 对 mysql80 输出与现状一致 | B1 |
| B7 | 全仓 | `docker/mysql80-init/02_cms.sql`（admin / admin_group / admin_permission / admin_log / request_log，utf8mb4_general_ci，不建外键），并写出对应模型 | init SQL + `app/Model/*` | SQL 不建外键 | 全新 compose up 后模型 CRUD 可用 | B4 |

### 阶段 C：配套组件（约 1.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| C1 | redis | RESP 客户端：连接、连接池、`command(string $name, array $args)` 通用入口 + 常用命令的显式方法 | `redis/src/*` + 集成测试 | 以 SP5 结论为准；不提供 `__call` 动态命令 | 与 mysql80 同 compose 网络内连 Redis 容器，常用命令往返 | SP5, A6 |
| C2 | cache | `Cache::store(name)`：get/set/has/delete/increment/decrement/forever；Array/File/Redis 三个存储 | `cache/src/*` | 存储实现 contracts 的 Cache 接口 | 三个存储行为一致性单测 | A1, C1 |
| C3 | session | `Session`（get/set/put/pull/forget/flush/all/regenerate/save）、`SessionManager`（Cookie 名、HttpOnly、Secure、SameSite、TTL）、`FileSessionHandler` | `session/src/*` | 文件读写加协程锁；Redis 存储由 redis 包实现 contracts 的 SessionHandler 接口 | 并发请求下会话不串；Session 固定 ID 攻击场景 regenerate 生效 | A2, A5, A6 |
| C4 | validation | `Validator::make($data, $rules, $messages)`；规则：required/nullable/int/string/bool/float/array/min/max/length/in/notIn/regex/email/url/ip/date/before/after/confirmed/different；`ValidationException` | `validation/src/*` + 单测 | 自定义规则用可调用规则类，不用捕获 `$this` 的闭包 | 规则逐条单测；422 响应结构断言 | A5 |
| C5 | event | `EventDispatcher`：`listen(事件类, 监听类)`、`dispatch(事件对象)`、`stopListen`（`dispatch` 签名对齐 PSR-14） | `event/src/*` | 事件是类型化类对象；监听类实现 `handle(Event $event)` | 监听顺序与停止传播断言 | A1 |
| C6 | rate-limiter | `RateLimiter::attempt/tooManyAttempts/hit/clear`；进程内计数实现；Redis 实现放在 redis 包 | `rate-limiter/src/*` | 窗口计数接口取自 contracts，存储可替换 | 阈值触发 429；窗口过期后自动恢复 | A5, C1 |
| C7 | captcha | SVG 图形验证码、算术验证码、校验（一次性使用） | `captcha/src/*` | 纯 PHP 生成 SVG，不依赖 GD | 图片可出、校验可过、重放被拒 | C2 |

### 阶段 D：通讯基建（约 1 周，C 可与 D 并行）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| D1 | server | `ConnectionInterface`、`ConnectionRegistry`：connectionId 分配、bindUid/bindGroup、sendToUid/sendToGroup/broadcast、断连自动摘除 | `server/src/Connection/*` + 单测 | 注册表操作在同一事件循环内，无需加锁 | 100 连接并发注册/广播无丢失；断连后 sendToUid 不报错 | A3, SP3 |
| D2 | server | WebSocket：同端口 `/ws` upgrade、帧收发、ping/pong 心跳、onOpen/onMessage/onClose | `server/src/Listener/WebSocket*` + echo 示例 | HTTP 路由与 WS 升级在同一监听器内按路径分流 | 回声测试通过；心跳超时断开；HTTP 接口不受影响 | D1 |
| D3 | server | 原生 TCP：accept 循环、`ProtocolInterface`、Line/LengthPrefix 两个内置协议 | `server/src/Listener/Tcp*`、`server/src/Protocol/*` + telnet 示例 | 解包缓冲区按连接独立 | 粘包、半包、超长包单测 | D1 |
| D4 | server | `TimerService`：tick/after、任务注册表、异常隔离、随 ServerManager 启停 | `server/src/Timer/*` + 单测 | 单个任务抛异常不影响其他任务 | 3 个 tick 并发，1 个抛异常，其余存活 | A3 |
| D5 | server | SSE：`/events` 监听、channel 订阅、心跳、复用 ConnectionRegistry 广播 | `server/src/Listener/Sse*` | 长连接写操作带超时，避免挂住协程 | 多客户端同时收到推送；HTTP/WS/TCP/SSE 四形态同进程 | D1 |

### 阶段 E：工程化（约 0.5 周）

| # | 包 | 任务 | 交付物 | 关键约束 | 验收 | 依赖 |
|---|---|---|---|---|---|---|
| E1 | console | 命令：serve / doctor / route:list / make:controller / make:model / make:middleware；argv 解析 | `console/src/*` | make:model 读取 schema 包生成带 typed property 的模型类；生成器只在开发期用，产物入库 | make:model 对 B7 的五张表生成可编译的模型 | B6, A5 |
| E2 | 全仓 | CI 六道门禁（见第六节）+ 包依赖方向检查脚本 | `.github/workflows/ci.yml` + 脚本 | 依赖检查按 3.3 的表逐包核对 use 语句 | 违反依赖方向的 PR 被拦下 | 全部包 |
| E3 | 全仓 | compose 启用 mysql57 + Redis，全部集成测试对两个 MySQL 版本各跑一遍 | compose 改动 + CI 矩阵 | 方言差异记在 `schema` 包内 | 双库全绿 | B1, C1 |
| E4 | 全仓 | 验收包：种子数据、示例接口清单、`docs/` 更新 | init SQL + 文档 | — | 全新环境按文档一条命令跑起来 | 全部包 |

### 阶段 F：应用层（组件之上的 CMS 业务，约 2.5 周）

这一阶段不再写框架能力，全部业务基于上面的包。任务内容沿用原拆解，只做两处调整：所有日志走 `log` 包、所有数据访问走 `orm` 包。

| # | 任务 | 用到的包 | 验收 | 依赖 |
|---|---|---|---|---|
| F1 | 登录：argon2id 密码散列、token 与过期、登录限速、验证码 | orm, session, rate-limiter, captcha, validation | 正确/错误密码、过期 token、停用账号、限速四类用例 | 阶段 C |
| F2 | 鉴权中间件 `AdminCheckMiddleware`（token 校验 + 权限点判定），挂 Admin 域路由中间件 | kernel, orm | 无 token 401、无权限 403 | F1 |
| F3 | 操作日志中间件 `AdminLogMiddleware` 落 admin_log；请求日志落 request_log | kernel, orm, log | Admin 域写操作全部留痕 | F2 |
| F4 | 控制器三域：`app/Controller/{Admin,Open,Web}`；Service 层规范 | — | 现有接口回归全绿 | F2 |
| F5 | 分类树基座（层级、排序、防环） | orm | 单测 | F4 |
| F6 | 内容模块：news / product / banner / video | orm, validation | CRUD 全链路 | F5 |
| F7 | 配置模块：config / seo / friendlink / lang / platform | orm, cache | CRUD 全链路 | F5 |
| F8 | 交互模块：message / feedback / joboffers（前台提交 + 后台管理） | orm, validation, event | 提交 → 列表 → 状态流转 | F5 |
| F9 | 文件上传：类型/大小白名单、`public/uploads/` 存储、文件记录表 | http, kernel(StaticFile), orm | 上传 → 外链可访问 → 删除 | F6 |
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

1. 目录齐全：`composer.json`、`src/`、`tests/`（PHPUnit，可独立运行）、`README.md`（职责、公开 API、边界）；`composer.json` 的 `autoload.psr-4` 按 PSR-4 映射到 `src/`，根 `require` 对该包不写 `*` 约束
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
   ▼
A1 contracts → A2 http → A3 server骨架 → A4 route → A5 kernel → A6 log / A7 config / A8 cors → A9 迁移回归
   ▼
B1 database池 → B2 → B3 QueryBuilder → B4 Model/Paginator → B5 关联 → B6 schema → B7 CMS 表与模型
   ▼                      ↖ 可并行
C1 redis → C2 cache → C6 rate-limiter        D1 Registry → D2 WebSocket → D3 TCP → D4 Timer → D5 SSE
C3 session / C4 validation / C5 event / C7 captcha
   ▼
E1 console / E2 CI / E3 双代联调 / E4 验收包
   ▼
F1 登录 → F2 鉴权 → F3 日志 → F4 三域 → F5 分类树 → F6–F10 业务模块
```

| 阶段 | 内容 | 预估（AI 辅助） | 出口标准 |
|---|---|---|---|
| 0 | 技术验证 | 0.5 周 | 6 个 spike 各有通过/不通过记录 |
| A | 内核与 HTTP 主干（9 个任务，8 个包） | 1.5 周 | 带路由参数的 HTTP 服务以二进制形态稳定运行，中间件管道顺序正确 |
| B | 数据层（7 个任务，3 个包） | 1.5 周 | 协程连接池 + ORM + 分页可用，并发查询无串包 |
| C | 配套组件（7 个任务，7 个包） | 1.5 周 | session/缓存/校验/限流/验证码各自单测与集成测试全绿 |
| D | 通讯基建（5 个任务） | 1 周 | HTTP/WS/TCP/SSE 四形态同进程运行 |
| E | 工程化（4 个任务） | 0.5 周 | 六道门禁全部自动执行，双代回归通过 |
| F | 应用层（10 个任务） | 2.5 周 | 登录到各业务模块的接口闭环 |
| **合计** | 19 个包 | **约 8.5 周** | |

与旧拆解（约 4 周）相比多出的时间来自：ORM 重写、redis/cache/session/validation/log 从无到有、以及阶段 0 的验证。

---

## 八、风险

| 风险 | 影响 | 应对 |
|---|---|---|
| SP2 不通过 | 永久没有注解路由，写路由比 webman 繁琐 | 可接受；可写 `route:list` 命令辅助核对 |
| SP3 不通过 | 阶段 D 需要改进程模型，工期至少 +1 周 | 阶段 0 最先验证；不通过则重新评估 D 阶段范围 |
| PDO 在协程下共享连接的行为不稳定 | B1 设计变更 | SP4 先行；池设计保留"每协程独占"的保守选项 |
| ORM 重写范围膨胀（关联、预加载、子查询、聚合） | 阶段 B 延期 | 第一版只做 B3–B5 列出的方法，其余按业务需要逐个加 |
| 19 个包的维护成本 | 每个包都要维护 composer.json、测试、README | 包内代码量过小（< 200 行且无独立扩展需求）时合并回相邻包，合并决定记录在本文 3.3 表 |
| TypePHP 版本升级引入新的不兼容项 | 全部包受影响 | 升级前跑六道门禁；版本锁定在 builder 镜像内 |

---

## 九、红线

### 9.1 官方规则（照 typephp-aot skill 第 3 节，每次写码前后自检）

**程序结构**

- [ ] 全局作用域只允许声明（namespace/use/常量/类型），可执行语句必须在函数或方法内
- [ ] bin 模式：全局唯一 `main()`，签名仅 `()` 或 `(int $argc, array $argv)`，返回 `void`
- [ ] 函数/方法内部禁止声明函数或具名类
- [ ] 所有源文件 UTF-8 编码

**禁用特性（编译期直接报错或语义不同）**

- [ ] 可变变量 `$$var`
- [ ] `extract()` / `get_defined_vars()`（AOT 代码内）
- [ ] `Closure::bind()` / `bindTo()` / `call()`
- [ ] 闭包/箭头函数按引用返回
- [ ] `declare(ticks=...)`、`declare(encoding)` 非 UTF-8、其他 declare 指令
- [ ] 闭包按引用捕获 Native Object / std 容器

**行为差异（能编译，语义要注意，按官方方式写）**

- [ ] `eval/require/include` 无调用者上下文；互操作只按"动态脚本返回 `static closure` + 显式传参"
- [ ] Generator 是 `FiberGenerator`：不写 `instanceof Generator`、不用 `ReflectionGenerator`、不按引用 yield
- [ ] native int 除零是 SIGFPE（需要 PHP 语义时用 `var int`）；有符号溢出不会升为 float
- [ ] `func_get_args()` 按固定形参计数；控制器参数注入不依赖它
- [ ] `switch` 非空 case 必须显式 `break/return`
- [ ] 固定类型属性未初始化是类型零值，`??` 依赖 uninitialized 的表达式可能不同
- [ ] 动态调用的引用参数必须显式 `std::ref()` / `toRef()`

### 9.2 项目补充（在官方规则之外，由本项目自己定）

1. 控制器、Service、ORM 不用 `__get/__set/__call/__callStatic`：它们不在禁用清单里，但属于动态回退，没有原生优化，且与静态签名校验冲突
2. SQL 一律 utf8mb4 + utf8mb4_general_ci，不建外键，值全部参数绑定
3. 每个任务合并前通过六道门禁（第六节）
