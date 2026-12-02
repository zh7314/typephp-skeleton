<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation;

/**
 * 点号路径的数组读写（`user.name` / `items.0.id`）。
 *
 * 独立成小工具而不是依赖 Illuminate：只有三个方法，放包里比引一个组件轻。
 */
final class Arr
{
    /** @param array<string, mixed> $data */
    public static function has(array $data, string $key): bool
    {
        if ($key === '') {
            return false;
        }
        if (array_key_exists($key, $data)) {
            return true;
        }

        $pos = strpos($key, '.');
        if ($pos === false) {
            return false;
        }
        $head = substr($key, 0, $pos);
        if (!array_key_exists($head, $data) || !is_array($data[$head])) {
            return false;
        }

        return self::has($data[$head], substr($key, $pos + 1));
    }

    /** @param array<string, mixed> $data */
    public static function get(array $data, string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return $default;
        }
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        $pos = strpos($key, '.');
        if ($pos === false) {
            return $default;
        }
        $head = substr($key, 0, $pos);
        if (!array_key_exists($head, $data) || !is_array($data[$head])) {
            return $default;
        }

        // 递归而不是「游标变量逐层下钻」：AOT 会把 `$cursor` 的类型锁在第一次赋值的 array 上，
        // 后面 `$cursor = $cursor[$segment]` 变成 string 后，再传给 array 形参就报
        // `parameter 1 must be array, got string`（2026-12-02 二进制实测）。
        return self::get($data[$head], substr($key, $pos + 1), $default);
    }

    /**
     * 把点号路径写回数组（返回新数组，不修改入参）。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function set(array $data, string $key, mixed $value): array
    {
        $segments = explode('.', $key);
        $segment = array_shift($segments);
        if ($segments === []) {
            $data[$segment] = $value;

            return $data;
        }

        $child = $data[$segment] ?? [];
        if (!is_array($child)) {
            $child = [];
        }
        // 不用引用（`$cursor = &$data[...]`）：AOT 编译器报
        // 「Cannot rebind fixed or typed reference variable」，改成递归逐层重建。
        $data[$segment] = self::set($child, implode('.', $segments), $value);

        return $data;
    }
}
