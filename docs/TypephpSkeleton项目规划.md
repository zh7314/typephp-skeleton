# 用 TypePHP 从 0 复刻 phpMyAdmin 全功能 —— 项目规划（v2）

> **修订说明**：TypePHP 是 Swoole 官方的 **PHP AOT 编译器**（PHP 源码 → C++17 → 原生机器码，产物为原生可执行文件 / PHP 扩展 / 共享库），不是 TypeScript，也不是传统 Web 框架。
> 本规划基于 `phpMyAdmin-5.2.3-all-languages` 源码反推功能面，用 **TypePHP（后端）+ React/TypeScript（前端）** 从 0 重写。
> 关键约束：TypePHP 只支持一个可测试的 PHP 子集（PHP 8.4/8.5 ZTS），phpMyAdmin 老代码高度动态、**无法直接移植**，必须按其兼容性边界重写。

---

## 一、TypePHP 关键认知（决定架构的前提）

| 特性 | 事实 | 对本项目的影响 |
|---|---|---|
| 编译模型 | PHP → C++17 → 原生机器码，无解释器/无字节码/无 JIT 预热 | 部署产物是原生二进制，目标机无需 PHP 环境（bin/ext 模式仅需 `libphpx.so`） |
| 三种构建模式 | `-m bin`（可执行，需 `main()`）/ `-m ext`（PHP 扩展 .so/.dll）/ `-m lib`（共享库） | 后端可用 bin 模式做常驻服务，或 ext 模式挂进 PHP-FPM/CLI 运行时 |
| SAPI | bin 模式可选 `embed`（默认）/ `cli` / `fpm`，`--php-builder` 可从 php-src 构建私有静态运行时 | fpm 目标 = 传统 Nginx+FPM 部署路径；embed = 单二进制常驻进程 |
| PHP 版本 | 8.4 / 8.5 ZTS，严格类型恒开（等价 strict_types=1，无弱类型强转） | 全部代码必须写严格类型，不能依赖弱类型行为 |
| 支持的扩展 | 内置 curl、openssl、pdo、mbstring 等常用扩展，`ext-deps: [pdo_mysql]` 声明依赖；**PECL 扩展需适配后使用** | 数据库层用 **PDO (pdo_mysql)**；⚠️ Swoole 扩展本身未见适配，不要把架构押在 Swoole 协程上 |
| 类型系统 | 原生 `int/float/bool` 直映 C++ 标量；`bigInt/decimal/bigFloat`（GMP/libmpdec/MPFR）；强类型容器 `std::vector/map/orderedMap`（比 PHP 数组快约 10 倍） | 元数据缓存、导入导出批处理等热点用强类型容器 |
| C++ 互操作 | `.stub.php` 声明 C++ API，PHP/C++ 双向调用 | 性能热点（如大文件导入的 SQL 切分）可下沉 C++ |
| Composer | `embedded-files: [vendor]` 打包进二进制（OPcache 字节码形态），或直接把依赖源码纳入 `sources` 编译 | 依赖越少越好，优先自研轻量组件 |
| ⚠️ 兼容性边界 | 只支持一个定义明确的 PHP 子集：全局作用域仅声明（可执行代码必须在函数/方法内）；bin 模式强制 `main()` 签名；禁止 `eval`；Nano 模式禁 `require/include`、匿名类；部分动态引用/反射/closure 模式不支持 | **这是本项目最大的技术约束**：从第一天起就要在 CI 里跑 `tpc` 编译校验，防止写出编译不过的 PHP |
| 成熟度/协议 | 活跃开发中（pre-1.0），GPL-3.0 开源免费商用 | 锁定版本、白名单化语言特性；项目自身也是 GPL 生态 |

> 结论：**架构哲学 = "用严格类型 PHP 写一个可被 AOT 编译的常驻后端"**。凡是依赖 PHP 动态特性的写法（变量变量、动态 include 模板、eval、`create_function` 式动态调用）一律禁用。

---

## 二、总体架构与部署形态

### 2.1 运行形态：**Docker 容器部署，单容器直接跑**（已确认）

TypePHP bin/embed 模式的产物仍依赖 `libphp.so`、`libphpx.so` 和 GMP/MPFR 动态库，手工部署麻烦——**Docker 多阶段构建正好把这个问题封装掉**：

| 阶段 | 基础镜像 | 做什么 |
|---|---|---|
| `frontend` | `node:20-alpine` | Vite 构建 React SPA → 产物 `dist/`（通过 `embedded-files` 打进二进制，或由 Nginx 容器托管） |
| `builder` | `ubuntu:24.04` | 装 PHP 8.4 ZTS（`--enable-embed=shared`）+ PHPX（cmake）+ tpc（GitHub Releases）→ `tpc project.yml -O2` 编译出原生二进制 |
| `runtime` | `ubuntu:24.04`（或 `debian:bookworm-slim`） | 只拷贝：编译产物 + `libphp.so` + `libphpx.so` + `libgmp/libmpfr` 等运行库 + 静态资源，`EXPOSE 8080`，`CMD ["./typeadmin"]` |

三个备选运行时方案（按推荐排序）：

| 方案 | 做法 | 优劣 |
|---|---|---|
| **① bin/embed + 多阶段镜像（推荐）** | builder 编译，runtime 拷二进制+so 库 | 单容器、启动即常驻 HTTP 服务；镜像约 200–300MB，可控 |
| ② `--php-builder` 私有静态运行时 | tpc 编译时从 php-src 构建私有静态运行时 | 产物更自包含，但构建慢、镜像构建复杂，作为二期优化 |
| ③ ext 模式 + `php:8.4-fpm` 官方镜像 | 业务编成扩展挂进 FPM + Nginx 容器 | 兜底方案：若 bin 骨架受阻，退回此路，仍是全容器化 |

开发期本地不装 TypePHP 也行：**用 `docker build` 的 builder 阶段直接编译**（或起一个带工具链的 dev 容器挂载源码热编译），Windows 本机零环境依赖。

### 2.2 技术栈

| 层 | 选型 | 说明 |
|---|---|---|
| 后端语言 | PHP 8.4（严格类型）+ TypePHP AOT（`tpc project.yml -O2`） | 恒开 strict 语义，天然契合 |
| 数据库驱动 | **PDO / pdo_mysql**（`ext-deps` 声明） | phpMyAdmin 本身就是元数据浏览器，不用 ORM |
| 元数据 | `information_schema` + `SHOW` 系列命令 | 屏蔽 MySQL 5.7/8.0/MariaDB 差异 |
| SQL 解析 | 自研语句拆分器（热点可 C++ 互操作）；可参考 phpMyAdmin 的 `Sql` 类逻辑用 PHP 重写 | 避免 vendor 依赖过多 |
| 会话/认证 | 自研：argon2id 密码散列 + 签名 cookie + TOTP（`ext openssl`） | 对应 phpMyAdmin cookie 认证 + 2FA |
| 实时推送 | SSE（Server-Sent Events）而非 WebSocket | bin 骨架下 SSE 实现简单，足够覆盖导入进度/监控图表 |
| 前端 | React 18 + TypeScript + Vite + Ant Design 5 | 前端与后端语言无关，TS 只在前端层 |
| 前端编辑器 | CodeMirror 6（SQL 高亮 + 表/列自动补全） | |
| 前端表格 | TanStack Table（虚拟滚动，百万行浏览） | |
| ER 设计器 | React Flow (xyflow) | 对应 phpMyAdmin Designer |
| 图表 | ECharts | 状态监控 / Profiler，替代 jqplot |
| 构建 | `tpc project.yml`（后端，Docker builder 阶段内编译）+ Vite（前端）+ Docker 多阶段构建 | CI：PHPUnit 测试 + tpc 编译校验双轨 |

### 2.3 架构图

```
┌──────────────────── Browser ────────────────────┐
│ React SPA：导航树 / SQL编辑器 / 结果网格 /        │
│ ER设计器(React Flow) / 监控图表(ECharts+SSE)     │
└───────────┬─────────────────────────────────────┘
            │ REST /api + SSE /events
┌───────────┴──── TypePHP 原生二进制（bin/embed）────┐
│ HttpKernel（薄骨架：路由/请求响应/SSE/静态资源）     │
│ AuthService（多服务器profile、签名cookie、2FA）    │
│ ConnectionPool（每会话独立PDO连接，USE隔离）        │
│ MetadataService（库/表/列/索引/外键/分区 元数据）   │
│ SqlExecutor（多语句拆分、多结果集、Profiler）       │
│ TableOps/DbOps/RoutineService/PrivilegeService   │
│ ImportExportService（插件化流式管道，热点C++）      │
│ StorageService（书签/历史/偏好 → 配置存储表）       │
└───────────┬──────────────────────────────────────┘
            │ pdo_mysql
     MySQL 5.7 / 8.0 / MariaDB（多实例）
```

### 2.4 Docker 容器化部署（核心交付物）

**多阶段 Dockerfile（目标形态）**：

```dockerfile
# ---- 阶段 1：前端构建 ----
FROM node:20-alpine AS frontend
WORKDIR /app/web
COPY web/ ./
RUN npm ci && npm run build          # 产出 dist/

# ---- 阶段 2：TypePHP 编译 ----
FROM ubuntu:24.04 AS builder
RUN apt-get update && apt-get install -y \
    build-essential cmake vendor/typephp-skeleton-config libgmp-dev libmpfr-dev \
    curl ca-certificates && rm -rf /var/lib/apt/lists/*
# PHP 8.4 ZTS + embed SAPI（或用预编译 PHP 到 /opt/php-8.4）
RUN install-php-8.4-zts-embed.sh     # 封装为脚本，见 M0
ENV PHP_HOME=/opt/php-8.4 PHPX_HOME=/opt/phpx
# PHPX 源码编译
RUN git clone https://github.com/swoole/phpx.git /opt/phpx \
 && cmake -S /opt/phpx -B /opt/phpx/build -DCMAKE_BUILD_TYPE=Release \
      -DBUILD_TESTS=OFF -Dphp_dir=$PHP_HOME \
 && cmake --build /opt/phpx/build --parallel $(nproc) --target phpx
# tpc 编译器（GitHub Releases 自举二进制）
RUN curl -L https://github.com/swoole/typephp/releases/download/<ver>/tpc_v<ver>_linux_x64_php8.4.*-zts.tar.gz \
    | tar -xz -C /usr/local/bin && chmod +x /usr/local/bin/tpc
WORKDIR /build
COPY src/ ./src/
COPY native/ ./native/
COPY project.yml ./
RUN tpc project.yml -O2 -o typeadmin

# ---- 阶段 3：极简运行镜像 ----
FROM ubuntu:24.04 AS runtime
RUN apt-get update && apt-get install -y libgmp10 libmpfr12 && rm -rf /var/lib/apt/lists/*
COPY --from=builder /build/typeadmin /app/typeadmin
COPY --from=builder /opt/php-8.4/lib/libphp.so   /app/lib/
COPY --from=builder /opt/phpx/lib/libphpx.so     /app/lib/
COPY --from=frontend /app/web/dist /app/public/
ENV LD_LIBRARY_PATH=/app/lib
WORKDIR /app
EXPOSE 8080
CMD ["./typeadmin"]
```

**docker-compose.yml（一键起全栈）**：

```yaml
services:
  app:
    build: .
    ports: ["8080:8080"]
    environment:
      TYPEADMIN_DEFAULT_HOST: mysql80
  mysql57:
    image: mysql:5.7
    environment: { MYSQL_ROOT_PASSWORD: root }
    command: --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci
  mysql80:
    image: mysql:8.0
    environment: { MYSQL_ROOT_PASSWORD: root }
    command: --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci
```

> 开发工作流：`docker compose up mysql80 -d` 起数据库 → 本地 `php -S` 跑业务（或 dev 容器挂载源码 `tpc --dry` 快速校验）→ `docker compose build app` 出镜像 → `docker compose up` 全栈联调。`docker compose build` 即发布，产物直接是可运行的容器。

---

## 三、phpMyAdmin 功能全景与优先级

（功能面按源码 `Controllers/{Server,Database,Table,Sql,Export,Import,Config,Preferences,Setup,Transformation,View}` + `Navigation/Designer/Partitioning/ConfigStorage` 反推）

### P0（MVP 主干）
| 模块 | 功能 |
|---|---|
| 认证 | cookie 登录、多服务器 profile、临时主机连接 |
| 导航 | 服务器→库→表 三级树、搜索过滤、建/删库表 |
| SQL | 多语句执行、多结果集、分页排序筛选、行内 UPDATE/DELETE/INSERT（含 NULL/BLOB） |
| 表结构 | 列 CRUD、索引管理、utf8mb4 排序规则、引擎信息 |
| 表操作 | 重命名/复制/清空/维护（CHECK/OPTIMIZE/REPAIR/ANALYZE） |
| 插入/搜索 | 表单式插入（函数选择器）、单表搜索 |
| 导入导出 | SQL 导出（结构+数据+选项）、SQL/CSV 流式导入（进度 SSE）、zip/gzip |
| 服务器 | 首页仪表盘、用户与权限（全局/库级）、进程列表与 KILL |
| 元数据基座 | information_schema 全封装，MySQL 5.7/8.0 双版本分支 |

### P1
视图/触发器/存储过程/函数/事件管理；查询历史与书签；服务器变量查看与动态修改；实时监控（SSE + ECharts）；CSV/JSON 导出；表级/列级权限矩阵；用户偏好；中英 i18n；深浅主题。

### P2
Designer ER 图（React Flow，外键关系可视化、生成 SQL、导出 PNG）；分区管理；生成列；外键管理页；PMADB 对应物（配置存储表集：书签/历史/关系/追踪）；TOTP 双因子；Profiler 可视化；GIS 数据地图渲染（WKT + Leaflet）；Setup 安装向导。

### P3（可砍）
变换 Transformations；中央列；追踪 Tracking 完整版；PDF/LaTeX/MediaWiki/YAML 等长尾导出格式；binlog 查看；复制管理完整版。

---

## 四、里程碑（从 0 开始）

### M0：工具链与骨架（第 1 周）
- [ ] Docker 化工具链：编写 builder 基础镜像（PHP 8.4 ZTS embed + PHPX + tpc），本机无需装任何环境
- [ ] `project.yml`：sources / build-dir / `ext-deps: [pdo_mysql, curl]` / `embedded-files`
- [ ] HttpKernel 骨架：`main()` + bin/embed 常驻 HTTP 骨架（或 ext+FPM 双模式）+ 路由 + JSON 响应 + SSE
- [ ] 前端 Vite + React + AntD 骨架 + 布局（顶栏/导航树占位）
- [ ] Docker Compose：mysql57 + mysql80 + app 三容器，`docker compose up` 一键起全栈
- [ ] **CI 双轨：PHPUnit 全绿 + Docker builder 内 `tpc` 编译零报错**（兼容性护栏，最关键的一步）

### M1：连接与导航（第 2 周）
- [ ] 登录（cookie 会话）+ 多服务器 profile + ConnectionPool
- [ ] 导航树（懒加载/过滤）+ 建删库表
- [ ] 服务器仪表盘（版本/字符集/引擎/运行时间）

### M2：SQL 执行与结果展示（第 3–4 周，最重）
- [ ] SqlExecutor：多语句拆分（自研解析，热点可 C++ 下沉）、多结果集、只读模式
- [ ] CodeMirror 编辑器：高亮 + 补全 + 执行快捷键
- [ ] 结果网格：分页/排序/筛选 + 行内编辑（主键 WHERE 回写，无主键表全行匹配 + 警示）
- [ ] 查询历史 + 书签

### M3：表级管理（第 5–6 周）
- [ ] 结构页：列/索引 CRUD（严格 utf8mb4_general_ci）
- [ ] 操作页：重命名/复制/清空/维护
- [ ] 插入页：表单 + 函数选择器 + BLOB 上传
- [ ] 搜索页：单表搜索 + QBE 构建器
- [ ] 视图/触发器/存储过程/函数/事件 CRUD

### M4：导入导出（第 7 周）
- [ ] 插件化导出管道：SQL → CSV → JSON；zip/gzip
- [ ] SQL 流式分块导入 + SSE 进度 + 错误容忍选项（利用 AOT 性能优势做大文件）
- [ ] CSV 导入（分隔符/转义/列映射）

### M5：服务器级管理（第 8 周）
- [ ] 用户与权限：CRUD、全局/库/表/列四级矩阵、SHOW GRANTS 导出
- [ ] 进程列表与 KILL、服务器变量查看与动态修改
- [ ] SSE 实时监控 + ECharts 图表 + 简单 Advisor

### M6：设计器与高级（第 9–10 周）
- [ ] Designer：React Flow ER 图、关系可视化、生成 SQL、导出 PNG
- [ ] 分区/生成列/外键管理；GIS 点位渲染；变换最小集（图片列预览/链接化）

### M7：配置存储与偏好（第 11 周）
- [ ] 配置存储表集（书签/历史/关系/追踪/偏好）自动安装
- [ ] 用户偏好页、主题、i18n 覆盖

### M8：安全与收尾（第 12 周）
- [ ] TOTP 2FA、登录限速、CSRF、SQL 注入审计（元数据值全参数化）
- [ ] Setup 向导（生成项目配置）
- [ ] E2E 回归 + 百万行虚拟滚动压测 + 发布构建（Docker 多阶段镜像，`docker compose build` 出正式交付物）
- [ ] 文档：README、部署手册、功能对标矩阵核对

---

## 五、仓库目录结构

```
typeadmin/
├── src/                        # 后端（全部严格类型 PHP，tpc 编译目标）
│   ├── kernel/                 # HttpKernel：路由/请求响应/SSE/静态资源（bin 骨架）
│   ├── auth/                   # 会话、多服务器 profile、2FA
│   ├── connection/             # PDO 连接池、USE 隔离
│   ├── metadata/               # information_schema 封装（含 5.7/8.0 分支）
│   ├── sql/                    # 执行器、语句拆分、Profiler、历史
│   ├── table/                  # 结构/操作/插入/搜索
│   ├── database/               # 库级操作
│   ├── server/                 # 用户权限/变量/进程/监控
│   ├── import-export/          # 插件化流式管道
│   ├── designer/               # 关系数据
│   ├── storage/                # 配置存储表（PMADB 对应物）
│   └── main.php                # main(int $argc, array $argv): void 入口
├── native/                     # 可选 C++ 互操作源（SQL 切分内核等）
│   ├── include/
│   └── sqlsplit.cpp + sqlsplit.stub.php
├── web/                        # React + TS 前端
│   └── src/features/{navigation,sql-editor,table,designer,server,import-export}
├── tests/                      # PHPUnit + PHPT
├── docker-compose.yml          # mysql57 + mysql80 + app
├── project.yml                 # tpc 项目配置
└── .github/workflows/ci.yml    # PHPUnit + tpc 编译校验双轨
```

---

## 六、风险与对策

| 风险 | 等级 | 对策 |
|---|---|---|
| **TypePHP 兼容性边界**（禁 eval、全局作用域仅声明、动态特性受限、pre-1.0） | 🔴 高 | 从第一天起 CI 强制 `tpc` 编译校验；建立团队语言特性白名单；锁定 TypePHP 版本；用 `--dry` 快速预检 |
| ~~Swoole 协程扩展未适配~~ **已修正（依据本地 typephp/docs 最新文档，2026-11）** | 🟡 中 | ① `php-builder` 官方支持把 PECL 扩展编进私有运行时，示例明确列出 `extensions: [swoole, mongodb]`（LIBPHP_INSTALLER.md）——即 bin/cli/fpm 模式的产物**可以加载 Swoole 扩展**；② 普通模式（bin/ext/lib）已支持 Fiber/Generator（generator 编译为 FiberGenerator，跨 Fiber suspend 的 native 局部变量 root 已有 PHPT 验证），仅 Nano/WASI 模式禁用。**待验证项**：Swoole 协程调度穿越 AOT native 栈帧、`Runtime::enableCoroutine` hook PDO 后的实际兼容性，官方无明确承诺 → M0 增加 spike 实测；通过则升级为协程常驻服务架构，不通过则退多进程骨架 |
| 大 vendor 依赖嵌入复杂（OPcache 字节码打包限制多） | 🟡 中 | vendor 依赖压到最少（甚至零依赖自研），第三方库只选纯 PHP 且无动态特性的；或直接纳入 sources 编译 |
| MySQL 5.7/8.0 元数据与语法差异 | 🟡 中 | MetadataService 版本分支 + CI 双实例回归 |
| 大文件导入内存 | 🟡 中 | 全链路流式（文件流→逐语句→批量执行），进度走 SSE；必要时 C++ 切分内核 |
| 无主键表行内编辑歧义 | 🟢 低 | 全列 WHERE 回写 + 行数校验 + 明确警示 |
| 范围失控（长尾格式/多语言） | 🟢 低 | 严格按 P0→P3 分层，P3 可砍 |

---

## 七、工作量粗估

| 阶段 | 人月（1 名全栈） |
|---|---|
| M0–M1 工具链/骨架/导航 | 0.6（TypePHP 学习曲线 + bin 骨架） |
| M2 SQL 核心 | 1.0 |
| M3 表管理 | 1.0 |
| M4 导入导出 | 0.5 |
| M5 服务器管理 | 0.5 |
| M6 设计器与高级 | 1.0 |
| M7–M8 收尾 | 1.0 |
| **合计** | **约 5.5–6 人月**（AI 辅助可压至 2–3 个月） |

> 与 TypeScript 方案相比的差异：多了 TypePHP 工具链与兼容性护栏成本（约 +2 周），换来源码保护（交付物是原生二进制）与 AOT 运行性能。

---

## 八、第一步行动清单（确认后即可开工）

1. 编写 Docker builder 基础镜像（PHP 8.4 ZTS embed + PHPX + tpc），`docker build` 跑通 hello.php 编译与运行
2. **Swoole 协程 spike（关键验证）**：`--php-builder='extensions: [swoole]; zts: on'` 编译一个最小常驻程序，实测 `Swoole\Http\Server` + `Runtime::enableCoroutine` + PDO hook 在 AOT 产物里是否正常——通过则采用协程常驻服务骨架，不通过则用多进程骨架（此结果决定 HTTP 骨架形态）
3. 建仓库骨架：`src/main.php` + `project.yml` + CI 双轨
4. Docker 内 `tpc` 编译 hello → bin 模式常驻 HTTP 骨架最小验证
5. `docker compose up` 起 mysql57/mysql80 + app 三容器，跑通 PDO 元数据查询 → M1 开工
