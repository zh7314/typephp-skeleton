<?php

declare(strict_types=1);

namespace App\Service\Cms;

use InvalidArgumentException;
use Support\AdminResource;
use TypePhpSkeleton\Database\DB;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 后台通用 CRUD（Z3）：24 个资源共用这一套读写编排。
 *
 * 契约来自 docs §12.1，这里逐条落实：
 * - 分页入参 `page/pageSize`，`pageSize` 省略或 0 表示不分页；出参 `{count,list}`；
 * - 过滤「非空才生效 + 精确匹配」，列必须在该资源的 `filters` 白名单里；
 * - 排序固定 `id DESC`（后台列表不开放任意排序，避免把用户串拼进 ORDER BY）；
 * - `getOne` 缺记录抛 `InvalidArgumentException`，由控制器转 `code=400`；
 * - `add` 带 id 报错；`delete` 为硬删除。
 *
 * 表名、列白名单、关联分类全部来自 `Support\AdminResource`；
 * 本类不含任何按资源名分支的业务逻辑，只有 admin 的密码需要特殊处理。
 */
final class ResourceService
{
    /** 这些键是「控制参数」，不参与列过滤 */
    private const RESERVED = ['page', 'pageSize', 'sortBy', 'sortDir', 'keyword', 'id', 'X-Token', 'token', '_t'];

    /** @var array<string, list<array<string, string>>> 每张表「非空且无默认值」的列（进程内缓存） */
    private static array $requiredCache = [];

    /** @return array<string, mixed> */
    public static function meta(string $resource): array
    {
        $meta = AdminResource::get($resource);
        if ($meta === null) {
            throw new InvalidArgumentException('未知资源：' . $resource);
        }

        return $meta;
    }

    /** @param array<string, string> $params @return array{count: int, list: list<array<string, mixed>>} */
    public static function getList(string $resource, array $params): array
    {
        $meta = self::meta($resource);
        $query = self::filtered(self::builder($meta)->select(self::listColumns($meta)), $meta, $params)
            ->orderBy('id', 'desc');

        $pageSize = (int) ($params['pageSize'] ?? 0);
        if ($pageSize <= 0) {
            $rows = $query->get();

            return ['count' => count($rows), 'list' => array_map(self::stripSecret(...), self::attachCate($rows, $meta))];
        }

        $page = (int) ($params['page'] ?? 1);
        $paginator = $query->paginate($page > 0 ? $page : 1, $pageSize);

        /** @var list<array<string, mixed>> $rows */
        $rows = $paginator->items;

        return [
            'count' => $paginator->total,
            'list' => array_map(self::stripSecret(...), self::attachCate($rows, $meta)),
        ];
    }

    /** @param array<string, string> $params @return array{count: int, list: list<array<string, mixed>>} */
    public static function getAll(string $resource, array $params): array
    {
        $meta = self::meta($resource);
        $rows = self::filtered(self::builder($meta)->select(self::listColumns($meta)), $meta, $params)
            ->orderBy('id', 'desc')
            ->get();

        return ['count' => count($rows), 'list' => array_map(self::stripSecret(...), self::attachCate($rows, $meta))];
    }

    /** @param array<string, string> $params @return array<string, mixed> */
    public static function getOne(string $resource, array $params): array
    {
        $meta = self::meta($resource);
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            throw new InvalidArgumentException('缺少 id');
        }

        $row = self::builder($meta)->where('id', $id)->first();
        if ($row === null) {
            throw new InvalidArgumentException('记录不存在：' . $id);
        }

        $rows = self::attachCate([$row], $meta);

        return self::stripSecret($rows[0]);
    }

    /** @param array<string, string> $params */
    public static function add(string $resource, array $params, int $adminId = 0): int
    {
        $meta = self::meta($resource);
        if ((string) ($params['id'] ?? '') !== '') {
            throw new InvalidArgumentException('新增不能带 id');
        }

        $data = self::writable($meta, $params);
        if (isset($meta['secret']) && is_array($meta['secret'])) {
            $data = self::applySecretOnAdd($meta, $params, $data);
        }
        // 记录归属人：前端不传时用当前登录管理员，列表里的「操作人」列才不会空
        if ($adminId > 0 && !isset($data['admin_id']) && in_array('admin_id', $meta['columns'] ?? [], true)) {
            $data['admin_id'] = (string) $adminId;
        }
        $data = self::stamp($meta, $data, true);
        $data = self::fillRequired($meta, $data);

        if ($data === []) {
            throw new InvalidArgumentException('没有可写入的字段');
        }

        $id = self::builder($meta)->insert($data);
        self::afterWrite($resource);

        return $id;
    }

    /** @param array<string, string> $params */
    public static function save(string $resource, array $params): int
    {
        $meta = self::meta($resource);
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            throw new InvalidArgumentException('缺少 id');
        }

        $data = self::writable($meta, $params);
        if (isset($meta['secret']) && is_array($meta['secret'])) {
            $data = self::applySecretOnSave($meta, $params, $id, $data);
        }
        $data = self::stamp($meta, $data, false);

        if ($data === []) {
            throw new InvalidArgumentException('没有可更新的字段');
        }

        $rows = self::builder($meta)->where('id', $id)->update($data);
        self::afterWrite($resource);

        return $rows;
    }

    /** @param array<string, string> $params */
    public static function remove(string $resource, array $params): int
    {
        $meta = self::meta($resource);
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            throw new InvalidArgumentException('缺少 id');
        }

        $rows = self::builder($meta)->where('id', $id)->delete();
        if ($rows === 0) {
            throw new InvalidArgumentException('记录不存在或已删除：' . $id);
        }
        self::afterWrite($resource);

        return $rows;
    }

    // ---------------------------------------------------------------- 内部

    /**
     * 写了「权限体系」相关资源后，让进程内权限缓存立刻失效。
     *
     * 只在这两张表上 flush：`admin` 的 `admin_group_ids` 变了不影响缓存键
     * （缓存键是组 id 串本身，换了组就是另一个键），其余资源与权限无关。
     */
    private static function afterWrite(string $resource): void
    {
        if ($resource === 'adminGroup' || $resource === 'adminPermission') {
            PermissionService::flush();
        }
    }

    /** @param array<string, mixed> $meta */
    private static function builder(array $meta): Builder
    {
        return (new Builder())->table((string) $meta['table']);
    }

    /**
     * 列表/详情一律返回整行（个别资源可用 `list` 收窄）。**不要**手工裁掉 `content` 这类长字段：
     * admin_ui 的编辑弹窗不请求详情，而是 `setData(row)` 把列表行灌进表单，
     * 裁掉等于编辑时正文/多图一片空白。真要减包，交给前端分页。
     *
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    private static function listColumns(array $meta): array
    {
        /** @var list<string> $columns */
        $columns = $meta['list'] ?? ['*'];

        return $columns;
    }

    /**
     * 永远不返回给前端的列：登录态与口令材料。
     *
     * `select('*')` 会把 `password`（md5 双层）、`salt`、`token` 一起吐出来，
     * 前端列表虽不显示，但它们就躺在 HTTP 响应里。
     *
     * 同时把 NULL 抹成空串：admin_ui 里 `scUpload/multiple.vue` 的 `toArr()` 直接
     * `str.split(',')`，拿到 `pics: null` 就当编辑弹窗挂载时抛错
     * （`Cannot read properties of null (reading 'split')`）。种子数据这批 `pics` 全是 NULL，
     * 原版 webman 靠「库里都写空串」蒙过去，兼容层统一转成 '' 更稳。
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function stripSecret(array $row): array
    {
        foreach (['password', 'salt', 'token', 'token_time'] as $key) {
            unset($row[$key]);
        }

        foreach ($row as $key => $value) {
            if ($value === null) {
                $row[$key] = '';
            }
        }

        return $row;
    }

    /**
     * 把请求里的过滤值取出来：同时接受顶层键（`?title=x`）与 `where[title]=x`。
     *
     * 三类条件：
     * - `filters` 白名单的列 → 精确匹配（空值跳过）；
     * - `search` 白名单的列 → 该列 LIKE `%值%`（前端各列表页是「按字段搜索」，
     *   例如 news 列表把 `search.title` 直接并进表格请求，不是 `keyword`）；
     * - `keyword` → 对整组 `search` 列做 OR LIKE（老契约）。
     *
     * 为什么必须补第二条：Z8 之前只认 `keyword`，而 admin_ui 的搜索框传的是
     * `title` / `short_title`，于是搜索请求发出、HTTP 200、列表纹丝不动——
     * 纯接口验收（传 keyword）永远发现不了。
     *
     * @param array<string, mixed> $meta
     * @param array<string, string> $params
     */
    private static function filtered(Builder $query, array $meta, array $params): Builder
    {
        /** @var list<string> $filters */
        $filters = $meta['filters'] ?? [];
        /** @var list<string> $search */
        $search = $meta['search'] ?? [];

        $exact = [];
        $fuzzy = [];
        foreach ($params as $key => $value) {
            $name = $key;
            if (str_starts_with($key, 'where[') && str_ends_with($key, ']')) {
                $name = substr($key, 6, -1);
            }
            if ($value === '' || is_array($value)) {
                continue;
            }
            // search 列优先走模糊：同一列不会既在 filters 又在 search（注册表里互不重叠）
            if (in_array($name, $search, true)) {
                $fuzzy[$name] = (string) $value;

                continue;
            }
            if (in_array($name, $filters, true)) {
                $exact[$name] = $value;
            }
        }

        foreach ($filters as $column) {
            if (isset($exact[$column])) {
                $query = $query->where($column, $exact[$column]);
            }
        }

        foreach ($search as $column) {
            if (isset($fuzzy[$column])) {
                $query = $query->whereAnyLike([$column], $fuzzy[$column]);
            }
        }

        $keyword = trim((string) ($params['keyword'] ?? ''));
        if ($keyword !== '' && $search !== []) {
            $query = $query->whereAnyLike($search, $keyword);
        }

        // 时间范围：前端日志页把日期控件拆成 start_time / end_time 两个字符串发出来，
        // 原版读的是 `time[]`（前端从不发），所以「最近 7 天」在原版点下去没反应。
        // 只在 meta 里声明了 time_range 的资源上生效，避免撞上业务自己的 start_time（发布时间）。
        $rangeColumn = (string) ($meta['time_range'] ?? '');
        if ($rangeColumn !== '') {
            $from = trim((string) ($params['start_time'] ?? ''));
            $to = trim((string) ($params['end_time'] ?? ''));
            if ($from !== '') {
                $query = $query->where($rangeColumn, '>=', $from);
            }
            if ($to !== '') {
                $query = $query->where($rangeColumn, '<=', $to);
            }
        }

        return $query;
    }

    /**
     * 只保留 `columns` 里声明过的列，且跳过空串（避免把「没填」写成空值覆盖原数据）。
     *
     * @param array<string, mixed> $meta
     * @param array<string, string> $params
     * @return array<string, string>
     */
    private static function writable(array $meta, array $params): array
    {
        /** @var list<string> $columns */
        $columns = $meta['columns'] ?? [];
        $data = [];
        foreach ($columns as $column) {
            if (!array_key_exists($column, $params)) {
                continue;
            }
            $value = $params[$column];
            if ($value === '') {
                continue;
            }
            $data[$column] = $value;
        }

        return $data;
    }

    /**
     * 新增时补时间戳；save 只补 update_at。返回新数组（不用引用参数，TypePHP 下更稳）。
     *
     * @param array<string, mixed> $meta
     * @param array<string, string> $data
     * @return array<string, string>
     */
    private static function stamp(array $meta, array $data, bool $create): array
    {
        /** @var list<string> $stamps */
        $stamps = $meta['stamp'] ?? ['create_at', 'update_at'];
        /** @var list<string> $intColumns 这几列是 int unsigned 时间戳（`file.create_at` 就是），不能写 datetime 串 */
        $intColumns = $meta['stamp_int'] ?? [];
        $now = date('Y-m-d H:i:s');
        $nowTs = (string) time();

        foreach ($stamps as $column) {
            if ($create) {
                $data[$column] = in_array($column, $intColumns, true) ? $nowTs : $now;
                continue;
            }
            if ($column === 'update_at') {
                $data[$column] = $now;
            }
        }

        return $data;
    }

    /**
     * 补齐「库要求非空、没有默认值、前端又没传」的列。
     *
     * 真实 admin_ui 里 `banner` / `video` / `productCate` 的 `url` 都是**非必填**（`rules` 里没有），
     * 用户留空保存时 MySQL 严格模式直接 1364 `Field 'url' doesn't have a default value`，
     * 前端只看到「服务异常」。兼容层在这里兜底：字符串 `''`、数值 `0`、时间 `now`。
     *
     * @param array<string, mixed> $meta
     * @param array<string, string> $data
     * @return array<string, string>
     */
    private static function fillRequired(array $meta, array $data): array
    {
        $table = (string) ($meta['table'] ?? '');
        $pos = strpos($table, '.');
        if ($pos === false) {
            return $data;
        }

        $columns = self::$requiredCache[$table] ??= DB::select(
            'SELECT COLUMN_NAME AS `name`, DATA_TYPE AS `type` FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND IS_NULLABLE = ? '
            . 'AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE ? AND EXTRA NOT LIKE ?',
            [substr($table, 0, $pos), substr($table, $pos + 1), 'NO', '%auto_increment%', '%GENERATED%']
        );

        foreach ($columns as $column) {
            $field = (string) ($column['name'] ?? '');
            if ($field === '' || isset($data[$field])) {
                continue;
            }
            $data[$field] = self::defaultFor((string) ($column['type'] ?? ''));
        }

        return $data;
    }

    /** 缺失列的类型化默认值 */
    private static function defaultFor(string $type): string
    {
        return match (strtolower($type)) {
            'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'bit' => '0',
            'date', 'datetime', 'timestamp' => date('Y-m-d H:i:s'),
            'time' => '00:00:00',
            'year' => date('Y'),
            default => '',
        };
    }

    /**
     * admin 的密码：`md5(md5(pwd + salt))`，新增时必须给密码。
     *
     * @param array<string, mixed> $meta
     * @param array<string, string> $params
     * @param array<string, string> $data
     * @return array<string, string>
     */
    private static function applySecretOnAdd(array $meta, array $params, array $data): array
    {
        $password = (string) ($params['password'] ?? '');
        if ($password === '') {
            throw new InvalidArgumentException('密码不能为空');
        }
        $salt = (string) ($params['salt'] ?? '');

        $data['password'] = AdminAuthService::hashPassword($password, $salt);
        $data['salt'] = $salt;

        return $data;
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, string> $params
     * @param array<string, string> $data
     * @return array<string, string>
     */
    private static function applySecretOnSave(array $meta, array $params, int $id, array $data): array
    {
        $password = (string) ($params['password'] ?? '');
        if ($password === '') {
            return $data;
        }

        $row = self::builder($meta)->where('id', $id)->first();
        if ($row === null) {
            throw new InvalidArgumentException('记录不存在：' . $id);
        }

        $salt = (string) ($params['salt'] ?? ($row['salt'] ?? ''));
        $data['password'] = AdminAuthService::hashPassword($password, $salt);
        $data['salt'] = $salt;

        return $data;
    }

    /**
     * 分类嵌套：一次 `whereIn` 批量取，避免每条列表都查一次分类（N+1）。
     *
     * @param array<string, mixed> $meta
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function attachCate(array $rows, array $meta): array
    {
        $cate = $meta['cate'] ?? null;
        if (!is_array($cate) || $rows === []) {
            return $rows;
        }

        $foreign = (string) $cate['foreign'];
        $key = (string) $cate['key'];

        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row[$foreign] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $map = [];
        if ($ids !== []) {
            $cateRows = (new Builder())->table((string) $cate['table'])->whereIn('id', array_values($ids))->get();
            foreach ($cateRows as $cateRow) {
                $map[(int) ($cateRow['id'] ?? 0)] = $cateRow;
            }
        }

        foreach (array_keys($rows) as $index) {
            $id = (int) ($rows[$index][$foreign] ?? 0);
            $rows[$index][$key] = $map[$id] ?? null;
        }

        return $rows;
    }
}
