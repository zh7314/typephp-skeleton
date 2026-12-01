<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm;

use InvalidArgumentException;

/**
 * 分页结果（纯值对象，不含查询逻辑）。
 *
 * 出参固定五个键：`page` / `pageSize` / `total` / `pages` / `items`。
 * `items` 里放的是模型实例或原始行，`toArray()` 负责把模型摊平成数组——
 * 这样控制器可以直接 `json_encode($paginator->toArray())`，不用关心元素类型。
 */
final class Paginator
{
    public int $page;

    public int $pageSize;

    public int $total;

    public int $pages;

    /** @var list<mixed> */
    public array $items;

    /**
     * @param list<mixed> $items
     */
    public function __construct(int $page, int $pageSize, int $total, array $items)
    {
        if ($page < 1) {
            throw new InvalidArgumentException('page 从 1 开始');
        }
        if ($pageSize < 1) {
            throw new InvalidArgumentException('pageSize 必须为正整数');
        }

        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->total = $total;
        // 总数为 0 时 pages 为 0 而不是 1：调用方据此判断「一条都没有」，比「有一个空页」更直白。
        // ⚠️ 不要写 `ceil($total / $pageSize)`：TypePHP native int 的 `/` 是 C++ 整除，
        // 16 / 15 得 1，ceil 再算也是 1，非整除时页数会少 1。intdiv 上取整在两种运行时下一致。
        $this->pages = $total === 0 ? 0 : intdiv($total + $pageSize - 1, $pageSize);
        $this->items = $items;
    }

    /**
     * @return array{page: int, pageSize: int, total: int, pages: int, items: list<mixed>}
     */
    public function toArray(): array
    {
        $items = [];
        foreach ($this->items as $item) {
            $items[] = $item instanceof Model ? $item->toRow() : $item;
        }

        return [
            'page' => $this->page,
            'pageSize' => $this->pageSize,
            'total' => $this->total,
            'pages' => $this->pages,
            'items' => $items,
        ];
    }
}
