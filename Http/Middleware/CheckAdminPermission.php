<?php

namespace App\Apps\CmsproQzyun\Http\Middleware;

use App\Http\Responses\ApiResponse;
use Closure;
use Illuminate\Http\Request;

/**
 * 后台接口权限校验。
 *
 * 复用框架 AdminUser::hasPermission()（内置 super_admin 放行），
 * 与视图按钮的 data-permission 使用同一套权限码，避免前端隐藏而后端可直调。
 */
class CheckAdminPermission
{
    public function handle(Request $request, Closure $next, string $permissionCode)
    {
        $user = $request->user('admin');

        if (! $user) {
            return response()->json(ApiResponse::error(40003, '登录已过期，请重新登录'), 401);
        }

        if ($user->hasPermission($permissionCode)) {
            return $next($request);
        }

        return response()->json(ApiResponse::error(40101, '无访问权限'), 403);
    }
}
