<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_qzyun_settings')) {
            return;
        }

        Schema::create('app_cmspro_qzyun_settings', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('key', 100)->comment('配置键，如 default_view');
            $table->text('value')->nullable()->comment('配置值，统一以字符串存储');
            $table->timestamp('create_time')->nullable()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->comment('更新时间');

            $table->unique('key', 'uniq_key');
        });

        DB::statement("ALTER TABLE `app_cmspro_qzyun_settings` COMMENT '全栈云盘应用-设置表'");
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_qzyun_settings');
    }
};
