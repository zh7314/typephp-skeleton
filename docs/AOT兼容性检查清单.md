# AOT 兼容性检查清单（必要 / 非必要）

> 读者对象：后续在 TypePHP AOT 上继续写代码的人。
> 一句话结论：**PHPUnit 全绿不等于二进制正确**。本骨架用一条 `GET /api/test/aot` 把「语言级」差异压成 16 条可执行断言，
> 其中 12 条是必要项（失败即缺陷），4 条是快照项（只记录差异，不作门禁）。

---

## 一、为什么要单独做这一层

`phpunit` 跑在 Zend VM 上，而线上是 `typephp-skeleton.bin`（TypePHP 把 PHP 直译成 C++ 再编译）。两者的差异**不是理论问题**，本仓库已经撞到三次：

| 时间 | 现象 | 只在 AOT 出现的根因 |
|---|---|---|
| A3 | 进程启动约 1 秒后静默 `exit 255` | `Swoole\Timer::tick()` 在 AOT 二进制里不可用 |
| A3 | `sleep(150ms)` 变成 0 | `$ms / 1000` 走 native int 整除（C++ 语义） |
| B5.5 | `where('id', 7)` 抛「运算符必须是字符串」 | `func_num_args()` 在 AOT 按**固定形参（含默认值）**计数，得 3 而不是 2 |

第三件事尤其说明问题：`BuilderTest` 里针对 `where('id', 7)` 的用例一直是绿的，因为 Zend 上它确实对。
**只有把同一段代码放进 `.bin` 里跑，才能看见它错。**

---

## 二、分级口径

| 级别 | 判定标准 | 门禁作用 |
|---|---|---|
| **必要** | 本项目真实代码路径用到；一旦在 AOT 下走样，会造成 500 / 数据错 / 静默丢功能 | `summary.required_failed > 0` ⇒ `ok=false`，视为缺陷，必须修到全绿 |
| **非必要** | 只用于记录「同一表达式两种运行时不同」的快照；或仅记录某项能力可用性 | 永远 `ok=true`，不参与门禁，出事时作为排障对照 |

**加检查的硬规矩**：每项必须写 `why`，且 `why` 要指向一个具体模块/函数。指不出来就别加——那是「为了用例而用例」。
`tests/AotCompatTest.php::testEveryCheckIsClassified()` 会强制校验分级与 `why` 非空，`testRequiredChecksKeepCoverage()` 兜住「必要项被人悄悄删掉」（下限 10 条）。

---

## 三、必要项（12 条）

跑法：`curl http://127.0.0.1:8080/api/test/aot`，看 `summary.required_failed`。

| # | 检查 | 期望 | 对应模块 | 失败后果 | 官方条款 |
|---|---|---|---|---|---|
| 1 | `where('id', 7)` 两参 | `WHERE \`id\` = ?` + `[7]` | B3 `Builder` | 条件错乱或直接 500 | `INCOMPATIBLE_PHP_FEATURES.md` L48–52（`func_num_args()` 计数口径） |
| 2 | `where('id', '>', 7)` 三参 | `WHERE \`id\` > ?` + `[7]` | B3 `Builder` | 同上 | 同上 |
| 3 | 非法运算符 `'~~'` | 抛 `InvalidArgumentException` | B3 `Builder` | 注入面重新打开 | L46（按静态签名校验）、L541 白名单实现 |
| 4 | `Paginator` 页数 | 16/15=**2**、15/15=1、0=0 | B4 `Paginator` | 前端漏最后一页 | L94–96（native int 算术 = C++ 语义） |
| 5 | JSON 中文往返 | 不转义、`json_decode` 回原值 | 全部接口 | 中文乱码 / `json_encode` 返回 false | 语言无关，本项目 B4 教训 |
| 6 | `mb_substr` 截 500 | 字符数 500 且可 JSON | B2 `QueryLogger` | 慢查询日志把多字节切坏 → 日志整体失败 | 同上 |
| 7 | `preg` 白名单 + 压行 | 合法 true / 非法 false / 压行成功 | B3 `Identifier`、B2 | 标识符逃逸、SQL 日志换行污染 | — |
| 8 | `(float) $ms / 1000.0` | 50ms → 0.05 | A3 `DrainTrigger`、B2 计时 | 休眠/轮询变成 0，优雅停机失效 | L94–96 |
| 9 | `try/catch/finally` | `finally` 必跑 | `DB::timed()` | 耗时统计丢失、连接泄漏 | — |
| 10 | 闭包 `use` + `array_map` | `[3,6,9]` | A5 中间件链、`ResponseNormalizer` | 管道直接断 | L27（闭包/箭头函数限制）、L56–68（引用捕获） |
| 11 | 构造器内校验抛异常 | 抛 `InvalidArgumentException` | B4 `Paginator` | 非法入参静默通过，负数分页 | — |
| 12 | `Registry` 键数 | ≥ 38 | A7 配置仓库 | 配置键丢失，运行期取默认值 | `Registry` 静态字面量表（A7 设计） |

第 4 项刻意用 `toArray()['pages']` 而不是 `->pages`：编译器在「同一类、多个不同变量读同名属性」时会生成互相冲突的属性符号
（`_object_prop_odd__pages` / `even` / `empty`），直接编译失败。见第五节第 3 条。

---

## 四、非必要项（4 条快照）

这些**永远 `ok=true`**，作用是把「已知差异」钉在响应里，排障时一眼看见，不用再翻文档。

| # | 快照 | Zend | AOT | 用途 |
|---|---|---|---|---|
| 13 | `func_num_args()`（3 个形参、传 1 个） | 1 | **3** | 就是第 1 项那个坑的原始形态；提醒后来者别用 |
| 14 | `16 / 15` 与 `ceil(16 / 15)` | `1.0667` / `2` | **`1` / `1`** | 提醒「写除法先想清楚要哪种语义」 |
| 15 | `getenv('PATH')` | 可用 | 可用 | A7 环境变量覆盖依赖它 |
| 16 | `ReflectionMethod` 反射 AOT 类 | 可用 | 可用 | A4 `ControllerInvoker` 依赖它；记下来避免误判版本回归 |

---

## 五、累计修掉的七个缺陷（都带证据）

### 1. `func_num_args()` 判参数个数（B3，运行期 500）

```php
// 改前：AOT 下 where('id', 7) 的 func_num_args() 返回 3 → 把 7 当运算符 → 抛异常
public function where(string $column, mixed $operator, mixed $value = null): self

// 改后：变参里只装「实际传进来的值」，两种运行时口径一致
public function where(string $column, mixed ...$rest): self
{
    return $this->addWhere('AND', $column, $rest);   // count($rest) === 1 或 2
}
```

证据（二进制内实测）：`func_num_args()=3`（见探针第 13 项），而 Zend 为 1。`having()` 同批改掉。

### 2. 分页上取整用 `ceil($total / $pageSize)`（B4，数据错）

```php
// 改前：AOT 里 16 / 15 得 1，ceil(1) 还是 1 → 16 条 15 条一页算成 1 页
$this->pages = $total === 0 ? 0 : (int) ceil($total / $pageSize);

// 改后：整数上取整，不经过浮点，也不依赖 `/` 的语义
$this->pages = $total === 0 ? 0 : intdiv($total + $pageSize - 1, $pageSize);
```

证据（二进制内实测）：`16/15 = 1`、`ceil(16/15) = 1`（探针第 14 项），改后 16/15 得 2。

### 3. 同一类多变量读同名属性（B5.5，**编译期**失败）

写探针时第一版直接 `$odd->pages` / `$even->pages` / `$empty->pages`，`tpc` 报：

```
AotCompat.cc:259: error: '_object_prop_even__pages' was not declared in this scope;
                did you mean '_object_prop_odd__pages'?
```

编译器为每个对象变量生成了各自的属性符号，只有第一个拿到定义。**规避写法**：同一函数里对同一类的多个实例，
不要用 `->prop` 逐个读，改成一次性转数组（`->toArray()`）或走方法取值。这条可以作为上游 issue 反馈。

### 4. 静态属性类型写 `?self`（C2，运行期 500）

`RedisPool` 原本是 `private static ?self $pool = null;`。Zend 下毫无问题，编译也通过，
但二进制里一调 `RedisPool::instance()` 就抛：

```
class 'TypePhpSkeleton\Redis\self' is undefined
```

证据：`dist/typephp-skeleton.bin` 的字符串表里只有一个 `...\self` 字面量，位置紧挨着
`127.0.0.1 / borrowed / makeConnection`（都是 `instance()` 里用到的字面量），说明编译器把
**属性类型里的 `self`** 当成类名写进了常量池。全仓只有这一处这种写法，改成
`private static ?RedisPool $pool` 后消失。

**规避写法**：静态属性（以及其他类型声明位置）写完整类名，不写 `self` / `static`。
方法返回值写 `: self` 目前正常（`Response::json()` 等大量在用），但新代码统一写完整类名更稳。

> 已知但**未**反馈上游的文档矛盾：`docs/zh-cn/INCOMPATIBLE_PHP_FEATURES.md` L96、`docs/en/INCOMPATIBLE_PHP_FEATURES.md` L218–219、
> `docs/zh-cn/UNIVERSAL_METHODS.md` L144 仍写 `var int / var float`，与 `NATIVE_TYPES.md` 及 `src/` 实现对不上。

### 5–7. 数组下钻的三个连锁坑（C4，编译期 1 + 运行期 2）

C4 `Arr` 最初用「引用游标」逐层下钻点号路径，三处接连踩雷：

| # | 报错 | 触发写法 | 修复 |
|---|---|---|---|
| 5 | **编译期** `Cannot rebind fixed or typed reference variable '$cursor'` | `$cursor = &$data[...]` 在循环里重绑引用 | `set()` 改递归重建数组，完全不用引用 |
| 6 | 运行期 `parameter 1 must be 'array', got 'string'` | `$cursor` 首次是 array，`$cursor = $cursor[$segment]` 变 string；AOT 锁死变量类型，再传给 `array_key_exists()` 的数组形参 | `get()`/`has()` 改递归传子数组，删掉游标变量 |
| 7 | 运行期同样报 `parameter 1 must be array`，但发生在校验入口 | `private function normalize(string\|array $definition)`：联合类型形参的实参分派错乱，传 string 命中 array 分支 | 形参写 `mixed`，`is_array()`/`is_string()` 手动分派 |

证据：`/api/test/validation` 在二进制里 500，Zend 全绿；控制器里加分阶段探针后定位到 `Arr::get('u.n')`
单独调用即失败；改成递归后一次通过（`{"dot":{"u":{"n":"ab"}},"arr_get":"ab"}`）。

**规避写法**：数组下钻一律递归传子数组；不要用引用游标，也不要用联合类型形参。

---

## 六、怎么跑

```powershell
# ① Zend 侧（防「探针自己写错」）
php vendor/bin/phpunit --testsuite app

# ② 自检（19 项，含探针必要项汇总）
php tests/run.php

# ③ 二进制侧（真正的门禁）
docker compose run --rm builder-glibc
docker compose build app && docker compose up -d --force-recreate app
curl.exe -s http://127.0.0.1:8080/api/test/aot
# 判据：summary.ok = true 且 summary.required_failed = 0
```

当前实测（85 文件编译通过，`typephp-skeleton/app:0.1.0`）：

```json
{"ok":true,"total":16,"required":12,"required_failed":0,"failed":0}
```

---

## 七、故意**没有**加的检查（以及理由）

区分「必要 / 非必要」的另一半是「明确不测」。以下能力官方文档有、本项目没用，加进来只增加维护成本和误报：

| 能力 | 出处 | 为什么不加 |
|---|---|---|
| Generator / `yield`（`FiberGenerator`） | `INCOMPATIBLE_PHP_FEATURES.md` L145、`YIELD_GENERATOR.md` | 骨架全程用数组与回调，没有生成器；将来引入再补 |
| Native Class、`.stub.php`、`#[Native]` | L26、`NATIVE_CLASS_OBJECT.md` | 本项目不写 C++ 扩展，纯 PHP 侧 |
| Property Hooks（PHP 8.4 `get`/`set`） | L20–21、`PROPERTY_HOOKS.md` | 用 readonly + 构造器校验已达目的，hook 会拖慢热路径 |
| `extract()` / `compact()` / `$$var` | L58、L16 | AOT 明确不支持；骨架里一行都没有，加用例也无从断言（编译即失败） |
| `eval()` / `include` 动态代码 | L115–118 | 同样的道理：写进来就编不过。约定「禁止使用」比写测试更有效 |
| FFI、`dl()`、Swoole 信号 API | L113、A3 实测 | 已知不可用，已在 §10.5「三个必须记住的 AOT 坑」里写明 |

`examples/error/`（`call-str-method.php`、`count-array.php`、`unset-int-prop.php`、`trait_conflict001.php` 等）
是**预期编译失败**的反例，属于编译器自身的回归集，不适合搬进业务仓库——我们要的是「我的代码在 AOT 下对不对」，
不是「编译器对外部语法错得对不对」。

---

## 八、后续衔接

- **B6（schema 包）已完成**：版本能力位由 `schema/tests/ServerVersionTest` 的矩阵锁死（5.7 / 8.0.12 / 8.0.13 / 8.0.16 / 9.x / MariaDB）。
  当初计划的两条检查最终**没有**进 `/api/test/aot`——探针必须保持无 DB 依赖；它们落在
  `schema/tests/SchemaReaderIntegrationTest`：出参键固定小写（不依赖服务端大小写）、`TABLE_SCHEMA = ?` 预处理绑定成立。
- 新增任何「AOT 敏感」写法（除法、`func_*`、动态调用、`switch`）之前，先在探针里加一条**必要**项，再写业务代码。
- 新增配置项/新包的门禁顺序不变：单测 → 自检 → 风格 → 编译 → 镜像 → 接口（探针即第六道里的语言级部分）。
