<?php

declare(strict_types=1);

namespace App\Service\Cms;

use App\Model\Cms\News;
use App\Model\Cms\NewsCate;
use InvalidArgumentException;

/**
 * 新闻写操作（B9）：新增 / 编辑 / 删除。
 *
 * 设计取舍：
 * 1. **先校验再落库**。`Model::create()` 遇到模型没声明的列会抛（B4 的刻意不对称），
 *    但那个异常是 `1054 Unknown column`——对调用方毫无指导。这里先按白名单筛一遍，
 *    未知字段直接 `未知字段：xxx`，HTTP 层转 400。
 * 2. **长度按 DDL 抄**。`title varchar(100)` 写 101 个字不拦，MySQL 严格模式直接 500；
 *    这里用 `mb_strlen` 按字符判，不会出现「100 个汉字 = 300 字节被判超长」。
 * 3. **`news_cate_id` 必须真实存在**。这套 CMS 的 dump 没建外键，库不会替我们挡孤儿分类。
 * 4. **可空列显式置 null**。`start_time / end_time` 空串转 null，
 *    否则 `''` 进 datetime 列在严格模式下同样报错。
 */
final class NewsWrite
{
    /** 允许写入的字段（不在这里的字段一律拒绝，列表外的名字多半是客户端写错） */
    public const EDITABLE = [
        'title', 'short_title', 'content', 'news_cate_id', 'admin_id', 'count',
        'is_show', 'sort', 'start_time', 'end_time', 'pic', 'pics',
        'seo_title', 'seo_keyword', 'seo_description', 'platform', 'lang',
    ];

    /**
     * 新增一条新闻。
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> 落库后的整行（不含关联）
     * @throws InvalidArgumentException 校验失败
     */
    public static function create(array $input): array
    {
        $data = self::validate($input, true);
        $now = date('Y-m-d H:i:s');
        $data['create_at'] = $now;
        $data['update_at'] = $now;

        $created = News::create($data);

        // 回读一次：`create()` 返回的是「模型对象 + 回填主键」，没写进去的列只有 PHP 默认值，
        // 而库里可能是 DDL 默认值（比如 `count DEFAULT 0`、`ON UPDATE CURRENT_TIMESTAMP`）。
        // 写接口的响应必须是库里真实的那一行，否则客户端拿到的和下一次 GET 对不上。
        $id = (int) $created->getKey();
        $fresh = News::find($id);

        return $fresh === null ? $created->toRow() : $fresh->toRow();
    }

    /**
     * 编辑：只更新传进来的字段，没传的不动。
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null 记录不存在返回 null
     * @throws InvalidArgumentException
     */
    public static function update(int $id, array $input): ?array
    {
        if ($id <= 0 || News::find($id) === null) {
            return null;
        }

        $data = self::validate($input, false);
        if ($data === []) {
            throw new InvalidArgumentException('没有可更新的字段');
        }
        $data['update_at'] = date('Y-m-d H:i:s');
        News::updateById($id, $data);

        $news = News::find($id);

        return $news === null ? null : $news->toRow();
    }

    /**
     * 删除；返回是否真的删掉了（重复删除返回 false，让上层给 404 而不是静默成功）。
     */
    public static function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        return News::deleteById($id) > 0;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function validate(array $input, bool $creating): array
    {
        foreach (array_keys($input) as $key) {
            if (!in_array($key, self::EDITABLE, true)) {
                throw new InvalidArgumentException('未知字段：' . (string) $key);
            }
        }

        $data = [];

        // title：必填、varchar(100)
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if ($title === '') {
                throw new InvalidArgumentException('title 不能为空');
            }
            if (mb_strlen($title) > 100) {
                throw new InvalidArgumentException('title 超过 100 个字符');
            }
            $data['title'] = $title;
        } elseif ($creating) {
            throw new InvalidArgumentException('title 不能为空');
        }

        // 可空定长文本
        foreach (['short_title' => 100, 'pic' => 100, 'pics' => 500, 'seo_title' => 200] as $field => $limit) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $text = trim((string) $input[$field]);
            if (mb_strlen($text) > $limit) {
                throw new InvalidArgumentException($field . ' 超过 ' . $limit . ' 个字符');
            }
            $data[$field] = $text === '' ? null : $text;
        }

        // 长文本：类型对就放行（longtext / text 的上限在 MySQL 那边）
        foreach (['content', 'seo_keyword', 'seo_description'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = (string) $input[$field];
            }
        }

        // 短码：空值不覆盖（避免把默认 PC / zh-CN 覆盖成空串）
        foreach (['platform' => 10, 'lang' => 10] as $field => $limit) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $text = trim((string) $input[$field]);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > $limit) {
                throw new InvalidArgumentException($field . ' 超过 ' . $limit . ' 个字符');
            }
            if (preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
                throw new InvalidArgumentException($field . ' 只能是字母、数字、下划线或中划线');
            }
            $data[$field] = $text;
        }

        // 分类：必填 + 必须存在
        if (array_key_exists('news_cate_id', $input)) {
            $cateId = (int) $input['news_cate_id'];
            if ($cateId <= 0 || !self::cateExists($cateId)) {
                throw new InvalidArgumentException('news_cate_id 指向的分类不存在：' . $cateId);
            }
            $data['news_cate_id'] = $cateId;
        } elseif ($creating) {
            throw new InvalidArgumentException('news_cate_id 不能为空');
        }

        // 整型列
        if (array_key_exists('is_show', $input)) {
            $isShow = (int) $input['is_show'];
            if ($isShow !== 10 && $isShow !== 20) {
                throw new InvalidArgumentException('is_show 只能是 10（显示）或 20（隐藏）');
            }
            $data['is_show'] = $isShow;
        }
        if (array_key_exists('sort', $input)) {
            $sort = (int) $input['sort'];
            if ($sort < 0 || $sort > 255) {
                throw new InvalidArgumentException('sort 必须在 0–255 之间');
            }
            $data['sort'] = $sort;
        }
        if (array_key_exists('count', $input)) {
            $count = (int) $input['count'];
            if ($count < 0) {
                throw new InvalidArgumentException('count 不能为负');
            }
            $data['count'] = $count;
        }
        if (array_key_exists('admin_id', $input)) {
            $data['admin_id'] = (int) $input['admin_id'];
        }

        // 可空时间列：空串 → null；格式不对当场拒
        foreach (['start_time', 'end_time'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $raw = trim((string) $input[$field]);
            if ($raw === '') {
                $data[$field] = null;
                continue;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw) !== 1) {
                throw new InvalidArgumentException($field . ' 格式必须是 YYYY-MM-DD HH:MM:SS');
            }
            $data[$field] = $raw;
        }

        return $data;
    }

    private static function cateExists(int $cateId): bool
    {
        return NewsCate::query()->where('id', $cateId)->exists();
    }
}
