# TypePhpSkeleton

**用 TypePHP（Swoole 官方 PHP AOT 编译器）从 0 复刻 phpMyAdmin 全功能。**
代码骨架参考 `webman-2.2.3`，编译底座复用 `docker-typephp-builder`（tinywan/typephp-builder）。

- 项目总体规划见上级目录 `../TypeAdmin项目规划.md`
- **开发与组件规范（vendor/typephp-skeleton-core Composer 包标准 / TypePHP 编码铁律）：`docs/开发与组件规范.md`**
- TypePHP 兼容性边界：`../typephp/docs/zh-cn/INCOMPATIBLE_PHP_FEATURES.md`

---

## 目录结构（webman 风格 + vendor→vendor/typephp-skeleton-core 改造）

```
typephp-skeleton/              # 仓库根（编译产物同名）
├── app/                      # 业务层（webman 同构；目录用 StudlyCaps 以匹配 App\ 命名空间）
│   ├── Controller/           #   控制器：Server / Database / Table / Sql 域
│   ├── Middleware/           #   中间件
│   ├── Service/              #   业务服务
│   ├── Model/                #   数据模型
│   └── Util/                 #   工具
├── config/                   # 配置层 —— ⚠️ 与 webman 的关键差异
│   ├── App.php               #   webman 的 config/*.php return 数组无法被
│   ├── Database.php          #   TypePHP 编译（全局作用域只允许声明），
│   ├── Server.php            #   故改为「类常量 + 静态方法」
│   └── Route.php             #   路由表："GET /path" => [Class, method]
├── vendor/typephp-skeleton-core/                      # ⚠️ vendor→vendor/typephp-skeleton-core：第一方组件库（原 vendor 位置）
│   ├── kernel/               #   HTTP 内核：Kernel/Router/Request/Response
│   ├── database/             #   PDO 连接 + information_schema 元数据服务
│   └── contracts/            #   接口契约（MiddlewareInterface 等）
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
└── tests/run.php             # 骨架自检（php tests/run.php）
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

## 路线图（对应总体规划）

- [x] 骨架：目录 / vendor/typephp-skeleton-core 组件化 / 配置类 / 路由 / Docker 双构建路径
- [x] M0 spike 前半（容器基线）：Swoole 6 协程 HTTP + PDO（SWOOLE_HOOK_ALL）在 Docker 容器内验证通过，
  10 协程并发 SELECT SLEEP(0.5) 实测 502ms（串行基线 5000ms）→ `Kernel::serve()` 确定采用协程常驻骨架
- [ ] M0 spike 后半：`tpc --php-builder='extensions: [swoole]; zts: on'` 编译验证协程穿越 AOT native 栈帧
- [ ] M1 连接与导航 → M8 安全收尾（详见 `docs/TypephpSkeleton项目规划.md`）

## 验收基线

1. `php tests/run.php` 全 PASS（路由/404/配置）
2. `docker compose build app` 编译零报错、容器可启动
3. `curl http://localhost:8080/` 返回 TypePhpSkeleton JSON
4. `curl http://localhost:8080/api/server/databases` 能列出 mysql80 实例的库列表
