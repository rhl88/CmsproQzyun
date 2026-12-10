<?php

namespace App\Apps\CmsproQzyun\Tests;

use App\Apps\CmsproQzyun\Models\Connection;
use App\Enums\Status;
use App\Models\AdminRole;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 全栈云盘应用 · 测试基类
 *
 * 说明：
 * 1. 应用迁移含 MySQL 专用 ALTER TABLE ... COMMENT，SQLite 无法执行，按迁移定义手工建表；
 * 2. 应用 ServiceProvider 仅对已安装应用注册，测试环境需手动注册以加载路由与视图命名空间。
 */
abstract class QzyunTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->registerQzyunProvider();
    }

    protected function createTables(): void
    {
        if (! Schema::hasTable('app_cmspro_qzyun_connections')) {
            Schema::create('app_cmspro_qzyun_connections', function ($table) {
                $table->bigIncrements('id');
                $table->string('name', 100);
                $table->string('base_url', 255)->default('https://pan.qzyun.net');
                $table->string('email', 190)->default('');
                $table->text('password')->nullable();
                $table->string('root_uri', 255)->default('cloudreve://my');
                $table->string('access_token', 2000)->nullable();
                $table->string('refresh_token', 2000)->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->timestamp('last_login_at')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->unsignedTinyInteger('status')->default(1);
                $table->integer('sort')->default(0);
                $table->string('remark', 500)->nullable();
                $table->timestamp('create_time')->nullable();
                $table->timestamp('update_time')->nullable();
            });
        }

        if (! Schema::hasTable('app_cmspro_qzyun_settings')) {
            Schema::create('app_cmspro_qzyun_settings', function ($table) {
                $table->bigIncrements('id');
                $table->string('key', 100)->unique('uniq_key');
                $table->text('value')->nullable();
                $table->timestamp('create_time')->nullable();
                $table->timestamp('update_time')->nullable();
            });
        }
    }

    protected function registerQzyunProvider(): void
    {
        $provider = $this->app->register(\App\Apps\CmsproQzyun\ServiceProvider::class);
        if ($provider && method_exists($provider, 'boot')) {
            $this->app->call([$provider, 'boot']);
        }

        $this->app->make('router')->getRoutes()->refreshNameLookups();
    }

    protected function actingAdmin(): AdminUser
    {
        $admin = AdminUser::create([
            'username' => 'admin_'.uniqid(),
            'password' => bcrypt('123456'),
            'name' => '测试管理员',
            'status' => 1,
        ]);

        $role = AdminRole::firstOrCreate(
            ['code' => 'super_admin'],
            [
                'name' => '超级管理员',
                'description' => '系统内置超级管理员',
                'parent_id' => 0,
                'sort' => 0,
                'status' => Status::ENABLED,
            ]
        );
        $admin->roles()->attach($role->id);

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    /**
     * 建一条带可用令牌的连接，避免测试里为每个接口再伪造登录。
     */
    protected function makeConnection(array $overrides = []): Connection
    {
        return Connection::create(array_merge([
            'name' => '测试云盘',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'tester@example.com',
            'password' => 'secret',
            'root_uri' => 'cloudreve://my',
            'access_token' => 'test-access-token',
            'status' => 1,
            'sort' => 0,
        ], $overrides));
    }

    /**
     * 云盘登录成功响应。
     */
    protected function loginPayload(string $accessToken = 'new-access-token'): array
    {
        return [
            'code' => 0,
            'msg' => '',
            'data' => [
                'user' => [
                    'id' => 'M1VcV',
                    'email' => 'tester@example.com',
                    'nickname' => '全栈用户',
                    'group' => ['name' => 'User-CN'],
                ],
                'token' => [
                    'access_token' => $accessToken,
                    'refresh_token' => 'new-refresh-token',
                    'access_expires' => now()->addHours(2)->format('Y-m-d H:i:s'),
                    'refresh_expires' => now()->addDays(30)->format('Y-m-d H:i:s'),
                ],
            ],
        ];
    }
}
