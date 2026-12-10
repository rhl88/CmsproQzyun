<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 升级补丁（1.0.0 → 1.0.1）：
 * 1. settings 表补 status 基础字段；
 * 2. settings 表 key 改名为 item_key，避开 MySQL 保留字；
 * 3. connections 表补 base_url 索引。
 *
 * 全部操作带存在性判断，可重复执行；已是最新结构的库直接跳过。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_qzyun_settings')) {
            if (! Schema::hasColumn('app_cmspro_qzyun_settings', 'status')) {
                Schema::table('app_cmspro_qzyun_settings', function (Blueprint $table) {
                    $table->unsignedTinyInteger('status')
                        ->default(1)
                        ->comment('状态：0-禁用 1-启用')
                        ->after('value');
                });
            }

            if (Schema::hasColumn('app_cmspro_qzyun_settings', 'key')
                && ! Schema::hasColumn('app_cmspro_qzyun_settings', 'item_key')) {
                Schema::table('app_cmspro_qzyun_settings', function (Blueprint $table) {
                    $table->renameColumn('key', 'item_key');
                });
            }
        }

        if (Schema::hasTable('app_cmspro_qzyun_connections')) {
            $indexes = collect(Schema::getIndexes('app_cmspro_qzyun_connections'))
                ->pluck('name')
                ->all();

            if (! in_array('idx_base_url', $indexes, true)) {
                Schema::table('app_cmspro_qzyun_connections', function (Blueprint $table) {
                    $table->index('base_url', 'idx_base_url');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('app_cmspro_qzyun_connections')) {
            $indexes = collect(Schema::getIndexes('app_cmspro_qzyun_connections'))
                ->pluck('name')
                ->all();

            if (in_array('idx_base_url', $indexes, true)) {
                Schema::table('app_cmspro_qzyun_connections', function (Blueprint $table) {
                    $table->dropIndex('idx_base_url');
                });
            }
        }

        if (Schema::hasTable('app_cmspro_qzyun_settings')) {
            if (Schema::hasColumn('app_cmspro_qzyun_settings', 'item_key')
                && ! Schema::hasColumn('app_cmspro_qzyun_settings', 'key')) {
                Schema::table('app_cmspro_qzyun_settings', function (Blueprint $table) {
                    $table->renameColumn('item_key', 'key');
                });
            }

            if (Schema::hasColumn('app_cmspro_qzyun_settings', 'status')) {
                Schema::table('app_cmspro_qzyun_settings', function (Blueprint $table) {
                    $table->dropColumn('status');
                });
            }
        }
    }
};
