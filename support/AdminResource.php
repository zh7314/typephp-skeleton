<?php

declare(strict_types=1);

namespace Support;

/**
 * 后台兼容层的资源注册表（Z3）。
 *
 * 每个资源只描述「数据长什么样」，六个动作（getList/getAll/getOne/add/save/delete）
 * 由 `ResourceService` 统一实现。这样做的原因：
 *
 * - AOT 不允许 `new $class` / `$obj->{$method}()`，如果按「24 个资源 × 6 个动作」铺开，
 *   要么 144 个 match 分支，要么 24 个薄子类里各写一遍同样的 6 段逻辑——前者不可维护，
 *   后者是纯复制。资源差异（表名、列白名单、筛选列、关联分类）本来就是数据，
 *   放进一张表驱动，控制器只剩一个 `match ($action)` 的 6 个分支，静态可解析。
 * - 列白名单集中在这里：add/save 的入参只认 `columns` 里出现过的键，
 *   前端多传的 `id` / `token` / `create_at` 一律丢弃，不需要每个动作再各自防一遍。
 *
 * 表结构以 `typephp_cms` 实际 schema 为准（`information_schema.COLUMNS` 导出）。
 */
final class AdminResource
{
    /** @return array<string, mixed>|null null = 该资源不在兼容层里 */
    public static function get(string $resource): ?array
    {
        return match ($resource) {
            'admin' => [
                'table' => 'typephp_cms.admin',
                // password 由 ResourceService 单独做 md5(md5(pwd+salt))，不在这里
                'columns' => ['name', 'salt', 'sex', 'email', 'mobile', 'login_ip', 'status', 'avatar', 'real_name', 'admin_group_ids', 'is_admin', 'sort'],
                'filters' => ['status', 'is_admin', 'sex', 'name', 'mobile', 'email'],
                'search' => ['name', 'real_name', 'mobile', 'email'],
                'secret' => ['password'],
            ],
            'adminGroup' => [
                'table' => 'typephp_cms.admin_group',
                'columns' => ['parent_id', 'name', 'permission_ids', 'sort'],
                'filters' => ['parent_id'],
                'search' => ['name'],
            ],
            'adminLog' => [
                'table' => 'typephp_cms.admin_log',
                'columns' => ['method', 'url', 'route_name', 'path', 'request_ip', 'data', 'admin_id', 'admin_name', 'route_desc'],
                'filters' => ['admin_id', 'method', 'request_ip', 'route_name'],
                'search' => ['url', 'path', 'admin_name', 'route_desc'],
            ],
            'adminPermission' => [
                'table' => 'typephp_cms.admin_permission',
                'columns' => ['parent_id', 'name', 'path', 'component', 'is_menu', 'icon', 'sort', 'hidden'],
                'filters' => ['parent_id', 'is_menu', 'hidden'],
                'search' => ['name', 'path', 'component'],
            ],
            'banner' => [
                'table' => 'typephp_cms.banner',
                'columns' => ['banner_cate_id', 'name', 'admin_id', 'url', 'sort', 'start_time', 'end_time', 'pic_path', 'video_path', 'platform', 'lang'],
                'filters' => ['banner_cate_id', 'admin_id', 'platform', 'lang'],
                'search' => ['name', 'url'],
                'cate' => ['table' => 'typephp_cms.banner_cate', 'foreign' => 'banner_cate_id', 'key' => 'banner_cate'],
            ],
            'bannerCate' => [
                'table' => 'typephp_cms.banner_cate',
                'columns' => ['parent_id', 'name', 'is_show', 'sort', 'pic', 'platform', 'lang'],
                'filters' => ['parent_id', 'is_show', 'platform', 'lang'],
                'search' => ['name'],
            ],
            'config' => [
                'table' => 'typephp_cms.config',
                'columns' => ['type', 'name', 'value'],
                'filters' => ['type', 'name'],
                'search' => ['name', 'value'],
            ],
            'download' => [
                'table' => 'typephp_cms.download',
                'columns' => ['download_cate_id', 'name', 'introduction', 'url', 'is_local', 'admin_id', 'is_show', 'sort', 'path', 'pic', 'platform', 'lang'],
                'filters' => ['download_cate_id', 'admin_id', 'is_local', 'is_show', 'platform', 'lang'],
                'search' => ['name', 'introduction', 'url'],
                'cate' => ['table' => 'typephp_cms.download_cate', 'foreign' => 'download_cate_id', 'key' => 'download_cate'],
            ],
            'downloadCate' => [
                'table' => 'typephp_cms.download_cate',
                'columns' => ['parent_id', 'name', 'is_show', 'sort', 'pic', 'platform', 'lang'],
                'filters' => ['parent_id', 'is_show', 'platform', 'lang'],
                'search' => ['name'],
            ],
            'feedback' => [
                'table' => 'typephp_cms.feedback',
                'columns' => ['nick_name', 'contact', 'content', 'platform', 'lang'],
                'filters' => ['platform', 'lang', 'nick_name', 'contact'],
                'search' => ['nick_name', 'contact', 'content'],
            ],
            'file' => [
                'table' => 'typephp_cms.file',
                'columns' => ['file_name', 'file_path', 'file_size', 'admin_id'],
                'filters' => ['admin_id'],
                'search' => ['file_name', 'file_path'],
                // 这张表没有 update_at，且 create_at 是 int unsigned 时间戳（不是 datetime）
                'stamp' => ['create_at'],
                'stamp_int' => ['create_at'],
            ],
            'friendLink' => [
                'table' => 'typephp_cms.friend_link',
                'columns' => ['title', 'url', 'is_follow', 'is_show', 'sort', 'pic', 'platform', 'lang'],
                'filters' => ['is_follow', 'is_show', 'platform', 'lang'],
                'search' => ['title', 'url'],
            ],
            'jobOffers' => [
                'table' => 'typephp_cms.job_offers',
                'columns' => ['title', 'url', 'content', 'is_show', 'sort', 'salary_range', 'place', 'number', 'platform', 'lang'],
                'list' => ['id', 'title', 'url', 'is_show', 'sort', 'salary_range', 'place', 'number', 'create_at', 'update_at', 'platform', 'lang'],
                'filters' => ['is_show', 'place', 'platform', 'lang'],
                'search' => ['title', 'place', 'salary_range'],
            ],
            'lang' => [
                'table' => 'typephp_cms.lang',
                'columns' => ['name', 'value', 'sort'],
                'filters' => ['name', 'value'],
                'search' => ['name', 'value'],
            ],
            'message' => [
                'table' => 'typephp_cms.message',
                'columns' => ['type', 'mobile', 'real_name', 'email', 'ip', 'status', 'title', 'content', 'pics', 'is_sent', 'remark', 'platform', 'lang'],
                'filters' => ['type', 'status', 'is_sent', 'platform', 'lang', 'mobile', 'email'],
                'search' => ['title', 'mobile', 'real_name', 'email'],
            ],
            'news' => [
                'table' => 'typephp_cms.news',
                'columns' => ['news_cate_id', 'title', 'short_title', 'content', 'admin_id', 'is_show', 'sort', 'start_time', 'end_time', 'pic', 'pics', 'seo_title', 'seo_keyword', 'seo_description', 'platform', 'lang'],
                // 列表不拖 content / pics / seo_*（longtext），详情才整行
                'list' => ['id', 'news_cate_id', 'title', 'short_title', 'admin_id', 'count', 'is_show', 'sort', 'start_time', 'end_time', 'create_at', 'update_at', 'pic', 'platform', 'lang'],
                'filters' => ['news_cate_id', 'admin_id', 'is_show', 'platform', 'lang'],
                'search' => ['title', 'short_title'],
                'cate' => ['table' => 'typephp_cms.news_cate', 'foreign' => 'news_cate_id', 'key' => 'news_cate'],
            ],
            'newsCate' => [
                'table' => 'typephp_cms.news_cate',
                'columns' => ['parent_id', 'name', 'is_show', 'sort', 'platform', 'lang'],
                'filters' => ['parent_id', 'is_show', 'platform', 'lang'],
                'search' => ['name'],
            ],
            'platform' => [
                'table' => 'typephp_cms.platform',
                'columns' => ['name', 'value', 'sort'],
                'filters' => ['name', 'value'],
                'search' => ['name', 'value'],
            ],
            'product' => [
                'table' => 'typephp_cms.product',
                'columns' => ['product_cate_id', 'title', 'short_title', 'content', 'admin_id', 'is_show', 'sort', 'url', 'start_time', 'end_time', 'pic', 'pics', 'video_url', 'platform', 'lang'],
                'list' => ['id', 'product_cate_id', 'title', 'short_title', 'admin_id', 'view_count', 'is_show', 'sort', 'url', 'start_time', 'end_time', 'pic', 'create_at', 'update_at', 'platform', 'lang'],
                'filters' => ['product_cate_id', 'admin_id', 'is_show', 'platform', 'lang'],
                'search' => ['title', 'short_title'],
                'cate' => ['table' => 'typephp_cms.product_cate', 'foreign' => 'product_cate_id', 'key' => 'product_cate'],
            ],
            'productCate' => [
                'table' => 'typephp_cms.product_cate',
                'columns' => ['parent_id', 'name', 'is_show', 'sort', 'url', 'description', 'pic', 'platform', 'lang'],
                'filters' => ['parent_id', 'is_show', 'platform', 'lang'],
                'search' => ['name', 'description'],
            ],
            'requestLog' => [
                'table' => 'typephp_cms.request_log',
                'columns' => ['method', 'ip', 'url', 'params', 'header', 'data'],
                'filters' => ['method', 'ip'],
                'search' => ['url', 'ip'],
            ],
            'seo' => [
                'table' => 'typephp_cms.seo',
                'columns' => ['title', 'keyword', 'description', 'position', 'is_show', 'sort', 'platform', 'lang'],
                'filters' => ['position', 'is_show', 'platform', 'lang'],
                'search' => ['title', 'keyword', 'description'],
            ],
            'video' => [
                'table' => 'typephp_cms.video',
                'columns' => ['video_cate_id', 'is_local', 'url', 'name', 'introduce', 'is_show', 'admin_id', 'sort', 'pic', 'file', 'platform', 'lang'],
                'filters' => ['video_cate_id', 'admin_id', 'is_local', 'is_show', 'platform', 'lang'],
                'search' => ['name', 'url'],
                'cate' => ['table' => 'typephp_cms.video_cate', 'foreign' => 'video_cate_id', 'key' => 'video_cate'],
            ],
            'videoCate' => [
                'table' => 'typephp_cms.video_cate',
                'columns' => ['parent_id', 'name', 'is_show', 'sort', 'platform', 'lang'],
                'filters' => ['parent_id', 'is_show', 'platform', 'lang'],
                'search' => ['name'],
            ],
            default => null,
        };
    }

    /** @return list<string> 已登记的资源名（文档与 /doctor 自检用） */
    public static function names(): array
    {
        return [
            'admin', 'adminGroup', 'adminLog', 'adminPermission',
            'banner', 'bannerCate', 'config', 'download', 'downloadCate',
            'feedback', 'file', 'friendLink', 'jobOffers', 'lang', 'message',
            'news', 'newsCate', 'platform', 'product', 'productCate',
            'requestLog', 'seo', 'video', 'videoCate',
        ];
    }
}
