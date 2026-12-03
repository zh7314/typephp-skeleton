# typephp-skeleton

TypePHP AOT + Swoole 协程框架骨架：PHP 源码经 `tpc` 编译成单个可执行文件（`.bin`），
运行镜像只有 `ubuntu:22.04`，不装 PHP、不装扩展。

**这个仓库只放框架。** 业务代码（CMS 后台、权限、新闻、上传、监控等）已拆分到
`typephp-skeleton-cms`，两者共用同一套包依赖与构建方式；业务项目在自己的
`Config\Route`、`App\Controller`、`App\Service` 上叠加即可，不需要改骨架内部。

## 一个健康检查 + 三个测试接口

| 接口 | 用途 | 依赖 |
| --- | --- | --- |
| `GET /doctor` | 运行时环境：PHP 版本 / SAPI / pdo_mysql / swoole / 副本状态；加 `?aot=1` 附带 AOT 语言级探针结果（`required_failed` 必须为 0） | 无 |
| `GET /api/test/random` | 纯计算链路：路由 → 控制器 → JSON | 无 |
| `GET /api/test/admin` | 数据链路：连接池 → PDO → `typephp_test.admin` 随机一条（返回含中文，乱码即 utf8mb4 断了） | mysql80 |
| `GET /api/test/static` | 静态文件链路：`public/test/demo.html` 以 `text/html` 返回 | `public/test/demo.html` |

```bash
curl http://127.0.0.1:8080/doctor
curl 'http://127.0.0.1:8080/doctor?aot=1'
curl http://127.0.0.1:8080/api/test/random
curl http://127.0.0.1:8080/api/test/admin
curl http://127.0.0.1:8080/api/test/static
```

## 目录

```
app/
  controller/        IndexController（/doctor）、TestController（random / admin / static）
  middleware/        RequestLogMiddleware（HTTP 访问日志示例）
  Event/ Listener/   事件与监听器示例
  Timer/             DemoTimers（进程内定时任务示例）
  Tcp/ WebSocket/    原生 TCP / WebSocket 回显示例
config/              路由、中间件、数据库、Redis、缓存、会话、限流、验证码、SSE、TCP、Timer
support/             App 引导、AotCompat 探针、SelfCheck、WorkerStatus、Events 门面
vendor/typephp-skeleton-core/  第一方包（http / kernel / route / database / orm / schema /
                               redis / cache / session / validation / event / rate-limiter /
                               captcha / log / config / cors / server / contracts）
docker/mysql80-init/ typephp_test 初始化（utf8mb4 + utf8mb4_general_ci，兼容 5.7/8.0）
scripts/             gate.ps1（提交门禁）、accept.ps1（验收）、check-deps.ps1、ws/tcp 客户端
tools/ide-helper/    配置键检查、模型 ↔ 表结构检查
```

## 快速开始

```powershell
docker compose up -d mysql80 redis app
curl.exe --noproxy '*' http://127.0.0.1:8080/doctor
```

改代码后必须重建镜像（AOT 二进制烘焙在镜像里，没有热重载）：

```powershell
docker compose build app; docker compose up -d app
```

单独出编译产物（写 `dist/`，约 40s）：

```powershell
docker compose run --rm builder-glibc
```

## 门禁与验收

```powershell
pwsh -NoProfile -File scripts\gate.ps1 -DualDb   # 11 道：composer / 依赖方向 / 配置键 / 风格 /
                                                 # 自检 / 模型 schema ×2 / PHPUnit ×2 / AOT / 镜像冒烟
pwsh -NoProfile -File scripts\accept.ps1         # 容器编排 → 三接口 → SSE → WS → TCP
```

`-SkipAot -SkipSmoke` 可只跑前四道（改文档/测试时用）。

## 数据库

- MySQL 8.0（33068）与 5.7（33067，`--profile matrix`）双代矩阵，Redis 16379。
- `typephp_test` 只放 ORM / Database 包集成测试用的夹具表（`admin`），建表见
  `docker/mysql80-init/01_admin.sql`。
- 排序规则统一 `utf8mb4_general_ci`，不要用 `0900_ai_ci` / `unicode_ci`（5.7 不认前者）。

## 约定

- 配置一律走 `TypePhpSkeleton\Config\Repository::get()`，环境变量名是 `TYPEPHP_SKELETON_<KEY>`；
  新增键要在 `php tools/ide-helper/generate.php` 里登记，否则门禁拦。
- 包依赖方向由 `scripts/check-deps.ps1` 守：`declared ⊆ allowed`、`src 使用 ⊆ 声明`。
- AOT 下不要用 `Swoole\Coroutine::defer()` 与 `Swoole\Timer::tick()`：worker 会以 rc=255
  静默退出（已实测），定时任务统一走 `TypePhpSkeleton\Server\Timer\TimerService`。

历史与细节见 `docs/框架说明-完整版.md`（拆分前版本，接口表以本文件为准）。
