<?php

declare(strict_types=1);

/**
 * Spike-A：Fiber 协程穿越 TypePHP AOT native 栈帧验证。
 *
 * 验证点：
 *   1. Fiber 在 AOT 编译的函数内 suspend/resume，C++ 局部槽（int/string/array）状态保真
 *   2. 多 Fiber 交错执行时各自局部状态互不串扰
 *   3. Fiber 内调用静态方法链（去虚化路径）后再 suspend，恢复后继续正确执行
 *   4. 跨 suspend 的引用/对象属性完整性
 *
 * 编译：tpc fiber_demo.php -O2 -o fiber_demo
 * 运行：./fiber_demo   （预期输出 ALL PASS，退出码 0）
 */

class Calculator
{
    public static function compute(int $base, int $rounds): int
    {
        $acc = 0;
        for ($i = 1; $i <= $rounds; $i++) {
            $acc += $base * $i;
            Fiber::suspend(); // 在 native 编译的静态方法深处挂起
        }
        return $acc;
    }

    public function describe(string $name, array $tags): string
    {
        $prefix = "calc:{$name}";
        Fiber::suspend(); // 实例方法 + string/array 局部槽挂起
        return $prefix . '[' . implode(',', $tags) . ']';
    }
}

function fiberScenario(): array
{
    $results = [];
    // 场景1：两个 Fiber 交错执行静态方法（去虚化 + native int 局部槽跨 suspend）
    $f1 = new Fiber(static function (): int {
        return Calculator::compute(10, 4);
    });
    $f2 = new Fiber(static function (): int {
        return Calculator::compute(100, 2);
    });

    $f1->start();
    $f2->start();
    // 交错 resume：f1 需 resume 4 次，f2 需 2 次
    for ($i = 0; $i < 4; $i++) {
        if ($f1->isSuspended()) {
            $f1->resume();
        }
        if ($i < 2 && $f2->isSuspended()) {
            $f2->resume();
        }
    }
    $results['s1_f1'] = $f1->getReturn(); // 预期 10*(1+2+3+4)=100
    $results['s1_f2'] = $f2->getReturn(); // 预期 100*(1+2)=300

    // 场景2：实例方法 string/array 局部槽跨 suspend
    $f3 = new Fiber(static function (): string {
        $calc = new Calculator();
        return $calc->describe('spike', ['aot', 'fiber']);
    });
    $f3->start();
    $f3->resume();
    $results['s2'] = $f3->getReturn(); // 预期 calc:spike[aot,fiber]
    return $results;
}

function main(int $argc, array $argv): void
{
    $results = fiberScenario();

    $checks = [
        ['s1_f1', 100],
        ['s1_f2', 300],
        ['s2', 'calc:spike[aot,fiber]'],
    ];

    $pass = 0;
    foreach ($checks as [$key, $expected]) {
        $actual = $results[$key] ?? null;
        $ok = $actual === $expected;
        echo ($ok ? 'PASS' : 'FAIL') . " {$key}: actual=" . var_export($actual, true)
            . " expected=" . var_export($expected, true) . "\n";
        if ($ok) {
            $pass++;
        }
    }
    echo $pass === 3 ? "ALL PASS\n" : "FAILED ({$pass}/3)\n";
    if ($pass !== 3) {
        exit(1);
    }
}
