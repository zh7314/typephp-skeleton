---
name: typephp-aot
description: TypePHP（Swoole 官方 PHP AOT 编译器）开发规范与工具技能。当任务涉及 TypePHP/tpc 编译、PHP 原生二进制开发、AOT 兼容性排查（禁 eval/顶层语句/动态特性）、php-builder 编入 Swoole 扩展、C++/PHP 互操作、或 typephp-skeleton 项目的骨架开发时使用。提供兼容性铁律、编译工作流、project.yml 模板、精选示例与测试基线。
---

# TypePHP AOT 开发技能

> 知识基线：基于本地完整源码仓库 `C:\Users\zx\Desktop\phpmyadmin\typephp`（文档 / 3597 个 PHPT / 43 个示例）提炼，文档快照见本目录 `references/`，示例见 `examples/`，兼容性测试基线见 `tests/`。

## 1. 何时使用本技能

- 编写、修改会被 `tpc` 编译的 PHP 代码（typephp-skeleton 的 `app/` `config/` `support/` `vendor/typephp-skeleton-core/`）
- 排查 "tpc 编译报错"、"编译产物运行异常"、"ABI / libphp / libphpx 不一致"
- 决策某个 PHP 语法/特性在 TypePHP 下能否使用
- 需要编译期代码生成属性（#[Getter]/#[Constructor] 等）、强类型容器、C++ 互操作、php-builder 私有运行时（含 Swoole 扩展）
- 为组件包（kernel/database/orm...）做可编译性审查

## 2. 心智模型（先建立正确认知）

| 认知 | 要点 |
|---|---|
| AOT 编译器 | PHP → C++17 → 原生机器码。**不是**字节码缓存，**不是**解释器，无 JIT 预热 |
| 三种产物 | `-m bin`（可执行，需全局 `main()`）/ `-m ext`（PHP 扩展）/ `-m lib`（共享库+`.stub.php`） |
| SAPI | bin 模式可选 `embed`（默认）/ `cli` / `fpm`；cli/fpm 必须启用 `php-builder` 私有运行时 |
| 严格类型恒开 | 等价 `declare(strict_types=1)` 恒生效；`strict_types=0` 直接拒绝编译 |
| 原生类型 | `int/float/bool` 直映 C++ `int64_t/double/bool`；推断出的 int/float/bool 局部变量自 0.8 起默认原生存储（`use native_types` 已移除，写了直接报错）；需 PHP 整数扩展/除零语义时用文件级 `use varint_types;`，单个值要动态语义用 `std::any()` |
| 动态回退 | 编译期无法静态确定的调用走 Zend 运行时回退（可用但无 native 优化） |
| 支持版本 | PHP 8.4 / 8.5 ZTS；宿主与目标 PHP 大小版本、ZTS/NTS、Debug 必须一致 |

## 3. 兼容性铁律（每次写码前后自检，完整版见 `references/zh-cn/INCOMPATIBLE_PHP_FEATURES.md`）

### 3.1 程序结构
- [ ] **全局作用域只允许声明**（namespace/use/常量/类型），可执行语句必须在函数/方法内
- [ ] bin 模式：全局唯一 `main()`，签名仅 `()` 或 `(int $argc, array $argv)`，返回 `void`
- [ ] 函数/方法内部禁止声明函数或具名类
- [ ] 所有源文件 UTF-8 编码

### 3.2 禁用特性（编译期直接报错或语义不同）
- [ ] 可变变量 `$$var`
- [ ] `extract()` / `get_defined_vars()`（AOT 代码内）
- [ ] `Closure::bind()` / `bindTo()` / `call()`
- [ ] 闭包/箭头函数按引用返回
- [ ] `declare(ticks=...)`、`declare(encoding)` 非 UTF-8、其他 declare 指令
- [ ] 闭包按引用捕获 Native Object / std 容器（会编译期拒绝）

### 3.3 行为差异（能编译但语义要注意）
- [ ] `eval/require/include` 无调用者上下文（无 `$this`/局部变量捕获），传值只能靠返回值+显式传参
- [ ] Generator 是 `FiberGenerator`：禁 `instanceof Generator`、`ReflectionGenerator`、按引用 yield
- [ ] native int 除零/取模零 = SIGFPE，有符号溢出不升 float（要 PHP 语义：文件级 `use varint_types;`）
- [ ] `func_get_args()` 按固定形参计数（补齐的默认值也计入），`func_get_arg()` 只接受字面量整数索引
- [ ] `switch` 非空 case 必须显式 `break/return/continue/exit/throw` 终止（`int/bool` native switch 仍可保留 C++ fallthrough，故项目统一显式终止）
- [ ] 固定类型属性未初始化是类型零值，`??` 依赖 uninitialized 的表达式可能不同
- [ ] 动态调用的引用参数必须显式 `std::ref()` / `toRef()`

### 3.4 鼓励使用（性能与安全红利）
- 原生标量类型、`std::vector/map/orderedMap`（比 PHP 数组快约 10 倍）
- 通用方法调用：`$s->upper()`、`$arr->contains()`（编译期直连 C 函数）
- 编译期代码生成：`#[Immutable]` `#[Getter]` `#[Setter]` `#[With]` `#[Constructor]` `#[Printer]` `#[Arrayable]`
- 高精度类型：`std::bigInt/decimal/bigFloat`
- C++ 互操作：`.stub.php` 声明 + `native/` 源码（性能内核下沉）

## 4. 标准开发工作流

```bash
# 1. 语法检查（最快反馈）
php -l <file>

# 2. 仓库级自检（typephp-skeleton）
php tests/run.php

# 3. AOT 编译预检（只生成 C++ 不链接，秒级验证可编译性）
tpc project.yml --dry
#   或 Docker 化：
docker compose -f typephp-skeleton/docker-compose.yml run --rm builder-glibc

# 4. 完整编译
tpc project.yml -O2 -o typephp-skeleton

# 5. 运行验证
./typephp-skeleton doctor
./typephp-skeleton serve
```

### 4.1 编译容器（不污染宿主机）

```bash
# 官方 Composer 方式
composer require --dev swoole/typephp
vendor/bin/tpc.php project.yml

# Docker builder 引擎（typephp-skeleton 当前只启用 glibc 一条链）
docker compose run --rm builder-glibc    # Ubuntu glibc 动态便携包（dist/：bin+lib+ext+php.ini+启动器）
# builder-static（Alpine Musl 全静态单文件）在 docker-compose.yml 中注释未启用，启用前不出产物
# 环境自检
docker run --rm tinywan/typephp-builder:alpine doctor
```

### 4.2 私有运行时（含 Swoole 扩展）

```bash
# 把 swoole 编进私有运行时（bin/cli/fpm 产物可加载 Swoole 扩展）
bin/tpc.php project.yml --php-builder='extensions: [swoole]; zts: on'
# 网络受限走代理（下载 php-src / PECL 归档）
bin/tpc.php project.yml --php-builder --proxy=socks5h://127.0.0.1:1080
# 缓存位于 ~/.typephp，扩展配置不同不共享缓存
```

## 5. project.yml 模板（typephp-skeleton 实际使用版）

```yaml
name: typephp-skeleton
mode: bin                 # 兜底方案可 -m ext 挂 FPM
version: 0.1.0
php-version: "8.4"
optimize: 2
job: 8
build-dir: build
cxx-std: c++17
sources:                  # 只放"类+静态方法"的目录，禁止顶层可执行语句
  - vendor/typephp-skeleton-core
  - support
  - config
  - app
  - main.php
ext-deps: [pdo_mysql, curl, mbstring]
# embedded-files: [vendor]   # 引入第三方 composer 依赖时启用（OPcache 字节码打包）
ignore: [build, dist, tests, web]
```

## 6. Swoole 协程要点（typephp-skeleton 的 Kernel::serve 路线）

- 官方示例：`examples/swoole/{http,co,echo,simple}.php` —— `main()` 内直接 `new Swoole\Http\Server` 或 `Swoole\Coroutine\run`
- Swoole 6 注意：旧 `Swoole\Coroutine\MySQL` 客户端已移除，统一 **PDO + `SWOOLE_HOOK_ALL`**（容器基线已验证：10 协程并发 SELECT SLEEP(0.5) 实测 502ms，见 `docker/swoole-demo/`）
- 协程 HTTP 骨架对齐 `examples/swoole/http.php` 的 `main()` 写法
- Generator/Fiber 编译为 `FiberGenerator`，跨 suspend 的 native 局部变量 root 已有 PHPT 验证（`tests/fiber-generator-arginfo.phpt` 等）

## 7. 排错速查

| 症状 | 处置 |
|---|---|
| `tpc: command not found` | 用完整路径或把 tpc 目录加入 PATH |
| `error while loading shared libraries ... not found` | 修正 `LD_LIBRARY_PATH` 或 `ldconfig`：需含 `$PHP_HOME/lib` 与 `$PHPX_HOME/lib` |
| `libphpx.so` 与 PHP ABI 不一致 | 用同一套 PHP 重编 PHPX：`cmake -S $PHPX_HOME -B build -Dphp_dir=$PHP_HOME && cmake --build build --target phpx` |
| 编译产物崩溃 / ABI 错 | PHP 头文件、php-config、libphp、扩展 ABI 必须同一版本同一 ZTS；禁止混用 Debug/Release |
| 增量编译变慢 | 固定 `--build-dir` 复用对象/PCH 缓存；不要盲目 `--force` |
| `tpc` 编译过但 `bin/tpc.php` 行为不同 | 用自举编译器（`./tpc`）复现——自举执行会暴露动态调用路径 |
| 匿名类 OPcache 报 raw file | 需要 `embedded-files` 时构建宿主必须有 CLI + OPcache；未变化的匿名类有独立缓存 |
| 拉取 php-src/PECL 网络失败 | `--proxy=socks5h://...` 或走 Docker builder 引擎（容器内网络环境独立） |

## 8. 资源索引

### 8.1 references/（官方文档快照，zh-cn 优先）
| 文件 | 内容 |
|---|---|
| `INCOMPATIBLE_PHP_FEATURES.md` | **兼容性边界权威清单（最重要）** |
| `COMPILATION_MODES.md` / `COMPILER_CLI.md` | 三种构建模式 / 全部 CLI 参数与 project.yml 键 |
| `LIBPHP_INSTALLER.md` | php-builder 私有运行时（含 `extensions: [swoole]`） |
| `EMBEDDED_FILES.md` | Composer vendor 打包进二进制 |
| `NATIVE_TYPES.md` / `STD_CONTAINERS.md` / `UNIVERSAL_METHODS.md` | 原生类型 / 强类型容器 / 通用方法 |
| `HIGH_PRECISION_TYPES.md` / `IMMUTABLE.md` / `TYPED_ARRAYS.md` / `TYPE_ANNOTATIONS.md` | bigInt 等 / 只读契约 / 类型化数组 |
| `PROPERTY_HOOKS.md` / `YIELD_GENERATOR.md` / `CLASS_INHERITANCE.md` | 8.4 hooks / Generator-Fiber / 继承去虚化 |
| `MIXED_CPP_PHP.md` / `COMPATIBILITY_POLICY.md` | C++ 互操作 / 兼容性策略 |
| `COMPILE_TIME_FUNCTIONS.md` / `QUICKSTART.md` | `std::any()/ref()/expected()` 编译期函数 / 快速上手 |

（`references/zh-cn/` 为中文版，`references/en/` 为英文版，内容同源）

### 8.2 examples/（精选可运行示例）
| 目录 | 演示 |
|---|---|
| `swoole/` | **bin 模式编译 Swoole HTTP 服务器 / 协程**（M0 spike 直接参考） |
| `project/` | 多文件项目：main.php + ext.cc + ext.stub.php（C++ 互操作完整样例） |
| `native/` | 原生类型 lowering（int/float/bool → C++） |
| `attributes/` | 编译期代码生成属性 |
| `methods/` / `ref/` / `extends/` | 通用方法 / 引用传递 / 继承覆盖规则 |
| `bigint/` / `decimal/` | 高精度类型 |
| `bench/` / `array-loop/` | 性能基线 |

### 8.3 tests/（兼容性测试基线，24 个精选 PHPT）
覆盖：eval/include 上下文语义、strict_types、闭包严格回退、match 惰性求值、Generator/FiberGenerator、变量变量、动态类名/动态属性/匿名类边界。
完整测试集（3597 个）在源仓库 `C:\Users\zx\Desktop\phpmyadmin\typephp\tests\`（compiler/core/std/zend/wasm/windows 八类），运行方式见源仓库 `run-tests.php`：
`php run-tests.php -q -j8 --compiler ./tpc tests/compiler`

### 8.4 项目内配套文档
- `typephp-skeleton/docs/开发与组件规范.md` —— 分层/Composer 包/配置路由/质量门禁（本 skill 的工程落地规范）
- `typephp-skeleton/README.md` —— 常用命令与路线图
