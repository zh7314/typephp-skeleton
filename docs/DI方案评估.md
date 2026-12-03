# TypePHP 依赖装配（DI）方案评估

> 读者对象：要做技术选型决策的人。
> 结论先行：**保留 Wire（B）+ 编译期自动装配（C）+ 只读边界容器（D）**，业务侧不引入任何运行期容器。
> 本文只陈述机制、成本与风险，不代替决策；第九节的权重是我的判断，请按自己的优先级改。

---

## 一、问题定义：三条约束，不是一条

讨论 DI 时最容易犯的错，是只讨论"怎么造对象"。在 Swoole + AOT 的骨架里，任何一个方案必须同时过三关：

| 层 | 约束 | 过不去的表现 |
|---|---|---|
| **DI 层** | 对象怎么被创建、依赖怎么传递 | 实例化报错、装配样板爆炸 |
| **协程层** | 一个 worker 并发跑几百个请求，所有对象共享 | 串数据、连接争用、延迟抖动 |
| **AOT 层** | PHP 直译成 C++ 再编译，`new $class()` 的类名必须在编译清单内 | 编译失败，或运行期调用不到（Zend 上全绿也没用） |

这决定了：**"哪个方案性能好"这个问题在 DI 层问是没有意义的**，必须落到"哪个方案在这三条约束下都成立"。

---

## 二、现状基线（方案 B，已落地）

### 2.1 形态

`tools/wire/generate.php` + `WireGenerator`（323 行）在构建期：

1. 读 `Config\Route`，构建期真跑一次路由注册，拿到控制器类名清单；
2. 反射每个 provider 方法的参数类型，做拓扑排序；
3. 生成 `app/Generated/Wire.php::controllers()`，里面全是显式 `new`。

运行期 `ControllerInvoker` 只做一次数组读，没有容器、没有反射（`ReflectionMethod` 只用于读 action 签名，按 `类::方法` 缓存一次）。

### 2.2 实测数据

| | 容器版（A） | Wire 版（B） | 差 |
|---|---|---|---|
| 微基准 invoke | 0.887 µs | 0.876 µs | −1.2% |
| 端到端 p50（c=4, 8000 req） | 280 / 279 / 281 µs | 276 / 275 / 276 µs | −1.4% |
| 端到端 rps | 13198 / 13413 / 13421 | 13400 / 13695 / 13696 | **区间重叠** |

**读数**：rps 三次重复的波动就有 ±2%，比两个形态的差异还大。结论是 **B 和 A 在性能上不可区分**，DI 形态不能拿性能当理由——无论支持哪一边。

### 2.3 其他已量过的单点成本

来自 `docs/typephp-latency-best-practices.md` §11：

| 动作 | 成本 |
|---|---|
| `new` | 0.033 µs |
| 反射构造 | 0.079 µs |
| 闭包工厂 | 0.046 µs |
| 单例命中（数组读） | **0.006 µs** |

一个请求解析 20 个服务约 1–1.6 µs，对 276 µs 的端到端是 0.4%。这就是"DI 性能"的真实天花板。

---

## 三、七个方案

### A. 运行时容器（已实现，已推翻）

**机制**：两张表 `$factories`（闭包）+ `$instances`（实例），`bind/instance/has/get`。

**为什么被推翻**：不是慢，是有三个在协程下不可接受的性质。

`Container::get()` 的取实例逻辑（`7a33190`）：

```php
$instance = $this->instances[$id] ?? null;
if ($instance !== null) { return $instance; }

$instance = $this->make($id);          // factory 里只要有一次 I/O，这里就 yield
$this->instances[$id] = $instance;
```

1. **首次构造竞态**：查表与写回不是原子的。factory 里有任何 I/O（连库、取 Redis），协程让出，第二个请求看到的还是 `null`，于是构造第二份——一个实例逃逸、连接池多占一条。骨架的 provider 全是纯 `new` 所以没触发，但这是靠纪律兜住的，不是靠结构。
2. **`MAX_INSTANCES = 512` 满了整表清空**：`if (count(...) >= 512) { $this->instances = []; }`。长驻进程里表现为周期性延迟毛刺，且日志里什么都没有。
3. **运行期可写全局**：`bind()`/`instance()` 在任何地方都能塞对象进进程级单例，而协程下"进程级单例"就是"跨所有并发请求共享"。这是串数据的入口，且 review 时看不见。

**保留价值**：作为对照组留在 `docs/typephp-latency-best-practices.md` §12，标注被 §13 取代。

---

### B. Wire 生成代码（现状）

**机制**：构建期生成显式 `new`，运行期查表。

**优点**

- 运行期零容器、零反射，构造全部发生在还没有请求的时候——**结构上不可能有构造竞态**；
- 依赖错误提前到生成期，五类错误各有具体文案（缺依赖/成环/标量参数/重复提供/有默认值）；
- 生成物可读、可 diff、可 grep。

**缺点**

- 每个类型要手写一个 provider 方法。**这是它面对第三方包时的主要短板**：库不会给你写 provider，而它的类全都有类型提示；
- 新增依赖要改两处（构造器签名 + `Providers`），漏了只能靠生成期报错兜；
- 生成器目前只覆盖控制器这一种根，中间件（`MiddlewareResolver` 的 `new $name()`）和事件监听器（`Dispatcher:117` 的 `new $listenerClass()`）仍是按名动态构造。

---

### C. 编译期自动装配（Wire 的下一档）

**机制**：不再要求一个类一个 provider 方法，而是从构造器类型提示自动推导，只对接口与标量要求声明：

```php
// config/Wire.php
return [
    'bindings' => [
        MailerInterface::class => SmtpMailer::class,
    ],
    'parameters' => [
        SmtpMailer::class => ['host' => 'mail.host', 'port' => 'mail.port'],
    ],
];
```

生成器读构造器签名 → 递归解析 → 接口按 `bindings` 换实现 → 标量按 `parameters` 从 `Config\Repository` 取值 → 输出仍是显式 `new`。

这是 Symfony container dump 的思路：**解析发生在构建期，产物里没有反射**。

**优点**

- 第三方包不需要提供任何东西就能被装配（它们有类型提示）；
- 业务侧仍然可以手写 provider（显式、可读），两种方式共存；
- 产物与手写 provider 同构，性能不变。

**缺点**

- 隐式：自动推导的那部分，依赖关系不出现在源码里，只出现在生成物里；
- 接口 → 实现必须显式声明，推导不出来；
- 循环依赖检测仍要做（现在已有）。

**成本**：生成器 +100~150 行，测试 +5~6 例。

---

### D. 只读边界容器（给第三方包的 PSR-11 缝）

**机制**：业务侧仍是 Wire；只给第三方包一个 `ContainerInterface`，**启动时一次填满、只读**：

```php
final class ThirdPartyContainer implements ContainerInterface
{
    public function __construct(private array $entries) {}

    public function get(string $id): mixed
    {
        return $this->entries[$id]
            ?? throw new NotFoundException('not registered in third-party container: ' . $id);
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}
```

没有 `set()`，没有懒构造。PSR-11 本来就只有 `get`/`has`，这个接口天然是只读表——所以第三节 A 的两个坑（构造竞态、清表）在这里**写不出来**。

**优点**

- 兼容要求 `ContainerInterface` 的包，改造成本 15 行；
- 只读意味着它不可能慢慢长成第二个运行期容器（前提是有门禁，见 7.3）。

**缺点与风险**

- **边界扩散**：最可能的失败方式是有人在业务代码里 `$c->get()`，一年后它变成事实上的容器。必须靠门禁守；
- 给出去的是进程内唯一一份，有内部可变状态的包（Guzzle client 的 header、handler 栈）会跨协程串。规则：这类包注册成工厂而不是共享条目。

---

### E. 双分区（D 的部署形态）

**机制**：业务图完全在 Wire 里，第三方图完全在边界容器里，两个 ID 空间不重叠。跨边界只在启动时发生一次——provider 方法里 `$thirdParty->get(MailerInterface::class)`。

**评价**：E 不是独立方案，是 D 的正确用法。单独列出来是因为它容易被做错：如果两边都能拿到同一个对象，就会出现"两个真相"，排查时最痛苦。

---

### F. 纯手工装配（不引容器）

**机制**：provider 里直接 `new`，配置从 `Config\Repository` 读。

**适用面**：**大多数第三方库属于这一类**——Monolog、php-jwt、Guzzle、各家云 SDK，它们就是一个类加一点配置，压根不需要容器。

**评价**：这是成本最低的路径，应该先穷尽它。给一个纯库上容器，是典型的过度设计。

---

### G. 构建期解析 ServiceProvider

**机制**：对带 `register()`/`boot()`、tag、decorator 的框架型包，在构建期把声明跑一遍，转成 Wire 的 provider。

**先例**：Laravel 的 `ProviderRepository` 把 provider 编译成 manifest，Symfony 的 `Extension` 编译成 dumped container。所以"第三方包 + 编译期"不是幻想。

**评价**：几百行起的工程，只支持 `singleton`/`bind` 两个原语，tag/decorator/contextual binding 不支持。**只有在真的引入框架型包时才做**，属于待命方案，不进当前路线。

---

## 四、横向对比

### 4.1 定性对比

| 维度 | A 运行时容器 | B Wire（现状） | C 自动装配 | D 边界容器 | F 手工装配 | G 解析 ServiceProvider |
|---|---|---|---|---|---|---|
| 运行期开销 / 请求 | 0.006–0.08 µs × 解析次数 | 一次数组读 | 同 B | 6–20 ns / 次 | 0 | ≈ B |
| AOT 可编译 | **有条件**：反射不可靠，类需在 sources 内 | ✅ | ✅ | ✅ | ✅ | ✅ |
| 协程安全 | ✗ 构造竞态 + 可写全局 | ✅ 启动期构造 | ✅ | ✅ 只读预填充 | ✅ | ✅ |
| 第三方包兼容 | 高 | **低**（要手写 provider） | 中高 | 高（PSR-11） | 低 | 高 |
| 开发体验 | 高（随处 get，但隐式） | 中（显式签名，改签名要动 provider） | 中高 | —（业务禁用） | 低 | 中 |
| 可审计性 | 低 | 高 | 中（推导部分不在源码） | 高 | 高 | 中 |
| 改动量 | 已实现过（≈300 行 + 9 测试） | 已落地 | +100~150 行 | +15 行 + 1 门禁 | 0 | +300~500 行 |
| 主要失败模式 | 串数据、静默清表、AOT 漏编 | 生成期报错（良性） | 隐式依赖、循环依赖 | 边界扩散成第二容器 | 样板重复 | 维护成本失控 |

### 4.2 加权打分

权重是我的判断，请按需要改（改权重后结论可能变，这正是要评估的地方）：

- 高并发正确性 30%
- 第三方包兼容 25%
- 开发体验 20%
- 可审计性 15%
- 改动成本 10%

| 组合 | 正确性 | 第三方 | 体验 | 审计 | 成本 | 加权 |
|---|---|---|---|---|---|---|
| A 运行时容器 | 2 | 4 | 5 | 2 | 4 | **3.30** |
| B 单独（现状） | 5 | 2 | 3 | 5 | 5 | **3.85** |
| C + B | 5 | 3 | 3.5 | 4 | 4 | **3.95** |
| **C + B + D** | **5** | **4.5** | **3.5** | **4.5** | **3** | **4.30** |
| G + B | 5 | 5 | 3 | 3.5 | 1.5 | **4.03** |

C+B+D 领先，且它的两个短板（体验 3.5、成本 3）都是可管理的：体验靠"业务类手写 provider、只有第三方类自动装配"这条分界保住；成本是一次性 115~165 行。

G 的分数不低但成本项塌了——它是"等真的需要再做"的典型。

---

## 五、推荐方案

**业务侧 Wire（B），第三方侧 C + D，G 待命。**

```
                构建期                          运行期
  ┌──────────────────────────┐      ┌────────────────────────────┐
  │ config/Wire.php          │      │ App::create()              │
  │   bindings / parameters  │      │   ├─ Wire::controllers()   │  业务：数组读
  │        ↓                 │ ───► │   └─ new ThirdPartyContainer│
  │ WireGenerator            │      │         (entries 预填满)    │  第三方：PSR-11
  │   手写 provider  + 推导   │      │                            │
  │        ↓                 │      │ 请求路径只碰第一行           │
  │ app/Generated/Wire.php   │      └────────────────────────────┘
  └──────────────────────────┘
```

三条边界规则，缺一条方案就会退化：

1. **业务类手写 provider，第三方类允许推导**。业务依赖必须出现在源码里，第三方装配才允许隐式。
2. **边界容器只读，业务代码禁止 `get()`**。用门禁守（7.3）。
3. **有内部可变状态的包不注册成共享条目**，注册成工厂，每次从池/工厂取。

---

## 六、落地路线

### 阶段 1：C 的 `bindings` + `parameters`（预计 1~1.5 天）

- 改 `WireGenerator`：解析器增加"无 provider 时按构造器类型推导"的分支；`config/Wire.php` 读 `bindings`/`parameters`；
- 生成物增加接口绑定表；
- 试验包：**Monolog**（纯内存，无 IO，AOT 友好，正好能一次验完三层）；
- 验收：`generate.php` 通过；`Wire` 生成物里能看到 Monolog 的完整构造链；AOT 镜像构建通过；`/api/test/random` 仍 200。

### 阶段 2：AOT 与协程验证（预计 0.5~1 天）

- Monolog 注册进 provider，控制器里写一条日志，跑 AOT 二进制；
- 压测 8000 请求 c=4，对比 p50 与 `restarts`；
- 验收：`restarts = 0`，p50 变化在 ±2 µs 内，日志内容在并发下不串。

### 阶段 3：D 的只读容器（预计 0.5 天，等第一个需要 PSR-11 的包出现再做）

- `App\ThirdParty\Container`（约 15 行）；
- `App::create()` 里预填 entries；
- 验收：第三方包能拿到依赖；对 entries 的写入尝试抛错。

### 阶段 4：第 13 道门禁（与阶段 3 同批，不能晚）

见 7.3。

### 阶段 5（待命）：G

只有在引入带 `ServiceProvider` 的框架型包时才启动。触发条件写在这里，避免到时候重新讨论一遍。

---

## 七、验证方法

### 7.1 C 的等价性（不需要压测）

同一张依赖图，一次用手写 provider、一次用自动装配，把两份 `app/Generated/Wire.php` 做 diff。如果只差调用顺序或变量名，二进制里就是同一件事——**性能不可能变**，不需要再跑基准。

### 7.2 D 的成本

`ThirdPartyContainer` 里加计数器（entries 数、`get` 调用数），跑 8000 请求 c=4，对比 p50。预期变化在 ±2 µs 噪声内；超过就说明有包进了请求路径，问题不在 D。

### 7.3 第 13 道门禁（守边界）

扫 `app/` 目录：

```
app(                  → 命中即失败
->get(                → 命中即失败（白名单：app/ThirdParty/*）
ContainerInterface    → 只允许出现在 app/ThirdParty/ 下
```

这条规则一加，D 就真的只是边界。没有它，方案会在一年内退化成 A（运行期容器），而且没人注意到是哪一天变的。

### 7.4 包的真实成本表

引包前用 `.doubao/bench-invoke.php` 扩一段，测「取 logger + 写一条日志」的完整耗时，和 0.876 µs 的 invoke 基准放同一张表。

参考量级，说明为什么这件事比选 DI 形态重要四个数量级：

| 动作 | 量级 |
|---|---|
| D 的 `get()` | 6–20 ns |
| 路由匹配 | 0.5–2 µs |
| 每请求写一次日志文件 | 100–800 µs |
| 包内部一次未 hook 的同步 IO | 1–20 ms |

---

## 八、风险清单

| 风险 | 触发条件 | 缓解 |
|---|---|---|
| 边界容器扩散 | 业务代码开始 `$c->get()` | 7.3 门禁；code review |
| C 引入隐式依赖 | 业务类被自动推导 | 只对 `App\ThirdParty\` 命名空间开放推导 |
| 共享对象串协程 | 把 Guzzle/EM 注册成共享条目 | 有内部可变状态的一律注册成工厂 |
| AOT 漏编第三方类 | 包的类不在 sources 内 | 阶段 2 用真实包验一遍，把"包能不能编进二进制"作为选包前置条件 |
| 阻塞 IO 进请求路径 | 包内部同步 curl/PDO | 选包前置检查；Swoole hook 是否在 AOT 下生效需单独验 |
| 生成器物化膨胀 | 自动推导生成几百行 | 生成物标 `linguist-generated`；PR 模板注明"看 `Providers` 即可" |

---

## 九、需要你决定的三件事

1. **4.2 的权重是否认同**？如果"改动成本"权重提到 25%，B 单独会反超 C+B+D——这不是数学问题，是当前节奏问题。
2. **C 的推导范围**：只对 `App\ThirdParty\` 开放，还是对 `App\Service\` 也开放？我建议只对第三方开放，业务保持显式。
3. **是否现在就做阶段 1**（Monolog 试验）。这件事的价值不在 Monolog，而在于用真实包一次性验完 DI / 协程 / AOT 三层，一天内知道这套方案在二进制里到底成不成立。

---

## 附录：数据来源

- 性能对照：`docs/typephp-latency-best-practices.md` §12（容器版）、§13（Wire 版）
- 单点成本（`new`/反射/闭包/单例命中）：同上 §11
- 容器实现与三个坑：`git show 7a33190:vendor/typephp-skeleton-core/kernel/src/Container.php`
- `new $class()` 在 AOT 下可用但类需在 sources 内：`docs/框架说明-完整版.md:1417`
- AOT 兼容性分级与 16 项检查：`docs/AOT兼容性检查清单.md`
- 生成器现状：`tools/wire/src/WireGenerator.php`、`app/Generated/Wire.php`
- 中间件与监听器的动态构造：`kernel/src/MiddlewareResolver.php`、`event/src/Dispatcher.php:117`
#（注：内容由AI生成）
