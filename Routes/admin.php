<?php

use App\Apps\CmsproQzyun\Controllers\Admin\ConnectionController;
use App\Apps\CmsproQzyun\Controllers\Admin\FileController;
use App\Apps\CmsproQzyun\Controllers\Admin\SettingController;
use App\Apps\CmsproQzyun\Controllers\Admin\ShareController;
use Illuminate\Support\Facades\Route;

// 后台视图页面（由菜单 iframe 加载）
Route::get('/files', [FileController::class, 'index'])->name('admin.cmspro.qzyun.files');
Route::get('/connections', [ConnectionController::class, 'index'])->name('admin.cmspro.qzyun.connections');
Route::get('/shares', [ShareController::class, 'index'])->name('admin.cmspro.qzyun.shares');
Route::get('/settings', [SettingController::class, 'index'])->name('admin.cmspro.qzyun.settings');
