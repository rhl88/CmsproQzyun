<?php

namespace App\Apps\CmsproQzyun;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 安装 / 卸载 / 升级：直接执行应用迁移并维护 migrations 表记录。
 *
 * 系统自动迁移在部分环境可能因路径解析失败未执行，这里做兜底，
 * 卸载时按迁移文件的 down() 回滚，保证可逆。
 */
class Install
{
    public function install(): void
    {
        $this->runMigrations();
    }

    public function uninstall(): void
    {
        $this->rollbackMigrations();
    }

    public function upgrade(string $fromVersion, string $toVersion): void
    {
        $this->runMigrations();
    }

    protected function runMigrations(): void
    {
        foreach (glob(__DIR__.'/Migrations/*.php') as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);

            if (DB::table('migrations')->where('migration', $name)->exists()) {
                continue;
            }

            $migration = require $file;
            if (! method_exists($migration, 'up')) {
                continue;
            }

            try {
                $migration->up();
                DB::table('migrations')->insert([
                    'migration' => $name,
                    'batch' => (int) DB::table('migrations')->max('batch') + 1,
                ]);
            } catch (\Throwable $e) {
                Log::error('全栈云盘应用迁移执行失败', [
                    'app' => 'cmspro.qzyun',
                    'file' => basename($file),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function rollbackMigrations(): void
    {
        foreach (array_reverse(glob(__DIR__.'/Migrations/*.php')) as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);

            if (! DB::table('migrations')->where('migration', $name)->exists()) {
                continue;
            }

            $migration = require $file;
            if (! method_exists($migration, 'down')) {
                continue;
            }

            try {
                $migration->down();
                DB::table('migrations')->where('migration', $name)->delete();
            } catch (\Throwable $e) {
                Log::error('全栈云盘应用迁移回滚失败', [
                    'app' => 'cmspro.qzyun',
                    'file' => basename($file),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
