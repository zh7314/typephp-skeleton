---
name: typephp-internals
description: TypePHP 编译产物内核模型与深度调试技能。当 AOT 编译产物出现诡异运行时行为需要定位根因时使用：引用写回异常、闭包捕获/作用域丢失、跨 Fiber 状态问题、对象布局与 Native Class 边界、生成 C++ 代码符号定位、std::vector/map 迭代中变更报错、属性 hook 元数据等。也可用于读懂 build/ 下生成的 C++ 代码。
---

# TypePHP 内核模型与深度调试技能

> 定位：`typephp-aot` 主技能管"怎么写能编译过的代码"；本技能管"编译过了但运行行为和 PHP 不一样时，怎么定位根因"。
> 知识基线：源仓库 `C:\Users\zx\Desktop\phpmyadmin\typephp` 的对象模型/作用域/符号命名系列文档（快照见 `references/`）+ 精选 PHPT（`tests/`）。

## 1. 何时使用

- 引用参数写回结果不对 / 引用被意外装箱
- 闭包捕获的变量值"过期"或与 PHP 行为不一致
- 跨 `Fiber::suspend()` 后局部变量/静态属性状态异常
- `std::vector/map` foreach 期间变更触发报错
- 生成 C++（`build/` 下）符号看不懂、想定位某 PHP 函数对应的 C++ 函数
- Native Class 与 Zend 对象互操作边界问题（如把 Native Object 塞进数组）
- 需要确认某个优化（去虚化/native call）是否影响当前代码

## 2. 核心模型速查（按排查方向）

### 2.1 对象存储三态（`references/zh-cn/OBJECT_STORAGE_AND_PASSING_MODES.md`）

| 模型 | 适用 | 关键边界 |
|---|---|---|
| Zend object | 普通类（动态回退/与 Zend 互操作） | 完整 PHP 语义 |
| Box | 装箱过渡 | Native 值进入动态槽位时创建 |
| Native object（`#[Native]`） | 固定布局、编译期确定 | **不能**当 PHP array key/value 或任意 mixed 用；限制动态成员/引用/static/readonly |

排查入口：先确认对象落在哪个模型——`NATIVE_CLASS_OBJECT.md` 有完整边界表（1300+ 行，含 Fiber root、GC 扫描挂起 Fiber）。

### 2.2 作用域管理（`SCOPE_MANAGEMENT.md`）

- 编译器为每个函数体生成 scope guard；`call_user_func*` 动态 callback 或无法匹配参数展开的内置函数会标记 `markUserCodeCallableScope()`
- Closure / Fiber / 普通方法的 guard 相互独立
- 生成路径在 `src/Generator/{ClosureGenerator,FiberGenerator}.php`
- 对应测试：`tests/compiler/callable/scoped-*.phpt`（本 skill `tests/` 有副本）

### 2.3 引用模型（`TYPED_NATIVE_REFERENCE_DESIGN.md`）

- 固定 `int/float/bool/string/array` 局部变量：`$alias =& $value` 函数顶层一次性绑定 → C++ `T&`，零装箱
- **不能**：改绑、条件/循环内首次绑定、`unset`、按引用返回局部、把引用存进属性/数组/全局槽
- 闭包 `use (&$v)` 是退化边界：变量降级为 `php::Var`（逃逸闭包持正常 Zend reference）
- 动态调用引用参数：必须显式 `std::ref()`，调用外保留临时引用会明确报错

### 2.4 Fiber / Generator（`YIELD_GENERATOR.md`）

- Generator = `FiberGenerator`（基于 Fiber），yield 时 `Fiber::suspend()` 交接 key/value
- Native Root Frame 注册表：thread-local 双向侵入链表，GC 同时扫描运行中与挂起 Fiber，**不依赖 LIFO 析构顺序**
- 普通 TypePHP 函数的 C++ 局部槽可跨 suspend 保活（已验证，见 `tests/fiber-generator-arginfo.phpt`）

### 2.5 生成代码符号定位（`CPP_SYMBOL_NAMING.md`）

- PHP 函数/方法 → 生成 C++ 符号有确定命名规则（按命名空间+类+方法拼接，文档 350+ 行有完整映射表）
- PHPX/TypePHP helper：`vendor/swoole/phpx/include/typephp_helper.h`
- embed module accessor：`vendor/swoole/phpx/src/misc/typephp_main.cc`
- 排查步骤：PHP 源码行号 → 符号命名规则 → `build/` 下 grep 对应 C++ → 对照本文档

### 2.6 std 容器与函数语义（`STD_FUNC_DESIGN.md`、`STD_CONTAINERS.md`）

- `std::vector/map/orderedMap` **foreach 期间禁止追加/插入/unset/整体替换**（结构性变更是编译期/运行期错误）；元素赋值式更新允许
- `std_func` 内置函数设计有独立文档（参数属性见 `STD_CONTAINER_PARAMETER_ATTRIBUTES.md`）

## 3. 深度排查工作流

```
1. 复现：写出最小可复现 PHP 片段（优先在 typephp-skeleton 内加临时端点）
2. 对照：在 tests/ 或源仓库 tests/compiler 找同类 PHPT，确认"已知边界"还是"新问题"
   - 已知边界 → 读对应 references 文档，改写代码规避
   - 疑似新问题 → 进入步骤 3
3. 定位：按 CPP_SYMBOL_NAMING 规则在 build/ 生成 C++ 里找到对应函数，人工核对 lowering
4. 验证：tpc --dry 重编确认；必要时构造新 PHPT 加入回归
5. 上报：确认是编译器缺陷时，带最小复现 + PHPT 提 issue 到 github.com/swoole/typephp
```

## 4. 资源索引

### references/（zh-cn + en 同源双份）
| 文档 | 内容 |
|---|---|
| `OBJECT_STORAGE_AND_PASSING_MODES.md` | 三态对象存储总纲（**先读**） |
| `NATIVE_CLASS_OBJECT.md` | Native Class 完整边界表（最长的深查手册） |
| `OBJECT_CREATION.md` | 对象创建路径与优化 |
| `SCOPE_MANAGEMENT.md` | 作用域 guard 生成规则 |
| `TYPED_NATIVE_REFERENCE_DESIGN.md` | 强类型原生引用（2026-10-13 已确认规则） |
| `LOCAL_CLOSURE_OPTIMIZATION.md` | 闭包捕获优化 |
| `CPP_SYMBOL_NAMING.md` | 生成 C++ 符号命名映射（定位生成代码必备） |
| `STD_FUNC_DESIGN.md` / `STD_CONTAINERS.md` / `STD_CONTAINER_PARAMETER_ATTRIBUTES.md` | std 函数/容器内核 |
| `VARINT_TYPES.md` | `use varint_types` 的 PHP 整数语义 |
| `NATIVE_CLASS_IMPLEMENTATION_AUDIT.md` | 实现审计（含 Fiber 非 LIFO 等已验证项） |
| `INTERFACE_PROPERTY_HOOKS.md` / `PROPERTY_HOOKS.md` | hook 的 lowering 与元数据 |
| `CLASS_INHERITANCE.md` | 方法去虚化与跨编译边界继承限制 |

### tests/（15 个精选 PHPT，文件名即主题）
引用与作用域：`array-key-reference-return-order` / `dynamic-container-write-references` / `item-ref` / `globals-assign-ref` / `globals-ref-arg` / `static-prop`
生命周期与克隆：`clone-with-references` / `clone-with-scope-readonly` / `clone-with-trait-scope` / `weak-reference-expression-lifetime`
动态分派：`dynamic-method-lexical-scope` / `scoped-callback-complex` / `scoped-internal-callbacks` / `attr-ref` / `dynamic-class-new-with-null-coalesce`（主 skill 亦有副本）

全量测试集：源仓库 `tests/`（compiler 八大类 + std 十四类约 1600 用例）：
`php run-tests.php -q -j8 --compiler ./tpc tests/compiler`、`php run-tests.php -q --compiler ./tpc tests/std`

### 关联
- 主技能 `../typephp-skill/SKILL.md`（兼容性铁律与编译工作流）
- `typephp-skeleton/docs/开发与组件规范.md` T1–T11 铁律的依据即本文档体系
