<?php

namespace App\Apps\CmsproQzyun\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * 接口请求恒以 JSON 应答：前端 ajax 期望 JSON 错误体，
 * 校验失败时 Laravel 默认重定向会让错误提示变成 200 HTML。
 */
class ForceJsonResponse
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
