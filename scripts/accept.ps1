# ===========================================================================
# E4 验收包：一条命令从「镜像就绪」验到「全部示例端点可用」。
#
#   默认（日常回归，不重新编译）：
#     pwsh -NoProfile -File scripts/accept.ps1
#
#   改过源码（AOT 二进制要重编）：
#     pwsh -NoProfile -File scripts/accept.ps1 -Rebuild
#
#   模拟全新环境（清库重建 + 重新编译 + 初始 SQL 重跑）：
#     pwsh -NoProfile -File scripts/accept.ps1 -Fresh
#
#   只验已启动的实例（连远程 / 已手工起好的服务）：
#     pwsh -NoProfile -File scripts/accept.ps1 -SkipUp
#
# 验收内容：容器编排 → 服务就绪 → HTTP 示例端点 → SSE 流 → WS 冒烟 → TCP 探活。
# 退出码：0 全通过；1 有失败项（逐项列在汇总表里）。
# ===========================================================================
param(
    [switch]$Fresh,
    [switch]$Rebuild,
    [switch]$SkipUp,
    [string]$BaseUrl = 'http://127.0.0.1:8080'
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$results = [System.Collections.Generic.List[object]]::new()

function Add-Result {
    param([string]$Step, [bool]$Ok, [string]$Detail)
    $results.Add([pscustomobject]@{ Step = $Step; Ok = $Ok; Detail = $Detail })
    $flag = if ($Ok) { '[PASS]' } else { '[FAIL]' }
    Write-Host ("  $flag $Step  $Detail")
}

function Invoke-Compose {
    param([string[]]$ComposeArgs)
    & docker compose @ComposeArgs
    if ($LASTEXITCODE -ne 0) {
        throw "docker compose $($ComposeArgs -join ' ') 失败（exit=$LASTEXITCODE）"
    }
}

function Wait-Http {
    param([string]$Url, [int]$Seconds, [int]$Consecutive = 1)
    $deadline = (Get-Date).AddSeconds($Seconds)
    $streak = 0
    while ((Get-Date) -lt $deadline) {
        try {
            $r = Invoke-WebRequest -Uri $Url -TimeoutSec 3 -SkipHttpErrorCheck
            if ([int]$r.StatusCode -ge 200 -and [int]$r.StatusCode -lt 500) {
                $streak++
                if ($streak -ge $Consecutive) {
                    return $true
                }
            } else {
                $streak = 0
            }
        } catch {
            # 还没起来，继续等
            $streak = 0
        }
        Start-Sleep -Milliseconds 300
    }

    return $false
}

# ---------------------------------------------------------------------------
# 0. 前置：docker 可用
# ---------------------------------------------------------------------------
Write-Host "`n==> 0. 前置检查"
try {
    & docker version --format '{{.Server.Version}}' *> $null
    if ($LASTEXITCODE -ne 0) { throw 'docker daemon 不可用' }
    Add-Result 'docker' $true 'daemon 可用'
} catch {
    Add-Result 'docker' $false $_.Exception.Message
    Write-Host "`ndocker 不可用，后续步骤跳过。"
    exit 1
}

# ---------------------------------------------------------------------------
# 1. 编排：起依赖 + 应用（按需重新编译）
# ---------------------------------------------------------------------------
if (-not $SkipUp) {
    Write-Host "`n==> 1. 容器编排"

    if ($Fresh) {
        Write-Host '  -Fresh：down -v（清数据卷，下次 up 会重跑初始化 SQL）'
        Invoke-Compose @('down', '-v')
        $Rebuild = $true
    }

    if ($Rebuild) {
        Write-Host '  重新编译 app 镜像（AOT 编译 + 打包，首次约 1-3 分钟）'
        Invoke-Compose @('build', 'app')
        Add-Result 'build app' $true '镜像已更新'
    } else {
        $image = & docker images -q 'typephp-skeleton/app:0.1.0'
        $hasImage = -not [string]::IsNullOrWhiteSpace(($image -join ''))
        Add-Result 'image' $hasImage $(if ($hasImage) { 'typephp-skeleton/app:0.1.0 已存在' } else { '缺镜像，请加 -Rebuild' })
        if (-not $hasImage) {
            Write-Host "`n缺 app 镜像，无法继续。跑一次 pwsh scripts/accept.ps1 -Rebuild"
            exit 1
        }
    }

    # compose 项目改过名（typephp-test → typephp-skeleton）时，同名旧容器会挡住 up：
    # 只清「同名 + 已停止 + 不属于当前项目」的残留，运行中的一律不动
    $project = 'typephp-skeleton'
    foreach ($name in @('typephp-skeleton-app', 'typephp-skeleton-demo')) {
        $label = (& docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' $name 2>$null) -join ''
        if ($LASTEXITCODE -ne 0 -or $label -eq '' -or $label -eq $project) {
            continue
        }
        $running = (& docker inspect --format '{{.State.Running}}' $name 2>$null) -join ''
        if ($running -eq 'true') {
            Write-Host "  跳过运行中的 $name（project=$label，请先 docker stop）"
            continue
        }
        Write-Host "  清理旧项目残留容器 $name（project=$label）"
        & docker rm -f $name *> $null
    }

    Invoke-Compose @('up', '-d', 'mysql80', 'redis', 'app')
    Add-Result 'compose up' $true 'mysql80 / redis / app 已启动'
}

# ---------------------------------------------------------------------------
# 2. 服务就绪：/doctor 连续 3 次应答才算好
#    原因（2026-12-02 实测）：4 副本是逐个 listen 的，第一次 200 只证明「至少一个副本就绪」，
#    此时打其它请求有约三成会落到还没监听完的副本上直接超时。
# ---------------------------------------------------------------------------
Write-Host "`n==> 2. 服务就绪"
$ready = Wait-Http -Url "$BaseUrl/doctor" -Seconds 90 -Consecutive 3
Add-Result 'service ready' $ready $(if ($ready) { "$BaseUrl/doctor 连续 3 次应答" } else { '90s 内未稳定就绪，看 docker logs typephp-skeleton-app' })

if (-not $ready) {
    Write-Host "`n服务未就绪，跳过端点验收。"
    $results | Format-Table -AutoSize
    exit 1
}

# ---------------------------------------------------------------------------
# 3. HTTP 示例端点（每个都要求 200 + 关键标记）
# ---------------------------------------------------------------------------
Write-Host "`n==> 3. HTTP 示例端点"

$checks = @(
    @{ Path = '/'; Expect = '' },
    @{ Path = '/doctor'; Expect = 'sapi' },
    @{ Path = '/api/server/status'; Expect = '' },
    @{ Path = '/api/server/databases'; Expect = '' },
    @{ Path = '/api/test/random'; Expect = '' },
    @{ Path = '/api/test/admin'; Expect = '' },
    @{ Path = '/api/test/static'; Expect = '' },
    @{ Path = '/api/test/timer'; Expect = '"probe":"timer"' },
    @{ Path = '/api/test/redis'; Expect = '' },
    @{ Path = '/api/test/cache'; Expect = '' },
    @{ Path = '/api/test/session'; Expect = '' },
    @{ Path = '/api/test/validation'; Expect = '' },
    @{ Path = '/api/test/event'; Expect = '' },
    @{ Path = '/api/test/ratelimit'; Expect = '' },
    @{ Path = '/api/test/captcha?debug=1'; Expect = '' },
    @{ Path = '/api/test/aot'; Expect = '' },
    @{ Path = '/api/cms/news'; Expect = '' },
    @{ Path = '/api/cms/cate/tree'; Expect = '' },
    @{ Path = '/api/test/sse/push?channel=accept&msg=hi'; Expect = 'relayed' },
    @{ Path = '/api/test/ws/push?msg=hi'; Expect = '"probe":"ws"' }
)

foreach ($check in $checks) {
    $path = [string]$check.Path
    try {
        $r = Invoke-WebRequest -Uri ($BaseUrl + $path) -TimeoutSec 15 -SkipHttpErrorCheck
        $status = [int]$r.StatusCode
        $body = [string]$r.Content
        $ok = ($status -eq 200) -and ($body.Length -gt 0) -and ($check.Expect -eq '' -or $body.Contains([string]$check.Expect))
        $detail = "HTTP $status, $($body.Length) bytes"
        if (-not $ok -and $check.Expect -ne '') {
            $detail += ", 缺标记 '$($check.Expect)'"
        }
        Add-Result "GET $path" $ok $detail
    } catch {
        Add-Result "GET $path" $false $_.Exception.Message
    }
}

# ---------------------------------------------------------------------------
# 4. SSE 流：2 秒内应收到 `: connected` 注释帧
# ---------------------------------------------------------------------------
Write-Host "`n==> 4. SSE 事件流"
try {
    $sse = & curl.exe -s -N --max-time 2 "$BaseUrl/events?channel=accept&uid=accept-probe" 2>$null
    $sseText = ($sse | Out-String)
    $ok = $sseText.Contains(': connected')
    Add-Result 'GET /events' $ok $(if ($ok) { '收到 : connected' } else { '未收到 : connected（种子帧）' })
} catch {
    Add-Result 'GET /events' $false $_.Exception.Message
}

# ---------------------------------------------------------------------------
# 5. WS 冒烟：握手 → welcome → ping/pong → whoami → echo
# ---------------------------------------------------------------------------
Write-Host "`n==> 5. WebSocket"
try {
    $wsOut = & docker run --rm --network typephp-skeleton_default -v "${root}:/app" -w /app `
        phpswoole/swoole:php8.4-alpine php scripts/ws-client.php --host=app --port=8080 --uid=accept 2>&1
    $wsExit = $LASTEXITCODE
    $wsText = ($wsOut | Out-String)
    # ws-client.php 用退出码表达结果（0 = 全部检查通过），最后一行是 OK close
    $ok = ($wsExit -eq 0) -and $wsText.Contains('OK close')
    $detail = if ($ok) {
        'upgrade/welcome/ping-pong/whoami/echo 全通'
    } else {
        (($wsText -split "`n" | Select-String -Pattern 'FAIL' | Select-Object -First 1) -join '').Trim()
    }
    Add-Result 'ws-client' $ok $detail
} catch {
    Add-Result 'ws-client' $false $_.Exception.Message
}

# ---------------------------------------------------------------------------
# 6. 原生 TCP：9502 发 ping 收 pong
# ---------------------------------------------------------------------------
Write-Host "`n==> 6. 原生 TCP (9502)"
try {
    $tcp = [System.Net.Sockets.TcpClient]::new('127.0.0.1', 9502)
    $tcp.ReceiveTimeout = 3000
    $stream = $tcp.GetStream()
    $writer = [System.IO.StreamWriter]::new($stream)
    $writer.NewLine = "`n"
    $writer.WriteLine('ping')
    $writer.Flush()
    $reader = [System.IO.StreamReader]::new($stream)
    $line = $reader.ReadLine()
    $tcp.Close()
    $ok = $line -eq 'pong'
    Add-Result 'tcp ping' $ok $(if ($ok) { 'ping -> pong' } else { "收到 '$line'" })
} catch {
    Add-Result 'tcp ping' $false $_.Exception.Message
}

# ---------------------------------------------------------------------------
# 汇总
# ---------------------------------------------------------------------------
$failed = @($results | Where-Object { -not $_.Ok })
Write-Host "`n================ 验收汇总 ================`n"
$results | Format-Table -AutoSize

if ($failed.Count -eq 0) {
    Write-Host "验收通过：$($results.Count) 项全绿"
    exit 0
}

Write-Host "验收失败：$($failed.Count) / $($results.Count) 项"
Write-Host '排查：docker logs --tail 100 typephp-skeleton-app'
exit 1
