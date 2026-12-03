# nginx 反向代理部署手册（与 sendfile 链路配合）

应用前面挂 nginx 时，`sendfile()` 依然有效，但它省下的只是 **PHP 进程内那一次文件 → 内存拷贝**；
如果 nginx 侧把整个响应再缓冲/落盘一遍，或者两边都压一次 gzip，收益就被吃回去了。
这份文档只解决这一件事：**nginx 怎么配，才不和应用的 sendfile / 连接池 / max_request 回收打架**。

下面两段配置在 `nginx:1.27-alpine` 上 `nginx -t` 通过，并对运行中的 `typephp-skeleton-app`
做过端到端验证（结果见 §7），可直接抄。

---

## 1. 拓扑与前提

| 事实 | 值 | 影响 |
| --- | --- | --- |
| 应用监听 | 容器内 `0.0.0.0:8080`（宿主映射 8080） | upstream 写**容器内端口**，不是映射端口 |
| 副本模型 | entrypoint 起 1–4 个进程，`SO_REUSEPORT` 共用 8080 | nginx 只需一个 upstream 地址，内核按连接分摊到各副本 |
| 静态文件 | 包内 `public/`（镜像里 `/app/public`） | 想让 nginx 直出，要另外把它挂给 nginx |
| 长连接路径 | SSE `/events`、WebSocket `/ws`，与 HTTP 同端口 | 这两条必须单独关缓冲 / 透传 Upgrade |
| 运维接口 | `/doctor` | 只给内网，且探活也用它 |

**两种部署形态**

1. **容器内互访（推荐）**：nginx 与 app 同在 `typephp-skeleton_default` 网络，
   upstream 写 `typephp-skeleton-app:8080`。
2. **同机二进制直跑**：AOT 包解压后由 systemd 拉 `start.sh`，upstream 写 `127.0.0.1:8080`。

---

## 2. 谁负责什么

| 职责 | 归谁 | 理由 |
| --- | --- | --- |
| TLS、域名、gzip | nginx | 压缩只能一层，应用侧要显式关掉 |
| 静态资源（css/js/图片/字体） | nginx 直出 | 不占 PHP 协程、不占连接池，是收益最大的一档 |
| 大文件下载 / 导出 | 应用 sendfile，nginx **关缓冲** | 应用省内存，nginx 别落临时文件 |
| 鉴权后的私有文件 | 应用判权限 + `sendfile`，将来可升 `X-Accel-Redirect` | 权限逻辑必须留在应用 |
| 动态 JSON | 应用 | 压缩交给 nginx |

---

## 3. 配置一：`/etc/nginx/nginx.conf`（http 级）

仓库内已随附同内容文件 `docker/nginx/nginx.conf`，compose 里直接挂载即可（见 §8.3）；
改这里要同步改文件，反之亦然。

```nginx
user  nginx;
worker_processes  auto;
error_log  /var/log/nginx/error.log warn;
pid        /var/run/nginx.pid;

events {
    worker_connections  8192;
}

http {
    include       /etc/nginx/mime.types;
    default_type  application/octet-stream;

    # 这两项只影响 nginx 自己发静态文件（/assets），与「反代到 typephp」链路无关
    sendfile        on;
    tcp_nopush      on;

    keepalive_timeout  65;
    server_tokens      off;

    log_format  main  '$remote_addr - $remote_user [$time_local] "$request" '
                      '$status $body_bytes_sent "$http_referer" '
                      '"$http_user_agent" rt=$request_time urt=$upstream_response_time';
    access_log  /var/log/nginx/access.log  main;

    # ---------- 压缩：只在 nginx 这一层做 ----------
    # 应用侧必须同步关掉（TYPEPHP_SKELETON_SERVER_HTTP_COMPRESSION=0），见 §6
    gzip              on;
    gzip_vary         on;
    gzip_comp_level   5;
    gzip_min_length   2048;
    gzip_proxied      any;
    gzip_types        text/plain text/css text/xml application/json
                      application/javascript application/xml image/svg+xml;

    include /etc/nginx/conf.d/*.conf;
}
```

`log_format` 里的 `urt=$upstream_response_time` 是排障主力：`rt` 高而 `urt` 低说明时间花在
nginx 到客户端这段（带宽/客户端慢），反之才是应用慢。

---

## 4. 配置二：`/etc/nginx/conf.d/typephp.conf`（upstream + server）

仓库内已随附同内容文件 `docker/nginx/typephp.conf`。

```nginx
upstream typephp {
    # 容器内端口是 8080（别写宿主机映射后的端口）；同机二进制直跑时改成 127.0.0.1:8080
    # 单地址后端不要开 max_fails：一旦被判 down，fail_timeout 内整个 upstream 直接 502
    server typephp-skeleton-app:8080 max_fails=0;

    keepalive 64;
    keepalive_requests 1000;
    # 必须小于应用的 MAX_IDLE_TIME（默认 60s），否则复用到刚被对端关闭的连接 → 偶发 502
    keepalive_timeout 50s;
}

server {
    listen      80;
    server_name _;

    # 三层上限里最短的那块板：必须 >= Swoole package_max_length（默认 8m）
    client_max_body_size 16m;
    client_body_timeout  30s;

    # max_request 主动回收、worker 退出瞬间会回 503 或直接断连接；换一次就能命中别的副本
    proxy_next_upstream         error timeout http_502 http_503;
    proxy_next_upstream_tries   2;
    proxy_next_upstream_timeout 5s;

    # 到上游的公共头
    proxy_http_version 1.1;
    proxy_set_header   Connection        "";
    proxy_set_header   Host              $host;
    proxy_set_header   X-Real-IP         $remote_addr;
    proxy_set_header   X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header   X-Forwarded-Proto $scheme;
    # 压缩归 nginx，不让上游再压一层
    proxy_set_header   Accept-Encoding   "";

    # 1) 静态资源：nginx 直出，完全不经过 PHP（收益最大的一档）
    location /assets/ {
        root       /srv/typephp/public;
        add_header Cache-Control "public, max-age=2592000, immutable";
        access_log off;
        try_files  $uri =404;
    }

    # 2) 下载 / 导出：必须关缓冲，否则 nginx 会把整个文件落一次临时文件，
    #    正好把应用侧 sendfile 省下来的收益吃回去
    location ~ ^/(download|export)/ {
        proxy_pass              http://typephp;
        proxy_buffering         off;
        proxy_max_temp_file_size 0;
        proxy_request_buffering off;
        proxy_read_timeout      300s;
        proxy_send_timeout      300s;
    }

    # 3) SSE：不能缓冲，否则事件攒满 buffer 才吐，前端等于断流
    location = /events {
        proxy_pass         http://typephp;
        proxy_buffering    off;
        proxy_cache        off;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        chunked_transfer_encoding on;
    }

    # 4) WebSocket：Upgrade 头必须透传
    location = /ws {
        proxy_pass         http://typephp;
        proxy_set_header   Upgrade    $http_upgrade;
        proxy_set_header   Connection "upgrade";
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }

    # 5) 运维接口只给内网
    location = /doctor {
        allow 127.0.0.1;
        allow 10.0.0.0/8;
        allow 172.16.0.0/12;
        allow 192.168.0.0/16;
        deny  all;
        proxy_pass http://typephp;
    }

    # 6) 其余动态接口
    location / {
        proxy_pass            http://typephp;
        proxy_connect_timeout 5s;
        proxy_send_timeout    30s;
        proxy_read_timeout    30s;
    }
}
```

`/assets/` 的 `root` 按实际目录改：**它必须指向与镜像里 `public/` 同源的那份文件**。
容器化时给 nginx 挂宿主 `./public`（见 §8.3），改完静态文件后 app 镜像要同步重建，
否则 nginx 直出的内容和应用自己 sendfile 的内容会不一致。

HTTPS 时再加一个 server 块即可，注意 HTTP/2 要写 `http2 on;`（1.25.1 起不再用 `listen ... http2`）：

```nginx
server {
    listen 443 ssl;
    http2  on;
    ssl_certificate     /etc/nginx/certs/fullchain.pem;
    ssl_certificate_key /etc/nginx/certs/privkey.pem;
    # 其余 location 与 80 端口完全一致
}
```

---

## 5. 七条约束，为什么必须这么配

### 5.1 压缩只能一层

应用侧 `SwooleResponseWriter::COMPRESS_MIN_BYTES = 8192`，nginx 侧 `gzip_min_length 2048`。
两层都开时，2–8KB 的响应只有 nginx 压，8KB 以上会被压两遍。
**双层压缩的表现是 CPU 白烧，不是坏响应**（nginx 看到 `Content-Encoding: gzip` 会跳过再压），
所以线上几乎看不出来，只能靠配置直接禁掉：`proxy_set_header Accept-Encoding ""` + 应用侧关闭。
阈值统一后以 nginx 的 2KB 为准，小 JSON 也能压到。

### 5.2 大文件必须关 `proxy_buffering`

nginx 默认 `proxy_buffering on`，响应超过 `proxy_buffers` 就落临时文件
（`proxy_max_temp_file_size` 默认 **1GB**）。一个 50MB 的下载会变成：
内核 → 应用 socket（sendfile，省了一次拷贝）→ **nginx 再落一次盘** → 客户端。
等于白干。下载/导出路径必须 `proxy_buffering off` + `proxy_max_temp_file_size 0`。

反过来，普通 JSON 接口**保持开启**：小响应有缓冲，上游连接能更快释放回 keepalive 池。

### 5.3 keepalive 的 60/50 关系

应用 `MAX_IDLE_TIME = 60`（空闲 60s 由服务端关连接），nginx `keepalive_timeout 50s`。
如果 nginx 比服务端持得更久，就会出现「复用到一条刚被对端关闭的连接」，
表现为**空闲一段时间后的第一个请求偶发 502**，且日志里 `upstream prematurely closed connection`。

还有一点容易忽略：`keepalive 64` 是每个 nginx worker 的空闲池上限。设成 `keepalive 1` 时，
所有请求会被钉在同一批连接上，`SO_REUSEPORT` 的多副本分摊就退化成「全压一个副本」。

### 5.4 `max_request` 回收期与 `proxy_next_upstream`

副本处理满 `MAX_REQUEST`（默认 200000）后会优雅回收：停止 accept、排空在途、`exit(0)`，
entrypoint 认 `rc=0` 补位。这个瞬间旧连接被关闭，nginx 可能拿到 503 或连接重置。
`proxy_next_upstream ... http_503` + `tries 2` 让它换一次；由于 4 个副本共用 8080，
重试会由内核分给另一个副本，用户无感。

单地址 upstream 也能重试同一地址，覆盖「连接被对端关闭」这一瞬间。

### 5.5 `client_max_body_size` 要对齐

nginx 默认 **1MB**，应用 `package_max_length` 是 **8MB**。不调的话，上传在 nginx 就被 413，
应用里那个 8MB 等于白配（三层里最短的那块板决定真实能力）。这里给 16m 留一倍余量。

### 5.6 静态资源交给 nginx 直出

这是唯一能同时省掉「PHP 协程 + 连接池 + sendfile 系统调用」的做法。
注意 HTTPS 下 nginx 自己也无法 sendfile（内容要先加密），但它依然不需要 PHP 参与，
仍然比走应用便宜。当前应用静态响应的 `Cache-Control` 是 `public, max-age=0, must-revalidate`
（"可替换 + ETag 校验"策略）；nginx 直出时可以按文件名是否带内容哈希改成
`max-age=2592000, immutable`，把回源也省掉。

### 5.7 Range 请求目前不支持

`StaticFile` 只做 200/304，不认 `Range`、不发 `Accept-Ranges`。
nginx 对没有 `Accept-Ranges` 的上游不会自己切片，所以**视频拖动、断点续传现在是不工作的**。
两条出路：静态资源走 §4 的 nginx 直出（自带 Range 支持），或者给应用补 Range 支持
（Swoole `sendfile()` 本身接受 offset/size，约几十行）。见 §9。

---

## 6. 应用侧要同步的环境变量

| 环境变量 | 取值 | 为什么 |
| --- | --- | --- |
| `TYPEPHP_SKELETON_SERVER_HTTP_COMPRESSION` | `0` | 压缩交给 nginx，避免双层 |
| `TYPEPHP_SKELETON_SERVER_PACKAGE_MAX_LENGTH` | `8388608`（默认） | 与 `client_max_body_size 16m` 配套 |
| `TYPEPHP_SKELETON_SERVER_MAX_REQUEST` | `200000`（默认） | 参与 §5.4 的回收，取值别调太小 |
| `TYPEPHP_SERVER_WORKERS` | `auto` / `4` | 副本数，配合 upstream keepalive |
| `TYPEPHP_SKELETON_SERVER_MAX_IDLE_TIME` | `60`（默认） | 必须大于 nginx 的 `keepalive_timeout 50s` |

---

## 7. 验证记录（本轮实测，2026-12-03）

起临时容器：`nginx:1.27-alpine` + 上面两份配置 + 挂 `typephp-skeleton_default` 网络，
映射 18081，反代到运行中的 `typephp-skeleton-app`。

| 检查项 | 命令 | 结果 |
| --- | --- | --- |
| 语法 | `nginx -t` | `syntax is ok` / `test is successful` |
| 动态接口 | `curl -sI :18081/doctor` | 200，`Content-Length: 253` |
| 静态直出 + 压缩 | `curl -sI -H 'Accept-Encoding: gzip' :18081/assets/app.css` | 200，`Content-Encoding: gzip`、`Vary: Accept-Encoding`、`Cache-Control: public, max-age=2592000, immutable` |
| 缩略页面 | `curl -sI :18081/test/demo.html` | 200，615B，`Etag: W/"615-1796127611"`，无压缩（615 < 2KB 阈值，符合预期） |
| 304 透传 | 带 `If-None-Match` 同上 | 304 |
| SSE 不缓冲 | `curl -N :18081/events` | 立刻收到 `: connected`，未被攒批 |
| 稳定性 | 连打 200 次 `/api/test/random` | 200/200 全 200，`error.log` 空 |
| keepalive | 200 次请求后统计 nginx→upstream 的 ESTAB | **只剩 4 条**（说明连接被复用，不是每请求新建） |

---

## 8. 常见故障对照

### 8.1 上传报 413，应用日志里没有请求

`client_max_body_size` 小于 `package_max_length`。改 nginx，不用改代码。

### 8.2 空闲一段时间后第一个请求 502

§5.3 的 keepalive 时间倒挂，或 `max_request` 回收瞬间。前者调小 `keepalive_timeout`，
后者检查 `proxy_next_upstream` 是否覆盖 `error timeout http_503`。

### 8.3 静态文件 404，但直连 8080 正常

nginx 的 `root` 没指到 `public/`。容器化时补 volume：

```yaml
  nginx:
    image: nginx:1.27-alpine
    container_name: typephp-skeleton-nginx
    ports: ["80:80"]
    volumes:
      - ./docker/nginx/nginx.conf:/etc/nginx/nginx.conf:ro
      - ./docker/nginx/typephp.conf:/etc/nginx/conf.d/default.conf:ro
      - ./public:/srv/typephp/public:ro
    depends_on: [app]
```

同一 compose 文件里加这个服务，它会自动加入 `typephp-skeleton_default` 网络，
`upstream typephp-skeleton-app:8080` 直接可解析。

### 8.4 SSE 要等一大段才一次性吐出

`/events` 漏了 `proxy_buffering off`，或上游被 gzip 了。两个都要查。

### 8.5 下载变慢，且 nginx 所在磁盘 IO 上升

走了 `proxy_buffering on` 的默认路径，文件被落进 `proxy_temp_path`。
按 §4 的下载 location 关缓冲，并清理 `/var/lib/nginx/proxy` 残留。

### 8.6 客户端 IP 全是同一个

见 §9.2：`SwooleRequestAdapter` 只读 socket 的 `remote_addr`，经 nginx 后恒为 nginx 的地址。

---

## 9. 尚未实现（应用侧）

这三项**没有**实现，属于「知道就行，别在生产上假设它存在」：

1. **Range / 206**：`StaticFile` 不发 `Accept-Ranges`，不处理 `Range`。静态资源走 nginx 直出可绕过。
2. **真实客户端 IP**：`SwooleRequestAdapter` 只读 `$server['remote_addr']`。经 nginx 后所有请求
   都是 nginx 的 IP，**任何按 IP 取键的限流、风控、审计日志都会退化成"1 个客户端"**。
   nginx 侧设 `X-Real-IP` 只是把值送到应用，应用侧不读就没有用；要修得改适配器读
   `X-Forwarded-For` 首段（并配合可信代理白名单，否则可被伪造）。
3. **`X-Accel-Redirect`**：鉴权私有文件目前还是应用 `sendfile` 发。若 nginx 能读同一路径，
   可以改成应用只判权限、回内部 location，由 nginx 零拷贝直发，应用侧连 sendfile 都省掉。

---

## 10. 上线前逐项打勾

- [ ] `nginx -t` 通过
- [ ] `client_max_body_size` ≥ 应用 `package_max_length`（8m）
- [ ] 应用侧 `TYPEPHP_SKELETON_SERVER_HTTP_COMPRESSION=0`，压缩只在 nginx 一层
- [ ] upstream 开了 `keepalive`，且 `keepalive_timeout` < 应用 `MAX_IDLE_TIME`
- [ ] 下载/导出路径 `proxy_buffering off` + `proxy_max_temp_file_size 0`
- [ ] `/events` 与 `/ws` 单独 location，`/doctor` 限内网
- [ ] 静态资源 nginx 直出，`root` 与镜像 `public/` 同源
- [ ] 若业务依赖客户端 IP，先补 §9.2，否则限流不可用
- [ ] 需要断点续传/视频拖动时，先补 §9.1 或改走 nginx 直出
