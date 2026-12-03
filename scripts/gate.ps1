# 提交前六道门禁（E1）：一条命令跑完，任一失败即非零退出。
#
# 用法：
#   pwsh -NoProfile -File scripts/gate.ps1                # 单库（mysql80）+ 全量
#   pwsh -NoProfile -File scripts/gate.ps1 -DualDb        # 追加 mysql57 矩阵
#   pwsh -NoProfile -File scripts/gate.ps1 -SkipAot -SkipSmoke   # 只跑前四道（改文档/测试时用）
#
# 为什么门禁要脚本化：这套命令散在文档里时，最容易漏的是「AOT 编译」和「镜像重建后
# 再看端点」——解释器下全绿、二进制里 500 的情况本项目已经踩过多次。脚本把顺序和判据固定下来。

param(
    [switch]$DualDb,
    [switch]$SkipAot,
    [switch]$SkipSmoke
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$phpImage = 'phpswoole/swoole:php8.4-alpine'
$network = 'typephp-skeleton_default'
$results = [System.Collections.Generic.List[object]]::new()

function Add-Result {
    param([string]$Name, [bool]$Ok, [string]$Detail)
    $results.Add([pscustomobject]@{ Step = $Name; Ok = $Ok; Detail = $Detail })
    if ($Ok) {
        Write-Host ("  [PASS] {0}  {1}" -f $Name, $Detail) -ForegroundColor Green
    } else {
        Write-Host ("  [FAIL] {0}  {1}" -f $Name, $Detail) -ForegroundColor Red
    }
}

function Invoke-Gate {
    param([string]$Name, [scriptblock]$Body)
    Write-Host ""
    Write-Host ("==> {0}" -f $Name) -ForegroundColor Cyan
    $sw = [System.Diagnostics.Stopwatch]::StartNew()
    try {
        $detail = & $Body
        Add-Result $Name $true ("{0}s {1}" -f [math]::Round($sw.Elapsed.TotalSeconds, 1), $detail)
    } catch {
        Add-Result $Name $false ("{0}s {1}" -f [math]::Round($sw.Elapsed.TotalSeconds, 1), $_.Exception.Message)
    }
}

function Assert-True {
    param([bool]$Condition, [string]$Message)
    if (-not $Condition) { throw $Message }
}

# 从命令输出里取最后一条匹配行，用于门禁汇总的 Detail 列
function Get-MatchLine {
    param([string]$Text, [string]$Pattern)
    $line = ($Text -split "`n" | Where-Object { $_ -match $Pattern } | Select-Object -Last 1)
    if ($null -eq $line) { return '' }
    return $line.Trim()
}

# 1) composer 元数据
Invoke-Gate 'composer validate' {
    $out = composer validate --no-check-publish 2>&1 | Out-String
    Assert-True ($LASTEXITCODE -eq 0 -and $out -match 'is valid') 'composer.json 校验失败'
    'valid'
}

# 1.5) 包依赖方向（E2 后半）：声明 ⊆ 允许表，src 使用 ⊆ 声明
Invoke-Gate 'package deps' {
    & (Join-Path $PSScriptRoot 'check-deps.ps1') *> $null
    Assert-True ($LASTEXITCODE -eq 0) '包依赖方向违规，单独跑 scripts/check-deps.ps1 看明细'
    'declared ⊆ allowed, src uses ⊆ declared'
}

# 1.6) 配置键闭环（T1）：Repository::get() 的字面量键必须都注册过，拼错会静默走默认值
Invoke-Gate 'config keys' {
    $out = php tools/ide-helper/generate.php --check 2>&1 | Out-String
    Assert-True ($LASTEXITCODE -eq 0) "配置键未注册：`n$out"
    (($out -split "`n") | Select-String -Pattern '注册' | Select-Object -First 1).Line
}

# 1.7) 装配代码新鲜度（Wire 形态）：Providers / 路由改了却没重新生成，运行期会「控制器未登记」
Invoke-Gate 'wire generated' {
    $out = php tools/wire/generate.php --check 2>&1 | Out-String
    Assert-True ($LASTEXITCODE -eq 0) '生成代码已过期：跑 php tools/wire/generate.php 并提交 app/Generated/Wire.php'
    Get-MatchLine $out 'wire:'
}

# 2) 代码风格
Invoke-Gate 'php-cs-fixer' {
    $out = php vendor/bin/php-cs-fixer fix --dry-run --diff 2>&1 | Out-String
    Assert-True ($LASTEXITCODE -eq 0 -and $out -match 'Found 0 of') '存在风格差异，先跑 php vendor/bin/php-cs-fixer fix'
    Get-MatchLine $out 'Found 0 of'
}

# 3) 自检（不依赖 PHPUnit / 数据库）
Invoke-Gate 'self-check' {
    $out = php tests/run.php 2>&1 | Out-String
    Assert-True ($LASTEXITCODE -eq 0 -and $out -match '(\d+) checks, 0 failed') '自检存在失败项'
    Get-MatchLine $out '\d+ checks, 0 failed'
}

# 4) 全量单测（容器内跑，才有 compose DNS 与 redis）
$dbTargets = @(@{ Name = 'mysql80'; Server = 1 })
if ($DualDb) {
    # 预检 mysql57：没起 matrix profile 时先拉起并等 healthy，
    # 否则下一步只会看到 PDO 连接错误，看不出「是没启动数据库」
    $exists = (docker inspect -f '{{.State.Status}}' typephp-skeleton-mysql57 2>$null)
    if ("$exists".Trim() -notin @('running', 'healthy')) {
        Write-Host 'mysql57 未运行，启动 matrix profile...' -ForegroundColor Yellow
        docker compose --profile matrix up -d mysql57 | Out-Null
    }
    $healthy = $false
    for ($i = 0; $i -lt 60; $i++) {
        $status = (docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' typephp-skeleton-mysql57 2>$null)
        if ("$status".Trim() -eq 'healthy') { $healthy = $true; break }
        Start-Sleep -Seconds 1
    }
    Assert-True $healthy 'mysql57 60s 内未 healthy：手动跑 docker compose --profile matrix up -d mysql57 后重试'
    $dbTargets += @{ Name = 'mysql57'; Server = 2 }
}

# 3.5) 模型属性 ↔ 表结构一致性（T1 第二阶段）：先于单测跑，错误信息比 SQL 的 Unknown column 直白
foreach ($modelTarget in $dbTargets) {
    $target = $modelTarget
    Invoke-Gate ('model schema @ ' + $modelTarget.Name) {
        $dockerArgs = @(
            'run', '--rm', '--network', $network,
            '-v', "${root}:/app", '-w', '/app',
            '-e', "TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=$($target.Server)",
            $phpImage, 'php', 'tools/ide-helper/check-models.php'
        )
        $out = & docker @dockerArgs 2>&1 | Out-String
        Assert-True ($LASTEXITCODE -eq 0) '模型属性与表结构不一致，单独跑 php tools/ide-helper/check-models.php 看明细'
        Get-MatchLine $out '模型检查（server='
    }
}

foreach ($target in $dbTargets) {
    $name = 'phpunit @ ' + $target.Name
    $server = $target.Server
    Invoke-Gate $name {
        $dockerArgs = @(
            'run', '--rm', '--network', $network,
            '-v', "${root}:/app", '-w', '/app',
            '-e', "TYPEPHP_SKELETON_TEST_REDIS_HOST=redis",
            '-e', 'TYPEPHP_SKELETON_TEST_REDIS_PORT=6379',
            '-e', "TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=$server",
            $phpImage, 'php', 'vendor/bin/phpunit'
        )
        # 先问一次「实际连到哪个版本」：双库矩阵最容易名不副实（测试读了编译期常量就会两遍都连 8.0）
        $probe = 'require "/app/vendor/autoload.php"; echo \TypePhpSkeleton\Database\ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get("database.default_server", 1))->query("SELECT VERSION()")->fetchColumn();'
        $verArgs = @(
            'run', '--rm', '--network', $network,
            '-v', "${root}:/app", '-w', '/app',
            '-e', "TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=$server",
            $phpImage, 'php', '-r', $probe
        )
        $version = (& docker @verArgs 2>&1 | Out-String).Trim()
        $out = & docker @dockerArgs 2>&1 | Out-String
        Assert-True ($LASTEXITCODE -eq 0 -and $out -match 'OK \(\d+ tests') '单测未全绿'
        (Get-MatchLine $out 'OK \(\d+ tests') + ' @ ' + $version
    }
}

if (-not $SkipAot) {
    # 5) AOT 编译
    Invoke-Gate 'AOT compile' {
        $out = docker compose run --rm builder-glibc 2>&1 | Out-String
        Assert-True ($LASTEXITCODE -eq 0 -and $out -match 'Build successful') 'AOT 编译失败'
        Get-MatchLine $out 'Successfully compiled'
    }
}

if (-not $SkipSmoke) {
    # 6) 镜像重建 + 端点冒烟
    Invoke-Gate 'image + smoke' {
        docker compose build app 2>&1 | Out-Null
        Assert-True ($LASTEXITCODE -eq 0) '镜像构建失败'
        docker compose up -d app 2>&1 | Out-Null
        Assert-True ($LASTEXITCODE -eq 0) '容器启动失败'

        $ready = $false
        for ($i = 0; $i -lt 30; $i++) {
            Start-Sleep 1
            try {
                $code = (curl.exe -s -o NUL -w '%{http_code}' 'http://127.0.0.1:8080/doctor')
                if ($code -eq '200') { $ready = $true; break }
            } catch { }
        }
        Assert-True $ready '/doctor 30s 内未就绪'

        $doc = curl.exe -s 'http://127.0.0.1:8080/doctor?aot=1' | ConvertFrom-Json
        Assert-True ($doc.data.aot.ok -eq $true -and $doc.data.aot.required_failed -eq 0) 'AOT 语言级门禁未通过'

        foreach ($path in @('/api/test/random', '/api/test/admin', '/api/test/static')) {
            $code = (curl.exe -s -o NUL -w '%{http_code}' ("http://127.0.0.1:8080" + $path))
            Assert-True ($code -eq '200') ("端点 " + $path + " 返回 " + $code)
        }

        $restarts = (docker inspect -f '{{.RestartCount}}' typephp-skeleton-app).Trim()
        Assert-True ($restarts -eq '0') ("RestartCount=" + $restarts)

        'aot ok, 3 endpoints 200, restarts 0'
    }
}

Write-Host ""
Write-Host "================ 门禁汇总 ================" -ForegroundColor Cyan
$results | Format-Table -AutoSize Step, Ok, Detail | Out-String -Width 200 | Write-Host

$failed = @($results | Where-Object { -not $_.Ok })
if ($failed.Count -gt 0) {
    Write-Host ("{0} 道门禁失败" -f $failed.Count) -ForegroundColor Red
    exit 1
}

Write-Host ("{0} 道门禁全部通过" -f $results.Count) -ForegroundColor Green
exit 0
