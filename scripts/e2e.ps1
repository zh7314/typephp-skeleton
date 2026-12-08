# Socket E2E runner (single / multi gateway / multi worker / persistence / drain / bench).
#
# Usage:
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode single
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode multi
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode workers
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode persist
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode drain
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode bench
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts/e2e.ps1 -Mode all
#
# Requirements: Docker Desktop running, image typephp-skeleton:latest (auto-built if missing).

param(
    [ValidateSet('single', 'multi', 'workers', 'persist', 'drain', 'bench', 'all')]
    [string]$Mode = 'single'
)

if ($Mode -eq 'all') {
    $failed = @()
    foreach ($m in @('single', 'multi', 'workers', 'persist', 'drain')) {
        Write-Host ''
        Write-Host ('===== ' + $m + ' =====') -ForegroundColor Cyan
        powershell -NoProfile -ExecutionPolicy Bypass -File $PSCommandPath -Mode $m
        if ($LASTEXITCODE -ne 0) {
            $failed += $m
        }
    }
    if ($failed.Count -gt 0) {
        Write-Host ('E2E FAIL modes: ' + ($failed -join ', ')) -ForegroundColor Red
        exit 1
    }
    Write-Host 'E2E ALL PASS' -ForegroundColor Green
    exit 0
}

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$network = 'tp-e2e'
$image = 'typephp-skeleton:latest'
$containers = @('tp-redis', 'tp-app', 'tp-gateway', 'tp-gw1', 'tp-gw2', 'tp-drain-client', 'mysql80')

function Remove-All {
    # Docker prints missing-container/network errors to stderr; do not let them
    # become terminating errors under $ErrorActionPreference = 'Stop'.
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'SilentlyContinue'
    try {
        foreach ($name in $containers) {
            docker rm -f $name 2>&1 | Out-Null
        }
        docker network rm $network 2>&1 | Out-Null
    } finally {
        $ErrorActionPreference = $previous
    }
}

function Wait-MySql {
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'SilentlyContinue'
    try {
        for ($i = 0; $i -lt 40; $i++) {
            docker exec -e MYSQL_PWD=root mysql80 mysqladmin ping -h 127.0.0.1 -uroot --silent 2>&1 | Out-Null
            if ($LASTEXITCODE -eq 0) {
                return
            }
            Start-Sleep -Seconds 2
        }
        throw 'mysql80 not ready in 80s'
    } finally {
        $ErrorActionPreference = $previous
    }
}

function Write-TempEnv {
    param([string]$Path, [string[]]$Lines)
    $text = ($Lines -join "`n") + "`n"
    [System.IO.File]::WriteAllText($Path, $text, (New-Object System.Text.UTF8Encoding -ArgumentList @($false)))
}

$code = 1
$appEnv = Join-Path $env:TEMP 'tp-e2e-app.env'
$gatewayEnv = Join-Path $env:TEMP 'tp-e2e-gateway.env'

try {
    cmd /c ("docker image inspect " + $image + " >NUL 2>NUL")
    if ($LASTEXITCODE -ne 0) {
        Write-Host "image missing, building $image ..."
        docker compose -f (Join-Path $root 'docker-compose.yml') build gateway
        if ($LASTEXITCODE -ne 0) {
            throw 'image build failed'
        }
    }

    Remove-All
    docker network create $network 2>&1 | Out-Null
    docker run -d --name tp-redis --network $network redis:7-alpine 2>&1 | Out-Null

    # msg.send persists before pushing, so every mode needs MySQL.
    docker run -d --name mysql80 --network $network -e MYSQL_ROOT_PASSWORD=root mysql:8.0 2>&1 | Out-Null
    Wait-MySql
    docker cp (Join-Path $root 'docker/mysql80-init/01_admin.sql') mysql80:/tmp/01_admin.sql 2>&1 | Out-Null
    docker cp (Join-Path $root 'docker/mysql80-init/02_im.sql') mysql80:/tmp/02_im.sql 2>&1 | Out-Null
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'SilentlyContinue'
    docker exec -e MYSQL_PWD=root mysql80 sh -c 'mysql -h 127.0.0.1 -uroot < /tmp/01_admin.sql && mysql -h 127.0.0.1 -uroot < /tmp/02_im.sql' 2>&1 | Out-Null
    $initCode = $LASTEXITCODE
    $ErrorActionPreference = $previous
    if ($initCode -ne 0) {
        throw 'mysql init failed'
    }

    Write-TempEnv $appEnv @(
        'TYPEPHP_SKELETON_SERVER_LISTEN_PORT=9501',
        'TYPEPHP_SKELETON_REDIS_HOST=tp-redis',
        'TYPEPHP_SKELETON_SOCKET_TICKET_SECRET=e2e-secret',
        'TYPEPHP_SKELETON_SOCKET_TICKET_ISSUE_TOKEN=e2e-ticket-token',
        'TYPEPHP_SKELETON_SOCKET_INTERNAL_TOKEN=e2e-token'
    )
    Write-TempEnv $gatewayEnv @(
        'TYPEPHP_SKELETON_REDIS_HOST=tp-redis',
        'TYPEPHP_SKELETON_SOCKET_TICKET_SECRET=e2e-secret',
        'TYPEPHP_SKELETON_SOCKET_INTERNAL_TOKEN=e2e-token',
        'TYPEPHP_SKELETON_SOCKET_INTERNAL_URLS=["http://tp-app:9501"]'
    )

    docker run -d --name tp-app --network $network --env-file $appEnv $image serve 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw 'app container start failed'
    }

    if ($Mode -eq 'single') {
        docker run -d --name tp-gateway --network $network --env-file $gatewayEnv $image gateway 2>&1 | Out-Null
    } elseif ($Mode -eq 'multi') {
        docker run -d --name tp-gw1 --network $network --env-file $gatewayEnv -e TYPEPHP_SKELETON_SOCKET_NODE_ID=gw1 $image gateway 2>&1 | Out-Null
        docker run -d --name tp-gw2 --network $network --env-file $gatewayEnv -e TYPEPHP_SKELETON_SOCKET_NODE_ID=gw2 $image gateway 2>&1 | Out-Null
    } elseif ($Mode -eq 'workers') {
        # 同一个 gateway 进程起 2 个 worker，每个 worker 独立 nodeId
        docker run -d --name tp-gateway --network $network --env-file $gatewayEnv -e TYPEPHP_SKELETON_SOCKET_WORKER_NUM=2 $image gateway 2>&1 | Out-Null
    } elseif ($Mode -eq 'drain') {
        docker run -d --name tp-gateway --network $network --env-file $gatewayEnv $image gateway 2>&1 | Out-Null
    } elseif ($Mode -eq 'bench') {
        # 压测关闭单连接限流，否则 60/10s 会先把吞吐卡死
        docker run -d --name tp-gateway --network $network --env-file $gatewayEnv -e TYPEPHP_SKELETON_SOCKET_RATE_LIMIT=0 $image gateway 2>&1 | Out-Null
    } else {
        docker run -d --name tp-gw1 --network $network --env-file $gatewayEnv -e TYPEPHP_SKELETON_SOCKET_NODE_ID=gw1 $image gateway 2>&1 | Out-Null
    }
    if ($LASTEXITCODE -ne 0) {
        throw 'gateway container start failed'
    }

    Start-Sleep -Seconds 4

    $scriptName = @{
        single = 'e2e-single.php'
        multi = 'e2e-multinode.php'
        workers = 'e2e-workers.php'
        persist = 'e2e-persist.php'
        drain = 'e2e-drain.php'
        bench = 'bench-socket.php'
    }[$Mode]
    $scriptPath = Join-Path $root ('scripts/' + $scriptName)

    Write-Host ("running " + $scriptName + " ...")
    if ($Mode -eq 'drain') {
        # drain 需要「客户端先跑、外部再停网关」，所以用 docker run -d 起常驻客户端；
        # 容器先等脚本被 docker cp 进去再执行，避免 create/start 在 Windows 上的偶发空启动。
        $clientName = 'tp-drain-client'
        $waitLoop = 'while [ ! -f /tmp/e2e.php ]; do sleep 0.2; done; exec php /tmp/e2e.php'
        $previous = $ErrorActionPreference
        # Continue（而不是 SilentlyContinue）：native stderr 只有非静默时才会转成字符串，
        # 否则失败原因会被吞掉，只剩一个空错误。
        $ErrorActionPreference = 'Continue'
        $removeOut = docker rm -f $clientName 2>&1 | Out-String
        $runOut = docker run -d --name $clientName --network $network --entrypoint sh $image -c $waitLoop 2>&1 | Out-String
        $runCode = $LASTEXITCODE
        $ErrorActionPreference = $previous
        if ($runCode -ne 0) {
            throw ('failed to start drain client: ' + $runOut.Trim() + ' | rm: ' + $removeOut.Trim())
        }
        docker cp $scriptPath ($clientName + ':/tmp/e2e.php') 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) {
            throw 'failed to copy E2E script into drain client'
        }

        $ready = $false
        $clientLog = ''
        for ($i = 0; $i -lt 20; $i++) {
            Start-Sleep -Seconds 1
            $previous = $ErrorActionPreference
            $ErrorActionPreference = 'SilentlyContinue'
            $clientLog = docker logs $clientName 2>&1 | Out-String
            $status = (docker inspect -f '{{.State.Status}}' $clientName 2>&1 | Out-String).Trim()
            $ErrorActionPreference = $previous
            if ($clientLog -match 'DRAIN READY') {
                $ready = $true
                break
            }
            if ($status -ne 'running') {
                Write-Host ('drain client exited early (state=' + $status + '):')
                Write-Host $clientLog
                throw 'drain client exited before DRAIN READY'
            }
        }
        if (-not $ready) {
            Write-Host $clientLog
            throw 'drain client not ready in 20s'
        }

        $previous = $ErrorActionPreference
        $ErrorActionPreference = 'SilentlyContinue'
        docker stop -t 30 tp-gateway 2>&1 | Out-Null
        $ErrorActionPreference = $previous
        $code = [int](docker wait $clientName).Trim()
        Write-Host '---- drain client log ----'
        docker logs $clientName 2>&1
        docker rm -f $clientName 2>&1 | Out-Null
    } else {
        # Use docker cp instead of piping stdin: PowerShell 5 re-encodes UTF-8 text on the pipe,
        # which can corrupt PHP source containing non-ASCII comments.
        $createArgs = @('create', '--network', $network, '--entrypoint', 'php')
        if ($Mode -eq 'bench') {
            $benchConnections = '100'
            if ($env:BENCH_CONNECTIONS) { $benchConnections = $env:BENCH_CONNECTIONS }
            $benchDuration = '5'
            if ($env:BENCH_DURATION) { $benchDuration = $env:BENCH_DURATION }
            $createArgs += @('-e', ('BENCH_CONNECTIONS=' + $benchConnections), '-e', ('BENCH_DURATION=' + $benchDuration))
        }
        $createArgs += @($image, '/tmp/e2e.php')
        $runner = (& docker @createArgs).Trim()
        if ($LASTEXITCODE -ne 0 -or $runner -eq '') {
            throw 'failed to create E2E runner container'
        }
        docker cp $scriptPath ($runner + ':/tmp/e2e.php') 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) {
            throw 'failed to copy E2E script into runner container'
        }
        docker start -a $runner 2>&1
        $code = [int](docker wait $runner).Trim()
        docker rm -f $runner 2>&1 | Out-Null
    }
} catch {
    Write-Host ("E2E error: " + $_.Exception.Message) -ForegroundColor Red
    $code = 1
} finally {
    Remove-Item $appEnv, $gatewayEnv -Force -ErrorAction SilentlyContinue
    if ($code -ne 0) {
        foreach ($name in @('tp-app', 'tp-gateway', 'tp-gw1', 'tp-gw2')) {
            $exists = (docker ps -a --filter ("name=^/" + $name + "$") --format '{{.Names}}' 2>&1 | Out-String).Trim()
            if ($exists -eq $name) {
                Write-Host ("---- logs: " + $name + " ----")
                $previous = $ErrorActionPreference
                $ErrorActionPreference = 'SilentlyContinue'
                $logs = docker logs --tail 30 $name 2>&1 | Out-String
                $ErrorActionPreference = $previous
                Write-Host $logs
            }
        }
    }
    if ($null -ne $runner -and $runner -ne '') {
        $previous = $ErrorActionPreference
        $ErrorActionPreference = 'SilentlyContinue'
        docker rm -f $runner 2>&1 | Out-Null
        $ErrorActionPreference = $previous
    }
    Remove-All
}

if ($code -eq 0) {
    Write-Host ("E2E PASS (" + $Mode + ")") -ForegroundColor Green
} else {
    Write-Host ("E2E FAIL (" + $Mode + ")") -ForegroundColor Red
}
exit $code
