#requires -Version 7
<#
.SYNOPSIS
    Z 阶段契约验收：后台 164 条 + 前台 5 条的关键路径，一条命令跑完。

.DESCRIPTION
    `accept.ps1`（E4）覆盖的是框架能力（医生、测试端点、SSE/WS/TCP）；
    这个脚本补上 CMS 兼容层的**业务契约**：登录 → 菜单/树 → 24 资源列表 → 增改删 →
    上传 → 监控 → 前台 5 条 → 限流。跑之前容器要已在跑（`docker compose up -d`）。

    为脚本化登录，验证码答案直接从 file 缓存里读：缓存文件名 = `sha1("cache:captcha:<key>")`，
    与 `FileStore::pathFor()` 同一算法（见 docs §10.49 附近说明）。

.EXAMPLE
    pwsh -NoProfile -File scripts/accept-cms.ps1
    pwsh -NoProfile -File scripts/accept-cms.ps1 -BaseUrl http://127.0.0.1:8080 -SkipCleanup
#>
param(
    [string]$BaseUrl = 'http://127.0.0.1:8080',
    [string]$Container = 'typephp-skeleton-app',
    [string]$RedisContainer = 'typephp-skeleton-redis',
    [string]$MysqlContainer = 'typephp-skeleton-mysql80',
    [switch]$SkipCleanup
)

$ErrorActionPreference = 'Stop'
$results = [System.Collections.Generic.List[object]]::new()
$fail = 0

function Add-Result {
    param([string]$Name, [bool]$Ok, [string]$Detail)
    $script:results.Add([pscustomobject]@{ Step = $Name; Ok = $Ok; Detail = $Detail })
    if ($Ok) {
        Write-Host ("  [PASS] {0}  {1}" -f $Name, $Detail) -ForegroundColor Green
    } else {
        $script:fail++
        Write-Host ("  [FAIL] {0}  {1}" -f $Name, $Detail) -ForegroundColor Red
    }
}

function Invoke-Api {
    param([string]$Path, $Body = $null, [string]$Token = '', [string]$Method = 'Post')
    $params = @{ Uri = "$BaseUrl$Path"; Method = $Method; NoProxy = $true; TimeoutSec = 20 }
    if ($Token -ne '') {
        $params.Headers = @{ 'X-Token' = $Token }
    }
    if ($null -ne $Body) {
        $params.Body = ($Body | ConvertTo-Json -Depth 6 -Compress)
        $params.ContentType = 'application/json; charset=utf-8'
    }
    return Invoke-RestMethod @params
}

function Test-Step {
    param([string]$Name, [scriptblock]$Body)
    try {
        $detail = & $Body
        Add-Result $Name $true $detail
    } catch {
        Add-Result $Name $false $_.Exception.Message
    }
}

# ---------------------------------------------------------------- 0. 前置
Write-Host "`n==> 0. 前置检查" -ForegroundColor Cyan
Test-Step 'GET /doctor' {
    $r = Invoke-Api -Path '/doctor' -Method 'Get'
    if (-not $r.data.sapi) { throw '/doctor 无 sapi 字段' }
    "sapi=$($r.data.sapi)"
}

# ---------------------------------------------------------------- 1. 版本（免 token）
Test-Step 'getVersion（无 token）' {
    $r = Invoke-Api -Path '/api/admin/getVersion' -Body @{}
    if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
    if (-not $r.data.version) { throw '缺少 version' }
    "version=$($r.data.version) php=$($r.data.php_version)"
}

# ---------------------------------------------------------------- 2. 登录
Write-Host "`n==> 1. 登录链路（验证码 → login）" -ForegroundColor Cyan
$token = ''
Test-Step 'getCaptcha + login' {
    $c = Invoke-Api -Path '/api/admin/getCaptcha' -Method 'Get'
    if ($c.code -ne 200 -or -not $c.data.key) { throw "getCaptcha code=$($c.code)" }

    $sha1 = [System.Security.Cryptography.SHA1]::Create()
    $bytes = [System.Text.Encoding]::UTF8.GetBytes("cache:captcha:$($c.data.key)")
    $file = (($sha1.ComputeHash($bytes) | ForEach-Object { $_.ToString('x2') }) -join '') + '.cache'

    $raw = docker exec $Container sh -c "cat runtime/cache/$file" 2>&1 | Out-String
    if ($raw -notmatch '"answer":"([^"]+)"') { throw "缓存里没找到验证码答案（$file）" }
    $answer = $Matches[1]

    $login = Invoke-Api -Path '/api/admin/login' -Body @{
        name = 'admin'; password = 'admin'; captchaKey = $c.data.key; code = $answer
    }
    if ($login.code -ne 200) { throw "login code=$($login.code) msg=$($login.msg)" }
    $script:token = $login.data.token
    if ($token.Length -lt 10) { throw 'token 为空' }
    "login ok, token=$($token.Substring(0, 8))…"
}

Test-Step 'getInfo（带 token）' {
    $r = Invoke-Api -Path '/api/admin/getInfo' -Body @{} -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
    "name=$($r.data.name)"
}

Test-Step 'getInfo（错 token 必须拒绝）' {
    $r = Invoke-Api -Path '/api/admin/getInfo' -Body @{} -Token 'deadbeefdeadbeefdeadbeefdeadbeef'
    if ($r.code -eq 200) { throw '错 token 竟然通过' }
    "code=$($r.code) msg=$($r.msg)"
}

# ---------------------------------------------------------------- 3. 菜单与树
Write-Host "`n==> 2. 菜单 / 7 棵树" -ForegroundColor Cyan
Test-Step 'getMenu' {
    $r = Invoke-Api -Path '/api/admin/getMenu' -Body @{} -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code)" }
    $menus = @($r.data.menu).Count
    $perms = @($r.data.permissions).Count
    if ($menus -lt 1 -or $perms -lt 1) { throw "menu=$menus permissions=$perms" }
    "menu=$menus permissions=$perms"
}

foreach ($tree in @('getGroupTree', 'getMenuTree', 'getNewsCateTree', 'getVideoCateTree', 'getProductCateTree', 'getDownloadCateTree', 'getBannerCateTree')) {
    $t = $tree
    Test-Step "tree: $t" {
        $r = Invoke-Api -Path "/api/admin/$t" -Body @{} -Token $token
        if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
        "items=$(@($r.data).Count)"
    }
}

# ---------------------------------------------------------------- 4. 24 资源 getList
Write-Host "`n==> 3. 24 资源 getList" -ForegroundColor Cyan
$resources = @(
    'admin', 'adminGroup', 'adminLog', 'adminPermission', 'banner', 'bannerCate', 'config', 'download',
    'downloadCate', 'feedback', 'file', 'friendLink', 'jobOffers', 'lang', 'message', 'news', 'newsCate',
    'platform', 'product', 'productCate', 'requestLog', 'seo', 'video', 'videoCate'
)
$listOk = 0
foreach ($resource in $resources) {
    $res = $resource
    Test-Step "getList: $res" {
        $r = Invoke-Api -Path "/api/admin/$res/getList" -Body @{ page = 1; pageSize = 5 } -Token $token
        if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
        if ($null -eq $r.data.count -or $null -eq $r.data.list) { throw '缺少 {count,list}' }
        $script:listOk++
        "count=$($r.data.count)"
    }
}

# ---------------------------------------------------------------- 5. news 增改查删
Write-Host "`n==> 4. news 增 → 查 → 改 → 删" -ForegroundColor Cyan
$newsId = 0
Test-Step 'news add' {
    $r = Invoke-Api -Path '/api/admin/news/add' -Body @{
        news_cate_id = 1; title = 'ACCEPT-CMS 自动化用例'; content = '<p>accept</p>'; is_show = 10
    } -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
    $script:newsId = [int]$r.data.id
    if ($newsId -le 0) { throw '未返回 id' }
    "id=$newsId"
}

Test-Step 'news save（改标题）' {
    $r = Invoke-Api -Path '/api/admin/news/save' -Body @{ id = $newsId; title = 'ACCEPT-CMS 已修改' } -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
    $one = Invoke-Api -Path '/api/admin/news/getOne' -Body @{ id = $newsId } -Token $token
    if ($one.data.title -ne 'ACCEPT-CMS 已修改') { throw "标题未更新：$($one.data.title)" }
    'title updated'
}

Test-Step 'news delete（硬删除）' {
    $r = Invoke-Api -Path '/api/admin/news/delete' -Body @{ id = $newsId } -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
    $one = Invoke-Api -Path '/api/admin/news/getOne' -Body @{ id = $newsId } -Token $token
    if ($one.code -eq 200) { throw '删除后仍能 getOne' }
    $script:newsId = 0
    'deleted'
}

# ---------------------------------------------------------------- 6. 上传
Write-Host "`n==> 5. 上传（后台 2 条 + 前台 2 条）" -ForegroundColor Cyan
$png = Join-Path $PSScriptRoot '..\.doubao\tmp-test.png'
$txt = Join-Path $PSScriptRoot '..\.doubao\tmp-test.txt'
if (-not (Test-Path $png)) {
    $bytes1x1 = [Convert]::FromBase64String('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
    [System.IO.File]::WriteAllBytes($png, $bytes1x1)
}
if (-not (Test-Path $txt)) { Set-Content -Path $txt -Value 'accept-cms upload probe' -NoNewline }

$uploaded = @()
foreach ($case in @(
        @{ Name = 'admin uploadPic'; Path = '/api/admin/uploadPic'; File = $png; Token = $token },
        @{ Name = 'admin uploadFile'; Path = '/api/admin/uploadFile'; File = $txt; Token = $token },
        @{ Name = 'open uploadPic'; Path = '/open/uploadPic'; File = $png; Token = '' },
        @{ Name = 'open uploadFile'; Path = '/open/uploadFile'; File = $txt; Token = '' }
    )) {
    $c = $case
    Test-Step $c.Name {
        $headers = if ($c.Token -ne '') { @('-H', "X-Token: $($c.Token)") } else { @() }
        $raw = & curl.exe -s --noproxy '*' @headers -F "file=@$($c.File)" "$BaseUrl$($c.Path)"
        $r = $raw | ConvertFrom-Json
        if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
        if (-not $r.data.url) { throw '缺少 url' }
        $script:uploaded += $r.data.url
        $code = (curl.exe -s --noproxy '*' -o NUL -w '%{http_code}' "$BaseUrl$($r.data.url)")
        if ($code -ne '200') { throw "取回 $($r.data.url) 返回 $code" }
        "$($r.data.url) 可访问"
    }
}

Test-Step 'open uploadFile 拒绝 .php' {
    $bad = Join-Path $PSScriptRoot '..\.doubao\tmp-test.php'
    Copy-Item $png $bad -Force
    $raw = & curl.exe -s --noproxy '*' -F "file=@$bad" "$BaseUrl/open/uploadFile"
    $r = $raw | ConvertFrom-Json
    if ($r.code -eq 200) { throw '非法扩展名竟然通过' }
    "code=$($r.code) msg=$($r.msg)"
}

# ---------------------------------------------------------------- 7. 监控
Write-Host "`n==> 6. 监控 4 条" -ForegroundColor Cyan
Test-Step 'monitor overview（嵌套结构对齐 admin_ui）' {
    $r = Invoke-Api -Path '/api/admin/monitor/overview' -Body @{} -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code)" }
    foreach ($key in 'checked_at', 'app', 'mysql', 'redis', 'disk', 'business', 'slow') {
        if ($null -eq $r.data.$key) { throw "缺少 data.$key" }
    }
    foreach ($key in 'php_version', 'framework_version', 'route_total', 'memory_usage') {
        if ($null -eq $r.data.app.$key) { throw "缺少 data.app.$key" }
    }
    foreach ($key in 'threshold_ms', 'count_24h', 'top_paths') {
        if ($null -eq $r.data.slow.$key) { throw "缺少 data.slow.$key" }
    }
    if ($r.data.mysql.tables -lt 1) { throw "mysql.tables=$($r.data.mysql.tables)" }
    if ($r.data.business.content_trend.Count -ne 14) { throw "content_trend 不是 14 天：$($r.data.business.content_trend.Count)" }
    "php=$($r.data.app.php_version) tables=$($r.data.mysql.tables) news=$($r.data.business.news_total)"
}
Test-Step 'monitor tableStatus（裸数组）' {
    $r = Invoke-Api -Path '/api/admin/monitor/tableStatus' -Body @{ limit = 5 } -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code)" }
    if ($r.data -isnot [System.Array]) { throw "data 不是数组：$($r.data.GetType().Name)" }
    if ($r.data.Count -lt 1 -or $r.data.Count -gt 5) { throw "count=$($r.data.Count)" }
    foreach ($key in 'table_name', 'table_rows', 'data_length', 'size_text') {
        if ($null -eq $r.data[0].$key) { throw "缺少 $key" }
    }
    "tables=$($r.data.Count) top=$($r.data[0].table_name)/$($r.data[0].size_text)"
}
Test-Step 'monitor slowList（分页 + 行字段）' {
    $r = Invoke-Api -Path '/api/admin/monitor/slowList' -Body @{ page = 1; pageSize = 5; min_ms = 100 } -Token $token
    if ($r.code -ne 200) { throw "code=$($r.code)" }
    if ($null -eq $r.data.count) { throw '缺少 count' }
    if ($null -eq $r.data.list) { throw '缺少 list' }
    if ($r.data.list.Count -gt 5) { throw "pageSize 未生效：$($r.data.list.Count)" }
    if ($r.data.list.Count -gt 0) {
        foreach ($key in 'create_at', 'method', 'path', 'duration_ms', 'level', 'ip', 'return_at') {
            if ($null -eq $r.data.list[0].$key) { throw "缺少行字段 $key" }
        }
        if ($r.data.list[0].duration_ms -lt 100) { throw "min_ms 未过滤：$($r.data.list[0].duration_ms)" }
    }
    "count=$($r.data.count) rows=$($r.data.list.Count)"
}
Test-Step 'monitor cleanSlow（非法阈值拒绝）' {
    $r = Invoke-Api -Path '/api/admin/monitor/cleanSlow' -Body @{ minMs = 1; days = 1 } -Token $token
    if ($r.code -eq 200) { throw '非法阈值竟然执行' }
    "code=$($r.code) msg=$($r.msg)"
}

# ---------------------------------------------------------------- 8. 前台
Write-Host "`n==> 7. 前台开放接口" -ForegroundColor Cyan
Test-Step 'GET /open/test' {
    $r = Invoke-Api -Path '/open/test' -Method 'Get'
    if ($r.code -ne 200) { throw "code=$($r.code)" }
    'ok'
}
Test-Step 'POST /message/feedback' {
    $r = Invoke-Api -Path '/message/feedback' -Body @{ content = 'ACCEPT-CMS 留言'; nick_name = 'accept' }
    if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
    "id=$($r.data.id)"
}
Test-Step 'POST /message/feedback 空内容拒绝' {
    $r = Invoke-Api -Path '/message/feedback' -Body @{ content = '  ' }
    if ($r.code -eq 200) { throw '空内容竟然通过' }
    "code=$($r.code) msg=$($r.msg)"
}

# ---------------------------------------------------------------- 9. 限流（Redis 共享桶）
Write-Host "`n==> 8. 公开留言限流（4 次里前 3 次通过）" -ForegroundColor Cyan
Test-Step 'rate limit 3/4' {
    docker exec $RedisContainer redis-cli --scan --pattern 'rate:*' 2>$null |
        ForEach-Object { docker exec $RedisContainer redis-cli DEL $_ 2>$null | Out-Null }
    $codes = @()
    for ($i = 0; $i -lt 4; $i++) {
        $r = Invoke-Api -Path '/message/feedback' -Body @{ content = "ACCEPT-CMS 限流探针 $i" }
        $codes += [int]$r.code
    }
    if ($codes[0] -ne 200 -or $codes[1] -ne 200 -or $codes[2] -ne 200 -or $codes[3] -ne 400) {
        throw "期望 200,200,200,400，实际 $($codes -join ',')"
    }
    '200,200,200,400'
}

# ---------------------------------------------------------------- 10. 接口级权限（Z9）
Write-Host "`n==> 10. 接口级权限（临时低权限账号，组 4）" -ForegroundColor Cyan
$script:permAdminId = 0
$script:permToken = ''
try {
    Test-Step '超管建临时管理员（组 4）' {
        docker exec $MysqlContainer mysql -uroot -proot -e "DELETE FROM typephp_cms.admin WHERE name='accept_perm';" 2>$null | Out-Null
        $r = Invoke-Api -Path '/api/admin/admin/add' -Token $token -Body @{
            name = 'accept_perm'; password = 'test1234'; real_name = '验收临时账号'
            admin_group_ids = '4'; is_admin = 99; status = 10; sex = 10; sort = 255
        }
        if ($r.code -ne 200) { throw "code=$($r.code) msg=$($r.msg)" }
        $script:permAdminId = [int]$r.data.id
        "id=$($script:permAdminId)"
    }

    Test-Step '临时账号登录' {
        $cap = Invoke-Api -Path '/api/admin/getCaptcha' -Method 'Get'
        if ($cap.code -ne 200) { throw "getCaptcha code=$($cap.code)" }
        $sha1 = [System.Security.Cryptography.SHA1]::Create()
        $bytes = [System.Text.Encoding]::UTF8.GetBytes("cache:captcha:$($cap.data.key)")
        $file = (($sha1.ComputeHash($bytes) | ForEach-Object { $_.ToString('x2') }) -join '') + '.cache'
        $raw = docker exec $Container sh -c "cat runtime/cache/$file" 2>&1 | Out-String
        if ($raw -notmatch '"answer":"([^"]+)"') { throw '验证码答案没找到' }
        $l = Invoke-Api -Path '/api/admin/login' -Body @{
            name = 'accept_perm'; password = 'test1234'; captchaKey = $cap.data.key; code = $Matches[1]
        }
        if ($l.code -ne 200) { throw "login code=$($l.code) msg=$($l.msg)" }
        $script:permToken = $l.data.token
        "token=$($script:permToken.Substring(0, 8))…"
    }

    Test-Step '低权：组 4 内的模块放行' {
        $a = Invoke-Api -Path '/api/admin/download/getList' -Body @{ page = 1; pageSize = 2 } -Token $script:permToken
        $b = Invoke-Api -Path '/api/admin/message/getList' -Body @{ page = 1; pageSize = 2 } -Token $script:permToken
        if ($a.code -ne 200 -or $b.code -ne 200) { throw "download=$($a.code) message=$($b.code)" }
        "download=$($a.code) message=$($b.code)"
    }

    Test-Step '低权：组外的模块一律拒绝' {
        $bad = @()
        foreach ($p in @('/api/admin/news/getList', '/api/admin/admin/getList', '/api/admin/monitor/slowList')) {
            $r = Invoke-Api -Path $p -Body @{ page = 1; pageSize = 2 } -Token $script:permToken
            if ($r.code -eq 200) { $bad += $p }
        }
        if ($bad.Count -gt 0) { throw "竟然放行：$($bad -join ', ')" }
        'news/admin/monitor 均 code=400'
    }
} finally {
    # 无论上面哪一项炸了都要把临时账号清掉，否则下次名称冲突
    if ($script:permAdminId -gt 0) {
        Invoke-Api -Path '/api/admin/admin/delete' -Body @{ id = $script:permAdminId } -Token $token | Out-Null
    }
    docker exec $MysqlContainer mysql -uroot -proot -e "DELETE FROM typephp_cms.admin WHERE name='accept_perm';" 2>$null | Out-Null
}

# ---------------------------------------------------------------- 11. 登出
Test-Step 'logout 后 token 失效' {
    $r = Invoke-Api -Path '/api/admin/logout' -Body @{} -Token $token
    if ($r.code -ne 200) { throw "logout code=$($r.code)" }
    $after = Invoke-Api -Path '/api/admin/getInfo' -Body @{} -Token $token
    if ($after.code -eq 200) { throw '登出后 token 仍可用' }
    "code=$($after.code)"
}

# ---------------------------------------------------------------- 清理
if (-not $SkipCleanup) {
    Write-Host "`n==> 12. 清理测试数据" -ForegroundColor Cyan
    docker exec $MysqlContainer mysql -uroot -proot -e "DELETE FROM typephp_cms.feedback WHERE content LIKE 'ACCEPT-CMS%';" 2>$null | Out-Null
    if ($script:newsId -gt 0) {
        docker exec $MysqlContainer mysql -uroot -proot -e "DELETE FROM typephp_cms.news WHERE id=$($script:newsId);" 2>$null | Out-Null
    }
    foreach ($url in $uploaded) {
        $rel = $url.TrimStart('/')
        docker exec $Container sh -c "rm -f public/$rel" 2>$null | Out-Null
        # 只删盘不够：`file` 表是上传记录的唯一出处，历史上漏删把 8 条种子攒成了 53 条
        docker exec $MysqlContainer mysql -uroot -proot -e "DELETE FROM typephp_cms.file WHERE file_path='$url';" 2>$null | Out-Null
    }
    docker exec $RedisContainer redis-cli --scan --pattern 'rate:*' 2>$null |
        ForEach-Object { docker exec $RedisContainer redis-cli DEL $_ 2>$null | Out-Null }
    'cleaned'
}

# ---------------------------------------------------------------- 汇总
Write-Host "`n================ 验收汇总 ================" -ForegroundColor Cyan
$pass = $results.Count - $fail
Write-Host ("共 {0} 项：通过 {1} / 失败 {2}" -f $results.Count, $pass, $fail)
if ($fail -gt 0) {
    Write-Host "排查：docker logs --tail 100 $Container" -ForegroundColor Yellow
    exit 1
}
Write-Host 'CMS 契约验收通过' -ForegroundColor Green
exit 0
