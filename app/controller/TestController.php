<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 骨架自带的两个最小测试接口。
 *
 * 刻意保持极简：不连库、不读文件，任何环境起来就能 200。
 * 想验证数据库 / 缓存 / 队列，请在自己的业务项目里加接口或用对应包的测试。
 */
final class TestController
{
    /**
     * GET /api/test/random：最小 JSON 往返冒烟。
     */
    public function random(Request $request): Response
    {
        $min = 0;
        $max = 999999;

        return Response::json([
            'random' => random_int($min, $max),
            'min' => $min,
            'max' => $max,
        ]);
    }

    /**
     * 路径参数注入示例（`{id:\d+}` → `int $id`）。
     *
     * **没有注册到路由表**：骨架线上只暴露三个静态接口，这个方法只给
     * `Support\SelfCheck` 用一个独立的 Router 装配后调用，用来覆盖
     * ControllerInvoker 的类型转换。业务项目里把它挂到自己的路由即可。
     */
    public function param(Request $request, int $id): Response
    {
        return Response::json([
            'id' => $id,
            'id_type' => get_debug_type($id),
        ]);
    }

    /**
     * GET /api/test/aot：AOT 语言级兼容探针。
     *
     * 探针本身是一段普通 PHP（`Support\AotCompat`），同一份代码在 Zend（PHPUnit）
     * 和 .bin 里各跑一遍：Zend 侧断言「语义正确」，二进制侧断言「语义没变」。
     * 只要 `required_failed > 0`，`ok` 就是 false —— 这一条失败比 100 条普通单测失败更值钱。
     */
    public function aotCompat(Request $request): Response
    {
        $cases = \Support\AotCompat::run();
        $summary = \Support\AotCompat::summarize($cases);

        return Response::json([
            'probe' => 'aot-compat',
            'summary' => $summary,
            'checks' => $cases,
        ]);
    }
}
