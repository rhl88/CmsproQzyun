<?php

use App\Apps\CmsproQzyun\Controllers\Admin\ConnectionController;
use App\Apps\CmsproQzyun\Controllers\Admin\FileController;
use App\Apps\CmsproQzyun\Controllers\Admin\SettingController;
use App\Apps\CmsproQzyun\Controllers\Admin\ShareController;
use App\Apps\CmsproQzyun\Controllers\Admin\UploadController;
use App\Apps\CmsproQzyun\Http\Middleware\CheckAdminPermission;
use App\Apps\CmsproQzyun\Http\Middleware\ForceJsonResponse;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Route;

// 文件管理：浏览、目录操作、上传、下载、回收站
Route::middleware([
    ForceJsonResponse::class,
    CheckAdminPermission::class.':cmspro.qzyun.manage',
])->group(function () {
    Route::get('/files', [FileController::class, 'browse']);
    Route::get('/files/connections', [FileController::class, 'connections']);
    Route::get('/files/info', [FileController::class, 'info']);
    Route::get('/files/trash', [FileController::class, 'trash']);
    Route::post('/files/folder', [FileController::class, 'createFolder']);
    Route::post('/files/folder/ensure', [FileController::class, 'ensureFolder']);
    Route::post('/files/file', [FileController::class, 'createFile']);
    Route::post('/files/rename', [FileController::class, 'rename']);
    Route::post('/files/move', [FileController::class, 'move']);
    Route::delete('/files', [FileController::class, 'destroy']);
    Route::delete('/files/lock', [FileController::class, 'unlock']);
    Route::delete('/files/trash', [FileController::class, 'emptyTrash']);
    Route::post('/files/restore', [FileController::class, 'restore']);
    Route::get('/files/url', [FileController::class, 'url']);
    Route::get('/files/download', [FileController::class, 'download']);
    Route::get('/files/preview', [FileController::class, 'preview']);
    Route::get('/files/thumb', [FileController::class, 'thumb']);
    Route::get('/capacity', [FileController::class, 'capacity']);

    // 直链：获取 / 列表 / 删除（网页端「获取直链」「管理直链」）
    Route::get('/files/direct-links', [FileController::class, 'directLinks']);
    Route::post('/files/direct-links', [FileController::class, 'createDirectLink']);
    Route::delete('/files/direct-links/{id}', [FileController::class, 'deleteDirectLink'])->where('id', '[A-Za-z0-9_-]+');

    // 标签、自定义图标、重置缩略图
    Route::post('/files/metadata', [FileController::class, 'metadata']);

    // 版本管理
    Route::get('/files/versions', [FileController::class, 'versions']);
    Route::post('/files/versions/current', [FileController::class, 'setVersion']);
    Route::delete('/files/versions', [FileController::class, 'deleteVersion']);

    // 活动记录
    Route::get('/files/activities', [FileController::class, 'activities']);

    // 分片上传：init 建立云盘会话，chunk 逐片中转，complete 合并并回调
    Route::post('/files/upload/init', [UploadController::class, 'init']);
    Route::post('/files/upload/chunk', [UploadController::class, 'chunk']);
    Route::post('/files/upload/complete', [UploadController::class, 'complete']);
    Route::post('/files/upload/abort', [UploadController::class, 'abort']);
});

// 账号管理：站点地址 + 登录邮箱 + 登录密码
Route::middleware([
    ForceJsonResponse::class,
    CheckAdminPermission::class.':cmspro.qzyun.connection',
])->group(function () {
    Route::post('/connections/test', [ConnectionController::class, 'testParams']);
    Route::get('/connections', [ConnectionController::class, 'list']);
    Route::get('/connections/sites', [ConnectionController::class, 'sites']);
    Route::post('/connections', [ConnectionController::class, 'store']);
    Route::get('/connections/{id}', [ConnectionController::class, 'show'])->whereNumber('id');
    Route::put('/connections/{id}', [ConnectionController::class, 'update'])->whereNumber('id');
    Route::delete('/connections/{id}', [ConnectionController::class, 'destroy'])->whereNumber('id');
    Route::post('/connections/{id}/test', [ConnectionController::class, 'test'])->whereNumber('id');
});

// 分享管理
Route::middleware([
    ForceJsonResponse::class,
    CheckAdminPermission::class.':cmspro.qzyun.share',
])->group(function () {
    Route::get('/shares', [ShareController::class, 'list']);
    Route::get('/shares/connections', [ShareController::class, 'connections']);
    Route::post('/shares', [ShareController::class, 'store']);
    Route::delete('/shares/{id}', [ShareController::class, 'destroy'])->where('id', '[A-Za-z0-9_-]+');
});

// 应用设置
Route::middleware([
    ForceJsonResponse::class,
    CheckAdminPermission::class.':cmspro.qzyun.setting',
])->group(function () {
    Route::get('/settings', [SettingController::class, 'show']);
    Route::put('/settings', [SettingController::class, 'save']);

    // 其余方法显式返回 JSON 错误，避免落到框架 500 调试页
    Route::match(['post', 'patch'], '/settings', function () {
        return ApiResponse::error(40001, '设置接口仅支持 GET（读取）与 PUT（保存）');
    });
});
