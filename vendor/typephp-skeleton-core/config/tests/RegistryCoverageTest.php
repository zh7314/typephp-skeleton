<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Config\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Registry;
use TypePhpSkeleton\Config\Repository;

/**
 * 双向覆盖校验：配置类常量 ↔ 注册表，任一侧多余都会红。
 *
 * 这条防线是为 A9 迁移和后续 `Config\*` 扩张准备的——漏登记一个常量，
 * 运行时 `Repository::get()` 会静默吃默认值，是最难查的那类 bug。
 */
final class RegistryCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        Repository::reset();
    }

    public function testEveryConfigConstantIsRegistered(): void
    {
        $missing = [];
        foreach (Registry::classes() as $segment => $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                $key = $segment . '.' . strtolower((string) $name);
                if (!Repository::has($key)) {
                    $missing[] = $key;
                }
            }
        }

        self::assertSame([], $missing, '这些 Config 常量没在 Registry 登记：' . implode(', ', $missing));
    }

    public function testEveryRegisteredKeyPointsToRealConstant(): void
    {
        foreach (array_keys(Registry::providers()) as $key) {
            $parts = explode('.', $key);
            self::assertCount(2, $parts, '键必须是 <类段>.<常量名> 两段：' . $key);

            $classes = Registry::classes();
            self::assertArrayHasKey($parts[0], $classes, '未知配置类段：' . $key);

            $constant = $classes[$parts[0]] . '::' . strtoupper($parts[1]);
            self::assertTrue(defined($constant), '键指向的常量不存在：' . $key . ' → ' . $constant);
        }
    }

    public function testRegisteredValueEqualsConstant(): void
    {
        $providers = Registry::providers();
        foreach (Registry::classes() as $segment => $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                $key = $segment . '.' . strtolower((string) $name);
                self::assertArrayHasKey($key, $providers, '常量未登记：' . $key);
                // 比的是 provider 闭包的原始取值，不走 Repository::get()——后者会叠加环境变量覆盖
                // （E3 双库矩阵用 TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=2 切库，常量本身仍是 1）
                self::assertSame($value, ($providers[$key])(), '取值与常量不一致：' . $key);
            }
        }
    }

    public function testKeysAreLowerCaseDotNotation(): void
    {
        foreach (array_keys(Registry::providers()) as $key) {
            self::assertSame(strtolower($key), $key, '键必须全小写：' . $key);
            self::assertStringNotContainsString('-', $key, '键里不要用连字符：' . $key);
        }
    }
}
