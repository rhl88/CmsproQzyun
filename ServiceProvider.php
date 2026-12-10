<?php

namespace App\Apps\CmsproQzyun;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

/**
 * 全栈云盘应用运行时入口：注册后台页面路由、后台接口路由与视图命名空间。
 */
class ServiceProvider extends BaseServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            base_path('app/Apps/CmsproQzyun/Config/qzyun.php'),
            'apps.cmspro.qzyun'
        );
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->loadViews();
    }

    protected function registerRoutes(): void
    {
        $base = 'app/Apps/CmsproQzyun/Routes/';

        // 后台视图页面（菜单 iframe 加载）
        Route::prefix('admin/cmspro/qzyun')
            ->namespace('App\Apps\CmsproQzyun\Controllers\Admin')
            ->middleware(['web', 'auth:admin'])
            ->group(base_path($base.'admin.php'));

        // 后台接口
        Route::prefix('api/admin/cmspro/qzyun')
            ->namespace('App\Apps\CmsproQzyun\Controllers\Admin')
            ->middleware(['web', 'auth:admin'])
            ->group(base_path($base.'admin-api.php'));
    }

    protected function loadViews(): void
    {
        $this->loadViewsFrom(
            base_path('app/Apps/CmsproQzyun/Views'),
            'cmspro.qzyun'
        );
    }
}
