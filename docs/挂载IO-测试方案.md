# 挂载文件 I/O 性能三方对比 · 测试方案

被测：Docker Desktop VMM（4.101.0）、Kiri 27.5.1（WSL2）、Docker Desktop WSL2（29.10.1）
目标：量化"容器读写宿主 Windows 盘文件"这条路径在三种虚拟化后端下的差距，并折算成对应用的真实影响。

---

## 0. 先说清一个前提（会影响方案设计）

我查了六栈的 compose：**当前六栈运行时没有任何 bind mount**。代码在构建阶段 `COPY` 进镜像，运行期只挂 `testapi-net`。唯一带挂载的是 `typephp-skeleton/docker-compose.yml` 里的 `builder`/`src` profile（`- ${SRC:-.}:/src`），那是编译用的，不在压测路径上。

所以：

1. 之前 54 点吞吐数据**完全不含挂载 I/O**，不能用来推断挂载性能。这也是本轮要单独测的原因。
2. 本轮必须自建挂载点，不能拿现有栈直接测。
3. 反过来可以得到一个有价值的分支结论：**"生产镜像 + COPY 代码"这一选择，让前 54 点在三种后端下的差异纯粹来自网络/进程/调度，没有被文件系统协议污染**。这点要写进报告，否则两批数据放一起会误导。

---

## 1. 要回答的三个问题

| 编号 | 问题 | 为什么值得单独测 |
|---|---|---|
| Q1 | 把宿主 D 盘目录 bind mount 进容器，三者的元数据操作（create/stat/open/readdir/unlink）差多少倍？ | PHP/Composer 启动、框架注解扫描、`require` 大量小文件全靠这个。它通常是 WSL2 最痛的地方，可能是数量级差异而非百分比。 |
| Q2 | 大文件顺序吞吐（单流）三者差多少？ | 决定日志轮转、上传落盘、`docker cp`/导出耗时。通常三者接近，用来证明"瓶颈只在元数据"。 |
| Q3 | 同一块盘放进 named volume（ext4 in vhdx）后，三者还差多少？ | 这是**区分"跨文件系统协议开销"与"虚拟化本身开销"的对照组**。若 named volume 三者接近而 bind mount 差距巨大，结论就是 9p/drvfs/virtiofs 协议差异，不是 CPU 虚拟化。 |

只有 Q3 存在，Q1/Q2 的数字才有解释力。所以 Q3 不是可选项。

---

## 2. 变量控制

### 2.1 固定项

- 宿主：同一台（18 核 / 31.5 GB / NVMe SSD 单盘 FORESEE XP2000G001T，D 盘 NTFS 661 GB 空闲 231 GB）
- 容器配额：8 核 / 15.62 GB
- 测试镜像：`testapi-webman-event:latest`（alpine + php 8.4，自带 `dd`/`tar`/`busybox`，三后端都已 load，零额外拉取）
- 测试数据规模：小文件 5,000 个 × 2 KB；大文件 1 GB；随机块 4 KB
- 每项跑 3 轮，取中位数；先跑 1 轮预热丢弃
- 测试期间不起任何应用栈、不起 MySQL，宿主不做其他重活

### 2.2 挂载矩阵（4 类，缺一不可）

| 代号 | 挂载 | 容器内路径 | 落盘位置 | 测什么 |
|---|---|---|---|---|
| **M1** | bind mount 宿主 D 盘 | `D:\php_code\test-api\.doubao\iobench` → `/mnt/host` | 真实 NTFS | 跨 VM 文件系统协议（核心） |
| **M2** | named volume | `iobench-vol` → `/mnt/vol` | 虚拟盘 ext4 | 纯虚拟化开销对照 |
| **M3** | 容器可写层 | `/tmp/iobench`（overlay 上层） | 虚拟盘 overlay | 理论最快基线，标定测量噪声 |
| **M4** | tmpfs | `--tmpfs /mnt/ram:size=4g` | 内存 | 上限参考，用于判断瓶颈是否在磁盘 |

M1 的宿主路径必须放在 **D 盘**（与 WSL vhdx 同盘，排除跨盘干扰），且**每轮测试前清空重建**，避免上轮缓存与残留 inode 影响。C 盘不测。

### 2.3 必须记录的协变量

- Windows Defender 实时保护状态（`Get-MpPreference | select DisableRealtimeMonitoring`）。这是 bind mount 小文件 I/O 的最大噪声源，跨后端保持一致，但在报告里必须注明。
- 若同一项 3 轮极差 > 15%，判定为噪声污染，对该目录加 Defender 排除后重测，并在报告里说明"已排除扫描"。
- 每后端的 `docker info`（引擎版本、内核、driver、cgroup）逐轮记录，确认切后端真的生效（上一轮的教训：settings 改了不等于引擎换了）。

---

## 3. 负载矩阵

全部在同一个容器内串行执行，避免并发互扰。每项前后 `sync`。

### P0（必测，无外部依赖）

| 编号 | 负载 | 命令（容器内） | 指标 |
|---|---|---|---|
| L1 | 小文件创建（元数据 + 写） | `tar -cf - -C /data small | tar -xf - -C /mnt/xxx`，5,000 个 2 KB | 文件/秒、总耗时 |
| L2 | 小文件 stat 风暴 | php 脚本对 5,000 文件各 `stat`+`filesize`+`filemtime` 3 次 | ops/s |
| L3 | 小文件顺序读（模拟 autoload） | php 脚本 `file_get_contents` 全部 5,000 个并累加长度 | MB/s、文件/s |
| L4 | 大文件顺序写（无 fsync） | `dd if=/dev/zero of=/mnt/xxx/big.bin bs=1M count=1024 conv=fdatasync` | MB/s |
| L5 | 大文件顺序读（绕缓存） | `dd if=/mnt/xxx/big.bin of=/dev/null bs=1M iflag=direct` | MB/s |
| L6 | 同步小写（日志/落盘延迟） | php 循环写 2,000 次 4 KB 并每次 `fsync` | 次/秒、平均延迟 |
| L7 | 目录遍历 | `find /mnt/xxx/small -type f | wc -l` | 秒 |

L1–L3、L6 是 PHP 应用的真实形状；L4/L5 是纯带宽；L7 测 readdir 放大。

### P1（条件允许）

| 编号 | 负载 | 说明 |
|---|---|---|
| L8 | fio 4K 随机读写 | `--rw=randrw --bs=4k --iodepth=32 --numjobs=4 --runtime=60`，需先 `apk add fio`。网络不通则整项跳过，不阻塞结论。 |
| L9 | 并发元数据（4 进程 × 1,250 文件） | 验证"协议开销是否随并发线性放大"，WSL2 的 9p 在多线程下有已知争用。 |

### P2（应用层折算，最有说服力但最费时）

| 编号 | 做法 | 产出 |
|---|---|---|
| L10 | 把 `webman-event` 源码 bind mount 到 `/app` 覆盖镜像内代码，冷启动计时（到 `healthcheck` 通过） | 冷启动秒数，三方对比 |
| L11 | 在 L10 状态下跑 `bench-host.ps1` 的 webman-event random 9 点 | RPS 折损率（相对无挂载的 19,882 / 20,688） |

L10/L11 是唯一能把"文件系统快多少"翻译成"业务快多少"的环节。如果时间只够做一半，优先 L10（冷启动），因为它对挂载延迟最敏感、测量最干净。

---

## 4. 判定与呈现

### 4.1 主指标

- **元数据 ops/s（L1/L2/L7）** — 预期这是三者差距最大的维度，用倍数表达（如 "5.2×"）
- **顺序带宽 MB/s（L4/L5）** — 用百分比表达
- **fsync 延迟 ms（L6）** — 用绝对值 + p95
- **RPS 折损率（L11）** — 用相对无挂载基线的下降百分比

### 4.2 预期的技术解释（要在报告里给出机制，不能只给数字）

- **WSL2（DD-WSL2 / Kiri）**：宿主盘经 9p / drvfs 暴露，每次 `stat`/`open` 都是跨 VM 边界的 RPC，往返延迟微秒级但次数放大，元数据类操作会成倍劣化；顺序大块 I/O 因批量传输受影响小。
- **Docker VMM**：bind mount 走 virtiofs（或 gRPC-FUSE，取决于 Desktop 版本与设置），同为用户态文件系统，但少了 systemd/WSL 发行版这一层，理论上元数据更轻。
- **M2/M3**：ext4 在虚拟盘内，三者差异应收缩到个位数百分比 —— 这一条是判断"是不是协议问题"的判据。

如果实测 M2 三者接近但 M1 差距巨大，结论成立；如果 M2 也有大差距，说明瓶颈在 CPU/调度而非文件系统协议，需要另找原因（那时要回收前面的吞吐结论）。

### 4.3 产出

- `docs\挂载IO-三方对比.md`：Q1/Q2/Q3 三问三答 + 机制解释 + 应用折算 + 选型建议
- `.doubao\logs\iobench-<backend>-<timestamp>.csv`：每行一个负载项（backend, mount, case, metric, value, run）
- `.doubao\scripts\iobench\`：php 基准脚本、宿主调度脚本、结果聚合脚本
- 白皮书新增 6.6 节「挂载 I/O」并回填第 2 章 Docker VMM vs WSL2 的机制段落

---

## 5. 执行流程

每个后端一轮，顺序：**DD-WSL2（当前已就绪，先跑）→ Docker VMM → Kiri**。先跑当前环境可以把"方案是否成立"的风险前置。

单轮步骤：

1. 校验后端身份：`docker info` 记录 Server 版本 / 内核 / driver；`wsl -l -v` 记录活跃 distro。不一致就停，不采数。
2. 清空 `D:\php_code\test-api\.doubao\iobench`，建 `small/`（5,000 × 2 KB）作为只读源数据（源数据放 M1 之外，用 M3 或宿主生成后复制，避免源本身受协议影响）。
3. `docker volume create iobench-vol`。
4. 一个长驻测试容器（三条命令一起挂 M1/M2，M4 单独 `--tmpfs`），`--cpus 8 --memory 15g`。
5. 每项先跑 1 轮预热丢弃，再跑 3 轮记录。
6. `docker rm -f` 容器，`docker volume rm`，清空 iobench 目录。
7. 导出 CSV。

切后端时额外注意：

- 切 VMM ↔ WSL2 必须重启 Desktop 并**等引擎真正起来**（`docker info` 返回新内核才算），不能只看 settings 文件。
- 切 Kiri 前 `kiri engine stop`，切回前 `kiri engine start`；Kiri 与 Desktop 不能同时占用。
- 每次切换后镜像库是独立的，`stacks-all.tar` 可能需要重新 `docker load`（仅 P2 的 L10/L11 需要）。
- 切换失败不要硬试：上一轮 `CreateVirtualDisk` 报错排查了两小时，这次若复现，直接跳过该后端并在报告里标注"未采到"，不阻塞另外两组。

### 时间预算

| 阶段 | 预计 |
|---|---|
| 写脚本 + 生成 5,000 小文件 + 冒烟 | 25 min |
| DD-WSL2 一轮（P0+P1+L10） | 20 min |
| 切 VMM + 一轮 | 25 min |
| 切 Kiri + 一轮 | 25 min |
| 聚合 + 写报告 | 25 min |
| **合计** | **约 2 小时**（不含切换故障） |

若时间压缩到 1 小时：只做 M1/M2/M3 × L1/L2/L4/L6 + L10，砍掉 L5/L7/L8/L9/L11。

---

## 6. 已知坑（提前规避）

1. **Defender 实时扫描**会吃掉 bind mount 小文件 I/O 的一半以上，且对三个后端影响不一致的几率很高（扫描发生在宿主侧，与后端无关，理论上应一致 —— 若不一致，说明噪声没控住）。必须记录状态，必要时加排除并标注。
2. **文件缓存**：L3/L5 必须用 `iflag=direct` 或每次先 `echo 3 > /proc/sys/vm/drop_caches`（容器内可能无权限，用 direct 更可靠）。否则第二轮起全是内存速度，三方都"一样快"，得出错误结论。
3. **写测试污染**：L1/L4/L6 会真实写 D 盘，1 GB × 多轮 × 3 后端。每轮必须删干净，否则 231 GB 空闲会被吃掉可观一部分。
4. **NTFS 大小写/权限语义**：9p 与 virtiofs 对 `chmod`/`chown` 的支持不同，`tar -x` 可能报权限告警。测试用 `--no-same-owner --no-same-permissions` 消除差异，否则会把"权限失败"误读成"性能差"。
5. **alpine 的 `dd` 是 busybox 版**，`iflag=direct` 支持不全。L5 改用宿主侧或 debian 容器；或统一用 `testapi-laravel-rust` 镜像（debian trixie-slim，coreutils dd 完整）跑 L4/L5，alpine 跑 PHP 类。
6. **不要把 M1 的测试目录放在 `D:\php_code\test-api` 根下**，5,000 个文件会污染项目目录与 Git 状态。统一放 `.doubao\iobench`，并在 `.gitignore` 里已有 `.doubao` 的前提下确认。

---

## 7. 优先级

- **P0**：M1/M2/M3 × L1/L2/L4/L6（六个数字就能回答 Q1/Q2/Q3 主干）+ 后端身份校验
- **P1**：L10/L11 应用折算、L7 目录遍历、L9 并发元数据
- **P2**：L5 direct 读、L8 fio 随机、M4 tmpfs 上限

建议按 P0 先出一版结论，若 P0 已经显示"WSL2 元数据慢 5× 以上"，那 P1 的 L10 冷启动几乎必然能验证，可以直接进报告，不必等全部跑完。
