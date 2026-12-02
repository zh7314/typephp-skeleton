<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache\Exception;

/**
 * 不可缓存的值（对象 / 资源 / 含不可序列化成员的数组）。
 *
 * 原因：AOT 下对象模型必须同一次编译才能还原，跨进程缓存回来的对象无法保证类型身份，
 * 所以缓存层只收标量与数组；需要缓存聚合结果就缓存 `toRow()` 之后的数组。
 */
final class InvalidCacheValue extends CacheException
{
}
