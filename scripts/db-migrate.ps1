# 现网库补丁（幂等）：02_cms.sql 的建表定义只对「新库」生效，已经跑起来的实例要单独补。
#
# 用法：
#   pwsh -NoProfile -File scripts/db-migrate.ps1
#   pwsh -NoProfile -File scripts/db-migrate.ps1 -Only mysql80
#
# 目前补两处（都与 docs/typephp-latency-best-practices.md 的核查项对应）：
#   1. typephp_cms.admin.idx_token          —— 每个后台请求都 WHERE token = ?
#   2. typephp_cms.request_log.duration_ms  —— 慢请求查询从 TIMESTAMPDIFF 全表扫改为列过滤
#
# 幂等判据走 information_schema（MySQL 5.7 / 8.0 对 ADD INDEX IF NOT EXISTS 支持不一致），
# 所以用 PREPARE + IF 包一层；重复执行不会报 1061/1060。

param(
    [ValidateSet('all', 'mysql80', 'mysql57')]
    [string]$Only = 'all'
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$targets = switch ($Only) {
    'mysql80' { @('typephp-skeleton-mysql80') }
    'mysql57' { @('typephp-skeleton-mysql57') }
    default { @('typephp-skeleton-mysql80', 'typephp-skeleton-mysql57') }
}

$null = docker version 2>&1
if ($LASTEXITCODE -ne 0) { throw 'docker 不可用' }

$migrateSql = @'
SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'typephp_cms' AND TABLE_NAME = 'admin' AND INDEX_NAME = 'idx_token');
SET @ddl := IF(@has = 0, 'ALTER TABLE typephp_cms.admin ADD KEY idx_token (token)', 'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'typephp_cms' AND TABLE_NAME = 'request_log' AND COLUMN_NAME = 'duration_ms');
SET @ddl := IF(@has = 0, 'ALTER TABLE typephp_cms.request_log ADD COLUMN duration_ms INT UNSIGNED NULL COMMENT ''耗时毫秒'' AFTER return_at', 'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'typephp_cms' AND TABLE_NAME = 'request_log' AND INDEX_NAME = 'idx_duration_ms');
SET @ddl := IF(@has = 0, 'ALTER TABLE typephp_cms.request_log ADD KEY idx_duration_ms (duration_ms)', 'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;
'@

$verifySql = @'
SELECT 'admin.idx_token' AS item, COUNT(*) AS present FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'typephp_cms' AND TABLE_NAME = 'admin' AND INDEX_NAME = 'idx_token'
UNION ALL
SELECT 'request_log.duration_ms', COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'typephp_cms' AND TABLE_NAME = 'request_log' AND COLUMN_NAME = 'duration_ms'
UNION ALL
SELECT 'request_log.idx_duration_ms', COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'typephp_cms' AND TABLE_NAME = 'request_log' AND INDEX_NAME = 'idx_duration_ms';
'@

$failed = 0

foreach ($container in $targets) {
    $status = (& docker inspect -f '{{.State.Status}}' $container 2>$null)
    if ("$status".Trim() -ne 'running') {
        Write-Host ("[skip] {0} 未运行（{1}）" -f $container, "$status".Trim()) -ForegroundColor Yellow
        continue
    }

    Write-Host ("==> {0}" -f $container) -ForegroundColor Cyan

    $out = & docker exec $container mysql -uroot -proot -N -B -e $migrateSql 2>&1 | Out-String
    if ($LASTEXITCODE -ne 0) {
        $failed++
        Write-Host ("  [FAIL] {0}" -f $out.Trim()) -ForegroundColor Red
        continue
    }

    $report = & docker exec $container mysql -uroot -proot -N -B -e $verifySql 2>$null | Out-String
    if ($LASTEXITCODE -ne 0) {
        $failed++
        Write-Host ("  [FAIL] 校验失败：{0}" -f $report.Trim()) -ForegroundColor Red
        continue
    }

    $missing = @()
    foreach ($line in ($report -split "`n" | Where-Object { $_.Trim() -ne '' })) {
        # mysql 客户端会把 "Using a password on the command line" 的告警写到 stderr，
        # 用 2>$null 已经挡掉；这里再兜一层，格式不对的行直接跳过而不是崩掉脚本。
        $parts = $line -split "`t"
        if ($parts.Count -lt 2 -or $line -match '^mysql:') { continue }
        $item = $parts[0].Trim()
        $present = 0
        if (-not [int]::TryParse($parts[1].Trim(), [ref]$present)) { continue }
        if ($present -lt 1) { $missing += $item }
    }

    if ($missing.Count -gt 0) {
        $failed++
        Write-Host ("  [FAIL] 缺失：{0}" -f ($missing -join ', ')) -ForegroundColor Red
    } else {
        Write-Host '  [PASS] admin.idx_token / request_log.duration_ms / idx_duration_ms 均已就位' -ForegroundColor Green
    }
}

if ($failed -gt 0) { exit 1 }
exit 0
