<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;
use TypePhpSkeleton\Orm\Relations\BelongsTo;

/**
 * 新闻（`typephp_cms.news`，24 行种子）。
 *
 * 真实 CMS 的字段比演示表复杂：`is_show` 10/20 是「显示/不显示」而不是布尔，
 * `start_time / end_time` 控制定时上下线（可空 = 不限），`platform + lang` 做多端多语言。
 * 这里保留原字段语义，不做「PHP 化」重命名——照抄库结构才不会在迁移时错位。
 */
final class News extends Model
{
    protected static string $table = 'news';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public int $news_cate_id = 0;

    public string $title = '';

    public ?string $short_title = null;

    public ?string $content = null;

    public int $admin_id = 0;

    public ?int $count = null;

    public int $is_show = 10;

    public int $sort = 255;

    public ?string $start_time = null;

    public ?string $end_time = null;

    public string $create_at = '';

    public string $update_at = '';

    public ?string $pic = null;

    public ?string $pics = null;

    public ?string $seo_title = null;

    public ?string $seo_keyword = null;

    public ?string $seo_description = null;

    public string $platform = 'PC';

    public string $lang = 'zh-CN';

    /** 新闻 → 分类（`news.news_cate_id` → `news_cate.id`） */
    public function cate(): BelongsTo
    {
        return $this->belongsTo(new NewsCate(), 'cate', 'news_cate_id');
    }
}
