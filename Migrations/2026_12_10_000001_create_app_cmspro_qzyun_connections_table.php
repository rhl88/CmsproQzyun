<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_qzyun_connections')) {
            return;
        }

        Schema::create('app_cmspro_qzyun_connections', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('name', 100)->comment('连接显示名称');
            $table->string('base_url', 255)->default('https://pan.qzyun.net')->comment('云盘站点地址，如 https://pan.qzyun.net');
            $table->string('email', 190)->default('')->comment('登录邮箱');
            $table->text('password')->nullable()->comment('登录密码，AES 加密存储（APP_KEY 绑定）');
            $table->string('root_uri', 255)->default('cloudreve://my')->comment('根目录 URI，默认个人空间');
            $table->string('access_token', 2000)->nullable()->comment('访问令牌缓存，过期自动刷新');
            $table->string('refresh_token', 2000)->nullable()->comment('刷新令牌，AES 加密存储');
            $table->timestamp('token_expires_at')->nullable()->comment('访问令牌过期时间');
            $table->timestamp('last_login_at')->nullable()->comment('最近一次登录成功时间');
            $table->string('last_error', 500)->nullable()->comment('最近一次登录失败原因');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态：0-禁用 1-启用');
            $table->integer('sort')->default(0)->comment('排序值，越小越靠前');
            $table->string('remark', 500)->nullable()->comment('备注说明');
            $table->timestamp('create_time')->nullable()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->comment('更新时间');

            $table->index('status', 'idx_status');
            $table->index('sort', 'idx_sort');
            $table->index('base_url', 'idx_base_url');
        });

        // 表备注为 MySQL 专用语法，SQLite（测试环境）不支持，按驱动判断避免迁移中断
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `app_cmspro_qzyun_connections` COMMENT '全栈云盘应用-账号连接表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_qzyun_connections');
    }
};
