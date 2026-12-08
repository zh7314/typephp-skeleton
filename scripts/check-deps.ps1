# 包依赖方向检查（E2 后半）：校验组件包依赖面与登记表一致，任一违规非零退出。
#
# 两道判据（都过才算绿）：
#   1. 方向合规：composer.json 里声明的包间依赖 ⊆ 3.3 登记的「允许依赖」；
#   2. 声明完整：src 里 `use TypePhpSkeleton\X\...` 用到的包（含 Contracts）必须已声明 require。
#
# 新增包间依赖的正确姿势：先改 docs/TypephpSkeleton框架基础建设.md 3.2/3.3 登记例外，
# 再改 composer.json，最后改本脚本里的 $allowed——三处必须同步，脚本就是为了防漏改。
#
# 用法：
#   pwsh -NoProfile -File scripts/check-deps.ps1

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$pkgsDir = Join-Path $root 'vendor/typephp-skeleton-core'

# 允许依赖表（与 docs 3.3「允许依赖」列一一对应；'%' 表示 kernel 例外：允许依赖全部组件包）
$allowed = @{
    'contracts'    = @()
    'http'         = @('contracts')
    'server'       = @('contracts', 'http', 'config', 'redis')
    'route'        = @('contracts')
    'kernel'       = '%'
    'log'          = @('contracts', 'config')
    'config'       = @('contracts')
    'cors'         = @('contracts', 'config')
    'database'     = @('contracts', 'log', 'config')
    'orm'          = @('contracts', 'database', 'config')
    'schema'       = @('contracts', 'database')
    'redis'        = @('contracts', 'log', 'config')
    'cache'        = @('contracts', 'redis', 'config')
    'session'      = @('contracts', 'log', 'config', 'redis')
    'validation'   = @('contracts')
    'event'        = @('contracts')
    'rate-limiter' = @('contracts', 'redis')
    'captcha'      = @('contracts', 'cache')
    'console'      = @('contracts', 'kernel')
    'jwt'          = @()
    'socket'       = @('contracts', 'jwt', 'redis', 'config')
    'internal-api' = @('contracts', 'config', 'log')
    'gateway'      = @('contracts', 'socket', 'internal-api', 'server', 'redis', 'config')
    'push'         = @('contracts', 'socket', 'redis', 'config')
    'snowflake'    = @('config')
    'sensitive'    = @('config')
}

# 命名空间段（小写）→ 包名：多单词包的命名空间与包名不一致（InternalApi → internal-api）
$namespaceAliases = @{
    'internalapi' = 'internal-api'
}

# src 里 use 语句指向的包名 => composer.json 里的包名（contracts 同名，无需映射）
function Get-SrcDeps {
    param([string]$SrcDir, [string]$Self)
    $deps = [System.Collections.Generic.HashSet[string]]::new()
    Get-ChildItem $SrcDir -Recurse -Filter '*.php' -ErrorAction SilentlyContinue | ForEach-Object {
        $text = Get-Content $_.FullName -Raw
        foreach ($m in [regex]::Matches($text, 'use\s+TypePhpSkeleton\\(\w+)(?:\\[\w]+)*\s*;')) {
            $dep = $m.Groups[1].Value
            $depLower = $dep.ToLowerInvariant()
            $normalized = if ($namespaceAliases.ContainsKey($depLower)) { $namespaceAliases[$depLower] } else { $depLower }
            if ($normalized -ne $Self -and $depLower -ne 'typephpskeleton') {
                [void]$deps.Add($normalized)
            }
        }
    }
    return @($deps)
}

$failures = [System.Collections.Generic.List[string]]::new()
$rows = [System.Collections.Generic.List[object]]::new()

Get-ChildItem $pkgsDir -Directory | Sort-Object Name | ForEach-Object {
    $pkg = $_.Name
    $composerFile = Join-Path $_.FullName 'composer.json'
    $manifest = Get-Content $composerFile -Raw | ConvertFrom-Json

    # 判据 1：声明方向 ⊆ 允许表
    $declared = @($manifest.require.PSObject.Properties.Name |
        Where-Object { $_ -like 'typephp-skeleton-core/*' } |
        ForEach-Object { ($_ -split '/')[1] })
    $allowedForPkg = $allowed[$pkg]
    if ($null -eq $allowedForPkg) {
        $failures.Add("$pkg : 未登记进允许依赖表（先改 docs 3.3，再改本脚本）") | Out-Null
    } elseif ($allowedForPkg -ne '%') {
        foreach ($dep in $declared) {
            if ($dep -notin $allowedForPkg) {
                $failures.Add("$pkg -> $dep : 依赖方向未登记（docs 3.3 允许 $($allowedForPkg -join ', ')）") | Out-Null
            }
        }
    }

    # 判据 2：src 实际 use ⊆ 声明（含 contracts）
    $srcDeps = Get-SrcDeps -SrcDir (Join-Path $_.FullName 'src') -Self $pkg
    foreach ($dep in $srcDeps) {
        if ($dep -notin $declared) {
            $failures.Add("$pkg : src 使用了 $dep 但 composer.json 未声明 require") | Out-Null
        }
    }

    $rows.Add([pscustomobject]@{
        Package  = $pkg
        Declared = ($declared -join ',')
        SrcUses  = ($srcDeps -join ',')
    })
}

$rows | Format-Table -AutoSize | Out-String -Width 200 | Write-Host

if ($failures.Count -gt 0) {
    Write-Host "包依赖方向检查：$($failures.Count) 项违规" -ForegroundColor Red
    $failures | ForEach-Object { Write-Host "  [FAIL] $_" -ForegroundColor Red }
    exit 1
}

Write-Host "包依赖方向检查：全部合规（声明 ⊆ 允许表，src 使用 ⊆ 声明）" -ForegroundColor Green
exit 0
