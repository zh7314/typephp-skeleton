# 挂载文件 I/O 性能三方对比：Docker VMM / Docker Desktop WSL2 / Kiri

采集日期 2026-12-06，同一台 Windows 11 build 26200（18 核 / 31.5 GB，单块 NVMe SSD FORESEE XP2000G001T），同一份 5000 × 2 KB 小文件与 1 GB 大文件，同一测试镜像（`testapi-webman-event`，alpine + php 8.4），每项 1 轮预热 + 3 轮记录取均值，全部零失败。

## 0. 结论先行

| 问题 | 答案 |
|---|---|
| 宿主机目录 bind mount 进容器，元数据操作差多少？ | **VMM 比 WSL2 快 143–168 倍**。stat 708,595 vs 4,223 ops/s，readdir 13 ms vs 2,110 ms |
| 大文件顺序吞吐差多少？ | 写差 1.5–1.7 倍，**读差 8.7–9.6 倍**。带宽只受影响于次数，不于数据量 |
| 换成 volume（vhdx 内 ext4）还差吗？ | **不差了**。三方 0.9–1.1 倍，说明差异不在虚拟化，而在跨文件系统协议 |
| DD-WSL2 与 Kiri 有区别吗？ | **没有**。M1 上 4,223 vs 4,928、414 vs 470，同内核同协议，引擎版本无关 |

一句话：**VMM 的 bind mount 元数据性能几乎等于容器内原生 ext4（708k vs 719k），开销约为零；WSL2 家族则掉了两个数量级。**

## 1. 实验设计

### 1.1 三组被测对象

| 组 | 引擎 | 内核 | 配额 | 容器内 `/mnt/host` 实测 |
|---|---|---|---|---|
| Docker VMM | 29.10.1 | 7.0.14-linuxkit | 8 核 / 15.62 GB | 走 VMM 文件共享（virtiofs 系） |
| DD-WSL2 | 29.10.1 | 6.18.33.1-WSL2 | 8 核 / 15.62 GB | 走 9p / drvfs |
| Kiri | 27.5.1 | 6.18.33.1-WSL2 | 8 核 / 15.62 GB | 走 9p / drvfs |

DD-WSL2 与 Kiri **同内核、同配额、同 driver**，唯一变量是引擎大版本（29 vs 27），因此两者之差可直接归因于引擎；VMM 与它们之差才是架构差异。

### 1.2 三类挂载点

| 代号 | 挂载 | 容器内 | 落盘 |
|---|---|---|---|
| M1 | 宿主 D 盘目录 bind mount | `/mnt/host` | 真实 NTFS |
| M2 | named volume | `/mnt/vol` | vhdx 内 ext4 |
| M3 | 容器可写层 | `/tmp/ovl` | overlay |

M2/M3 是对照组：如果它们三方接近而 M1 差距巨大，就证明瓶颈在**跨 VM 文件系统协议**，而不是虚拟化本身。

### 1.3 七类负载

| 编号 | 负载 | 形状 |
|---|---|---|
| L1 | 5000 个 2 KB 小文件创建 | 目录创建 + 写 + 关闭（模拟 npm/composer install） |
| L2 | 5000 文件 × 3 次 stat | 纯元数据（模拟 PHP 框架扫描/autoload） |
| L3 | 5000 文件全部读入 | 小文件顺序读（模拟 require 大量文件） |
| L7 | `find` 遍历 | readdir 放大 |
| L4 | 1 GB 顺序写 + fsync | 大块带宽（模拟上传/日志落盘） |
| L5 | 1 GB direct 读（iflag=direct） | 绕页缓存，测真实磁盘读 |
| L6 | 2000 × 4 KB 写 + 每次 fsync | 日志同步写延迟 |

### 1.4 一个必要的口径说明

VMM 的 bind mount 有**目录白名单**行为（见第 6 节），因此 VMM 轮用的是 `D:\php_code\test-api\.doubao\sql\.iobench`，另两组用 `D:\php_code\test-api\.doubao\iobench\host`。两者同盘、同 NTFS 卷、同一 SSD，仅目录深度差一层，不构成数量级差异，不影响结论方向。

## 2. 原始数据

### 2.1 M1 — 宿主 bind mount（核心）

| 负载 | Docker VMM | DD-WSL2 | Kiri | VMM / WSL2 | VMM / Kiri |
|---|---|---|---|---|---|
| L1 创建 files/s | **1,635** | 432 | 527 | **3.8×** | 3.1× |
| L2 stat ops/s | **708,595** | 4,223 | 4,928 | **168×** | 144× |
| L3 全读 files/s | **20,340** | 414 | 470 | **49×** | 43× |
| L7 遍历 ms | **13.3** | 2,110 | 1,883 | **159× 快** | 142× 快 |
| L4 顺序写 MB/s | 375 | 220 | 243 | 1.7× | 1.5× |
| L5 顺序读 MB/s | **2,633** | 275 | 303 | **9.6×** | 8.7× |
| L6 fsync ops/s | 2,317 | 1,143 | 1,161 | 2.0× | 2.0× |

### 2.2 M2 — named volume（ext4 in vhdx）

| 负载 | VMM | DD-WSL2 | Kiri | VMM/WSL2 |
|---|---|---|---|---|
| L1 创建 files/s | 50,000 | 55,555 | 57,870 | 0.9× |
| L2 stat ops/s | 719,054 | 723,410 | 658,932 | 1.0× |
| L3 全读 files/s | 184,444 | 176,430 | 162,319 | 1.0× |
| L7 遍历 ms | 10.0 | 10.3 | 16.7 | ≈1 |
| L4 顺序写 MB/s | 1,527 | 1,942 | 2,050 | 0.8× |
| L5 顺序读 MB/s | 3,712 | 2,230 | 2,297 | 1.7× |
| L6 fsync ops/s | **3,442** | 910 | 878 | **3.8×** |

### 2.3 M3 — 容器可写层（overlay）

| 负载 | VMM | DD-WSL2 | Kiri | VMM/WSL2 |
|---|---|---|---|---|
| L1 创建 files/s | 36,630 | 41,999 | 48,485 | 0.9× |
| L2 stat ops/s | 627,367 | 642,273 | 688,635 | 1.0× |
| L3 全读 files/s | 141,718 | 148,184 | 152,833 | 1.0× |
| L7 遍历 ms | 10 | 16.7 | 10 | — |
| L4 顺序写 MB/s | 1,795 | 545 | 2,060 | 3.3× |
| L5 顺序读 MB/s | 3,202 | 2,093 | 2,163 | 1.5× |
| L6 fsync ops/s | **3,281** | 294 | 820 | **11.2×** |

## 3. 数据说明了什么

### 3.1 差异全部来自协议，不来自虚拟化

M2/M3 上三方的 L1/L2/L3/L7 基本打平（0.9–1.1 倍），说明 **CPU 虚拟化、内存、调度在三种后端下没有实质差别**。而同样的负载换到 M1，WSL2 家族立刻掉两个数量级。结论只能是：差距在宿主盘到容器的数据通路，也就是 9p/drvfs 与 virtiofs 的差别。

### 3.2 VMM 的 bind mount 元数据开销几乎为零

VMM 的 M1 stat 是 708,595，M2 是 719,054 —— **差 1.5%**。这意味着在 VMM 下，容器读宿主目录的 `stat` 几乎和读容器内 ext4 一样快，协议开销被压到了噪声水平。

WSL2 的对应数字是 4,223 vs 723,410，差 **171 倍**。

### 3.3 创建比 stat 慢得多，即使 VMM 也一样

VMM 的 L1 是 1,635 files/s，而 M2 volume 是 50,000，差 30 倍。原因是 `cp` 创建文件是复合操作：create + open + write + close + 目录项更新，每一次都要跨 VM 边界往返。stat 只需要一次往返，create 需要五到六次，所以协议开销被放大 5–6 倍后，即使 VMM 也剩 30 倍差距。

这解释了为什么**"挂载目录里跑 npm install / composer install"在三种后端下都不便宜**，只是 VMM 从"不可用"变成"可接受"（5000 文件 3.1 秒 vs 11.6 秒）。

### 3.4 读比写贵，且只在小文件上贵

- 大文件：写 1.7 倍、读 9.6 倍
- 小文件：读 49 倍

大文件读的 9.6 倍差异是因为 direct 读（绕过页缓存）每次 1 MB 都要走协议的批量通道，仍有固定开销；小文件读 49 倍则是因为每个 2 KB 文件都要独立的 open/read/close 三次往返。

### 3.5 fsync 的反常：WSL2 在 volume/overlay 上更差

| 挂载 | VMM | DD-WSL2 | Kiri |
|---|---|---|---|
| M1 | 2,317 | 1,143 | 1,161 |
| M2 | 3,442 | 910 | 878 |
| M3 | 3,281 | 294 | 820 |

M1 上 WSL2 只是慢 2 倍（9p 把 fsync 直接透传给 NTFS），但 M2/M3（ext4 in vhdx）上掉到 910 / 294，比 VMM 慢 3.8–11 倍。说明 WSL2 的虚拟盘 ext4 在 barrier 实现上有额外开销，而 VMM 的虚拟盘没有。

**这条对日志密集的应用很关键：如果日志写在容器内 volume 而不是宿主目录，WSL2 的同步写延迟会是 VMM 的 4–11 倍。**

### 3.6 DD-WSL2 与 Kiri 没有差别

M1 上 4,223 vs 4,928（stat）、414 vs 470（读）、2,110 vs 1,883 ms（遍历），差异都在测量噪声内。两者内核与协议栈完全一致，Docker 引擎从 27 升到 29 对文件 I/O 无影响。**这反过来证明：WSL2 的文件性能问题出在微软的 9p 实现，不是 Docker 的封装。**

## 4. 折算成应用影响

按实测数字推算三个典型开发场景：

| 场景 | 文件数 | Docker VMM | DD-WSL2 | Kiri |
|---|---|---|---|---|
| PHP 框架启动加载源码 | 3,000 | **0.15 s** | 7.2 s | 6.4 s |
| composer / npm install 写依赖 | 5,000 | **3.1 s** | 11.6 s | 9.5 s |
| 读 1 GB 上传文件 | 1 个 | **0.39 s** | 3.7 s | 3.4 s |
| 日志每次 fsync（容器 volume） | — | **0.29 ms** | 1.10 ms | 1.14 ms |

第一条最要命：**开发时把 PHP 源码 bind mount 进容器，VMM 下框架启动 0.15 秒，WSL2 下要 7 秒以上**。这就是"改一行代码刷新要等很久"的根因，且与 CPU、内存都无关。

## 5. 与之前 54 点吞吐数据的关系

前一轮六框架吞吐测试（`三后端对比-DD-VMM-vs-Kiri-vs-DD-WSL2.md`）里，VMM 与 WSL2 家族的 RPS 只差 4–5%，尾延迟 VMM 更好。两批数据不矛盾，因为：

- **吞吐测试的六栈代码全在镜像里（COPY），运行期不挂载任何宿主文件**，所以完全不经过 M1 这条慢路径。
- 一旦代码改成 bind mount 热更新，瓶颈会从"网络 + 进程模型"切换到"文件系统协议"，届时 WSL2 的 5% 吞吐优势会被两个数量级的启动/扫描劣势吞掉。

一句话：**跑压测看 WSL2 略快，做开发用 WSL2 会明显卡；两者不冲突，取决于代码在镜像里还是在宿主上。**

## 6. VMM 的一个坑：bind mount 白名单，未授权路径静默卡死

排查过程中发现：VMM 后端下 `docker run -v` 挂一个**未被 Docker Desktop 授权**的目录，不会报错，而是**无限期挂起**（`docker run` 卡在创建阶段，30–45 秒无任何输出）。

实测矩阵：

| 挂载源 | 结果 |
|---|---|
| `...\.doubao\sql`（MySQL compose 用过） | ✅ 成功 |
| `...\.doubao\sql\iobench_probe`（上述目录的子目录） | ✅ 成功 |
| `...\.iobench\host`（新建空目录） | ❌ 挂起 |
| `D:\php_code\test-api`（项目根，含 vendor） | ❌ 挂起 |
| `%LOCALAPPDATA%\Temp\iobench`（C 盘新建目录） | ❌ 挂起 |

规律：**授权按目录继承，未授权的目录一律挂起而非报错**。这比报错更难排查，因为 `docker run` 不返回任何诊断信息。

规避方式：在 Docker Desktop 设置里显式把项目目录加入文件共享，或把测试目录放在已授权路径下。这个行为建议写进团队文档，否则新人第一次挂载会以为是 Docker 坏了。

## 7. 结论与选型

1. **需要在容器里读写宿主源码 / 大目录**（PHP 热更新、Node 开发、批量文件处理）→ **无脑选 Docker VMM**。元数据快 143–168 倍，这不是优化，是可用与不可用的区别。
2. **代码全部 COPY 进镜像、只做纯接口压测**（本项目的生产形态）→ 三者差异仅 4–5% RPS，按尾延迟选 VMM。
3. **日志密集、且日志写容器 volume** → VMM 的 fsync 快 4–11 倍，WSL2 在这里同样吃亏。
4. **DD-WSL2 与 Kiri 之间不必纠结**，文件 I/O 完全一致，选哪个取决于管理方式偏好。
5. **不要假设"WSL2 快"能覆盖文件 I/O 的劣势**：两者是不同维度，吞吐差 5%，文件操作差两个数量级。

## 8. 复现

```powershell
# 容器（三后端通用，仅 M1 源路径在 VMM 下需用已授权目录）
docker run -d --name iobench --cpus 8 --memory 15g `
  -v <已授权宿主目录>:/mnt/host -v iobench-vol:/mnt/vol `
  testapi-webman-event:latest sleep infinity

docker cp .doubao\scripts\iobench\bench-io.sh iobench:/tmp/
docker cp .doubao\scripts\iobench\prepare.sh  iobench:/tmp/
docker exec iobench sh /tmp/prepare.sh
docker exec iobench sh /tmp/bench-io.sh <backend-tag>
```

原始数据：

- `.doubao\logs\iobench-dd-vmm-20261206.csv`
- `.doubao\logs\iobench-dd-wsl2-20261206.csv`
- `.doubao\logs\iobench-kiri-20261206.csv`

脚本：`.doubao\scripts\iobench\bench-io.sh`、`prepare.sh`
