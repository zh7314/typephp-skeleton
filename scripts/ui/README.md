# UI 联调脚本（CDP）

这套脚本用**真实浏览器 + 真实前端**验证兼容层，不是接口模拟：

```
headless Edge (CDP 9222) ──► admin_ui dev server (9030) ──► TypePHP /api/admin (8080)
```

为什么不在门禁里：依赖本机 Edge、Vue dev server、以及正在运行的四副本容器。
换机器或缺一环就失效，放进 11 道门禁会让「拉下来就能验」变成「先装一堆东西」。
所以它属于**改完兼容层后的手动验收**，和 `accept-cms.ps1`（纯接口）互补。

## 前置

1. 后端在跑：`docker compose up -d`，`curl http://127.0.0.1:8080/doctor` 返回 `code:0`
2. 前端 dev server 在跑（在 admin_ui 目录 `npm run dev`，端口 9030）
3. `pwsh scripts/ui/start-edge.ps1` 启动 headless Edge

## 脚本

| 脚本 | 作用 | 典型用法 |
|---|---|---|
| `login.mjs` | 走真实验证码登录，落 token 到 cookie，截图 | `node scripts/ui/login.mjs` |
| `pages.mjs` | 逐个切菜单页面，统计表格行数/网络失败/console 错误 | `node scripts/ui/pages.mjs` |
| `eval.mjs` | 在页面上下文执行任意表达式（读 localStorage、调接口） | `node scripts/ui/eval.mjs "location.hash"` |

环境变量（都有默认值，一般不用传）：

| 变量 | 默认 | 说明 |
|---|---|---|
| `BASE` | `http://127.0.0.1:9030` | 前端地址 |
| `CDP` | `http://127.0.0.1:9222` | 浏览器调试端口 |
| `OUT` | `runtime/ui` | 截图与结果 JSON 的输出目录 |
| `CMS_USER` / `CMS_PASS` | `admin` / `admin` | 登录账号（验低权限菜单过滤时改成普通管理员） |
| `CMS_CONTAINER` | `typephp-skeleton-app` | 读验证码缓存用的容器名 |
| `PAGES` | 空（跑内置 25 页） | JSON 数组，限定要跑的路径 |

## 顺序很重要

后端是**单 token** 设计：任何一次 `login` 都会覆盖上一条 token。
所以：

1. 先跑 `accept-cms.ps1`（它结尾会 logout）
2. 再跑 `login.mjs` 拿新 token
3. 最后跑 `pages.mjs` 等 UI 脚本

反过来会看到「表格永远暂无数据」「上传 400 未登录」——那不是兼容层的问题。

## 已知限制

- 只支持 Windows + Edge（`start-edge.ps1` 里按 `Program Files` 找 msedge）
- 需要 `docker` CLI（读验证码缓存）
- 页面等待是固定 2.5s，机器慢时可能采到空白，可多次跑取稳定结果
