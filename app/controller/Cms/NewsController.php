<?php

declare(strict_types=1);

namespace App\Controller\Cms;

use App\Model\Cms\News;
use App\Model\Cms\NewsCate;
use App\Service\Cms\NewsQuery;
use InvalidArgumentException;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * CMS 后台只读接口（B8）：
 *   GET /api/cms/news?cate=&keyword=&isShow=&platform=&lang=&page=&pageSize=&sortBy=&sortDir=
 *   GET /api/cms/news/{id}
 *   GET /api/cms/cate/tree
 *
 * 全部只读，一行 SQL 都不在这里拼——筛选/排序/列裁剪都在 `NewsQuery`，这里只做参数解析和状态码。
 */
final class NewsController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->queryParam('page', '1'));
        $pageSize = min(50, max(1, (int) $request->queryParam('pageSize', '15')));

        $filters = [
            'cate' => (int) $request->queryParam('cate', '0'),
            'isShow' => (int) $request->queryParam('isShow', '0'),
            'platform' => (string) $request->queryParam('platform', ''),
            'lang' => (string) $request->queryParam('lang', ''),
            'keyword' => (string) $request->queryParam('keyword', ''),
        ];
        $sortBy = (string) $request->queryParam('sortBy', 'id');
        $sortDir = strtolower((string) $request->queryParam('sortDir', 'desc'));

        try {
            $paginator = NewsQuery::list($filters, $page, $pageSize, $sortBy, $sortDir);
        } catch (InvalidArgumentException $e) {
            // 白名单外的排序参数属于客户端错误，不能糊成 500
            return Response::error($e->getMessage(), 400);
        }

        return Response::json([
            'table' => News::qualifiedTable(),
            'sortable' => NewsQuery::SORTABLE,
            'filters' => $filters,
            'sort' => ['by' => $sortBy, 'dir' => $sortDir],
            'page' => $paginator->toArray(),
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $row = NewsQuery::detail($id);
        if ($row === null) {
            return Response::error('news not found: ' . $id, 404);
        }

        return Response::json(['news' => $row]);
    }

    public function cates(Request $request): Response
    {
        return Response::json([
            'table' => NewsCate::qualifiedTable(),
            'tree' => NewsCate::tree(),
        ]);
    }
}
