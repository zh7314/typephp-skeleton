# TypephpSkeleton 框架基础建设文档

> 版本：1.0（2026-11-30）
> 本文档由《TypephpSkeleton项目规划.md》与《CMS骨架任务拆解.md》合并而成，**phpMyAdmin 相关内容已全部移除**；合并后以本文为准。
> 参考工程：`D:\php_code_finsh\zx-webman-cms\webman-2.2.3`（webman 传统 CMS 骨架）
> 前置阅读：`docs/开发与组件规范.md`（〇 核心约束：AOT 编译优先）、`docs/Docker运行说明.md`。

---

## 一、TypePHP 关键认知（决定架构的前提）

| 特性 | 事实 | 对本项目的影响 |
|---|---|---|
| 编译模型 | PHP → C++17 → 原生机器码，无解释器/无字节码/无 JIT 预热 | 部署产物是原生二进制，目标机无需 PHP 环境（bin/ext 模式仅需 `libphpx.so`） |
| 三种构建模式 | `-m bin`（可执行，需 `main()`）/ `-m ext`（PHP 扩展 .so/.dll）/ `-m lib`（共享库） | 后端用 bin 模式做常驻服务；ext 模式仅灾备预案 |
| SAPI | bin 模式可选 `embed`（默认）/ `cli` / `fpm`，`--php-builder` 可从 php-src 构建私有静态运行时 | embed = 单二进制常驻进程；fpm = 传统 Nginx+FPM 兜底 |
| PHP 版本 | 8.4 / 8.5 ZTS，严格类型恒开（等价 strict_types=1，无弱类型强转） | 全部代码必须写严格类型，不能依赖弱类型行为 |
| 支持的扩展 | 内置 curl、openssl、pdo、mbstring 等，`ext-deps` 声明依赖；PECL 扩展需适配 | 数据库层用 **PDO (pdo_mysql)** |
| 类型系统 | 原生 `int/float/bool` 直映 C++ 标量；`bigInt/decimal/bigFloat`（GMP/libmpdec/MPFR）；强类型容器 `std::vector/map/orderedMap`（比 PHP 数组快约 10 倍） | 热点路径用强类型容器 |
| C++ 互操作 | `.stub.php` 声明 C++ API，PHP/C++ 双向调用 | 性能热点可下沉 C++ |
| Composer | `embedded-files: [vendor]` 打包进二进制，或依赖源码纳入 `sources` 编译 | 依赖越少越好，优先自研轻量组件 |
| ⚠️ 兼容性边界 | 只支持一个定义明确的 PHP 子集：全局作用域仅声明；bin 模式强制 `main()`；禁 `eval`；Nano 模式禁 require/include、匿名类；部分动态引用/反射/closure 不支持 | **最大技术约束**：从第一天起 CI 跑 `tpc` 编译校验（见《开发与组件规范》〇-B1） |
| Swoole 扩展 | 已实测：builder 镜像编译 Swoole 6.3.0 + bin/embed 产物加载 Swoole，`Co\run` + 协程 HTTP + PDO hook（SWOOLE_HOOK_ALL）全链路跑通（2026-11-30） | 协程常驻服务架构成立，Kernel::serve() 即此形态 |
| 成熟度/协议 | 活跃开发中（pre-1.0），GPL-3.0 开源免费商用 | 锁定版本、语言特性白名单化 |

> 结论：**架构哲学 = "用严格类型 PHP 写一个可被 AOT 编译的常驻后端"**。凡依赖 PHP 动态特性的写法（变量变量、动态 include 模板、eval）一律禁用。

---

## 二、总体架构与运行形态

### 2.1 运行形态：Docker 容器部署，单容器直接跑（已实测跑通）

| 阶段 | 基础镜像 | 做什么 |
|---|---|---|
| `frontend`（后置） | `node:20-alpine` | Vite 构建 React SPA → 产物进 `public/`（或 Nginx 容器托管） |
| `builder` | `typephp-skeleton/builder:0.1.0`（tinywan 底座 + Swoole 6.3.0） | `tpc project.yml` AOT 编译 → entrypoint 打包 dist/ 便携包（bin + lib/ + ext/ + php.ini + start.sh） |
| `runtime` | `ubuntu:22.04` | 只拷贝 dist/，`EXPOSE 8080`，`CMD serve`，无 PHP 解释器 |

> 实测细节与踩坑记录见 `docs/Docker运行说明.md`（apt 换源、project.yml LF、libphp 真实文件、BUILDER_IMAGE 等）。

### 2.2 技术栈

| 层 | 选型 | 说明 |
|---|---|---|
| 后端语言 | PHP 8.4（严格类型）+ TypePHP AOT（`tpc project.yml -O2`） | 恒开 strict 语义 |
| 常驻服务 | Swoole 协程 HTTP（`Coroutine\Http\Server` + `SWOOLE_HOOK_ALL`），WS/TCP/SSE 由 server 组件统一承载 | 见阶段 S |
| 数据库驱动 | PDO / pdo_mysql（`ext-deps` 声明），**不用 ORM**，自研轻量 TableGateway | utf8mb4 + utf8mb4_general_ci，MySQL 5.7/8.0 双代兼容 |
| 认证 | 自研：argon2id 密码散列 + token + 签名 cookie + RBAC | 对标 webman AdminCheck 模式 |
| 实时推送 | SSE（Server-Sent Events） | bin/embed 骨架下实现简单，覆盖进度推送/监控 |
| 前端 | React 18 + TypeScript + Vite + Ant Design 5 | 后台管理 SPA |
| 构建 | `tpc project.yml`（Docker builder 内编译）+ Vite（前端）+ Docker 多阶段 | CI：tests + tpc 编译校验双轨 |

### 2.3 架构图

```
┌──────────────────── Browser ────────────────────┐
│ React SPA：登录 / 后台管理（内容/配置/交互模块）/   │
│ 前台站点数据消费                                  │
└───────────┬─────────────────────────────────────┘
            │ REST /api + SSE /events + WebSocket /ws
┌───────────┴── TypePHP 原生二进制（bin/embed）─────┐
│ ServerManager（HTTP/WS/TCP/SSE 多监听器）          │
│ HttpKernel（路由 / 中间件管道 / 静态文件）           │
│ AuthService（登录、RBAC、操作日志）                 │
│ Connection（PDO 多 profile，5.7/8.0 双代）          │
│ Model 层（TableGateway）+ Service 层三域           │
│ TimerService（定时任务）/ ConnectionRegistry       │
└───────────┬──────────────────────────────────────┘
            │ pdo_mysql
     MySQL 8.0（主）/ 5.7（双代联调）
```

### 2.4 Docker 化交付（核心交付物）

- 镜像链：`typephp-skeleton/builder:0.1.0`（编译引擎）→ `typephp-skeleton/app:<semver>`（运行镜像）
- compose：`app` + `mysql80` + `skeleton-demo`（协程基线参照）+ `builder-glibc`（一次性编译服务）
- 开发工作流：改码 → `docker compose build app` → `up -d app`；本地单测 `php tests/run.php`
- 命令速查见 `docs/Docker运行说明.md`

---

## 三、现状盘点（骨架已有 vs 缺口）

| 能力 | webman-2.2.3 | TypePHP 骨架现状 | 缺口 |
|---|---|---|---|
| HTTP 常驻 | workerman 多进程 | ✅ Kernel::serve() Swoole 协程（bin/embed，已实测） | 无 |
| 路由 | 注解 #[RouteGroup]+#[Post] + route.php 兜底 | ✅ config/Route::map() 静态表 | 路由增多后需决策分组规范 |
| 中间件管道 | middleware.php + 注解挂载 | ⚠️ contracts 有 MiddlewareInterface，但 Router **未接管道**；RequestLogMiddleware 未生效 | 🔴 缺管道接入 |
| 静态文件 | static.php 配置开关 | ⚠️ 有 Response::file()，无静态路由分发 | 缺 /static/* 分发 |
| 控制器分层 | Admin/Open/Web 三域 | ⚠️ 零散 controller | 缺三域目录规范 |
| Service 层 | app/service/{Admin,Web} | ❌ 无 | 全缺 |
| Model 层 | Eloquent ORM | ❌ 无（不用 ORM） | 需自研轻量 Model |
| 认证 RBAC | AdminCheck(token+权限) | ❌ 无 | 全缺 |
| 操作日志 | AdminLog 中间件 | ⚠️ RequestLogMiddleware 类存在未接入 | 接入+落库 |
| 工具层 | util/GlobalCode/Msg/ResponseTrait | ⚠️ Response 内置 code/data 结构 | 补错误码表 |
| 数据库 | database.php + Eloquent | ✅ Connection（PDO 多 profile）+ mysql80 初始化 | admin/RBAC 种子表未建 |
| 双代联调 | 单库 | ⚠️ mysql57 在 compose 中已写好被注释 | 按需启用 |
| socket 基建 | workerman Connection/Protocol/Timer | ❌ 无（规划阶段 S） | WS/TCP/Timer/Registry 全缺 |
| CI | composer test | ⚠️ tests/run.php 自检脚本（手跑） | 无自动 CI 双轨 |
| 前端 | view/index 模板 | ❌ 无 | React+Vite+AntD（D3） |
| 会话/Cookie | session.php | ❌ 无 | 全缺 |

---

## 四、webman 概念 → TypePHP 对应物（映射表）

| webman-2.2.3 | TypePHP 对应物 | 说明 |
|---|---|---|
| `config/route.php` + 注解路由 | `config/Route::map()` 静态强类型表 | TypePHP 全局仅声明，注解扫描依赖反射受限 → **维持静态表**，按域分组：`'POST /api/admin/news/getList'` |
| `config/middleware.php` | `config/Middleware::global()` 类常量数组 | Router 构造时加载 |
| 控制器注解 `#[Middleware(...)]` | Route::map() 值扩展为 `[class, method, [middleware...]]` | 路由级中间件随路由表声明 |
| `app/middleware/*` | `app/middleware/*` | 实现 contracts\MiddlewareInterface：process(Request, callable): Response |
| `app/service/*` | `app/service/{Admin,Web,Open}/*` | 全静态方法 + 强类型参数 |
| `app/model/*`（Eloquent） | `app/model/*`（自研 TableGateway） | 每表一个类：静态 CRUD + 行数组返回；禁 ORM 动态特性 |
| `app/view/*` 模板 | JSON + React 渲染（后台 SPA + 前台消费） | TypePHP 禁动态 include → 不做服务端模板 |
| `support/` 助手函数 | 静态类（如 parameterCheck → `support/Validator`） | 全局函数受限，能力入类 |
| `util/GlobalCode/GlobalMsg` | `support/ResultCode.php` 常量表 + Response::ok/fail | 错误码枚举 |
| `process/` 自定义进程 | compose 独立 service 容器 | 定时/队列任务各起容器 |
| `windows.bat` | 不需要 | bin 产物跨平台由 builder 决定 |

---

## 五、任务拆解

### 阶段 A：骨架补齐（对标 webman 骨架，全部为框架层）

| # | 任务 | 锚点 | 交付物 | 验收标准 | 依赖 |
|---|---|---|---|---|---|
| A1 | **中间件管道接入 Router**：全局中间件 + 路由级中间件三段式（前/后/异常兜底） | config/middleware.php、注解 #[Middleware] | `config/Middleware.php`（全局表）+ Router 改造（路由值支持第三段中间件数组）+ MiddlewareInterface 接口固化 | `tests/run.php` 用例：全局+路由级中间件按序执行、短路返回、异常转 500 JSON | 无 |
| A2 | **静态文件分发**：`/static/**` 与 public 目录直读（含 MIME 表、路径穿越防护、304） | config/static.php | Kernel::handleRequest 增加静态分支 + MIME 常量表 | curl 取 /static/test/demo.html 返回正确 Content-Type；`../` 穿越返回 404 | 无 |
| A3 | **统一响应与错误码**：ResultCode 常量表 + Response::ok/fail 规范（沿用 code/data 结构） | util/GlobalCode、ResponseTrait | `support/ResultCode.php` + Response 扩展 | 全部现有路由迁移新规范；错误码单测 | 无 |
| A4 | **请求日志中间件落库**：接入 A1 管道，写 `typephp_test.request_log` | ApiLog/RequestLogMiddleware | RequestLogMiddleware 改造 + 建表 SQL | 任意请求后表中有 method/path/status/耗时/UA | A1、B1 |
| A5 | **跨域中间件**：CORS（OPTIONS 204、Allow-Origin 配置化） | CrossDomain | `app/middleware/CrossDomainMiddleware.php` | 预检请求 204，正常请求带 CORS 头 | A1 |
| A6 | **控制器三域目录规范**：app/controller/{Admin,Open,Web} 迁移现有 controller；Route::map 键名规范定稿 | app/controller/{Admin,Open,Web} | 目录迁移 + 规范文档增补路由/分层章节 | 现有接口回归全绿；规范文档可指导新模块 | 无 |
| A7 | **tpc 编译校验脚本化**：`php tests/run.php` + `builder-glibc` 容器编译双轨一键脚本 | 《开发与组件规范》G3/G5 | `.doubao/` 下脚本（或 composer script）+ README 说明 | 一条命令完成单测 + tpc 编译零报错 | 无 |

### 阶段 S：Server 基建组件（workerman 对标，基于 Swoole，先于 B 执行）

> 定位：把"HTTP 服务 + socket 通讯"做成第一方组件包 `typephp-skeleton/server`（vendor 布局、只依赖 contracts，见《开发与组件规范》D3），对标 workerman 的 Worker/Connection/Protocol/Timer 四大基建；运行底座是 Swoole 协程（`Coroutine\Http\Server` + `Coroutine\Socket`），AOT 编译为二进制运行。
> 执行位次：S1–S4 属于一切业务的前置基建，**插在阶段 A 与 B 之间执行**；S5–S9 可与 B/C 并行。

**workerman → Swoole/TypePHP 映射表**

| workerman 概念 | 本组件对应物 | 说明 |
|---|---|---|
| `Worker` 进程容器 | `ServerManager`（多监听器装配：http/ws/tcp 各一个 ListenConfig） | workerman 一进程一端口；Swoole 协程下单容器多协程，横向扩容靠容器副本 |
| `$worker->onConnect/onMessage/onClose` | `ConnectionHandlerInterface` 三回调（强类型签名） | 回调对象由 app 装配，组件只管生命周期 |
| `Connection`（TCP/WS 连接对象） | `ConnectionInterface` + Swoole 实现（Http 连接 / WS 帧 / `Coroutine\Socket`） | 统一 `getId/send/close/getMeta` |
| `Connection::$uid` / group 分组广播 | `ConnectionRegistry`（静态槽注册表：bind/bindUid/bindGroup/sendToUid/sendToGroup/broadcast） | 协程安全：注册表操作天然在同一事件循环内，无需加锁 |
| 协议类（`Worker::$protocol`） | `ProtocolInterface` + 内置 Line / LengthPrefix / Http / WebSocket 四实现 | TCP 解包策略注入 |
| `Timer::add` | `TimerService`（协程安全 tick/after + 任务注册表 + 异常隔离） | tick 回调抛异常不得杀死 worker 协程 |
| reload/SIGUSR1 热重启 | 优雅停机：SIGTERM 捕获 → 停止 accept → 等待协程排空 → exit | 容器场景热重启=重建容器，不做 worker 内 reload |
| `count` 多进程 | 单进程多协程（worker 数配置保留但默认 1） | ZTS+协程下多进程收益有限，后置 S8 再评估 |

| # | 任务 | 锚点 | 交付物 | 验收标准 | 依赖 |
|---|---|---|---|---|---|
| S1 | **server 组件包骨架**：`vendor/typephp-skeleton/server/`（composer.json + src + tests，登记进根 require），定义 `ServerManager` / `ListenConfig` / `ConnectionInterface` / `ConnectionHandlerInterface` / `ProtocolInterface`；`Kernel::serve()` 改为装配 ServerManager | workerman Worker / 规范 D3、P1-P7 | server 包 + kernel 改造 + Autoload/编译 sources 增补 | 现有 8080 全部路由经 server 包照常服务（回归全绿）；独立包 composer validate 过 | A6 |
| S2 | **HTTP 基建完善**：keepalive/超时/最大请求体等连接参数配置化（`Config\Server` 扩展 ListenConfig），SIGTERM 优雅停机，多端口监听支持 | workerman Worker 属性 | ListenConfig 字段集 + 信号处理 | 并发请求下 stop 不丢已接连接；8080+9502 双端口可同进程监听 | S1 |
| S3 | **ConnectionRegistry 连接注册表**：connectionId 分配、bindUid/bindGroup、sendToUid/sendToGroup/broadcast/close、断连自动摘除 | workerman Connection uid/group | `ConnectionRegistry`（静态槽）+ 单测 | 100 连接并发注册/广播无丢失；断开后 sendToUid 该连接被摘除 | S1 |
| S4 | **WebSocket 基建**：HTTP 同端口 upgrade 握手、frame 收发、心跳 ping/pong、onOpen/onMessage/onClose 生命周期 | workerman ws protocol | WS 监听器（`/ws` 路径升级）+ Echo 演示 | websocat 回声测试通过；心跳超时自动断开；HTTP 路由不受影响 | S2、S3 |
| S5 | **原生 TCP socket 基建**：`Coroutine\Socket` accept 循环 + ProtocolInterface 解包（Line/LengthPrefix 两内置实现） | workerman TCP + 协议层 | TCP 监听器 + 两个协议实现 + telnet echo demo | telnet 发包按协议回包；粘包/半包场景单测覆盖 | S3 |
| S6 | **TimerService 定时器**：tick/after 注册表 + 异常隔离 + 与 ServerManager 生命周期绑定 | workerman Timer | `TimerService` + 单测 | 3 个 tick 任务并发跑 10s，其中一个抛异常其余存活 | S1 |
| S7 | **SSE 基座迁入 server 组件**：复用 ConnectionRegistry 做频道广播（channel 订阅模型） | 技术栈 §2.2、E2 | SSE 监听器 + channel API | 多浏览器标签页同时收推送；HTTP/WS/SSE 三形态共存一进程 | S2、S3 |
| S8 | **多进程/守护评估**（后置可选）：ZTS 下 Swoole 多进程（Process 模块）或容器多副本方案验证与压测，产出决策记录 | workerman count | 决策文档（默认：容器多副本） | 有压测数据支撑结论 | S2 |
| S9 | **server 组件测试与示例集**：echo(ws+tcp)、chat 广播 demo、tests/run.php 增补断言 | 组件包规范 P7 | examples + 测试 | `php tests/run.php` 全绿 + builder tpc 编译零报错 | S4–S7 |

> TypePHP 红线同样适用（见第八节）：**禁止在回调里 require 动态文件**；连接元数据用强类型属性存储。

### 阶段 B：认证与 RBAC（CMS 主干前置）

| # | 任务 | 锚点 | 交付物 | 验收标准 | 依赖 |
|---|---|---|---|---|---|
| B1 | **CMS 基础表 SQL**：admin / admin_group / admin_permission / admin_log / request_log（utf8mb4_general_ci，禁外键，全量初始化脚本） | webman model 层 + 用户偏好 | `docker/mysql80-init/02_cms.sql` | 重建容器自动建表；5.7/8.0 双实例语法兼容 | 无 |
| B2 | **轻量 Model 层**：TableGateway 基类（静态 find/paginate/insert/update/delete）+ 5 个 CMS 模型 | webman app/model | `app/model/Admin.php` 等 + `app/model/support/TableGateway.php` | 单测覆盖 CRUD 与分页；tpc 编译通过 | B1 |
| B3 | **Service 层规范**：Admin/Login/AdminGroup/AdminPermission/AdminLog 五个 Service | webman app/service/Admin | `app/service/Admin/*` | 每个方法强类型签名 + 单测；无全局可执行语句 | B2 |
| B4 | **登录认证**：password_hash(argon2id) + token（admin 表 token/token_time 模式，与 webman 同构）+ 登录限速 | AdminCheck 逻辑 | LoginService + `POST /api/admin/login` | 正确/错误密码、过期 token、停用账号四类用例全过 | B2 |
| B5 | **鉴权中间件**：AdminCheckMiddleware（token 校验 + 权限点判定）挂 Admin 域 | app/middleware/AdminCheck | 中间件类 + Route::map Admin 域统一挂载 | 无 token 401 / 无权限 403 用例 | A1、B4 |
| B6 | **操作日志中间件**：AdminLogMiddleware 写 admin_log | app/middleware/AdminLog | 中间件类 | 登录后所有 Admin 域写操作落 admin_log | B5 |
| B7 | **验证码**：CaptchaService（图形验证码；确认 tpc/GD 可用性，不可用则降级算术验证码） | util/Captcha | CaptchaService + `/api/open/captcha` | 验证码图片可出、校验可过 | A3 |

### 阶段 C：CMS 业务模块（webman 24 个 controller 按优先级落地）

| # | 任务 | 锚点 | 交付物 | 验收标准 | 依赖 |
|---|---|---|---|---|---|
| C1 | **分类树基座**：通用 Category/树形结构 Service（NewsCate/ProductCate 等共用） | 各 CateService | CategoryTreeService + 惰性树/整树两种出参 | 单测：层级/排序/防环 | B2 |
| C2 | **内容四件套**：news / product / banner / video（.getList/getInfo/save/del/批量状态） | 对应 4 组 Controller+Service+Model | 4×(controller+service+model) + 路由表扩展 | CRUD 全链路 curl 回归 | B5、C1 |
| C3 | **配置类模块**：config / seo / friendlink / lang / platform | 对应 5 组 | 同上 | 同上 | B5 |
| C4 | **交互模块**：message / feedback / joboffers（前台提交 + 后台管理） | Web/MessageController 等 | Web 域提交接口 + Admin 域管理接口 | 前台提交→后台列表→处理状态流转 | B5、C1 |
| C5 | **文件上传**：FileService（public/uploads 存储、大小/类型白名单、文件记录表） | FileController+FileService | FileService + 静态托管配合 A2 | 上传→外链可访问→管理页删除 | A2、B5 |
| C6 | **下载中心**：download/downloadCate（含计数） | DownloadController | 同 C2 形态 | 同上 | C2 |
| C7 | **监控与请求日志管理页接口**：monitor（服务器状态聚合）/ request_log 分页 | MonitorController、RequestLogController | 2 组接口 | 数据与 docker stats / request_log 表一致 | A4 |

### 阶段 D：Open / Web 前台域

| # | 任务 | 锚点 | 交付物 | 验收标准 | 依赖 |
|---|---|---|---|---|---|
| D1 | **Open 域**：无鉴权对外接口 + 简易限流中间件（令牌桶，静态槽计数） | Open/IndexController | Open 域路由 + RateLimitMiddleware | 限流阈值触发 429 | A1 |
| D2 | **Web 域前台 API**：首页聚合（banner+news+product）/ 列表 / 详情，全部 JSON | Web/IndexController | Web 域接口 | 前台页面所需数据一次聚合返回 | C2 |
| D3 | **React 后台前端骨架**：Vite + React + TS + AntD5，登录页 + 布局 + 菜单树，对接 B5/C2 接口 | 技术栈 §2.2 | `web/` 目录 + Vite 构建进 public（或 Nginx 容器） | 登录→列表 CRUD 全流程可用 | B5、C2 |
| D4 | **SEO 友好路由**：Web 域伪静态路径（/news/{id}）映射静态路由表 | SeoController | 路由表生成脚本（build 期生成，非运行期反射） | curl 伪静态 URL 命中 | A6 |

### 阶段 E：工程化与联调收尾

| # | 任务 | 锚点 | 交付物 | 验收标准 | 依赖 |
|---|---|---|---|---|---|
| E1 | **双代联调**：compose 启用 mysql57，Connection profile 2 回归（5.7/8.0 SQL 方言差异表） | 双代兼容要求 | compose 改动 + 方言差异记录 | 同一套 CMS SQL 双库全绿 | B1 |
| ~~E2~~ | **SSE 基座**：已并入 **S7**（server 组件 SSE 监听器 + channel 广播） | — | 见 S7 | 见 S7 | — |
| E3 | **CI 双轨固化**：GitHub Actions（或本地一键）跑 tests + builder 内 tpc 编译 | 《开发与组件规范》G 门禁 | workflow 文件 | PR 红/绿反馈 < 10min | A7 |
| E4 | **CMS 骨架验收包**：种子数据完整 demo（1 套新闻+banner+商品演示数据） | — | init SQL 追加 | 全新 compose up 后 CMS 可直接演示 | C 阶段全量 |

---

## 六、执行顺序与工作量

```
A1→A2→A3（并行）→ A4/A5/A6 → A7
      ↓
S1→S2→S3→S4（基建主线，业务前置）
S5/S6（可与 B 并行）→ S7→S9
      ↓
B1→B2→B3→B4→B5→B6→B7
      ↓
C1→C2→C3→C4→C5→C6→C7   ←（C2/C3 可与 D3 前端并行）
      ↓
D1→D2→D3→D4 ＋ E1/E3/E4
```

| 阶段 | 内容 | 预估（AI 辅助） | 出口标准 |
|---|---|---|---|
| A | 骨架补齐（框架层 7 任务） | 0.5 周 | 中间件管道+静态文件+三域规范落地，tests 全绿 |
| S | Server 基建组件（9 任务，HTTP/WS/TCP/Timer/SSE） | 1 周 | HTTP/WS/TCP 三形态可同进程服务，Registry/Timer 单测全绿，tpc 编译零报错 |
| B | 认证 RBAC（7 任务） | 0.5 周 | 登录→鉴权→日志闭环，curl 回归通过 |
| C | CMS 业务模块（7 任务） | 1 周 | 24 个 webman controller 对应面覆盖核心 80% |
| D | 前台域+前端（4 任务） | 1 周 | React 后台可操作全模块 |
| E | 工程化（4 任务，E2 并入 S7） | 0.5 周 | CI 双轨红绿可见，双代回归通过 |
| **合计** | | **约 4.5 周** | |

---

## 七、风险与对策

| 风险 | 等级 | 对策 |
|---|---|---|
| **TypePHP 兼容性边界**（禁 eval、全局作用域仅声明、动态特性受限、pre-1.0） | 🔴 高 | 从第一天起 CI 强制 `tpc` 编译校验；语言特性白名单；锁定 TypePHP 版本；`tpc --dry` 快速预检 |
| Swoole 协程调度穿越 AOT native 栈帧的长期稳定性 | 🟡 中 | 已通过 spike 验证（协程 HTTP + PDO hook 跑通）；server 组件单测覆盖异常路径；异常时退多进程骨架（规划 §2.1 方案③） |
| 大 vendor 依赖嵌入复杂 | 🟡 中 | vendor 压到最少（自研轻量组件），第三方只选纯 PHP 无动态特性的，或纳入 sources 编译 |
| MySQL 5.7/8.0 元数据与语法差异 | 🟡 中 | Connection profile 分支 + CI 双实例回归（E1） |
| WS/TCP 长连接在容器环境的生命周期管理 | 🟡 中 | 优雅停机（S2）+ 心跳超时（S4）+ 容器健康检查 |
| 范围失控 | 🟢 低 | 严格按 A→S→B→C→D→E 顺序推进，S8 及以后可选任务不阻塞主线 |

---

## 八、TypePHP 兼容性红线（每个任务的通用验收项）

1. 全局作用域只允许声明，可执行代码必须在类静态方法/函数内（main.php 除外）
2. 禁 `eval` / 动态 include / `create_function` 式调用；变量变量不用
3. Model/Service/组件全静态方法 + 强类型参数返回值；数组键显式 string/int
4. 每个任务合并前必须过：`php tests/run.php` 全绿 + builder 容器 `tpc` 编译零报错（A7 脚本一键跑）
5. SQL 一律 utf8mb4 + utf8mb4_general_ci，**不建外键**，元数据值全参数化
6. 扩展依赖三处同步：`project.yml ext-deps` + builder 镜像 + composer.json（见《开发与组件规范》〇-B4）

> 一句话记忆：**先问"能不能编译"，再问"对不对"；解释器只是我们的编译器测试仪。**
