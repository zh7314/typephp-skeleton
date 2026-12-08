<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Orm\Paginator;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * AOT 兼容性探针（B6 前的一道「语言级」门禁）。
 *
 * 为什么需要它：PHPUnit 跑在 Zend 上，语句能过、断言能过，**不代表编译进二进制后行为一致**。
 * A3 的 `Timer::tick` 静默退出、`$ms / 1000` 整除得 0，B5 的 `func_num_args()` 语境差异，
 * 全都是「Zend 通过 / AOT 出事」的类型。这类差异只有把同一段代码放进 .bin 里跑才看得见。
 *
 * 分级约定：
 * - `必要`：本项目真实代码路径用到，失败即视为缺陷，必须修到全绿（`/doctor?aot=1` 返回 ok=false）。
 * - `非必要`：只是记录语言差异快照（例如 native int 除法与 PHP 不同），用于排障对照，不作门禁。
 *
 * 每一项都标了 `why`，指向具体受影响的模块；没有对应代码路径的检查不要往这里加——
 * 那只会变成「为了用例而用例」。
 */
final class AotCompat
{
    public const LEVEL_REQUIRED = '必要';

    public const LEVEL_INFO = '非必要';

    /**
     * @return array<int, array{name: string, level: string, ok: bool, expect: string, actual: string, why: string}>
     */
    public static function run(): array
    {
        $out = [];

        // ── 必要 1：where 两参写法（B3 构造器） ────────────────────────────────
        // 旧实现用 func_num_args() 判「传了两个还是三个参数」；AOT 按固定形参计数，
        // where('id', 7) 会得到 3，于是把 7 当运算符抛异常 —— 线上就是 500。
        $compiled = (new Builder())->table('admin')->where('id', 7)->compile();
        $out[] = self::result(
            'builder.where 两参（列, 值）',
            self::LEVEL_REQUIRED,
            str_contains($compiled->sql, 'WHERE `id` = ?') && $compiled->bindings === [7],
            'WHERE `id` = ? + bindings [7]',
            $compiled->sql . ' + ' . (string) json_encode($compiled->bindings),
            'B3 构造器：参数个数判定改走变参，不依赖 func_num_args()'
        );

        // ── 必要 2：where 三参写法 ───────────────────────────────────────────
        $compiled = (new Builder())->table('admin')->where('id', '>', 7)->compile();
        $out[] = self::result(
            'builder.where 三参（列, 运算符, 值）',
            self::LEVEL_REQUIRED,
            str_contains($compiled->sql, 'WHERE `id` > ?') && $compiled->bindings === [7],
            'WHERE `id` > ? + bindings [7]',
            $compiled->sql . ' + ' . (string) json_encode($compiled->bindings),
            'B3 构造器：运算符不在白名单时必须抛异常，合法时必须原样下发'
        );

        // ── 必要 3：非法运算符必须抛（异常类型在 AOT 下不能退化成 TypeError）────
        $thrown = false;
        try {
            (new Builder())->table('admin')->where('id', '~~', 1)->compile();
        } catch (\InvalidArgumentException $e) {
            $thrown = true;
        }
        $out[] = self::result(
            'builder.where 非法运算符抛 InvalidArgumentException',
            self::LEVEL_REQUIRED,
            $thrown,
            'InvalidArgumentException',
            $thrown ? 'InvalidArgumentException' : '没有抛异常',
            'B3 构造器：注入面靠白名单挡住，异常被吞掉等于防线失效'
        );

        // ── 必要 4：分页页数（B4 Paginator）────────────────────────────────────
        // 旧实现 `(int) ceil($total / $pageSize)`：AOT 的 native int 除法是 C++ 整除，
        // 16 / 15 得 1，ceil 再算仍是 1 —— 非整除时页数少 1，前端翻页直接漏最后一页。
        //
        // 这里刻意走 `toArray()['pages']` 而不是 `->pages`：AOT 编译器在「同一类、多个不同变量
        // 读同名属性」时会生成互相冲突的属性符号（_object_prop_odd__pages vs even/empty），
        // 直接编译失败。数组取值既绕开该坑，又顺带验了保留关键词方法 `toArray()` 在 AOT 下可调用。
        $odd = (new Paginator(1, 15, 16, []))->toArray();
        $even = (new Paginator(1, 15, 15, []))->toArray();
        $empty = (new Paginator(1, 15, 0, []))->toArray();
        $oddPages = (int) $odd['pages'];
        $evenPages = (int) $even['pages'];
        $emptyPages = (int) $empty['pages'];
        $out[] = self::result(
            'paginator.pages 上取整（16/15=2, 15/15=1, 0=0）',
            self::LEVEL_REQUIRED,
            $oddPages === 2 && $evenPages === 1 && $emptyPages === 0,
            '2 / 1 / 0',
            $oddPages . ' / ' . $evenPages . ' / ' . $emptyPages,
            'B4 分页：不能用 ceil($total / $pageSize)，改 intdiv 上取整以规避整除语义'
        );

        // ── 必要 5：JSON 中文往返（所有接口响应）────────────────────────────────
        $payload = ['display_name' => '超级管理员', 'role' => 'super'];
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $decoded = json_decode($json, true);
        $out[] = self::result(
            'json 中文往返（不转义、可解回）',
            self::LEVEL_REQUIRED,
            str_contains($json, '超级管理员') && is_array($decoded) && ($decoded['display_name'] ?? '') === '超级管理员',
            '原文保留 + json_decode 回原值',
            $json,
            'B4 曾因多字节截断导致 json_encode 抛错；接口层全部走 Response::json'
        );

        // ── 必要 6：mb_substr 按字符截断（SQL 日志）──────────────────────────────
        $long = str_repeat('汉', 600);
        $cut = mb_substr($long, 0, 500);
        $cutJson = json_encode(['sql' => $cut], JSON_UNESCAPED_UNICODE);
        $out[] = self::result(
            'mb_substr 按字符截断 500 后仍可 JSON',
            self::LEVEL_REQUIRED,
            mb_strlen($cut) === 500 && is_string($cutJson),
            '500 字符 + json_encode 成功',
            'len=' . mb_strlen($cut) . ' json=' . (is_string($cutJson) ? 'ok' : 'false'),
            'B2 QueryLogger::normalize()：用 substr 会切断多字节字符，json_encode 直接失败'
        );

        // ── 必要 7：preg（标识符白名单 + SQL 压行）──────────────────────────────
        $identifierOk = preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', 'admin_log') === 1;
        $identifierBad = preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', 'admin`; DROP') === 0;
        $squashed = preg_replace('/\s+/', ' ', "SELECT  *\n FROM\tadmin") === 'SELECT * FROM admin';
        $out[] = self::result(
            'preg 校验标识符 + 压行空白',
            self::LEVEL_REQUIRED,
            $identifierOk && $identifierBad && $squashed,
            '合法=true 非法=false 压行=SELECT * FROM admin',
            ($identifierOk ? 'true' : 'false') . '/' . ($identifierBad ? 'true' : 'false') . '/' . (string) preg_replace('/\s+/', ' ', "SELECT  *\n FROM\tadmin"),
            'B3 Identifier 白名单、B2 QueryLogger 压行'
        );

        // ── 必要 8：float 毫秒→秒（A3/DrainTrigger、B2 计时）──────────────────
        $ms = 50;
        $seconds = (float) $ms / 1000.0;
        $out[] = self::result(
            'float 毫秒换算（50ms -> 0.05s）',
            self::LEVEL_REQUIRED,
            abs($seconds - 0.05) < 1e-12,
            '0.05',
            (string) $seconds,
            'A3 踩过 `$ms / 1000` 整除得 0；DrainTrigger 与 slow-sql 都依赖浮点换算'
        );

        // ── 必要 9：try/catch/finally（DB::timed 计时放 finally）────────────────
        $finallyRan = false;
        $caught = false;
        try {
            throw new \RuntimeException('boom');
        } catch (\RuntimeException $e) {
            $caught = true;
        } finally {
            $finallyRan = true;
        }
        $out[] = self::result(
            'try/catch/finally 顺序（finally 必跑）',
            self::LEVEL_REQUIRED,
            $caught && $finallyRan,
            'caught=true finally=true',
            'caught=' . ($caught ? 'true' : 'false') . ' finally=' . ($finallyRan ? 'true' : 'false'),
            'B1/B2 DB::timed()：耗时统计放在 finally，finally 不跑会导致统计口径错乱'
        );

        // ── 必要 10：闭包捕获 + array_map（中间件链、响应归一化）────────────────
        $factor = 3;
        $mapped = array_map(static function (int $v) use ($factor): int {
            return $v * $factor;
        }, [1, 2, 3]);
        $out[] = self::result(
            '闭包 use 捕获 + array_map',
            self::LEVEL_REQUIRED,
            $mapped === [3, 6, 9],
            '[3,6,9]',
            (string) json_encode($mapped),
            'A5 中间件链、ResponseNormalizer 都靠闭包与 array_map 组装'
        );

        // ── 必要 11：public 提升属性 + readonly（Request/Response/Route 全靠它）──
        $forwarded = false;
        try {
            new Paginator(0, 15, 0, []);
        } catch (\InvalidArgumentException $e) {
            $forwarded = true;
        }
        $out[] = self::result(
            '构造器内校验 + 抛出（page<1）',
            self::LEVEL_REQUIRED,
            $forwarded,
            'InvalidArgumentException',
            $forwarded ? 'InvalidArgumentException' : '没有抛异常',
            'B4 Paginator：构造期校验在 AOT 下同样要生效，不能被静默忽略'
        );

        // ── 必要 12：静态方法 + 数组常量返回（Config Repository 的口径）──────────
        $all = \TypePhpSkeleton\Config\Repository::all();
        $out[] = self::result(
            'config 键注册表可读（38 键）',
            self::LEVEL_REQUIRED,
            is_array($all) && count($all) >= 38,
            '>= 38 个键',
            'count=' . count($all),
            'A7 配置仓库：静态字面量表在 AOT 下必须完整带进二进制'
        );

        // ── 非必要 1：func_num_args 计数口径快照（就是 where 那个坑的原始形态）────
        $arity = self::arityProbe(1);
        $out[] = self::result(
            '（快照）func_num_args 计数口径',
            self::LEVEL_INFO,
            true,
            'AOT 预期 3（按固定形参含默认值）；Zend 预期 1（按实参）',
            'func_num_args()=' . $arity,
            'B3 where 旧实现靠它判两参/三参，AOT 下必然判错——所以现在一律用变参数组'
        );

        // ── 非必要 2：native int 除法差异快照（排障用，不作门禁）─────────────────
        $rawDiv = 16 / 15;
        $ceilDiv = ceil(16 / 15);
        $out[] = self::result(
            '（快照）native 16/15 与 ceil(16/15)',
            self::LEVEL_INFO,
            true,
            'AOT 预期 1 / 1；Zend 预期 1.0667 / 2',
            (string) $rawDiv . ' / ' . (string) $ceilDiv,
            '记录「同一个表达式两种运行时不同」，新写除法前先看这一行'
        );

        // ── 非必要 2：getenv 可用性 ──────────────────────────────────────────
        $path = getenv('PATH');
        $out[] = self::result(
            '（快照）getenv 可用',
            self::LEVEL_INFO,
            true,
            '能读到 PATH',
            is_string($path) && $path !== '' ? 'PATH 长度=' . strlen($path) : '未读到',
            'A7 环境变量覆盖走 getenv；这里只记录能力，不比较值'
        );

        // ── 非必要 3：ReflectionMethod 可用性 ─────────────────────────────────
        $ok = false;
        $name = '';
        try {
            $method = new \ReflectionMethod(Paginator::class, 'toArray');
            $name = $method->getName();
            $ok = $name === 'toArray';
        } catch (\Throwable $e) {
            $ok = false;
        }
        $out[] = self::result(
            '（快照）ReflectionMethod 可反射 AOT 类',
            self::LEVEL_INFO,
            true,
            'getName() = toArray',
            $ok ? $name : '不可用',
            'A4 ControllerInvoker 用反射读 handler；仅记录，避免误判为版本回归'
        );

        return $out;
    }

    /**
     * @param array<int, array{name: string, level: string, ok: bool, expect: string, actual: string, why: string}> $cases
     * @return array{ok: bool, total: int, required: int, required_failed: int, failed: int}
     */
    public static function summarize(array $cases): array
    {
        $required = 0;
        $requiredFailed = 0;
        $failed = 0;
        foreach ($cases as $case) {
            if ($case['level'] === self::LEVEL_REQUIRED) {
                $required++;
                if (!$case['ok']) {
                    $requiredFailed++;
                }
            }
            if (!$case['ok']) {
                $failed++;
            }
        }

        return [
            'ok' => $requiredFailed === 0,
            'total' => count($cases),
            'required' => $required,
            'required_failed' => $requiredFailed,
            'failed' => $failed,
        ];
    }

    /**
     * 计数口径探针：默认值齐全，但只传一个实参。
     *
     * Zend 返回 1（实际传入个数），TypePHP AOT 返回 3（固定形参数量，默认值也计入）。
     */
    private static function arityProbe(int $a, int $b = 2, int $c = 3): int
    {
        // TypePHP AOT 直接拒绝这条调用（Cannot call func_num_args() dynamically），
        // 抛的是 \Error，这里兜住，用 -1 表示"该运行时不让数实参"。
        try {
            return func_num_args();
        } catch (\Throwable) {
            return -1;
        }
    }

    /**
     * @return array{name: string, level: string, ok: bool, expect: string, actual: string, why: string}
     */
    private static function result(string $name, string $level, bool $ok, string $expect, string $actual, string $why): array
    {
        return [
            'name' => $name,
            'level' => $level,
            'ok' => $ok,
            'expect' => $expect,
            'actual' => $actual,
            'why' => $why,
        ];
    }
}
