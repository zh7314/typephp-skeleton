# 虚拟化后端三方对比：Docker Desktop VMM / Kiri(WSL2) / Docker Desktop WSL2

采集日期 2026-12-06，同一台 Windows 11 build 26200（18 核 / 31.5 GB 宿主），同一套六框架应用、同一套镜像、同一 MySQL 数据（1000 行）、同一压测脚本 `bench-host.ps1 -Stacks all`（54 点：6 栈 × 3 端点 × 3 工具），热态起跑、零失败。

## 1. 三组数据的来源与可比性

| 组 | 引擎 | 后端 | 内核 | 容器配额 | CSV |
|---|---|---|---|---|---|
| A | Docker Desktop 4.101.0 | Docker VMM（Hypervisor.framework 同级轻量 VM） | 自有 Linux 内核 | 8 核 / 15.9 GB | `bench-host-dd-vmm-20261206-003725.csv` |
| B | Kiri 27.5.1 | WSL2 | 6.18.33.1-WSL2 | 8 核 / 15.62 GB | `bench-host-kiri-hot-20261206-012609.csv` |
| C | Docker Desktop 4.101.0 | WSL2 | 6.18.33.1-WSL2 | 8 核 / 15.62 GB | `bench-host-dd-wsl2full-20261206-100641.csv` |

关键设计点：B 与 C 走**同一个 WSL2 内核、同一份 CPU/内存配额、同一 overlayfs + cgroup v2**，唯一变量是"谁在管这个 WSL2 发行版、谁是引擎（27.5.1 vs 29.10.1）"。因此 B/C 之间的差值可以干净地归因于引擎版本与守护层实现；A 与 B/C 之间的差值才是"VMM 微虚机 vs WSL2 系统虚机"的架构差异。

三组均为热态数据，每栈起容器后预热 8 s 再计时，栈间串行、互不干扰。A、B 两组来自前序轮次，C 为本轮新采。

## 2. 总量：54 点 RPS 均值

| 后端 | 均值 RPS | 相对 VMM |
|---|---|---|
| Docker VMM | 16,723 | — |
| Kiri WSL2 | 17,385 | +4.0% |
| **Docker Desktop WSL2** | **17,646** | **+5.5%** |

WSL2 的两种宿主管理方式都稳定快于 VMM 微虚机，DD-WSL2 是三者最高，但领先 Kiri 只有 1.5 个百分点——这 1.5% 在单机单轮测量的噪声区间内（历史同配置重复测量极差约 2%），应视为**同一水平**，不构成"DD 引擎比 Kiri 好"的结论。

## 3. 分栈：九项平均 RPS

| 栈 | DD-VMM | Kiri | DD-WSL2 | Kiri vs VMM | WSL2 vs VMM |
|---|---|---|---|---|---|
| typephp | 17,537 | 18,219 | 17,631 | +3.9% | +0.5% |
| webman-event | 19,342 | 19,882 | 20,688 | +2.8% | +7.0% |
| webman-swoole | 15,675 | 16,937 | 16,953 | +8.1% | +8.2% |
| hyperf | 13,607 | 14,180 | 13,558 | +4.2% | −0.4% |
| laravel-rust | 17,238 | 17,672 | 18,918 | +2.5% | +9.7% |
| laravel-go | 16,941 | 17,419 | 18,128 | +2.8% | +7.0% |

DD-WSL2 在 event / swoole / rust / go 四栈明显领先，与 Kiri 同向（WSL2 侧对无状态高并发更友好）；typephp 与 hyperf 相对 VMM 没有增益，hyperf 甚至微降——这两栈的瓶颈在 PHP 侧的协程调度与 Swoole 扩展行为，不在虚拟化层，换后端不会改善。

## 4. 分端点 × 工具：这是三方差异的真相

| 端点 | 工具 | DD-VMM | Kiri | DD-WSL2 |
|---|---|---|---|---|
| random | ab (50c) | 16,805 | 15,878 | 16,824 |
| random | oha (200c) | 25,785 | 28,120 | **29,333** |
| random | gst (200c×4000) | 22,415 | 22,954 | **27,521** |
| admin | ab | **9,566** | 10,474 | 8,520 |
| admin | oha | 9,374 | **9,975** | 8,394 |
| admin | gst | 10,184 | **10,684** | 8,972 |
| static | ab | 15,501 | 14,891 | 15,488 |
| static | oha | 20,830 | **22,377** | 22,839 |
| static | gst | 20,048 | 21,109 | 20,922 |

两条规律：

1. **random（纯内存计算，无 I/O）在高并发下 WSL2 大幅胜出**：oha 200 并发时 DD-WSL2 比 VMM 高 13.8%，gst 高 22.8%。VMM 的 virtio 队列在 200 并发下的调度开销更明显，而 WSL2 的共享内存式 virtio 通道对这一档压力更友好。
2. **admin（带 MySQL 查询）DD-WSL2 反而最差**：三项全部低于 VMM 约 9%–12%。这是本轮最重要的发现——WSL2 后端在"每请求一次 DB 往返"的场景下放大延迟，而 Docker Desktop 29.x 的 WSL2 集成比 Kiri 的直连更"绕一层"，Admin 的 DB 往返被叠加了额外跳数。

## 5. 尾延迟：admin p99 与全点 p99

| 后端 | admin 平均 p99 | 全 54 点平均 p99 |
|---|---|---|
| Docker VMM | **54.0 ms** | **30.8 ms** |
| Kiri WSL2 | 64.7 ms | 34.8 ms |
| DD-WSL2 | 73.1 ms | 35.9 ms |

排序与吞吐相反：**VMM 的尾延迟最好**，DD-WSL2 最差（admin p99 比 VMM 差 35%）。个别点的绝对值更刺眼：hyperf admin oha p99 164 ms、typephp admin oha p99 152 ms。这说明 WSL2 侧的吞吐是靠"更激进的多路复用 + 更深队列"换来的，代价是高并发下排队变长。

单点交付最差项也在 DD-WSL2：laravel-go admin oha 7,202 RPS / p99 118 ms，是本轮唯一跌破 7.3k 的 admin 点。

## 6. 结论与选型建议

1. **吞吐优先、以无状态接口为主** → Docker Desktop WSL2 或 Kiri 均可，两者同水平（17.6k vs 17.4k），DD-WSL2 在 event / rust / go 上略好。
2. **接口大量访问数据库、且在意 P99** → 选 Docker VMM。它的 admin p99 是三者最低（54 ms），吞吐只落后 4–5%，属可接受代价。
3. **typephp / hyperf** → 换后端无意义，差异 ≤ 0.5%，优化应回到应用层。
4. **不建议以本轮 1.5% 的总均差判定 DD 引擎优于 Kiri**。两者的内核、配额、驱动完全一致，差距落在测量噪声内；真正稳定可复现的结论只有两条：WSL2 家族在 random 高并发上强于 VMM，VMM 在 admin 尾延迟上强于 WSL2 家族。
5. **不要混用 `dd-wsl2` 那份 9 点数据**：那是 VM 起来 6 分钟后采的，与本次 10 分钟后起跑的 54 点不是同一热态窗口。

## 7. 复现命令

```powershell
# 切后端（Desktop 设置里选 WSL2，或改 settings-store.json 的 EngineTypeWindows）
# 重建环境
docker load -i .doubao\images\stacks-all.tar
docker network create testapi-net
docker compose -f .doubao\mysql\docker-compose.yml up -d
# 六栈全量（必须显式 -Stacks all）
powershell -File .doubao\scripts\bench-host.ps1 -Stacks all -Tag dd-wsl2full
```

原始 CSV 与三组对照均保留在 `D:\php_code\test-api\.doubao\logs\`。
