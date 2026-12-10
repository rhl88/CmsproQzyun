<?php

use App\Apps\CmsproQzyun\Controllers\Admin\ConnectionController;
use App\Apps\CmsproQzyun\Controllers\Admin\FileController;
use App\Apps\CmsproQzyun\Controllers\Admin\SettingController;
use App\Apps\CmsproQzyun\Controllers\Admin\ShareController;
use App\Apps\CmsproQzyun\Http\Middleware\CheckAdminPermission;
use App\Apps\CmsproQzyun\Http\Middleware\ForceJsonResponse;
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
    Route::post('/files/file', [FileController::class, 'createFile']);
    Route::post('/files/rename', [FileController::class, 'rename']);
    Route::post('/files/move', [FileController::class, 'move']);
    Route::delete('/files', [FileController::class, 'destroy']);
    Route::delete('/files/trash', [FileController::class, 'emptyTrash']);
    Route::post('/files/restore', [FileController::class, 'restore']);
    Route::get('/files/url', [FileController::class, 'url']);
    Route::get('/files/download', [FileController::class, 'download']);
    Route::get('/files/preview', [FileController::class, 'preview']);
    Route::get('/files/thumb', [FileController::class, 'thumb']);
    Route::get('/capacity', [FileController::class, 'capacity']);

    // 分片上传：init 建立云盘会话，chunk 逐片中转，complete 合并并回调
    Route::post('/files/upload/init', [FileController::class, 'uploadInit']);
    Route::post('/files/upload/chunk', [FileController::class, 'uploadChunk']);
    Route::post('/files/upload/complete', [FileController::class, 'uploadComplete']);
    Route::post('/files/upload/abort', [FileController::class, 'uploadAbort']);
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
    Route::delete('/shares/{id}', [ShareController::class, 'destroy'])->where('id', '[A-Za-z0-9]+');
});

// 应用设置
Route::middleware([
    ForceJsonResponse::class,
    CheckAdminPermission::class.':cmspro.qzyun.setting',
])->group(function () {
    Route::get('/settings', [SettingController::class, 'show']);
    Route::put('/settings', [SettingController::class, 'save']);
});
