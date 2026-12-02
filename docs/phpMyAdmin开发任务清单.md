# phpMyAdmin 5.2.3 → typephp-skeleton 开发任务清单

> **已归档（2026-12-02）**：项目已移除「复刻 phpMyAdmin 全功能」目标，本清单仅作历史参考，
> 不再作为必达里程碑。当前定位见 `TypephpSkeleton框架基础建设.md` 开头的「目标调整」。

> 源码基准：`C:\Users\zx\Desktop\phpmyadmin\phpMyAdmin-5.2.3-all-languages`（2343 个 PHP 文件）
> 总规划：见 `TypephpSkeleton项目规划.md`（M0–M8 里程碑 / P0–P3 优先级），本文档把源码模块逐个落成可开发任务。
> 任务 ID 规范：`T-M<里程碑>-<序号>`；验收标准里的"编译"均指 tpc AOT 编译通过且行为正确（双 skill 自检）。

## 一、源码模块 → 任务映射总表

| phpMyAdmin 模块（libraries/classes） | 文件数 | 对应骨架任务域 | 里程碑 | 优先级 |
|---|---:|---|---|---|
| Config（45） | 45 | 配置系统（config 类 + 静态方法化） | M0/M7 | P0 |
| Controllers/Database（19）+ Database（11） | 30 | 库级操作：建/删/改库、状态、授权 | M1 | P0 |
| Controllers/Server（14）+ Server（13） | 27 | 服务器级：进程/变量/状态/权限/日志 | M5 | P1 |
| Controllers/Table（29）+ Table（5） | 34 | 表级操作：结构/浏览/操作/触发器等 | M3 | P0 |
| Controllers/Sql（6）+ Query（4）+ Dbal（8） | 18 | SQL 执行内核与结果集 | M2 | P0 |
| Navigation（24） | 24 | 左侧导航树（库/表/事件/视图分组） | M1 | P0 |
| Plugins/Export（15）+ Export（3）+ Controllers/Export（3） | 21 | 导出引擎（SQL/CSV/JSON/...15 格式） | M4 | P1 |
| Plugins/Import（9）+ Import（2）+ Controllers/Import（3） | 14 | 导入引擎（SQL/CSV/ODS/...8 格式） | M4 | P1 |
| Plugins/Auth（4） | 4 | 认证体系（Cookie/Http/Signon） | M8 | P0 |
| Plugins/TwoFactor（5）+ WebAuthn（6） | 11 | 双因子认证（TOTP/WebAuthn/Key） | M8 | P2 |
| ConfigStorage（22） | 22 | pmadb 配置存储（书签/历史/关系等） | M7 | P1 |
| Engines（12） | 12 | 存储引擎页（InnoDB/MyISAM/Aria...） | M3/M5 | P1 |
| Partitioning（4） | 4 | 分区管理 | M3 | P2 |
| Gis（10） | 10 | GIS 数据可视化（SVG/WKT） | M6 | P3 |
| Plugins/Schema（7） | 7 | 设计器/ER 图导出（PDF/SVG/DIA/EPS） | M6 | P2 |
| Plugins/Transformations（~20+） | 20+ | 字段变换（Link/PreApPend/图像等） | M6 | P3 |
| Controllers/Preferences（8） | 8 | 用户偏好设置 | M7 | P1 |
| Controllers/Setup（5）+ Setup（3）+ setup/ | 8+ | 安装向导 | M8 | P1 |
| Charsets（2）+ Crypto（1）+ Http（2）+ Image（1） | 6 | 基础设施（字符集/加解密/HTTP/图像） | M0/M8 | P0 |
| Twig（12）+ templates/（~350 模板） | 362 | 视图层（迁移为编译安全的输出方案） | 全程 | P0 |

## 二、按里程碑任务详表

### M0：工具链与骨架（已完成 ✅）

| ID | 任务 | 状态 | 产物 |
|---|---|---|---|
| T-M0-01 | TypePHP 铁律梳理 + 双 skill（typephp-aot / internals） | ✅ | docs/ 双 skill |
| T-M0-02 | webman 式骨架（vendor/typephp-skeleton-core 三组件包） | ✅ | 骨架仓库 |
| T-M0-03 | docker 编译引擎 + compose + 定制 builder 镜像（swoole 6.3.0） | ✅ | docker/builder/Dockerfile |
| T-M0-04 | Spike-A Fiber 穿越 native 栈帧 / Spike-B AOT+Swoole 协程 HTTP | ✅ | /parallel 10 协程 501ms |

### M1：连接与导航（第 2 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M1-01 | 服务器连接层：DSN 配置、PDO 协程连接池（mysql57/80 双代） | Dbal/、Config/ | 协程并发查询不串连接；utf8mb4_general_ci 全链路 |
| T-M1-02 | 登录页 + Cookie 认证会话 | Plugins/Auth/AuthenticationCookie.php | 登录/登出/超时重登；密码 blowfish 加密（Crypto/） |
| T-M1-03 | 左侧导航树：库列表→表列表两级懒加载 | Navigation/（24 类） | 大库（>100 表）分页不卡；树状态可折叠记忆 |
| T-M1-04 | 数据库概览页：建库/删库/改库/复制库 | Controllers/Database/（19 个） | 建库字符集排序规则可选；危险操作二次确认 |
| T-M1-05 | 数据库状态页：空间/行数统计排序 | Database/、Controllers/Database/ | 数值排序正确；utf8mb4 体积计算与 5.7/8.0 兼容 |

### M2：SQL 执行与结果展示（第 3–4 周，最重）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M2-01 | SQL 解析入口：多语句拆分、语法高亮 | Sql/、Query/ | 多语句逐一执行并逐结果返回 |
| T-M2-02 | 结果集渲染：分页/排序/筛选/全选 | templates/sql/、Display/ | 10 万行表分页流畅（协程流式取行） |
| T-M2-03 | 行内编辑：UPDATE 单字段/整行、NULL 处理 | Controllers/Table/（部分） | 编辑回写零丢字段；NULL 与空串区分 |
| T-M2-04 | 行内插入：多行批量 INSERT | Sql/ | 严格类型校验（int/float/date/enum） |
| T-M2-05 | 行删除 + 撤销提示 | Sql/ | WHERE 构造防全表误删 |
| T-M2-06 | SQL 历史记录（先内存会话级） | ConfigStorage/Bookmark 部分 | 历史可重放、可清空 |
| T-M2-07 | 查询书签（公共/私有） | ConfigStorage/Relation_*.php | 依赖 pmadb，M7 前用会话降级方案 |

### M3：表级管理（第 5–6 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M3-01 | 建表/改表 DDL 生成器（字段/索引/外键 UI） | Controllers/Table/（29 个） | 生成的 SQL 与 MySQL 5.7/8.0 双方言兼容 |
| T-M3-02 | 表结构页：字段列表/改字段/拖动排序 | tbl_structure 模板族 | 外键按用户强要求：默认不创建（全量移除外键规范） |
| T-M3-03 | 表操作页：清空/删除/维护（ANALYZE/OPTIMIZE/CHECK） | tbl_operations | 危险操作二次确认；MyISAM/InnoDB 差异提示 |
| T-M3-04 | 索引管理：增删改/前缀索引/全文索引 | Table/Index 相关 | 生成的 DDL 语法正确（含 8.0 函数索引降级提示） |
| T-M3-05 | 触发器/事件/存储过程/函数管理 | Command/、routines 相关 | 增删改 + 定义体高亮 |
| T-M3-06 | 视图管理：建/改/删视图 | Controllers/View/ | ALTER VIEW 与 CREATE OR REPLACE 双支持 |
| T-M3-07 | 存储引擎详情页 | Engines/（12 类） | InnoDB 状态缓冲池等指标渲染 |
| T-M3-08 | 分区管理 | Partitioning/（4 类） | 分区增删改 + 分区数据裁剪提示 |

### M4：导入导出（第 7 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M4-01 | 导出框架：插件接口 + 元数据（格式/压缩/编码） | Plugins/Export/Plugin.php 体系 | 接口与 phpMyAdmin 语义对齐，便于移植官方插件 |
| T-M4-02 | 导出 SQL（结构/数据/两者、完整 INSERT） | Export/ExportSql.php | mysqldump 级还原度；50 万行流式输出不爆内存 |
| T-M4-03 | 导出 CSV/JSON/XML/Yaml（P1 首批 4 格式） | Export/Export*.php | UTF-8 BOM 可选；转义符合 RFC 4180 |
| T-M4-04 | 导出 Latex/Medaiwiki/PHP array/Ods/Odt/Htmlword/Codegen/Pdf/Texytext（P2 余量） | 同上 | 按需分批移植 |
| T-M4-05 | 导入框架：分块读取 + 大文件进度 | Plugins/Import/ | 500MB SQL 文件协程流式导入不断连 |
| T-M4-06 | 导入 SQL/CSV/Xml/Ods（P1）；Mediawiki/Shp/Ldi（P3） | Import/Import*.php | CSV 分隔符/包围符/转义可配 |
| T-M4-07 | 压缩支持：gzip/zip（zlib 已入 builder 镜像） | Export 压缩插件 | 导出可压缩、导入可解压 |

### M5：服务器级管理（第 8 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M5-01 | 服务器概览：版本/运行时长/流量/连接数 | Controllers/Server/（14 个） | 5.7 与 8.0 的 SHOW 字段差异适配 |
| T-M5-02 | 进程列表：查看/KILL | Server/Process 相关 | 危险操作确认；协程安全 KILL |
| T-M5-03 | 系统变量：浏览/搜索/编辑 | Server/Variables 相关 | 8.0 persist 变量与 5.7 GLOBAL 差异适配 |
| T-M5-04 | 状态变量（SHOW STATUS）+ 复制状态 | Server/Status 相关 | 主从拓扑展示（P2 可延） |
| T-M5-05 | 用户账户管理：增删改用户/全局与库表级授权 | Server/Privileges 相关 | GRANT 语句生成双代兼容；密码策略插件字段 |
| T-M5-06 | 二进制日志/慢查询/错误日志页 | Server/Logs 相关 | 文件流式读取 |

### M6：设计器与高级（第 9–10 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M6-01 | 表间关系（内部关系，免外键方案） | ConfigStorage/Relation | 与"全量移除外键"规范配套的关系元数据 |
| T-M6-02 | 可视化设计器：拖拽布线/ER 图 | Plugins/Schema/、designer 模板 | 导出 SVG/PDF |
| T-M6-03 | GIS 可视化 | Gis/（10 类） | SVG 渲染 POINT/LINE/POLYGON |
| T-M6-04 | 字段变换（Transformations）首批 | Plugins/Transformations/ | Link/PreApPend/Substring 三插件 |
| T-M6-05 | 集合（Central columns）/ 字段类型字典 | ConfigStorage/CentralColumns | |

### M7：配置存储与偏好（第 11 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M7-01 | pmadb 12 张元数据表自动创建（utf8mb4_general_ci） | sql/create_tables.sql | 一键安装脚本 + 5.7/8.0 双代验证 |
| T-M7-02 | 书签/历史/关系/列注释/用户配置存储接入 | ConfigStorage/（22 类） | T-M2-06/07 从会话降级切换到持久化 |
| T-M7-03 | 用户偏好页（主题/行为/SQL 框） | Controllers/Preferences/（8 个） | 偏好持久化到 pmadb，导出/导入设置 |
| T-M7-04 | 配置系统重构：config.inc.php → 类常量+静态方法 | Config/（45 类） | 全部可编译；运行时可覆盖层（env 变量 TYPEPHP_SKELETON_*） |

### M8：安全与收尾（第 12 周）

| ID | 任务 | 源码参照 | 验收标准 |
|---|---|---|---|
| T-M8-01 | Signon/Http 认证方式 | Plugins/Auth/ | 单点登录联动（P2 可延） |
| T-M8-02 | 双因子：TOTP/WebAuthn | Plugins/TwoFactor/（5）+ WebAuthn/（6） | TOTP P2 必做；WebAuthn P3 |
| T-M8-03 | CSRF 防护 + XSS 清洗 + SQL 注入面审计 | 全局 token 机制 | 自动化用例覆盖写路径 |
| T-M8-04 | Setup 安装向导 | Controllers/Setup/（5） | 生成 config 并落盘（dist 打包资源约定） |
| T-M8-05 | 多语言（zh_CN/en 优先） | locale/、js/ | 文案抽取为资源文件，避免编译期字符串表膨胀 |
| T-M8-06 | 发布链路：dist 便携包 → app 镜像 → compose 一键起 | Dockerfile/compose | curl 全部核心页面 200；doctor 全绿 |

## 三、插件矩阵（M4/M6/M8 移植清单）

| 插件类目 | 官方 5.2.3 实现 | 首批必做（P1） | 余量（P2/P3） |
|---|---|---|---|
| Export（15） | Codegen/Csv/Excel/Htmlword/Json/Latex/Mediawiki/Ods/Odt/Pdf/Phparray/Sql/Texytext/Xml/Yaml | Sql、Csv、Json、Xml | 其余 11 |
| Import（8+1） | Csv、Ldi、Mediawiki、Ods、Shp、Sql、Xml（+ShapeFile 解析） | Sql、Csv、Xml | Mediawiki/Shp/Ldi |
| Auth（3+1） | Cookie、Http、Signon（+Config） | Cookie | Http、Signon |
| TwoFactor（5） | Application(TOTP)、Key、Simple、WebAuthn、Invalid | Application | Key/Simple/WebAuthn |
| Schema（4） | Dia、Eps、Pdf、Svg | Svg | Dia/Eps/Pdf |
| Transformations | Text_Plain 系 + Input/Output/Abs 三族 | Link/PreApPend/Substring | 其余 |

## 四、路由面统计（Controller = 页面清单）

| 控制器域 | 数量 | 说明 |
|---|---:|---|
| Table | 29 | 浏览/结构/操作/索引/触发器/搜索/替换/图表/追踪等 |
| Database | 19 | 概览/操作/事件/例程/中央列/设计器/多表等 |
| Server | 14 | 概览/进程/变量/状态/日志/用户组/复制/二进制日志等 |
| Preferences | 8 | 外观/SQL/导航/主面板/导入导出/功能/特性 |
| Sql | 6 | SQL 执行/结果/雕刻（sql 框行为） |
| Setup + Config + Export/Import/Transformation/View | 21 | 向导/偏好/导入导出/变换/视图 |

> 189 个控制器 ≈ 189 个页面级任务入口；P0 主干（M1–M3）约覆盖 70 个。

## 五、TypePHP 适配红线（写每个任务时的共同前置）

1. config 一律"类常量 + 陝态方法"，常量表达式禁 `__DIR__` 等魔术常量（T-M7-04 重构时全量清查）。
2. 模板层禁 Twig 运行时动态 include；视图输出收敛为"强类型 DTO + 输出类"或编译期资源内嵌（见 typephp-aot skill §3）。
3. Swoole 6 无 `Swoole\Coroutine\MySQL`：数据库层一律 PDO + `SWOOLE_HOOK_ALL`（T-M1-01 定死）。
4. 全局作用域只声明；`main()` 只在 main.php；eval/可变变量/Closure::bind 全禁。
5. MySQL 元数据表统一 utf8mb4 + utf8mb4_general_ci，兼容 5.7/8.0（含 8.0 `caching_sha2_password` → 连接参数统一 `mysql_native_password` 或 PDO 适配）。
