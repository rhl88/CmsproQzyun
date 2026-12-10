<?php

namespace App\Apps\CmsproQzyun\Tests;

use App\Apps\CmsproQzyun\Models\Connection;
use App\Enums\Status;
use App\Models\AdminRole;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 全栈云盘应用 · 测试基类
 *
 * 说明：
 * 1. 直接执行应用 Migrations 目录下的迁移文件（含 1.0.1 升级补丁），保证 SQLite 内存库与
 *    生产 MySQL 走同一套结构定义，避免「手工建表掩盖迁移缺陷」；
 * 2. 应用 ServiceProvider 仅对已安装应用注册，测试环境需手动注册以加载路由与视图命名空间。
 */
abstract class QzyunTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateApp();
        $this->registerQzyunProvider();
    }

    /**
     * 按文件名顺序执行应用迁移，迁移自身带存在性判断可重复执行。
     */
    protected function migrateApp(): void
    {
        $files = glob(dirname(__DIR__).'/Migrations/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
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
