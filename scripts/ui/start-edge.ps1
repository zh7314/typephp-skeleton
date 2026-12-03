#!/usr/bin/env pwsh
# 启动一个 headless Edge 供 scripts/ui 下的 CDP 脚本使用（Windows 本机）。
#
# 存在理由：这套脚本连的是「真实浏览器 + 真实 dev server」，不是 CGI 模拟。
# 它们不能进门禁（换机器就失效），但每次改兼容层后跑一遍，比手点 25 个页面可靠得多。

param(
    [int]$Port = 9222,
    [string]$Profile = '',
    [string]$Edge = ''
)

$ErrorActionPreference = 'Stop'

if ($Edge -eq '') {
    $candidates = @(
        "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe",
        "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe"
    )
    $Edge = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
}
if (-not $Edge -or -not (Test-Path $Edge)) {
    throw "找不到 msedge.exe，请用 -Edge 指定路径"
}

if ($Profile -eq '') {
    $Profile = Join-Path $env:TEMP 'typephp-ui-cdp'
}

# 已经在跑就不重复开（否则第二个实例会因为 profile 锁直接退出）
try {
    $v = Invoke-RestMethod -Uri "http://127.0.0.1:$Port/json/version" -TimeoutSec 2 -NoProxy
    Write-Host "CDP 已在 $Port 上运行：$($v.Browser)"
    return
} catch { }

New-Item -ItemType Directory -Force -Path $Profile | Out-Null
Start-Process -FilePath $Edge -ArgumentList @(
    '--headless=new',
    "--remote-debugging-port=$Port",
    "--user-data-dir=$Profile",
    '--no-first-run',
    '--disable-gpu',
    'about:blank'
) | Out-Null

for ($i = 0; $i -lt 30; $i++) {
    Start-Sleep -Milliseconds 500
    try {
        $v = Invoke-RestMethod -Uri "http://127.0.0.1:$Port/json/version" -TimeoutSec 2 -NoProxy
        Write-Host "CDP 就绪：$($v.Browser)（profile: $Profile）"
        return
    } catch { }
}

throw "Edge 启动超时：检查 $Port 是否被占用、$Profile 是否被其它实例锁住"
