# TypePhpSkeleton

**用 TypePHP（Swoole 官方 PHP AOT 编译器）+ Swoole 搭一个可运行的 AOT 通用框架骨架，调用习惯对齐 webman。**
代码骨架参考 `webman-2.2.3`，编译底座复用 `docker-typephp-builder`（tinywan/typephp-builder）。

- 历史规划文档（phpMyAdmin 复刻）已归档，仅作参考：`docs/phpMyAdmin开发任务清单.md`
- **开发与组件规范（vendor/typephp-skeleton-core Composer 包标准 / TypePHP 编码铁律）：`docs/开发与组件规范.md`**
- **测试与压测手册（单测/冒烟/压测/优雅停机/门禁）：`docs/测试与压测手册.md`**
- 任务拆解与实施进展：`docs/TypephpSkeleton框架基础建设.md`
- TypePHP 兼容性边界：`../typephp/docs/zh-cn/INCOMPATIBLE_PHP_FEATURES.md`

---

## 目录结构（webman 风格 + vendor→vendor/typephp-skeleton-core 改造）

```
typephp-skeleton/              # 仓库根（编译产物同名）
├── app/                      # 业务层（webman 同构；目录用 StudlyCaps 以匹配 App\ 命名空间）
│   ├── Controller/           #   控制器：Server / Database / Table / Sql 域
│   ├── Middleware/           #   中间件
│   ├── Service/              #   业务服务
│   ├── Model/                #   数据模型（Admin.php 对应 typephp_test；Cms/ 下是真实 CMS 库）
│   └── Util/                 #   工具
├── config/                   # 配置层 —— ⚠️ 与 webman 的关键差异
│   ├── App.php               #   webman 的 config/*.php return 数组无法被
│   ├── Database.php          #   TypePHP 编译（全局作用域只允许声明），
│   ├── Server.php            #   故改为「类常量 + 静态方法」
│   └── Route.php             #   路由表："GET /path" => [Class, method]
├── vendor/typephp-skeleton-core/                      # ⚠️ vendor→vendor/typephp-skeleton-core：第一方组件库（原 vendor 位置）
│   ├── kernel/               #   HTTP 内核：Kernel/Router（Request/Response 已下沉 contracts）
│   ├── http/                 #   Swoole 请求适配 / 响应写出 / MimeTypes / UploadedFile
│   ├── database/             #   连接池 + PDO 门面 + SQL 日志/慢查询
│   ├── schema/               #   information_schema 读取器（版本能力感知：5.7 / 8.0 / 8.4 / 9.x）
│   └── contracts/            #   接口契约（MiddlewareInterface / UploadedFileInterface 等）
│   （每个 vendor/typephp-skeleton-core/* 自带 composer.json，可独立发布成 Composer 包；根 composer.json
│     以 path repository 引用，随时可拆包发版，发布后换回正常 vendor 依赖）
├── support/                  # 引导层（webman support 对应物）
│   ├── Autoload.php          #   零依赖 PSR-4 自动加载（仅开发期用；bin 模式静态编译无需）
│   └── App.php               #   dev 入口引导
├── main.php                  # TypePHP bin 模式入口：function main(int $argc, array $argv): void
├── start.php                 # 开发期入口（php -S 127.0.0.1:8080 start.php）
├── project.yml               # tpc 编译配置（bin 模式 / ext-deps / sources）
├── Dockerfile                # 多阶段：typephp-builder 引擎内编译 → 极简 alpine 运行镜像
├── docker-compose.yml        # builder-glibc + app + skeleton-demo + mysql80（builder-static / mysql57 为注释态）
├── support/SelfCheck.php     # 自检断言（run.php 与 PHPUnit 共用）
└── tests/run.php             # 骨架自检入口（php tests/run.php）
```

## TypePHP 兼容性设计要点（骨架已内置）

| webman 惯例 | 本骨架做法 | 原因 |
|---|---|---|
| `config/*.php` return 数组 | `Config\Xxx` 类常量 + 静态方法 | bin 模式全局作用域禁止可执行语句 |
| `start.php` require autoload | dev 专用，不进 tpc sources | require 动态加载受限 |
| Composer vendor 运行时加载 | `vendor/typephp-skeleton-core/` 第一方包直接进 sources 编译；第三方依赖尽量归零 | embedded-files 打包限制多、体积大 |
| 弱类型随处可用 | 全量 `declare(strict_types=1)` + 属性强类型 + readonly | TypePHP 恒开严格类型，native 类型直映 C++ |

## 常用命令

```bash
# 骨架自检（开发期，普通 PHP 8.4 CLI）
php tests/run.php

# 开发期跑 HTTP（PHP 内置服务器）
php -S 127.0.0.1:8080 start.php

# 起 MySQL 8.0 联调实例（mysql57 服务为注释态，需要时在 docker-compose.yml 取消注释）
docker compose up -d mysql80

# Swoole 协程 Demo（M0 spike 基线：协程 HTTP + PDO hook + 并发验证）
docker compose up -d swoole-demo
curl http://localhost:9501/            # 环境信息
curl http://localhost:9501/ping        # 协程 sleep 计时
curl http://localhost:9501/db          # PDO 协程查询 mysql80（SWOOLE_HOOK_ALL）
curl http://localhost:9501/concurrent  # 10 协程并发 SELECT SLEEP(0.5)，应 ~500ms

# AOT 编译（方式一：builder 引擎容器，产物落 dist/）
docker compose run --rm builder-glibc
#   注：builder-static（Alpine Musl 全静态）在 docker-compose.yml 中为注释态，启用后才可用

# AOT 编译 + 运行镜像（方式二：多阶段构建，直接出可运行容器）
docker compose build app
docker compose up app        # http://localhost:8080

# 镜像环境自检
docker run --rm tinywan/typephp-builder:alpine doctor
```

## 测试接口（联调冒烟）

三个接口由 `app/Controller/TestController.php` 提供，用于验证「AOT 二进制 → 路由 → 控制器 → 响应」整条链路。
容器形态（`docker compose up app`，端口 8080）与开发形态（`php -S 127.0.0.1:8080 start.php`）路径一致。

| 接口 | 用途 | 依赖 | 实测响应 |
|---|---|---|---|
| `GET /api/test/random` | 纯计算链路：路由命中 → 控制器 → JSON 响应，不碰 IO | 无 | `{"code":0,"data":{"random":804950,"min":0,"max":999999}}` |
| `GET /api/test/admin` | 数据链路：PDO → mysql80 → 随机取一条 `typephp_test.admin` | mysql80 + 种子 SQL | `{"code":0,"data":{"admin":{"id":8,"username":"dba_sun","role":"operator","created_at":"2026-11-25 11:11:11"}}}` |
| `GET /api/test/static` | 静态文件链路：从 `public/` 直读文件并带 `Content-Type` 返回 | `public/test/demo.html` | `200` + HTML 页面（非 JSON） |
| `GET/POST /api/test/echo` | 请求无损回显：method/path/query/post/headers/cookies/client_ip/rawBody 长度与 sha1/files 元信息，同时下发 `X-Echo-Server` 与 `Set-Cookie` | 无 | 见下方「请求往返验证」 |
| `POST /api/test/upload` | 上传落盘：multipart 字段 `file` → `runtime/uploads/<name>`，回报 size 与 sha1 | 无 | `{"saved_to":"runtime/uploads/x.txt","size":38,"sha1":"09c09e…"}` |
| `GET /api/test/log?msg=&level=` | 日志落盘（A6）：写一条到 `runtime/logs/app-*.log`，回报目录与缓冲阈值 | 无 | `{"logged":true,"level":"info","message":"probe","flush_bytes":8192}` |
| `GET /api/test/config?key=app.debug` | 配置读取（A7）：经 `Repository` 取值，回报类型、环境变量名、已注册键数 | 无 | `{"key":"app.debug","found":true,"value":false,"type":"boolean","registered":38}` |
| `GET /api/test/slow-sql?ms=150` | 慢查询验证（B2）：跑 `SELECT SLEEP(:seconds)`，超过 `database.slow_query_ms` 即写 `sql` channel | mysql80 | `{"requested_ms":150,"elapsed_ms":160.33,"slow_threshold_ms":100}` + `sql.WARNING: slow sql ...` |
| `GET /api/server/database/{id:\d+}` | 路径参数 → 形参 `int $id` → Repository 取 server profile（不含 password） | 无 | `{"id":2,"id_type":"integer","server":{...},"default":false}`；不存在 → 404 |
| `GET /api/test/model?pageSize=3` | 模型分页（B4）：`App\Model\Admin::paginate()`，走 LSB → Builder → 连接池 → MySQL | mysql80 | `{"orm":"Model::paginate","table":"typephp_test.admin","page":{"page":1,"pageSize":3,"total":16,"pages":6,"items":[...]}}` |
| `GET /api/test/aot` | AOT 兼容探针（12 项必要 + 4 项快照）：同一段代码编进二进制后执行，专抓「Zend 通过 / AOT 走样」 | 无 | `{"summary":{"ok":true,"required":12,"required_failed":0,...}}` |
| `GET /api/server/tables?db=typephp_test` | 表列表（B6）：引擎 / 行数估算 / 排序规则 / 注释，行数已归一化成 int | mysql80 | `{"database":"typephp_test","tables":[{"name":"admin","engine":"InnoDB","rows":16,...}]}` |
| `GET /api/server/table/{db}/{table}` | 单表详情（B6）：概要 + 列 + 索引（按名聚合，函数索引渲染成 `((expr))`，5.7 的 `visible` 为 null） | mysql80 | `{"info":{"engine":"InnoDB","auto_increment":91},"columns":[5 列],"indexes":[2 个]}`；表不存在 → 404 |
| `GET /api/test/cms?page=1&pageSize=5` | 跨库 CMS 模型（B7）：`typephp_cms.news` 分页 + `news→news_cate` 关联 + 权限菜单树根数 | mysql80（已含 `typephp_cms`） | `{"table":"typephp_cms.news","page":{"total":24,"pages":5,...},"first_news_cate":{"name":"公司动态"},"permission_roots":3}` |
| `GET /api/cms/news?cate=&keyword=&isShow=&platform=&lang=&page=&pageSize=&sortBy=&sortDir=` | 后台新闻列表（B8）：筛选 + 关键字（`title OR short_title` 带括号）+ 排序白名单 + 列裁剪 | mysql80 | `{"table":"typephp_cms.news","sortable":[...],"page":{"total":6,"pages":3,"items":[{"title":...,"create_at":...}]}}`；`sortBy=evil` → 400 |
| `GET /api/cms/news/{id}` | 新闻详情（B8）：整行 + `cate` 摊平；不存在 → 404 | mysql80 | `{"news":{"id":1,"content":"<p>…</p>","cate":{"name":"公司动态"}}}` |
| `GET /api/cms/cate/tree` | 分类树（B8）：`parent_id` 自引用递归，每节点带 `children` | mysql80 | `{"tree":[{"id":1,"name":"集团新闻","children":[{"id":6,"name":"公司动态","children":[]}]}]}` |
| `POST /api/cms/news` | 新增（B9）：JSON 或表单体；校验必填 / 长度 / 分类存在 / 枚举 / 时间格式 | mysql80 | `201` + `{"news":{"id":46,"title":...,"count":0,"platform":"PC"}}`；`title` 超 100 字 → 400 |
| `PUT /api/cms/news/{id}` | 编辑（B9）：只更新传入字段，未传字段保持不变 | mysql80 | `{"news":{"title":"…改","update_at":"…"}}`；未知字段 → 400；不存在 → 404 |
| `DELETE /api/cms/news/{id}` | 删除（B9）：幂等语义——重复删除 404 | mysql80 | `{"deleted":true,"id":46}` |

```bash
curl http://localhost:8080/api/test/random   # 随机数
curl http://localhost:8080/api/test/admin    # admin 表随机一条
curl http://localhost:8080/api/test/static   # 静态文件 demo.html
```

`/api/test/random` 与 `/api/test/static` 无外部依赖，是每次编译/部署后的最小冒烟组合；
`/api/test/admin` 额外验证协程下的 PDO 与字符集（返回中文不乱码即说明 `utf8mb4` 链路正常）。
种子 `docker/mysql80-init/01_admin.sql` 内置 16 个账号：super ×2、operator ×6、auditor ×4、viewer ×4，
`INSERT IGNORE` + username 唯一键保证可重复执行。

**排障：`/api/test/admin` 返回 500 且 body 含 `Unknown database 'typephp_test'`**
说明 mysql80 的初始化 SQL 没执行。`docker/mysql80-init/` 已挂到 `/docker-entrypoint-initdb.d`，但该目录
**只在数据卷为空时执行**；若 `mysql80-data` 卷早于 SQL 文件创建，需手动补一次：

```bash
Get-Content ./docker/mysql80-init/01_admin.sql -Raw | docker exec -i typephp-skeleton-mysql80 sh -lc 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"'
# 或彻底重来（会清空数据）：docker compose down -v && docker compose up -d mysql80
```

## HTTP 层（A2）

`vendor/typephp-skeleton-core/http` 是 **Swoole 类型唯一允许出现的两个边界之一**（另一个是 server 包），其余代码只认 contracts 的 `Request`/`Response`。

| 类 | 职责 |
|---|---|
| `SwooleRequestAdapter` | `\Swoole\Http\Request` → `Contracts\Request`：method / path / query / post / headers（键统一小写）/ cookies / files / rawBody / clientIp |
| `SwooleResponseWriter` | `Contracts\Response` → `\Swoole\Http\Response`：状态码、响应头、长度交给 Swoole 自动补、gzip 协商、Cookie 下发 |
| `MimeTypes` | 扩展名 → MIME 静态表；`withCharset()` 只给文本类加 `charset=utf-8`；`isCompressible()` 是压缩白名单 |
| `UploadedFile` | `Contracts\UploadedFileInterface` 实现，`moveTo()` 自动建目录、优先 `rename()`（Swoole 的临时文件 `is_uploaded_file()` 恒 false） |

`contracts` 侧同步新增 `UploadedFileInterface`，`Request` 增加 `files` 属性与 `file()/hasFiles()/files()` 访问器（构造参数追加在末尾，旧调用不受影响）。嵌套参数压平成 `tags[0]`、`filter[role]` 这类字符串键，不丢信息。

### 请求往返验证（容器内实测）

```bash
# 头 + Cookie + 嵌套 query
curl -g "http://127.0.0.1:8080/api/test/echo?q=a&tags[]=x&tags[]=y" \
     -H "X-Trace-Id: abc123" -H "X-Custom: custom-value" -b "sid=S123; theme=dark"
#  → headers 全部小写回显（x-trace-id / x-custom）、cookies={"sid":"S123","theme":"dark"}、
#    query={"q":"a","tags[0]":"x","tags[1]":"y"}、client_ip=172.18.0.1

# rawBody：POST JSON，服务端 sha1 与本地一致
curl -X POST "http://127.0.0.1:8080/api/test/echo" -H "Content-Type: application/json" -d '{"a":1,"b":"中文"}'
#  → body_length=20，body_sha1=9c01803d09c9f4baea2fbb485a58a2aca4f6790b（与本地 sha1 相同）

# 上传：multipart 落盘，sha1 与本地一致
curl -F "file=@probe.txt" "http://127.0.0.1:8080/api/test/upload"
#  → saved_to=runtime/uploads/probe.txt，size/sha1 均与源文件一致

# gzip：1750B JSON → 235B，Content-Encoding: gzip + Vary: Accept-Encoding
curl --compressed -D - -o /dev/null "http://127.0.0.1:8080/api/test/echo?pad=$(python -c 'print("x"*1500)')"
```

gzip 由 `Config\Server::HTTP_COMPRESSION` 开关控制，命中条件：状态 200–299、体积 ≥ 1024B、客户端接受 gzip、
类型在 `MimeTypes::isCompressible()` 白名单内、且未自带 `Content-Encoding`。`zlib` 已加入 `project.yml` 的 `ext-deps`。

**不要自己写 `Content-Length`**（已踩过）：`Swoole\Http\Response::end($body)` 会按实际长度自动补这个头；
一旦响应同时带 `Content-Encoding`/客户端带 `Accept-Encoding`，再手动设置它会被 Swoole 忽略并给**每个请求**
打一条 `WARNING Context::build_header() (ERRNO 7105)`，压测时日志直接刷屏。现在 `SwooleResponseWriter::write()`
遍历 headers 时跳过 `content-length`（用 `continue`，不用 `unset()`），压缩后长度也自动正确。

**已知限制**：`Response::headers` 是 `array<string,string>`，一条响应只能带一个 `Set-Cookie`；多条 Cookie 请用
`SwooleResponseWriter::cookie($res, ...)`（Swoole 的 `cookie()` 会正确拼接多条 `Set-Cookie`）。

上传落盘目录 `runtime/uploads/` 需要可写；容器内 `runtime` 由镜像 `WORKDIR` 创建，`dist/` 便携包运行时需保证同目录可写。

## 服务生命周期（A3）

`vendor/typephp-skeleton-core/server` 接管监听与停机，kernel 退化为「装配 + 路由」。

| 类 | 职责 |
|---|---|
| `ListenConfig` | 不可变监听配置（host/port/maxConn/backlog/maxIdleTime/maxCoroutine/gracefulTimeout/drainFlagFile），`fromConfig()` 读 `Config\Server`，`toServerSettings()` 直接喂 `Server::set()`，`isValid()` 做配置自检 |
| `HttpServer` | 协程 HTTP 监听器：造 `Coroutine\Http\Server`、挂请求回调、维护在途计数、执行 drain |
| `InFlight` | 在途请求计数 + draining 标记 + `waitUntilIdle(timeout, sleep)` |
| `DrainTrigger` | 轮询排水标记文件，出现即触发 drain |
| `ServerManager` | 生命周期门面：配置自检 → 建监听器 → 起事件循环 |

server 不认识路由和中间件，只认 `Contracts\HttpHandlerInterface::handle(Request): Response`；
kernel 的 `RouterHandler` 实现它。新增接口一律加在 contracts，server 侧不用改。

### 优雅停机链路（AOT 特有，与常规 Swoole 不同）

```
docker stop → SIGTERM → entrypoint.sh（PID 1，shell 能可靠捕获）
           → touch runtime/drain.flag
           → 服务端 50ms 协程轮询发现标记 → 新请求返回 503 + Connection: close
           → 等在途请求排空（上限 Config\Server::GRACEFUL_TIMEOUT = 10s）
           → $server->shutdown() → 事件循环退出 → 进程 exit 0
```

`docker-compose.yml` 里 app 服务配了 `stop_grace_period: 15s`（必须大于 graceful_timeout）。

实测（1.5s 慢请求，跑到 400ms 时 `docker stop`）：

```
[entrypoint] signal received -> drain (flag: ./runtime/drain.flag)
shutdown: draining (inflight=1)
shutdown: drained (inflight=0)
```
curl 退出码 0、`200`、body `{"requested_ms":1500,"slept_ms":1498}`；`docker stop` 耗时 1.41s；容器 `exit 0`。
改造前同一测试是 curl exit 52（空响应）、`exit 255`、请求被掐断。

### 三个必须记住的 AOT 坑（都是实测撞出来的）

| 坑 | 现象 | 结论 |
|---|---|---|
| `Swoole\Process::signal(SIGTERM, cb)` | 返回 `true`，但回调**永不执行**；SIGTERM 直接把进程杀掉（`exit 255`，日志无 drain 记录） | AOT 二进制里不能用 Swoole 信号 API |
| `Swoole\Timer::tick()` | 进程启动后约 1 秒**静默退出 255**，没有任何错误输出，容器陷入 crash loop | 用协程 `while + Coroutine::sleep` 轮询替代 |
| `pcntl_signal()` | 官方 `COMPILATION_MODES.md` 推荐 bin 模式用它，但 dist 里**没有 `pcntl.so`**（只静态编进 builder 的 PHP） | dist 运行期不可用，只能走 entrypoint 标记文件 |

还有一个算术坑：`$ms / 1000` 在 native int 语义下是**整除**（300/1000 = 0），`Co::sleep` 直接返回 0ms。
必须写 `(float) $ms / 1000.0`。

## 路由层（A4）

`vendor/typephp-skeleton-core/route` 取代了原来的「`"METHOD /path" => handler` 哈希表」，`Kernel\Router` 变成薄封装，
对外 API 不变（`Router::make()` / `dispatch()` / `all()`，新增 `routes()` 与 `collector()`）。

**A9 起路由表改为声明式注册**（原来是 `Config\Route::map()` 返回数组）：

```php
// config/Route.php
public static function routes(RouteCollector $routes): void
{
    $routes->get('/', [IndexController::class, 'index']);
    $routes->add(['GET', 'POST'], '/api/test/echo', [TestController::class, 'echoRequest']); // 多方法一条搞定
    $routes->get('/api/server/database/{id:\d+}', [StatusController::class, 'database']);   // 路径参数
}
```

`Router::make()` 内部走 `Router::fromCollector()`；`fromRoutes([...])` 仍保留给测试与旧写法，两者等价。

| 组件 | 职责 |
|---|---|
| `RouteCompiler` | 模板 → 正则 + 变量表，注册期编译一次；`{id}`、`{id:\d+}`、可选段 `[/{x}]`（可嵌套） |
| `Route` | 不可变路由：方法集、路径、处理器、名字、中间件、编译产物 |
| `RouteCollector` | `add/get/post/put/patch/delete/head/options/any/group/resource/fallback` |
| `Dispatcher` | 静态索引 → 动态路由 → 405（带 `Allow`）→ fallback/404；`HEAD` 回落 `GET` |
| `UrlGenerator` | 具名路由反查：`route('user.show', ['id' => 7])`，可选段缺参自动省略 |

```powershell
# 405 带 Allow 头（以前一律 404）
& curl.exe -s -D - -o NUL -X POST http://127.0.0.1:8080/doctor | Select-String 'HTTP/|Allow'
#  → HTTP/1.1 405 Method Not Allowed
#  → Allow: GET, HEAD
```

**性能坑（已修，务必别退回去）**：初版动态路由是「按注册顺序线性 `preg_match` 扫全表」，
5000 条路由下最坏一次分发 **28.1 ms**（≈36 QPS）。现在按**首个静态段分桶**（`/user/{id}` → 桶 `user`，
首段是变量的进通配桶、按下标归并保序），同一场景降到 **1.03 µs**，静态路由 0.40 µs。压测 random c=100 88,528 rps 无回归。

细节与 5 条偏离见 [`docs/TypephpSkeleton框架基础建设.md` §10.6](docs/TypephpSkeleton框架基础建设.md)。

## App 管道（A5）

`Kernel\App` 是组合根，`RouterHandler` 现在包的是它。请求按固定十步走：

```
① 静态文件（public/ 命中直出，带 ETag/304/穿越防护）
② 路由前中间件（config/Middleware.php::preRouting()，A8 起：CORS 预检在这里短路）
③ 路由匹配 → 未命中 fallback/404；方法不符 405（带 Allow）
④ 全局中间件（config/Middleware.php::global()）
⑤ 控制器中间件 → ⑥ 路由中间件 → ⑦ 方法中间件（洋葱，先入后出）
⑧ ControllerInvoker：Request + 路由参数按形参名注入并按类型转换
⑨ 返回值归一化：Response 原样 / array → JSON / string → HTML
⑩ 异常统一走 ExceptionHandler（按 Config\App::DEBUG 决定是否暴露细节）
```

**为什么会有 ② 这个「路由前」阶段**：405/404 是在 ③ 直接返回的，不经过 ④ 之后任何中间件。
CORS 预检是 `OPTIONS`，而路由表里没有 OPTIONS 方法 → 必然 405；若 CORS 挂在全局中间件上，
预检永远拿不到 204（实测就是这样，见「跨域（A8）」）。所以给了个「早于路由」的正式挂载点，
它的末环是 `Kernel\RoutingCore`（指向 `App::route()`）。没有这类中间件时不建链，常规请求零额外分配。

```powershell
# 参数注入（{id:\d+} + 可选段）
& curl.exe -s http://127.0.0.1:8080/api/test/param/42
#  → {"code":0,"data":{"id":42,"id_type":"integer","name":"anonymous",...}}
& curl.exe -s http://127.0.0.1:8080/api/test/param/43/bob      # name=bob
& curl.exe -s -o NUL -w "%{http_code}`n" http://127.0.0.1:8080/api/test/param/abc   # 404（正则约束不匹配）

# 静态文件直出 + 304
& curl.exe -s -D - -o NUL http://127.0.0.1:8080/test/demo.html | Select-String 'ETag'
& curl.exe -s -o NUL -w "%{http_code}`n" -H 'If-None-Match: W/"615-1796091527"' http://127.0.0.1:8080/test/demo.html   # 304
```

**性能代价（A/B 实测，c=100 的 random）**：直连 `Router::dispatch` 峰值 80.7k rps；初版 App 管道 + 全局中间件降到
37.7k（−35%，其中一半是 `RequestLogMiddleware` 每请求 `error_log` 到 stderr，`DEBUG=true` 时更惨到 33.3k）；
补两处优化后回升到 **58–63k（−22%）**：

1. `StaticFile` 先判「末段有没有扩展名」，让 `/api/*` 这种请求省掉一次 `realpath` + `stat`（代价：无扩展名的静态文件要显式注册路由）；
2. `ControllerInvoker` 对 `(Request)` 签名走快路径，`MiddlewareChain` 单层时不再分配 `NextHandler`。

所以 **`Config\App::DEBUG` 默认改成了 `false`**——需要请求日志时手动改回 `true`。

## 跨域（A8）

`vendor/typephp-skeleton-core/cors`，挂在 `Config\Middleware::preRouting()`（路由之前），配置在 `config/Cors.php`。

| 规则 | 行为 |
|---|---|
| 无 `Origin` 头（同源/curl/健康检查） | 直接放行，**不产生任何 CORS 头**，零开销 |
| 预检（`OPTIONS` + `Access-Control-Request-Method`） | 回 **204**，不进路由 |
| 白名单命中 | `Allow-Origin` 回显 origin（或 `*`，见下）；`Vary: Origin` 必带 |
| 白名单未命中 | 实际请求照常 200 但**不下发** `Allow-Origin`；预检 204 只带 `Vary`（浏览器拦，服务端不暴露策略） |
| `CREDENTIALS = true` | `Allow-Origin` **强制回显**具体 origin（`*` 与凭据互斥），并补 `Allow-Credentials: true` |
| `Vary` 已存在 | 按 token 去重合并，不覆盖（否则缓存会串站） |

**origin 白名单写法**（`Config\Cors::ORIGINS`）：

| 写法 | 含义 |
|---|---|
| `*` | 任意站点（不带凭据时回 `*`） |
| `https://admin.example.com` | 精确匹配（大小写不敏感） |
| `*.example.com` | 任意子域，协议不限；**`evil-example.com` 不命中**，裸域也不命中 |
| `https://*.example.com` | 指定协议的子域 |

**实测**（默认 `['*']`）：

```powershell
# 实际请求 → Allow-Origin: *
& curl.exe -s -D - -o NUL -H "Origin: https://anything.example" http://127.0.0.1:8080/api/test/random | Select-String 'Access-Control|Vary'
# 预检 → 204 + Allow-Methods / Allow-Headers / Max-Age
& curl.exe -s -D - -o NUL -X OPTIONS -H "Origin: https://anything.example" -H "Access-Control-Request-Method: POST" http://127.0.0.1:8080/api/test/echo | Select-String 'HTTP/|Access-Control'
# 404 也带 CORS 头（因为挂在路由前阶段）
& curl.exe -s -D - -o NUL -H "Origin: https://anything.example" http://127.0.0.1:8080/api/no/such/route | Select-String 'HTTP/|Access-Control'
```

白名单模式用环境变量验（不用改代码）：

```powershell
docker run -d --name corsprobe --network typephp-skeleton_default -p 8081:8080 `
  -e 'TYPEPHP_SKELETON_CORS_ORIGINS=["https://a.example","https://*.example.com"]' typephp-skeleton/app:0.1.0
# https://a.example      → Allow-Origin: https://a.example
# https://x.example.com  → Allow-Origin: https://x.example.com
# https://evil.example.org      → 无 Allow-Origin
# https://evil.example.org 预检 → 204 + 仅 Vary
```

**注意**：`Cors` 中间件只补头、不拦请求。真正的访问控制仍靠鉴权中间件——
CORS 是浏览器的规则，不是服务端的权限。

## 配置（A7）

两层命名，别混淆：

| 名字 | 是什么 |
|---|---|
| `Config\App` / `Config\Server` / `Config\Database` / `Config\Log` | 应用配置类，全是 `public const`（bin 模式不能 `return [...]`） |
| `TypePhpSkeleton\Config\Repository` | 读取引擎：`dot.key` → 常量值 → 环境变量覆盖 → 缓存 |

```php
use TypePhpSkeleton\Config\Repository;

Repository::get('server.listen_port');          // 8080
Repository::get('app.debug', false);            // 未知键返回默认值，不抛异常
Repository::envName('app.debug');               // TYPEPHP_SKELETON_APP_DEBUG
Repository::misses();                           // 本进程查过的未知键（排查用）
```

**为什么是一张静态表（`Registry`）而不是 `new ('Config\\' . ucfirst($seg))`**：TypePHP 只认编译期可静态解析的类名，
动态拼出来的类名编译器看不见、会漏编。所以映射写成字面量表 + 箭头函数直接读常量，常量在编译期折叠成字面量，
运行时零反射零拼接。

**环境变量覆盖**（`TYPEPHP_SKELETON_<KEY>`，键里的 `.`/`-` 变 `_` 再大写）：

| 环境变量 | 效果 |
|---|---|
| `TYPEPHP_SKELETON_APP_DEBUG=1` | `bool` 认 `1/true/on/yes/y` 与 `0/false/off/no/n`；其他写法保留原值，不瞎猜 |
| `TYPEPHP_SKELETON_SERVER_MAX_CONN=8192` | 数字挡位按原值类型转换，非数字保留原值 |
| `TYPEPHP_SKELETON_DATABASE_SERVERS='{"1":{...}}'` | 数组按 JSON 解析，失败保留原值 |

**未知键的处理**：返回调用方默认值 + 记一次 miss + **同进程只向 `config` channel 告警一次**
（配置笔误不该让线上请求 500，也不该刷爆日志）。实测：

```powershell
& curl.exe -s "http://127.0.0.1:8080/api/test/config?key=app.typo"
#  → {"key":"app.typo","found":false,"value":null,"registered":38}
# runtime/logs/config-2026-12-01.log（停机刷盘后）：
#  [2026-12-01 14:55:24] config.WARNING: config key not registered: app.typo {"key":"app.typo","known":28}
```

**防漂移**：`RegistryCoverageTest` 做双向校验——`Config\*` 的每个常量都必须在 `Registry` 登记，`Registry` 的每个键
都必须指向真实常量、且值相等。漏登记一个常量会直接红，不用等线上吃到默认值。

**关于 `.env`**：项目**不自动加载** `.env`（曾经有一份，但没人读，且变量名与下面规则全对不上，已删）。配置真源是 `config/*.php` 的类常量；部署差异用进程环境变量，容器里交给 `env_file:`/`environment:`。`.env.example` 是一份**覆盖清单**，不是被解析的文件。

**AOT 实测**：`getenv()` 在编译后的二进制里可用（`docker run -e TYPEPHP_SKELETON_APP_DEBUG=1` → 接口返回 `true`、
`server.max_conn=8192`、`log.level=debug`）。缓存是**进程级快照**：改了环境变量必须重启进程。

## 日志（A6）

`vendor/typephp-skeleton-core/log`，PSR-3 风格接口（取自 contracts），落盘布局 `runtime/logs/<channel>-YYYY-MM-DD.log`。

```php
use TypePhpSkeleton\Log\LoggerFactory;

LoggerFactory::make()->info('{method} {path} -> {status} ({ms}ms)', [
    'method' => 'GET', 'path' => '/api/test/random', 'status' => 200, 'ms' => 1.2,
]);
LoggerFactory::make('sql')->debug('SELECT ...');   // 按 channel 分文件
```

| 组件 | 要点 |
|---|---|
| `FileHandler` | 按日切割、句柄复用、**8KB 字节缓冲**（`Config\Log::FLUSH_BYTES`） |
| `StreamHandler` | stdout/stderr，不缓冲（容器采集） |
| `CoroutineLock` | `Coroutine\Channel(1)` 信号量；非协程/无扩展时 no-op |
| `LineFormatter` / `JsonFormatter` | 人读单行 / 结构化 JSON；换行压成 `\n` 字面量，保证一行一条 |
| `LoggerFactory` | 按 channel 缓存实例；`flushAll()` 挂在 `Kernel::serve()` 的 `register_shutdown_function` 上 |

**压测口径（c=100，random，同一环境连续测量）**

| 配置 | rps |
|---|---|
| 访问日志关闭（默认，`Config\Log::HTTP_ACCESS_LOG=false`） | 56,264 / 32,828 |
| 访问日志开启（8KB 缓冲） | 29,284 / 29,992（p99 3.8ms → 77ms） |
| 对照：A5 直接 `error_log` 逐条 stderr | 33,300 |

**结论**：60k QPS 级别不适合逐请求写访问日志，默认关掉，交给网关记；应用内只记 error 以上。
`FLUSH_BYTES=0` 只用于调试。

**退出刷盘已验证**：`GET /api/test/log?msg=probe` 只写缓冲（文件里还没有）→ `docker stop` → 重启后
`runtime/logs/app-YYYY-MM-DD.log` 能看到该行；`register_shutdown_function` 在 AOT 下可用。
被 `SIGKILL`（`docker kill`）时最多丢 8KB 尾部日志。

## 迁移与自检（A9）

A 阶段收口，把「历史写法」统一成「一套写法」，顺带把自检从临时脚本升级成一等公民。

| 迁移项 | 之前 | 之后 |
|---|---|---|
| 路由表 | `Route::map(): array` + 字符串键 | `Route::routes(RouteCollector)` 声明式注册；多方法路由用 `add(['GET','POST'], ...)` |
| 配置读取 | 各包直接 `\Config\X::CONST` | 统一 `Repository::get('x.y')`（含 `TYPEPHP_SKELETON_*` 覆盖） |
| 自检 | 9 条临时 `check()` 写在 `tests/run.php` | 断言搬到 `support/SelfCheck.php`，`run.php` 只负责打印；`tests/SelfCheckTest.php` 用 dataProvider 逐条映射 |
| 示例接口 | — | `GET /api/server/database/{id:\d+}` → 控制器形参 `int $id`，数据来自 Repository，`password` 字段不下发 |

**为什么自检要「一份两用」**：`php tests/run.php` 不依赖 Composer（只用 `support/Autoload.php`），
在没装 vendor 的机器或容器里能直接跑；但单测需要断言粒度。两套各写一份必然漂移，所以断言只写一份，
run.php 打印、PHPUnit 断言，谁改了逻辑两边同时生效。

**验收实测（AOT 镜像）**：14 条路由（含 `{id}` 示例）全部按预期返回——`/api/server/database/1`、`/2` → 200、
`/9` → 404、`POST /api/test/echo` → 200；`RestartCount` 0；`server.max_conn` / `log.level` 这类
环境变量覆盖在二进制里确实生效（`TYPEPHP_SKELETON_LOG_LEVEL=debug` 能让 debug 行落盘）。

```powershell
& curl.exe -s http://127.0.0.1:8080/api/server/database/2
# → {"code":0,"data":{"id":2,"id_type":"integer","server":{"name":"Local MySQL 5.7",...},"default":false}}
& curl.exe -s -o NUL -w "%{http_code}`n" http://127.0.0.1:8080/api/server/database/9   # 404
```

## 数据库连接池（B1）

`vendor/typephp-skeleton-core/database` 里不再有 `Connection` 这个「每 worker 缓存一条 PDO」的静态类，
取而代之的是三件套：

| 类 | 职责 |
|---|---|
| `ConnectionFactory` | 按 `Config\Database::SERVERS` 的 profile 建一条 PDO（DSN 固定 `charset=utf8mb4`，`ERRMODE_EXCEPTION`、`EMULATE_PREPARES=false`）；支持 `TYPEPHP_DB_HOST` / `TYPEPHP_DB_PORT` 环境变量覆盖，便于宿主机跑集成测试 |
| `ConnectionPool` | 协程 `Channel` 做空闲队列，`POOL_MIN`/`POOL_MAX` 控制上下限；取用超时抛 `PoolTimeoutException`；非协程环境（`php -S`、命令行脚本）自动退化为直连 |
| `DB` | 门面：`DB::run(fn(PDO $pdo) => ..., $serverId)`、`DB::transaction(fn(PDO $pdo) => ..., $serverId)`、`DB::pool()` |

业务代码只允许通过 `DB::run()` / `DB::transaction()` 拿连接，**不要自己 new PDO、也不要跨协程复用同一条 PDO**：

```php
$row = DB::run(
    static fn (\PDO $pdo): array => $pdo->query('SELECT 1')->fetchAll(\PDO::FETCH_ASSOC),
    \Config\Database::DEFAULT_SERVER
);
```

### 为什么池是可用性前置而非性能优化（SP4 结论）

改造前 `Connection::$instances` 每个 worker 只缓存一条 PDO，`/api/test/admin` 在 **并发 ≥2** 时直接崩进程：
容器 `RestartCount` 从 0 涨到 16、日志栈帧停在 `PDO->query()`，`try/catch` 兜不住（AOT 下 MySQL 协议状态被打乱后进程终止）。
同样走 PDO 的 `/api/server/status` 也能复现，说明是 DB 通路通病而不是某个控制器写错。

### 压测基线（`docker/bench/bench.php`，keep-alive，10 秒，单进程事件循环）

> 三工具（ab / bench.php / go-stress-testing）的完整用法、参数、全部结果与压测期的坑，
> 见 **[`docs/压测工具与结果.md`](docs/压测工具与结果.md)**。本节只放结论数字。

```bash
docker run --rm --network typephp-skeleton_default -v "<项目根>/docker/bench:/bench:ro" \
  phpswoole/swoole:php8.4-alpine php /bench/bench.php http://app:8080/api/test/admin 100 10
```

| 接口 / 并发 | 改造前 | 改造后（POOL_MAX=16） |
|---|---|---|
| `/api/test/admin` c=1 | 3,694 rps / p50 0.24ms | — |
| `/api/test/admin` c=2 | **崩溃**（p50 1009ms，18,942+ 连接失败） | 无此问题 |
| `/api/test/admin` c=10 | 崩溃 | 约 2.0 万 rps / p50 0.5ms / 0 失败 |
| `/api/test/admin` c=100 | 崩溃 | 约 1.9–2.1 万 rps / p50 4.7–5.1ms / p99 ≈ 9ms / 0 失败 |
| `/api/test/admin` c=400 | 崩溃 | 约 1.7–1.8 万 rps / p50 ≈ 22ms / 0 失败 |

压测后 `docker inspect -f "{{.RestartCount}}" typephp-skeleton-app` 仍为 `0`；`Threads_connected` 稳定在 16，
说明连接数确实被 `POOL_MAX` 卡住而不是随并发膨胀。

池上限调优实测（同一台机器、只改 `POOL_MAX` 重编译）：c=100 时 16→20,584、32→19,036、64→18,304 rps，
连接越多反而越慢（单核事件循环 + MySQL 侧争用），因此**保持 16**。

另外两个参照接口：`/api/test/random` 单核约 105k rps（纯计算，每请求约 10µs）；
`/api/test/static` 仅 17.6k rps / 1.62 核，因为每请求都做 `is_file()` + `file_get_contents()`，
是后续要加 stat/ETag 缓存的位置。

### 三接口重测（A2 http 层合入后，重新编译的 dist 产物）

编译：`docker compose run --rm builder-glibc` → 29 文件 → `docker compose build app` → `up -d --force-recreate app`。
压测走容器内网直连 `http://app:8080`（keep-alive，10 秒）；经宿主机发布端口 `172.18.0.1:8080` 复测同一档位差异 <1%，docker-proxy 开销可忽略。

| 接口 | c=10 rps / p50 | c=100 rps / p50 / p99 | c=400 rps / p50 |
|---|---|---|---|
| `/api/test/random` | 76,641 / 0.10ms | 84,054 / 1.10ms / 2.52ms | 74,454 / 5.20ms |
| `/api/test/admin` | 19,130 / 0.46ms | 18,989 / 4.98ms / 10.50ms | 17,602 / 22.30ms |
| `/api/test/static` | 15,184 / 0.60ms | 16,728 / 5.84ms / 8.44ms | 15,049 / 26.38ms |

9 次压测全部 `non_200=0 failed=0`，`RestartCount` 保持 0。c=100 时的核占用：random 1.00 核、admin 1.00 核、static 1.87 核
（单进程单事件循环，random/admin 已顶到单核天花板）。

**观察**：`/api/test/random` 从 A2 前的 ~105k 降到 ~84–87k rps（单核 -18%）。原因是适配器现在每次都映射
headers/cookies/rawBody（`rawContent()` 会读一遍请求体），而旧实现只取 method/path/query/post。
GET 无 body 时跳过 `rawContent()` 是可预期的回收点，留待 A5 重构 App 管道时一起做。

### ab 压测（ApacheBench 2.3，Windows 本地客户端）

```powershell
# D:\phpstudy_pro\Extensions\Apache2.4.43\bin\ab.exe
& ab -k -n 20000 -c 50 http://127.0.0.1:8080/api/test/random
```

| 接口 | 并发 | rps | P50 | P99 | 最长 | Exceptions | 非 2xx |
|---|---|---|---|---|---|---|---|
| `/api/test/random` | 50 / 200 / 500 | 18,739 / 15,426 / 15,232 | 2 / 11 / 28 ms | 5 / 26 / 106 ms | 15 / 55 / 160 ms | 0 | 0 |
| `/api/test/admin` | 50 / 200 / 500 | 9,177 / 8,904 / 8,505 | 5 / 22 / 55 ms | 8 / 29 / 103 ms | 19 / 57 / 152 ms | 0 | 0 |
| `/api/test/static` | 50 / 200 / 500 | 10,204 / 9,734 / 9,040 | 5 / 20 / 52 ms | 8 / 27 / 115 ms | 17 / 68 / 166 ms | 0 | 0 |

两点读法：

- **ab 的 `Failed requests` 不是真失败**：random/admin 的计数全部来自 `(Length: N)`，因为响应体长度每次不同
  （随机数、随机 id/时间戳），ab 判为长度不符；`Exceptions` 恒为 0、无 `Non-2xx`。static 是定长响应，`Failed requests: 0`。
- **ab 是单线程客户端，这组数字测的是本地链路而不是服务端上限**：同一接口用 Swoole 协程压测器是 84k rps，
  ab 只到 18.7k。对比服务端能力请看上一节。

> 上两张表是 A2 合入当轮的采集。2026-12-01 修掉 `Content-Length` 重复设置后重测的同口径三工具数据
> （含 go-stress-testing）见 [`docs/压测工具与结果.md`](docs/压测工具与结果.md)：random c=100 为 64.3k、c=10 为 69.9k，
> 与上表相差约 ±20%，属单机 Docker Desktop 的宿主资源争抢噪声，不影响结论。

### 协程与连接限额（压测前调大）

`Config\Server`：`MAX_COROUTINE=200000`、`MAX_CONN=8192`、`BACKLOG=2048`、`MAX_IDLE_TIME=60`；
`Config\Database`：`POOL_MIN=4`、`POOL_MAX=32`。`Kernel::serve()` 把前四项经 `Coroutine::set()` / `Server::set()` 下发。

高并发复核（协程压测器，客户端需 `php -d memory_limit=1G`，否则客户端自己 OOM）：
random c=1000 → 63,904 rps / P50 15.4ms、c=2000 → 61,172 rps / P50 32.0ms；admin c=1000 → 14,798 rps；
static c=1000 → 13,000 rps。全部 0 失败、`RestartCount` 0，2000 条长连接稳定，说明 `max_conn=8192` 生效
（默认 1024 那一档会开始丢连接）。

池上限从 16 提到 32 的代价：c=100 吞吐 20.5k → 19.0k（-7%），换来并发 DB 操作上限翻倍。

## SQL 日志与慢查询（B2）

`database` 包的 `QueryLogger` 只管「要不要记」，写哪儿交给注入的 `LoggerInterface`——
**本包不依赖 log 包的具体类**，组合根在 `Kernel::serve()` 里接 `LoggerFactory::make('sql')`。

```php
// 业务侧：带耗时统计的预编译查询
$rows = DB::select('SELECT * FROM admin WHERE id = :id', ['id' => 7]);
$affected = DB::execute('UPDATE admin SET last_login = NOW() WHERE id = :id', ['id' => 7]);
```

| 配置键 | 默认 | 作用 |
|---|---|---|
| `database.slow_query_ms` | 100 | 超过即写 `warning` 到 `sql` channel |
| `database.log_queries` | false | 记录**全部** SQL（debug 级）；压测时必须关 |

日志里带 `ms` / 压成一行的 `sql` / `bindings`（`password`、`token`、`secret` 一类键自动打码成 `***`）。
SQL 按**字符**截断到 500（`mb_substr`，按字节切会劈坏多字节字符，JSON 格式化器会直接抛错）。

**实测（AOT 容器）**

| 场景 | 结果 |
|---|---|
| `GET /api/test/slow-sql?ms=150`（阈值 100） | `{"elapsed_ms":160.33,...}`；`sql-2026-12-01.log` 出现 `sql.WARNING: slow sql 159.94ms: SELECT SLEEP(:seconds) AS slept {"ms":159.94,...,"threshold_ms":100}` |
| `GET /api/test/slow-sql?ms=0` | 200，**不记**（默认只记慢查询） |
| `-e TYPEPHP_SKELETON_DATABASE_SLOW_QUERY_MS=300 -e ..._LOG_QUERIES=1` | 150ms 那条约 156ms → **无 WARNING**，只有 `sql.DEBUG`（说明阈值与全量开关都走 Repository，环境变量覆盖在二进制里生效） |

## 查询构造器（B3）

`TypePhpSkeleton\Orm\Query\Builder`：链式拼 SQL，**值全部走 `?` 绑定，标识符走白名单**。

```php
use TypePhpSkeleton\Orm\Query\Builder;

$rows = (new Builder())->table('typephp_test.admin')
    ->select(['id', 'username AS name'])
    ->where('role', 'super')
    ->orWhere('role', '=', 'operator')
    ->orderBy('id', 'desc')
    ->limit(20)
    ->get();

$id = (new Builder())->table('typephp_test.admin')->insert([
    'username' => 'probe', 'display_name' => '探针', 'role' => 'viewer',
]);
```

**为什么不用 `__call` 做「优雅链式」**：魔术方法在 AOT 下编译期看不见方法名，写错一个字母要到运行时才炸，
而这里每个方法都有显式签名与返回类型——写错当场报错。

**可编译性 / 安全性上的三个硬约束**

| 约束 | 原因 |
|---|---|
| 不提供 `whereRaw()` | 一旦允许原生片段，白名单就形同虚设；复杂条件用 `whereIn/between/whereNull` 组合或写固定 SQL |
| `JOIN ... ON` 只接受「列 运算符 列」 | 字符串 ON 就是第二个注入入口 |
| `LIMIT/OFFSET` 用 `(int)` 强转后内联 | PDO 原生预处理（`EMULATE_PREPARES=false`）下 `LIMIT ?` 绑字符串会报错 |

列名/表名走 `Identifier::wrap()`：正则白名单 `^[A-Za-z_][A-Za-z0-9_]{0,63}$`（支持 `table.col`、`table.*`、
`col as alias`），通过后再加反引号。**白名单而不是转义**——转义总有漏网之鱼（反引号、注释、反斜杠）。

**空 `IN` 的处理**：`whereIn('id', [])` 生成 `0 = 1`（恒假），`whereNotIn('id', [])` 生成 `1 = 1`（恒真）。
比拼出 `IN ()` 让 MySQL 报语法错更接近调用者本意，也不会把错误延迟到执行期。

**实测**：`LIMIT 3` 的原生预处理在 MySQL 8.0.46 上正常；`insert` 返回自增 id（`DB::insert()` 内部取
`lastInsertId()`，必须在同一条连接上，所以单独开了一个方法而不是复用 `execute()`）。
## 模型与分页（B4）

`TypePhpSkeleton\Orm\Model`（抽象基类）+ `Paginator`。模型只声明 typed property，属性名就是列名：

```php
final class Admin extends Model
{
    protected static string $table = 'admin';   // 库名由 database.default_database 补全
    public int $id = 0;
    public string $username = '';
    public string $display_name = '';
}

$page = Admin::paginate(1, 3);        // {"page":1,"pageSize":3,"total":16,"pages":6,"items":[...]}
$one  = Admin::findOrFail(7);         // 找不到抛 ModelNotFoundException
$id   = Admin::create(['username' => 'x', 'display_name' => '中文'])->id;
Admin::updateById($id, ['role' => 'auditor']);
```

**三条刻意的「不做」**

| 不做 | 原因 |
|---|---|
| 不做 `__get`/`__set` 属性魔术 | 属性全部显式声明，拼错字段名在赋值时炸，而不是挂个动态属性 |
| 不做 snake/camel 自动转换 | 属性名 = 列名，少一层隐式映射就少一处排障成本 |
| 子类不标 `#[Native]` | `static::`/`new static()` 靠 late static binding，Native Class 在 AOT 下没有运行时 `zend_class_entry` |

**未知列处理刻意不对称**

- `fromRow()` 遇到模型没声明的列**静默丢弃**：查询结果比模型宽是常态；
- `create()/updateById()` 遇到模型没声明的键**直接抛**：写错字段名若静默丢弃，会得到「返回成功但什么都没写」，这是最难查的一类 bug。

**表名补全**：连接 DSN 不带 dbname（多库管理类应用要跨库查），所以 `$table = 'admin'` 会由
`Model::qualifiedTable()` 补成 `typephp_test.admin`；已经写全限定名的表直接使用，模型因此也能指向别的库。

**AOT 实测**：`/api/test/model?pageSize=2` 返回
`{"orm":"Model::paginate","table":"typephp_test.admin","page":{"page":1,"pageSize":2,"total":16,"pages":8,"items":[...]}}`，
说明 `new static()`、hydration、分页在编译后的二进制里都成立（编译 79 文件，2026-12-01 已确认这条路由可跑）。

**顺带修掉一处种子数据编码问题**：`admin` 表 16 行的 `display_name` 曾是**双重编码**
（`超级管理员` 存成 `è¶…çº§ç®¡ç†å‘˜`，HEX `C3A8C2B6...`，15 字符 / 33 字节），
原因是早先导入种子时客户端字符集不是 utf8mb4。已备份到 `.doubao/admin-before-utf8-repair.sql` 后修复为
`E8B685E7BAA7...`（5 字符 / 15 字节），并补了 `testChineseRoundTripStaysUtf8` 用例防止回归。
**以后导入种子务必带** `mysql --default-character-set=utf8mb4`。
## 关联与预加载（B5）

四种关联，从 `orm/src/Relations/` 暴露：`belongsTo` / `hasOne` / `hasMany` / `belongsToMany`。

```php
final class RelUser extends Model
{
    public function group(): BelongsTo
    {
        return $this->belongsTo(new RelGroup(), 'group', 'group_id');   // 传实例，不传类名
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(new RelRole(), 'roles', 'user_role', 'user_id', 'role_id');
    }
}

// 懒加载（单条父记录）
$group = RelUser::findOrFail(1)->group()->getResults();     // 1 条查询

// 预加载（多条父记录，N+1 不出现）
$users = RelUser::all();
$users[0]->group()->eagerLoad($users);                      // 1 条查询覆盖全部
$users[1]->relation('group');                               // 读预加载结果
```

**为什么关联传「实例」而不是类名**：`new $class()` 的类名在 AOT 编译期不可见，
编译器无法把它链进二进制；而 `new RelGroup()` 写在模型方法体里是静态可见的。
这一条直接决定了关联方法的写法，不是风格问题。

**查询次数（这就是 B5 的验收标准）**

| 关联 | 懒加载 | 预加载（N 条父记录） |
|---|---|---|
| `belongsTo` | 1 | **1**（与 N 无关） |
| `hasMany` / `hasOne` | 1 | **1**（与 N 无关） |
| `belongsToMany` | 2（中间表 + 关联表） | **2**（与 N 无关） |

计数方式：`QueryLogger` 开「阈值 0 + 记录全部」，用 `countQueries()` 前后相减。
**不用「清空日志再数」**——取父记录本身就是一条查询，手动 reset 很容易漏掉一半用例（本轮真漏过）。

**中间表也要补库名**：`BelongsToMany` 的 pivot 不是模型，但走的仍是同一套 `Model::qualify()`，
否则 DSN 不带 dbname 时直接 `1046 No database selected`。

**关联结果不进列集合**：模型内部用私有 `array $relations` 缓存，`toRow()` 与 `fill()` 都会把它排除——
否则它会被当成一个叫 `relations` 的列，`create()` 时直接插库。

## AOT 兼容探针（B5.5）

`GET /api/test/aot` 把一段**普通 PHP**（`support/AotCompat.php`）编进 `.bin` 后执行，专门抓
「Zend 上通过、二进制里走样」的语言级差异——A3 的 `Timer::tick` 静默退出、`$ms / 1000` 整除得 0
都属于这一类，普通单测**看不见**。

```powershell
& curl.exe -s http://127.0.0.1:8080/api/test/aot
# → {"code":0,"data":{"summary":{"ok":true,"total":16,"required":12,"required_failed":0,"failed":0},...}}
# 判据：ok=true 且 required_failed=0
```

| 编号 | 级别 | 检查 | 对应真实路径 |
|---|---|---|---|
| 1–3 | 必要 | `Builder::where` 两参/三参/非法运算符抛 `InvalidArgumentException` | B3 构造器（`func_num_args` 在 AOT 下按形参计数） |
| 4 | 必要 | `Paginator` 上取整 16/15=2、15/15=1、0=0 | B4 分页（native int 是 C++ 整除） |
| 5 | 必要 | JSON 中文不转义且可解回 | 所有接口响应 |
| 6 | 必要 | `mb_substr` 截断 500 字符后仍能 `json_encode` | B2 `QueryLogger::normalize()` |
| 7 | 必要 | `preg` 标识符白名单 + SQL 压行 | B3 `Identifier`、B2 日志 |
| 8 | 必要 | `(float) $ms / 1000.0` = 0.05 | A3 `DrainTrigger`、B2 慢查询计时 |
| 9 | 必要 | `try/catch/finally` 中 `finally` 必跑 | `DB::timed()` 计时口径 |
| 10 | 必要 | 闭包 `use` 捕获 + `array_map` | A5 中间件链、响应归一化 |
| 11 | 必要 | 构造器内校验抛异常不被吞 | B4 `Paginator` 入参校验 |
| 12 | 必要 | `Registry` 38 个键完整进二进制 | A7 配置仓库 |
| 13–16 | 非必要 | `func_num_args` 计数、`16/15` 与 `ceil`、`getenv`、`ReflectionMethod` 快照 | 只记录，不作门禁 |

分级与逐条理由见 `docs/AOT兼容性检查清单.md`；**原件（同一份 `AotCompat::run()`）在 PHPUnit 里也跑一遍**，
所以「探针写错」和「二进制走样」是两种不同的红。

## Schema 与多版本兼容（B6）

`vendor/typephp-skeleton-core/schema` 取代了原来 `database` 包里的 `MetadataService`（已删除），
提供 `SchemaReader` + `ServerVersion`：库 / 表 / 列 / 索引 / 引擎 五类元数据，外加版本能力判断。

**为什么要版本能力位**：`information_schema` 的**列集合**随版本变化，SELECT 里多写一个列就是 `1054 Unknown column`。

| 能力 | 起始版本 | 影响的列 | 判错后果 |
|---|---|---|---|
| 索引可见性 | MySQL 8.0 | `STATISTICS.IS_VISIBLE` | 5.7 上整个索引列表 500 |
| 函数索引表达式 | MySQL 8.0.13 | `STATISTICS.EXPRESSION`（此时 `COLUMN_NAME` 为 NULL） | 函数索引渲染成空列名 |
| 空间列参考系 | MySQL 8.0.13 | `COLUMNS.SRS_ID` | 5.7 / 8.0.12 上列表页 500 |
| CHECK 约束 | MySQL 8.0.16 | `CHECK_CONSTRAINTS` 是否有内容 | 5.7 上显示「有约束」但查不到 |

字段列表由 `SchemaReader::indexColumnsSql()/columnFieldsSql()` 按能力拼，**不是**靠 try/catch 兜。
MariaDB 一律按「不支持」处理（10.x 起已与 MySQL 分叉，没有 `IS_VISIBLE`）。

**出参归一化**：PDO 把什么都取成字符串（`TABLE_ROWS = "16"`），这里统一成 int / bool / null，
5.7 / 8.0 / 9.x 的 JSON 长得一样，前端不用为版本写分支。`STATISTICS` 的「一列一行」也在
`groupIndexes()` 里聚成「一个索引一条」，复合索引按 `SEQ_IN_INDEX` 排序，前缀索引渲染 `username(8)`，
函数索引渲染 `((lower(\`role\`)))`。

**MySQL 9.x**：元数据视图与 8.x **同构**，9.x 直接复用 8.x 的能力位；真正的坑在**连接**层——
9.0 彻底移除了 `mysql_native_password`：

```text
# 错：9.0 里没有这个变量，容器起不来
--default-authentication-plugin=mysql_native_password
# 报错形如：Plugin 'mysql_native_password' is not loaded
```

因此 `docker-compose.yml` 的 `mysql90` 段（注释态）不写该参数，账号默认走 `caching_sha2_password`，
客户端需要 PDO 7.4+（本项目 8.4 满足）。`config/Database.php` 已加 `3 => mysql90` profile。

**二进制内实测（MySQL 8.0.46）**

```json
{"version":{"raw":"8.0.46","family":"8.0","maria_db":false},
 "capabilities":{"index_visibility":true,"functional_index":true,"column_srs_id":true,"check_constraints":true},
 "databases":5}
{"database":"typephp_test","table":"admin","info":{"engine":"InnoDB","rows":16,"auto_increment":91,"collation":"utf8mb4_general_ci"}}
{"columns":["id","username","display_name","role","created_at"],
 "indexes":[{"name":"PRIMARY","unique":true,"visible":true,"columns":[{"display":"id"}]},
            {"name":"uk_admin_username","unique":true,"visible":true,"columns":[{"display":"username"}]}]}
```

表不存在时 `/api/server/table/typephp_test/nope` → **404**（不是 200 + 空数组，后者会被 UI 当成「表存在但没有列」）。

## Redis 与缓存（C0–C2）

`docker-compose.yml` 里的 `redis:7-alpine`（`16379:6379`，关持久化、256MB `allkeys-lru`）是 C 阶段的硬前置。
容器内 host 是 `redis`，本机 CLI 用 `TYPEPHP_SKELETON_REDIS_HOST=127.0.0.1` + `TYPEPHP_SKELETON_REDIS_PORT=16379` 覆盖。

**`vendor/typephp-skeleton-core/redis`（C1）**：自己实现的 RESP2 客户端，不依赖 phpredis 扩展。
五个类——`Resp`（编解码）、`RespReader`（增量读，半包抛 `IncompleteReply`）、`RedisConnection`
（协程内 `Swoole\Coroutine\Client`，CLI 退化为 `stream_socket_client`）、`RedisPool`（Channel 空闲队列）、
`Redis` 门面（显式命令方法，**不提供 `__call`**：动态方法名 AOT 看不见）。键前缀只在门面层加一次，
`command()` 原样下发，运维拿裸键也能排查。验收：`GET /api/test/redis`。

**`vendor/typephp-skeleton-core/cache`（C2）**：`Cache::store('array'|'file'|'redis')`，三种存储一套语义。

| 存储 | 适用 | 关键实现 |
|---|---|---|
| `array` | 单测、请求内复用 | 进程级数组，读取时判 TTL |
| `file` | 开发默认、单机部署 | 一键一文件 `sha1(键).cache`，tmp + `rename()` 原子替换 |
| `redis` | 多实例共享、限流计数 | 直接 `INCRBY`/`DECRBY`，唯一严格原子的计数器 |

值编码是带类型标记的字符串（`n` / `b:1` / `s:...` / `f:1.5` / `a:[...]`），**整数存裸十进制**——
这样 Redis 才能把它当计数器原子自增。不用 `serialize()`：AOT 下对象模型必须同一次编译才能还原，
跨进程缓存回来的对象类型身份不可靠，所以缓存只收标量与数组，对象直接抛 `InvalidCacheValue`。

`file` 存储的 `increment()` 是读-改-写，**不是严格原子**；需要精确计数（限流、验证码重试）请用 `redis` 存储。
配置在 `config/Cache.php`（STORE / PATH / PREFIX），环境变量 `TYPEPHP_SKELETON_CACHE_*` 覆盖。验收：`GET /api/test/cache`。

## 会话（C3）

`vendor/typephp-skeleton-core/session`：`Session`（惰性 start、`get/set/put/pull/forget/flush`、`regenerate()`、只在脏/fresh 时 `save()`）+
`SessionManager`（读 cookie 建会话、`commit()` 在 fresh 时下发 `Set-Cookie`、`destroy()` 下发过期 cookie）+
`FileSessionHandler`（`sess_<id>`、tmp + `rename()`）/ `RedisSessionHandler`（`SET EX`）。

- 会话数据存 JSON：AOT 下不跨进程还原对象，只收标量与数组；坏数据按空会话处理。
- `regenerate()` **先毁旧 ID 再换新**，旧会话立刻失效（防固定会话攻击）；因此 ID 是可变属性。
- cookie 全策略走 `config/Session.php`（默认 `HttpOnly`、`SameSite=Lax`、`Secure=false`，生产 HTTPS 记得开）。
- 环境变量 `TYPEPHP_SKELETON_SESSION_*` 覆盖；容器里切 Redis 存储：`TYPEPHP_SKELETON_SESSION_STORE=redis`。

验收：`curl -c jar http://127.0.0.1:8080/api/test/session` 第一次 `fresh=true` + `Set-Cookie`，
`curl -b jar` 第二次同 ID、`visits` 递增、不再下发 cookie。

> AOT 实测坑（2026-12-02）：静态属性类型不能写 `?self` —— 编译器会把 `self` 当类名，二进制里报
> `class TypePhpSkeleton\Redis\self is undefined`；写完整类名即可。规则已进框架文档 §9.2 与 `docs/AOT兼容性检查清单.md`。

## 真实 CMS 库接入（B7）

B4/B5 的模型都挂在演示库 `typephp_test` 上。B7 换成真实素材：`docs/sql_bak/web_20261031_0205.sql`
（mysqldump 8.0.46，库 `web`，**24 张表**），用来验证「模型层能不能直接吃一套第三方库的结构」。

**不直接导 dump，而是生成一份受控初始化脚本**，理由三条：

1. dump 里库名是 `web`，直接导会和 `typephp_test.admin` 抢表名；
2. 原库是 `utf8mb4_unicode_ci`，与项目「统一 `utf8mb4_general_ci`」的约定冲突（全表列也不一致）；
3. `admin_log` 有一段 5376 行的单条 INSERT（约 1MB），压进初始化脚本只会拖慢每次重建。

生成器 `.doubao/make-cms-init.php` 读 dump → 只抽 `CREATE TABLE` 块与 `^INSERT INTO` 行 →
`utf8mb4_unicode_ci` → `general_ci` → 每表前置 `DROP TABLE IF EXISTS` → 输出
`docker/mysql80-init/02_cms.sql`（163.7 KB / 24 表 / 24 条 INSERT）。**阈值是字节**（当前 60000），
调阈值改脚本后重跑，不要手改产物：

```bash
php .doubao/make-cms-init.php
cmd /c "docker exec -i typephp-skeleton-mysql80 mysql -uroot -proot < docker\mysql80-init\02_cms.sql"
```

**跨库靠 `Model::$database`**（新增）：连接 DSN 不带 dbname（要支持跨库查询），所以「这张表在哪个库」
必须显式化。模型声明 `protected static string $database = 'typephp_cms';`，`qualify()` 就补成
`typephp_cms.news`；不声明则回落到 `database.default_database`——B4 的 `App\Model\Admin` 不受影响。

**可空列必须如实声明成 `?T`**：`Model::castTo()` 对 `null` 不做兜底（B4 的设计意图是「建模错误早暴露」），
但真实 CMS 里 `news.start_time / end_time / content / seo_*`、`admin.email / avatar / token` 等大量列可空。
第一版模型把它们写成 `string $x = ''`，`News::first()` 立刻 `TypeError: Cannot assign null to property`。
结论：**可空性照 DDL 抄**，不要用空串假装非空。

`app/Model/Cms/` 七个模型：`Admin`（`groupIds()` 解析逗号串）、`AdminGroup`（`permissionIds()`）、
`AdminPermission`（`menuTree()` 自引用递归 + `children`）、`AdminLog`、`RequestLog`、`News`（`cate()` belongsTo）、
`NewsCate`（`newsList()` hasMany）。

**一致性用例 `tests/CmsModelTest.php`** 是本阶段的重点，断言的是「结构对齐」而非「能查出行」：
模型 `toRow()` 的键集合 **必须等于** `SchemaReader::listColumns()` 的列集合（7 张表逐张比），
另加真实数据断言（24 条新闻分页、非整除页数上取整、`news_cate.name` 非空、菜单树第一层 `parent_id=0`、
种子管理员 `groupIds()` 非空）。表结构一漂移，这里第一时间红。

**二进制内实测**

```text
GET /api/test/cms?page=1&pageSize=2
{"table":"typephp_cms.news","table_of_cate":"typephp_cms.news_cate",
 "page":{"page":1,"pageSize":2,"total":24,"pages":12,"items":[{"title":"秋叶原集团亮相2026中国国际线缆工业展览会","platform":"PC","start_time":null,...}]},
 "first_news_cate":{"id":6,"name":"公司动态"},
 "permission_roots":3}
```

## CMS 后台只读接口（B8）

三条路由，全部只读，全部经 `Builder`（一行 SQL 都不在控制器里拼）：

| 路由 | 做什么 |
|---|---|
| `GET /api/cms/news` | 列表：`cate` / `isShow` / `platform` / `lang` / `keyword` 筛选，`sortBy` + `sortDir` 排序，分页 |
| `GET /api/cms/news/{id}` | 详情：整行 + `cate` 摊平；不存在 → 404 |
| `GET /api/cms/cate/tree` | 分类树：`parent_id` 自引用递归，每节点带 `children` |

**四个「看起来能跑但迟早出事」的点，都在 `app/Service/Cms/NewsQuery.php` 里堵住了**

1. **排序白名单**：`SORTABLE = [id, sort, count, create_at, update_at]`。用户传 `sortBy=create_at; DROP TABLE news`
   直接 400，不会有任何串进 `ORDER BY`（`ORDER BY` 是标识符位，参数绑定保护不到它）。
2. **关键字必须成组**：`(title LIKE ? OR short_title LIKE ?)`。不带括号时编译成
   `WHERE news_cate_id = ? AND title LIKE ? OR short_title LIKE ?`，`AND` 优先级高于 `OR`，
   「别的分类里 short_title 命中」的记录会漏进来——这是后台组合筛选最常见的线上 bug。
   为此给 `Builder` 新增 `whereAnyLike(array $columns, string $keyword)`，由它负责加括号。
3. **通配符转义**：`%` `_` `\` 走 `addcslashes`，用户搜 `100%` 不会被当通配符。
   用例 `testKeywordWildcardsAreEscaped` 直接断言 `keyword=%` 命中 0 条（若未转义则为 24 条）。
4. **列裁剪**：列表只取 15 列，不拖 `content`（longtext）/ `pics` / `seo_*`；详情才整行。
   次级排序固定 `id DESC`，主排序值相同（比如 `sort` 都是 1）时翻页顺序才稳定。

**二进制内实测**

```text
GET /api/cms/news?cate=6&pageSize=2&sortBy=create_at&sortDir=desc
{"table":"typephp_cms.news","sortable":["id","sort","count","create_at","update_at"],
 "page":{"page":1,"pageSize":2,"total":6,"pages":3,"items":[{"id":3,"create_at":"2026-10-29 11:24:00",...}]}}
GET /api/cms/news?sortBy=evil  -> 400
GET /api/cms/news/999999        -> 404
GET /api/cms/cate/tree          -> {"tree":[{"name":"集团新闻","children":[{"name":"公司动态"},{"name":"荣誉资质"}]},...]}
```

## CMS 写操作（B9）

`POST /api/cms/news`、`PUT /api/cms/news/{id}`、`DELETE /api/cms/news/{id}`，校验集中在
`app/Service/Cms/NewsWrite.php`，控制器只负责把 `InvalidArgumentException` 转成 **400**。

**为什么要在服务层再校验一遍**（模型层其实已经会抛）

| 场景 | 不校验会怎样 | 这里的处理 |
|---|---|---|
| 客户端塞了不存在的字段（拼错 / 老版本字段） | `Model::create()` 抛 `1054 Unknown column 'xxx'`，HTTP 变 500，排查得翻 SQL 日志 | 白名单 `EDITABLE`，直接 `未知字段：xxx` → 400 |
| `title` 写 101 个汉字 | MySQL 严格模式报 `Data too long`，同样 500 | 按 `mb_strlen`（字符，不是字节）判 → 400 |
| `news_cate_id` 指向不存在的分类 | 这套 CMS 的 dump **没有外键**，库里照单全收，前台出现孤儿文章 | 先查一次 `news_cate` → 不存在就 400 |
| `is_show` 传 30 / `sort` 传 999 | `tinyint` 会静默截断成 0 或 127，语义错得无声无息 | 枚举 / 区间校验 → 400 |
| `start_time` 传 `2026/01/01` | `datetime` 列在严格模式下 500 | 正则卡 `YYYY-MM-DD HH:MM:SS`；空串 → `NULL` |

**写接口的响应必须是库里真实的那一行**

`Model::create()` 返回的是「模型对象 + 回填主键」，没写进去的列只有 PHP 默认值，而库里可能是 DDL 默认值
（`count int unsigned DEFAULT 0`、`create_at/update_at DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`）。
第一版直接把它当响应，`create` 返回 `count: null`，而下一次 `GET` 是 `count: 0`——客户端对不上。
现在 `create()` 落库后 `find()` 回读一次再返回；编辑同理（`update_at` 由 MySQL `ON UPDATE` 刷新）。

**幂等语义**：删两次第二次返回 **404** 而不是「成功」；改不存在的 id 也是 404，客户端不会把「什么都没改」
当成成功。

**二进制内实测**

```text
POST /api/cms/news  {"title":"B9 校验稿","news_cate_id":6}
-> 201 {"id":46,...,"count":0,"admin_id":0,"platform":"PC","create_at":"2026-12-01 17:56:48"}
   DB: 46  0  0  2026-12-01 17:56:48  2026-12-01 17:56:48   （响应与库一致）
PUT  /api/cms/news/46 {"title":"B9 校验稿 v2"} -> update_at 由 17:56:48 变 17:56:51
POST {"title":"x","news_cate_id":999999} -> 400 {"message":"news_cate_id 指向的分类不存在：999999"}
POST title=101 个「长」                    -> 400 {"message":"title 超过 100 个字符"}
DELETE /46 -> 200；再删一次 -> 404
```

## 校验（C4）

`vendor/typephp-skeleton-core/validation`：`Validator::make($data, $rules)->validate()`，失败抛
`ValidationException`（`errors()` 字段→文案数组、`first()` 第一条）。

```php
$data = Validator::make($_POST, [
    'name'     => 'required|string|between:2,10',
    'email'    => 'required|email',
    'password' => 'required|string|min:6|confirmed',
    'role'     => 'required|in:admin,editor',
    'tags'     => 'nullable|array|max:3',
], ['password.confirmed' => '两次输入的密码不一致'], ['name' => '姓名'])->validate();
```

18 条内置规则：`required / string / integer / numeric / boolean / array / email / url / min / max /
between / in / regex / date / confirmed / same / size / alpha_dash`。`nullable`、`sometimes` 是流程标记；
字段支持点号路径（`user.name`），每字段只报第一条错误；返回的子集只含规则表里登记过的字段。

验收：`GET /api/test/validation` 同时跑「全合法 / 全非法」两组数据。

## 事件（C5）

`vendor/typephp-skeleton-core/event`：`Event` 基类 + `Dispatcher`（按**事件类名**索引监听器，注册顺序即执行顺序，
监听器实例按类缓存，`stopPropagation()` 后不再往后传）。

```php
final class UserRegistered extends Event
{
    public array $handledBy = [];

    public function __construct(public readonly int $userId, public readonly string $email) {}
}

Support\Events::dispatch(new UserRegistered(42, 'user@example.com'));
```

监听器实现 `TypePhpSkeleton\Contracts\EventListenerInterface`，在 `config/Event.php::LISTENERS` 里登记
（事件类 => 监听器类数组）。契约不做闭包监听：类监听器的 `handle()` 是 AOT 编译期可解析的调用点。

验收：`GET /api/test/event`（3 个监听器按序执行）、`GET /api/test/event?blocked=1`（第 2 个监听器停止传播）。

## 限流（C6）

`vendor/typephp-skeleton-core/rate-limiter`：固定窗口计数，`InProcessStore`（单机兜底）与 `RedisStore`（多实例，`INCR` + `EXPIRE`）两种存储，判定逻辑只写一份。

```php
$result = Support\RateLimits::attempt('login:1.2.3.4');   // 默认 3 次 / 10 秒
$result->allowed;      // false 时接口应回 429
$result->remaining;    // 剩余额度
$result->retryAfter;   // 窗口剩余秒数（放行时为 0）
```

配置在 `config/RateLimiter.php`（DRIVER / LIMIT / WINDOW / PREFIX），环境变量 `TYPEPHP_SKELETON_RATE_LIMITER_*` 覆盖；
多实例把 `DRIVER=redis` 打开。进程内实现**每个 worker 各算各的**，只适合开发与兜底。

验收：`GET /api/test/ratelimit` 连打 4 次 → 200 / 200 / 200 / 429。

## 验证码（C7）

`vendor/typephp-skeleton-core/captcha`：纯 PHP 生成 SVG，不依赖 GD、不依赖字体文件。
每个字符按 5×7 位图逐格画 `<rect>`，**响应里没有 `<text>`**——文字节点能被直接复制，等于明文。

```php
$challenge = Support\Captchas::make()->generate('svg');       // 或 'arithmetic'
$challenge->key;          // 32 位 hex，随表单回传
$challenge->svg;          // '<svg ...>...</svg>'，可直接内联或转 data URI
$challenge->expiresIn;    // 120 秒

Support\Captchas::make()->verify($key, $userInput);           // CaptchaVerdict
// ->valid / ->reason / ->remainingAttempts
```

一次性的语义：答对**立即删除**状态；答错累计到 `MAX_ATTEMPTS` 也删除；重放只会得到
`not_found_or_used`。状态只经 `Contracts\CacheInterface` 存取，所以把
`TYPEPHP_SKELETON_CACHE_STORE=redis` 打开，验证码就跟着 cache 一起多实例共享。

配置在 `config/Captcha.php`（LENGTH / TTL / MAX_ATTEMPTS / PREFIX / CHARSET / WIDTH / HEIGHT）。

验收：`GET /api/test/captcha?debug=1` 拿 key + answer → `/api/test/captcha/verify` 200 `ok` →
再打一次 422 `not_found_or_used`；`?type=arithmetic` 走算术题。

## 质量门禁（E1）

提交前一条命令，任一失败即非零退出：

```powershell
pwsh -NoProfile -File scripts/gate.ps1            # 单库 + AOT + 镜像冒烟
pwsh -NoProfile -File scripts/gate.ps1 -DualDb    # 追加 mysql57 全量单测
pwsh -NoProfile -File scripts/gate.ps1 -SkipAot -SkipSmoke   # 快速档
```

九类（`-DualDb` 时 11 步）：`composer validate` → 包依赖方向（`scripts/check-deps.ps1`，E2）→
配置键闭环（`tools/ide-helper/generate.php --check`，T1）→ `php-cs-fixer --dry-run` →
自检（23 checks）→ 模型属性 ↔ 表结构一致性（`tools/ide-helper/check-models.php`，T1 第二阶段；容器内连库）→
phpunit（容器内，`-DualDb` 时 8.0/5.7 各一遍，汇总里带实际连到的版本号）
→ AOT 编译（`Build successful`）→ 镜像重建 + 端点冒烟（`/doctor`、`/api/test/aot` 的 `required_failed=0`、
captcha/random/admin/static/timer 全 200、`RestartCount=0`）。

CI 见 `.github/workflows/ci.yml`：托管 runner 跑 static 与单测矩阵（mysql 8.0 / 5.7 + redis），
AOT 与镜像冒烟依赖私有 builder 镜像，放在 self-hosted runner 上 `workflow_dispatch` 手动触发。

## 多副本扩容（SO_REUSEPORT）

服务默认按容器核数起副本（`auto` = `min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)`，上限默认 4）：

```bash
docker compose up -d app                                          # auto：16 核机器 → 4 副本
TYPEPHP_SERVER_WORKERS=8 docker compose up -d app                  # 显式指定
TYPEPHP_SERVER_WORKERS_MAX=2 docker compose up -d app              # 收紧 auto 上限
TYPEPHP_SERVER_WORKERS=1 docker compose up -d app                  # 退回单进程
docker exec typephp-skeleton-app ps -ef | grep typephp-skeleton.bin   # 副本进程数
docker logs typephp-skeleton-app | grep reuse_port                    # pid=... reuse_port: on
```

实测（16 核同机，10s + 2s 预热）：random 36.4k → 96–108k（2.6–3.0×）、admin 13.3k → 18.1k（MySQL 卡住）、
static 11.9k → 22.2k；4 副本内存 77 MB，`docker stop` 0.4s / exit 0。

注意两件事：每副本各有独立连接池（4 × 32 = 128，MySQL 默认 `max_connections` 151 已偏紧）；
限流/计数/`InProcessStore` 会变成每副本一份配额，需要全局语义的放 Redis。
原理、坑与运维口径见 [`docs/Swoole多核与进程模型.md`](docs/Swoole多核与进程模型.md) §十。

## WebSocket（D1/D2，含心跳/跨副本）

与 HTTP 共用 8080 端口，路径 `/ws`，可选 `?uid=` 直接绑到连接注册表：

```bash
# 容器内跑冒烟客户端：upgrade → welcome → ping/pong → whoami → echo → close
docker run --rm --network typephp-skeleton_default -v "${PWD}:/app" -w /app \
  phpswoole/swoole:php8.4-alpine php scripts/ws-client.php --host=app --port=8080 --uid=42
```

- 业务回调实现 `Contracts\WebSocketHandlerInterface`（示例 `App\WebSocket\EchoHandler`）；
- 连接注册表 `Server\Connection\ConnectionRegistry`：`sendToId / sendToUid / sendToGroup / broadcast`，
  断连自动摘索引，`closeAll()` 供停机统一关长连接；
- **收帧必须用 `recv()` 循环**：`Swoole\Http\Response` 没有 `on()`，`$response->on('message', ...)` 会直接报
  `Call to undefined method`（AOT 下表现为握手成功但收不到帧）；每条 WS 连接占一个协程；
- **心跳**：`recv()` 以 `server.websocket_heartbeat_seconds`（默认 15s，`Config\Server::WEBSOCKET_HEARTBEAT_SECONDS`）为超时，
  空闲满一个间隔就 `ping()`，失败即断；计时逻辑在 `Server\Heartbeat`，与 SSE 的心跳同一套语义；
- **跨副本**：`RegistryHolder::sendToUid($uid, $msg)` / `broadcastAll($msg)` 先投本副本、再发 Redis pub/sub
  （`ws:relay`，`server.websocket_relay_*` 控制），各副本跳过自己发的、转发给本地连接；
  Redis 不可用时降级为只投本副本（返回 `relayed:false`）。手工验收：

```bash
curl "http://localhost:8080/api/test/ws/push?uid=42&msg=hello"
# → {"probe":"ws","pid":10,"target":{"type":"uid","value":"42"},"sent":1,"relayed":true,"connections":3}
```

## 定时任务（D4）

进程内 `TimerService`（不用 `Swoole\Timer`——AOT 下会静默退出）：

```php
$timers = new TimerService(0.05, null, $errorHandler);
$timers->tick('report.metrics', 60.0, fn () => Metrics::flush());
$timers->after('bootstrap.warmup', 3.0, fn () => Cache::warm());
```

- 先推进 next 再执行 → 回调抛异常不会连触发；慢任务不补跑积压；任务异常隔离；
- `Config\Timer::ENABLED` 总开关（`TYPEPHP_SKELETON_TIMER_ENABLED=0` 可关），`SWEEP_SECONDS` 默认 0.05；
- 验收：`curl http://localhost:8080/api/test/timer`，`ticks` 应≈`uptime`、`once_ran` 恒为 1、`boom_runs` 增长但 ticks 不受影响。

## SSE 事件流（D5）

与 HTTP 共用 8080 端口，路径 `/events`（`Config\Sse::PATH`，空串即关闭），只认 `GET`：

```bash
# 两个客户端订阅同一频道
curl -N "http://localhost:8080/events?channel=room&uid=alice"
curl -N "http://localhost:8080/events?channel=room"

# 往频道推一条：sent 是「本副本」命中数，relayed 表示是否已发到 Redis 中继
curl "http://localhost:8080/api/test/sse/push?channel=room&msg=hello"
# → {"probe":"sse","pid":10,"channel":"room","sent":2,"relayed":true}
```

- 每连接一个 `Coroutine\Channel`（`QUEUE_SIZE` 默认 64）做收敛写：`send()` 非阻塞入队（0.05s 超时，队列满/已关返 `false`），
  由连接自己的协程按序 `write()`，慢客户端不会拖住推送方；
- 空闲超过 `HEARTBEAT_SECONDS`（默认 15s）写一条 `: ping <time>` 注释帧，防中间层掐连接；
- 消息里的换行压成空格（`data:` 只占一行）；断连/停机时 `closeAll()` 统一写关闭哨兵并 `$response->close()`；
- **不进路由表**：`HttpServer::dispatch()` 在 WS 之后直接分流，长连接不计入 `InFlight`，否则优雅停机会等满 10s；
- **跨副本（D5.1）**：每条推送先投本副本、再发 Redis pub/sub（`sse:relay`），各副本订阅后转发给本地连接并跳过自己发的；
  Redis 不可用时自动降级为「只投本副本」，推送接口返回 `relayed:false`。实测 4 副本 8 个客户端，一次推送 8/8 全收到。

## 原生 TCP（D3）

独立端口 `9502`（`Config\Tcp::PORT`，`TYPEPHP_SKELETON_TCP_PORT=0` 可关），协议二选一：

| 协议 | 帧格式 | 适用 |
|---|---|---|
| `line`（默认） | `\n` 分隔，兼容 `\r\n` | telnet / 手写脚本调试 |
| `length_prefix` | 4 字节大端长度 + 负载 | 二进制、定长解析 |

```bash
# 容器内冒烟：ping→pong、hello→echo:hello、quit→不回包
docker run --rm --network typephp-skeleton_default -v "${PWD}:/app" -w /app \
  phpswoole/swoole:php8.4-alpine php scripts/tcp-client.php --host=app --port=9502
# 换协议：TYPEPHP_SKELETON_TCP_PROTOCOL=length_prefix 重启 app，再加 --protocol=length_prefix
```

- 业务只实现 `Contracts\TcpHandlerInterface`（`handle(string $frame, string $connectionId): ?string`，返回 null 不回包），
  示例 `App\Tcp\EchoHandler`；拆帧在 `Server\Tcp\FrameDecoder`（半包留存、粘包一次切多帧、超 `MAX_FRAME` 断连）；
- **多副本必须 `SO_REUSEPORT`**（由 `ListenConfig::reusePort` 透传）：否则第 2 个进程 bind 失败、直接少副本；
- 收帧用**阻塞 `recv()`**：带超时版空闲 1s 就返回 `false`，与「对端关闭」无法区分，会把空闲连接误断（实测踩过）；
- 停机：`TcpListener::stop()` 先 `shutdown()` 再逐个 `close()`，连接协程收到 `false` 自行退出（实测 433ms）。

## 路线图（对应总体规划）

- [x] 骨架：目录 / vendor/typephp-skeleton-core 组件化 / 配置类 / 路由 / Docker 双构建路径
- [x] M0 spike 前半（容器基线）：Swoole 6 协程 HTTP + PDO（SWOOLE_HOOK_ALL）在 Docker 容器内验证通过，
  10 协程并发 SELECT SLEEP(0.5) 实测 502ms（串行基线 5000ms）→ `Kernel::serve()` 确定采用协程常驻骨架
- [ ] M0 spike 后半：`tpc --php-builder='extensions: [swoole]; zts: on'` 编译验证协程穿越 AOT native 栈帧
- [x] A0 工程基线（PHPUnit 11.5 + php-cs-fixer @PSR12 + 包 version 约束）、A1 contracts 依赖倒置
- [x] A2 http 层（Swoole 请求适配 / 响应写出 / MimeTypes / UploadedFile），请求头·Cookie·上传·rawBody 往返无损
- [x] A3 server 层（ListenConfig / HttpServer / InFlight / DrainTrigger / ServerManager），SIGTERM 优雅停机在途请求不丢
- [x] A4 route 层（RouteCompiler / Route / RouteCollector / Dispatcher / UrlGenerator），动态路由 + 405 带 Allow + 具名反查
- [x] A5 kernel 管道（App / MiddlewareChain / ControllerInvoker / StaticFile / ExceptionHandler），参数注入 + 中间件洋葱 + 静态 304
- [x] A6 log 层（Logger / FileHandler 按日切割 + 8KB 缓冲 / StreamHandler / CoroutineLock / Line+JSON 格式），退出前刷盘
- [x] A7 config 层（Repository dot-key + Registry 静态表 + 环境变量覆盖 + 未知键告警 + 双向覆盖测试）
- [x] A8 cors 层（CorsMiddleware + CorsPolicy：origin 白名单/子域通配/预检 204/凭据回显/Vary 合并），挂在路由前阶段
- [x] A9 全仓迁移与回归（`Route::routes(collector)` 声明式注册、配置读取统一走 Repository、自检一份两用、`{id}` 示例接口）
- [x] B5 关联与预加载（`belongsTo` / `hasOne` / `hasMany` / `belongsToMany`，预加载固定查询条数）
- [x] B4 模型与分页（`Model` + `Paginator`：typed property、LSB、表名补全、未知键抛错）
- [x] B3 查询构造器（`Builder` + `Identifier`：参数绑定、标识符白名单、结构化 JOIN、无 `__call`）
- [x] B2 SQL 日志与慢查询（`QueryLogger` + `DB::select/execute`，阈值与全量开关走 Repository，敏感绑定打码）
- [x] B1 连接池（`ConnectionFactory` / `ConnectionPool` / `DB`），修复 PDO 并发崩溃
- [x] B5.5 AOT 兼容加固（12 项必要探针 + 修掉 `func_num_args` / 整除上取整 / 属性符号冲突三个静默坑）
- [x] B6 schema 包（`SchemaReader` + `ServerVersion`：库/表/列/索引/引擎，5.7 / 8.0 / 8.4 / 9.x 能力位裁剪字段）
- [x] B7 真实 CMS 库（`typephp_cms` 24 表、7 个跨库模型、`Model::$database`、菜单树、模型↔表结构一致性用例）
- [x] B8 CMS 只读接口（`/api/cms/news` 筛选排序、`/api/cms/news/{id}` 详情、`/api/cms/cate/tree` 树；`Builder::whereAnyLike`）
- [x] B9 CMS 写操作（新增 / 编辑 / 删除 + 白名单校验 + 回读真实行；`NewsWrite`）
- [x] C0 Redis 服务 + C1 RESP2 客户端（compose `redis:7-alpine`、自写协议、协程连接池、无 `__call`；`/api/test/redis`）
- [x] C2 cache 包（array / file / redis 三存储，类型标记编码 + Redis `INCRBY` 原子计数；`/api/test/cache`）
- [x] C3 session 包（Session/SessionManager、file+redis handler、cookie 下发与 regenerate；`/api/test/session`）
- [x] C4 validation 包（18 条内置规则、点号字段、ValidationException；`/api/test/validation`）
- [x] C5 event 包（类型化事件、类监听器、停止传播；`/api/test/event`）
- [x] C6 rate-limiter 包（固定窗口、进程内 + Redis、429 语义；`/api/test/ratelimit`）
- [x] C7 captcha 包（纯 PHP SVG 位图字形 / 算术题、一次性校验走 Cache 契约；`/api/test/captcha`）
- [x] E3 双库矩阵（mysql57 走 `profiles: matrix`，5.7.44 与 8.0 各 519 用例 / 2,471 断言全绿；`TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2` 切库）
- [x] E2 后半：包依赖方向检查（`scripts/check-deps.ps1`：声明 ⊆ docs 3.3 允许表、src 使用 ⊆ 声明；
      已补齐 database/log/orm/server 四包的欠声明并登记 config/redis 例外）
- [x] E1 六道门禁（`scripts/gate.ps1` 一条命令 + CI：static / phpunit 双库矩阵 / self-hosted AOT）
- [x] E0 多副本扩容（`TYPEPHP_SERVER_WORKERS=N` + `SO_REUSEPORT`：random 2.6–3.0×、admin 1.36×、static 1.87×；`docker stop` 0.4s 优雅退出）
- [x] D1 连接注册表（`ConnectionRegistry`：connectionId / uid / group、sendToUid/Group、断连摘索引、`closeAll`）
- [x] D2 WebSocket（同端口 `/ws` 升级 + `recv()` 收帧循环 + 回声示例；AOT 实测 upgrade/ping/echo/close 全通）
- [x] D4 定时任务（`TimerService`：tick/after/取消/异常隔离/不补跑积压；`/api/test/timer` 实测 ticks≈uptime）
- [x] D5 SSE（`/events` 分流 + 每连接队列收敛写 + 心跳 + 停机 `closeAll()`；双客户端收推送、`docker stop` 444ms 实测）
- [x] D5.1 SSE 跨副本中继（Redis pub/sub，origin 去重；4 副本 8 客户端一次推送 8/8 收到）
- [x] D2/D5.2 WS 心跳统一 + 跨副本中继（`Heartbeat` 统一 SSE/WS「空闲满间隔发心跳」语义，WS 心跳秒数改配置；
      `WsRelay` + `RegistryHolder::sendToUid/broadcastAll` 走 Redis 中继、origin 去重；`/api/test/ws/push` 验收端点）
- [x] D3 原生 TCP（`line` / `length_prefix` 拆帧 + `FrameDecoder` 半包/粘包/超限单测 + 多副本 REUSEPORT；9502 实测 ping/echo）
- [x] E4 验收包（`scripts/accept.ps1` 一条命令：编排 → 就绪 → 20 个 HTTP 端点 → SSE 首帧 → WS 冒烟 → TCP 探活，27 项全绿；
      自动清理旧 compose 项目残留同名容器；`-Rebuild` / `-Fresh` / `-SkipUp` 三种模式）
- [x] G3 AOT 编译（192 文件）+ G6 镜像重建与端点冒烟（2026-12-02，`/api/test/cache`、`/api/test/redis` 全绿，`RestartCount` 0）
- [x] T1 **TypePHP IDE Helper**（用户要求排到最后）：**第一阶段**`tools/ide-helper/generate.php`
      校验 `Repository::get()` 的字面量键必须都在 Registry 注册（拼错会静默走默认值），并生成
      `.phpstorm.meta.php` 提供键补全；**第二阶段**`tools/ide-helper/check-models.php` 校验 8 个模型属性 ↔
      24 张表结构（缺列/多列/类型族错配为 ERROR，可空性不一致为 WARN），两阶段都已接入门禁。
      做第二阶段时发现并修掉一个真 bug：双库矩阵里「@ mysql57」那遍实际一直连 8.0（测试读的是编译期常量，
      读不到 `TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER`），现在每遍 phpunit 汇总都带实际服务器版本。详见
      `docs/TypephpSkeleton框架基础建设.md` §10.48
- [x] Z1 后台契约层（`support/ApiResponse.php`：HTTP 恒 200 + `{code,msg,data}`、分页 `{count,list}`；
      `POST /api/admin/{resource}/{action}` 通配分发，未实现回 `code=404` 仍 200；AOT 实测通过，见 docs §10.41）
- [x] Z2 后台鉴权（`support/AdminInput.php` 表单/JSON 双通道；`AdminAuthService` 复用
      `md5(md5(pwd+salt))`、token 24 小时、`status=10` 才放行；验证码一次性且有尝试上限；
      `getCaptcha/login/logout/getInfo/changePwd` 五条端点；AOT 实测「登录→改密→再登录→改回→登出」
      全链路通过，见 docs §10.42）
- [x] Z3 通用 CRUD（`support/AdminResource.php` 注册 24 个资源：表名、可写列白名单、过滤列、
      搜索列、分类关联；`ResourceService` 一套代码实现 getList/getAll/getOne/add/save/delete，
      空串不生效、排序固定 id desc、列表裁掉 longtext、分类批量嵌套；鉴权上移到通配入口；
      24 资源 `getList` 与 news 增删改全链路 AOT 实测通过，见 docs §10.43）
- [x] Z4 菜单与下拉树（`MenuService`：`getMenu` 返回 `{dashboardGrid,permissions,menu}` 并按
      `admin_group.permission_ids` 过滤；7 棵 `get*Tree` 共用一套 `parent_id` 折树逻辑；
      实测 3 个根菜单 / 33 条权限 / 7 棵树全部 200。注意超管判定按数据改为 `is_admin=10`
      ——文档原写 99，但库里 99 是普通账号，见 docs §10.44）
- [x] Z5 上传（`uploadPic` / `uploadFile`：扩展名白名单 + 图片内容嗅探 + 5MB/20MB 分档 +
      随机重命名落 `public/upload/`，返回可直接访问的 `/upload/...`；同时写 `file` 台账；
      顺带修掉 `file.create_at` 是 int 时间戳、写 datetime 会被 MySQL 截断的问题，见 docs §10.45）
- [x] Z6 监控（`monitor/{overview,tableStatus,slowList,cleanSlow}`：进程事实 + `information_schema.TABLES`
      + `request_log` 现算耗时；慢请求阈值 100ms 保底、清理只删「慢且旧」，防一次误点清空日志，见 docs §10.46）
- [x] Z7 前台开放接口 + 收尾（`app/controller/Open/OpenController.php`：`/open/test`、`/open/uploadPic`、
      `/open/uploadFile`、`/open/messageUploadPic`、`/message/feedback`；上传逻辑抽成 `Service\Cms\UploadService`
      后前后台共用；`getVersion` 免 token；公开写入限流改为 **Redis 共享计数**——4 副本下 inprocess 各算各的
      等于没限，实测改成 redis 后同一 IP 第 4 次起 400，见 docs §10.47）
- [ ] **Z 阶段：CMS 接口对齐（最后一批，排在 T1 之后）**：把 `D:\code\zx-webman-cms`（webman 2.2.3）的
      **164 条 `/api/admin/**`** 接口在 TypePHP 上复刻为兼容层（全 POST、`{code,msg,data}`、HTTP 恒 200、
      `X-Token` 鉴权、`md5(md5(pwd+salt))` 密码），并接通前端 `C:\Users\zx\Desktop\phpmyadmin\admin_ui`。
      后台 24 资源 CRUD / 鉴权 / 菜单 / 上传 / 监控 / 前台 5 条已全部落地（Z1–Z7）；admin_ui 浏览器联调因前端目录
      不在本机未执行，改用契约自查 + 端到端 curl 覆盖。端点清单与风险见
      `docs/TypephpSkeleton框架基础建设.md` §12
- [x] 历史里程碑 M1–M8 已随「复刻 phpMyAdmin」目标移除，仅存档在 `docs/phpMyAdmin开发任务清单.md`

## 验收基线

0. `pwsh -NoProfile -File scripts/accept.ps1`（E4 验收包）一条命令全绿：起容器 → 等 `/doctor` →
   20 个 HTTP 端点 → `/events` 收 `: connected` → WS 冒烟 → TCP `ping→pong`，共 27 项；
   改过源码用 `-Rebuild`，模拟全新环境用 `-Fresh`（会清数据卷）
0.5 `pwsh -NoProfile -File scripts/accept-cms.ps1`（Z 契约验收）54 项：登录/菜单/7 棵树/24 资源 getList/
   news 增改删/4 条上传/监控 4 条/前台 5 条/限流 3+1/登出失效，跑完自动清测试数据（见 docs §10.50）
1. `php tests/run.php` 全 PASS（23 项，断言逻辑在 `support/SelfCheck.php`，与 `tests/SelfCheckTest.php` 共用同一份）
2. `php vendor/bin/phpunit` 全绿（560 用例 / 2,633 断言，mysql80 与 mysql57 各一遍；连不到 MySQL 时 database / schema / Cms* 集成用例自动 skip）
3. `php vendor/bin/php-cs-fixer fix --dry-run` 零差异
4. `docker compose build app` 编译零报错、容器可启动
5. `curl http://localhost:8080/` 返回 TypePhpSkeleton JSON
6. `curl http://localhost:8080/api/server/databases` 能列出 mysql80 实例的库列表
7. `/api/test/admin` 在并发 100 下压测零失败，容器 `RestartCount` 保持 0
8. `curl http://localhost:8080/api/test/aot` 的 `summary.required_failed` 为 0（必要项全绿，快照类允许与 Zend 不同）
9. `curl http://localhost:8080/api/server/table/typephp_test/admin` 返回 5 列 + 2 索引，`info.engine=InnoDB`、`info.auto_increment>0`（B6）
10. `curl "http://localhost:8080/api/test/cms?page=1&pageSize=5"` 返回 `table=typephp_cms.news`、`page.total=24`、`first_news_cate.name` 非空、`permission_roots=3`（B7）
11. `curl "http://localhost:8080/api/cms/news?cate=6&sortBy=create_at&sortDir=desc"` 返回只含 `news_cate_id=6`；`sortBy=evil` → 400；`/api/cms/news/999999` → 404（B8）
12. `POST /api/cms/news` 建一条 → 201 且响应里的 `count/admin_id/create_at` 与 `SELECT` 结果一致；`PUT` 只改传入字段；`DELETE` 两次依次 200 / 404（B9）


