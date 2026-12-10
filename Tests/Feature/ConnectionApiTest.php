<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Models\Connection;
use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 账号管理接口：保存凭据、模拟登录、令牌维护与权限边界。
 */
class ConnectionApiTest extends QzyunTestCase
{
    public function test_新增连接保存加密密码并完成模拟登录(): void
    {
        $this->actingAdmin();

        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token' => Http::response($this->loginPayload()),
        ]);

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '全栈云盘主账号',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'owner@example.com',
            'password' => 'Secret#2026',
            'root_uri' => 'cloudreve://my',
            'status' => 1,
            'sort' => 0,
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertNull($response->json('data.login_error'));

        $connection = Connection::query()->firstOrFail();
        $this->assertSame('全栈云盘主账号', $connection->name);
        $this->assertSame('new-access-token', $connection->access_token);
        $this->assertSame('Secret#2026', $connection->password);
        $this->assertNotNull($connection->last_login_at);
        $this->assertNull($connection->last_error);

        // 数据库落库的是密文，不是明文
        $raw = (string) DB::table('app_cmspro_qzyun_connections')->value('password');
        $this->assertNotSame('Secret#2026', $raw);
        $this->assertStringContainsString('eyJpdiI', $raw);
    }

    public function test_登录失败仍然保存连接并记录失败原因(): void
    {
        $this->actingAdmin();

        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token' => Http::response([
                'code' => 40069,
                'msg' => 'Incorrect password',
            ], 200),
        ]);

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '错误密码账号',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'owner@example.com',
            'password' => 'wrong-password',
            'status' => 1,
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('账号或密码错误', $response->json('data.login_error'));

        $connection = Connection::query()->firstOrFail();
        $this->assertSame('账号或密码错误', $connection->last_error);
        $this->assertNull($connection->access_token);
    }

    public function test_列表密码掩码且单条详情回填明文(): void
    {
        $this->actingAdmin();
        $connection = $this->makeConnection(['password' => 'plain-secret']);

        $response = $this->getJson('/api/admin/cmspro/qzyun/connections');

        $response->assertOk()->assertJsonPath('code', 0);
        // 列表不再整表下发明文口令
        $this->assertSame('••••••', $response->json('data.items.0.password'));
        $this->assertTrue($response->json('data.items.0.has_password'));
        $this->assertArrayNotHasKey('refresh_token', $response->json('data.items.0'));
        $this->assertArrayNotHasKey('access_token', $response->json('data.items.0'));
        $this->assertSame(1, $response->json('data.total'));

        // 编辑弹窗按单条详情取明文回填
        $detail = $this->getJson('/api/admin/cmspro/qzyun/connections/'.$connection->id);
        $detail->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('plain-secret', $detail->json('data.password'));
    }

    public function test_表单参数测试登录失败返回云盘业务码(): void
    {
        $this->actingAdmin();

        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token' => Http::response([
                'code' => 40069,
                'msg' => 'Incorrect password',
            ], 200),
        ]);

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections/test', [
            'name' => '临时测试',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'owner@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertOk()->assertJsonPath('code', 40069);
        $this->assertSame(0, Connection::query()->count());
    }

    public function test_编辑时密码留空不覆盖原密码(): void
    {
        $this->actingAdmin();
        $connection = $this->makeConnection(['password' => 'keep-me']);

        $response = $this->putJson('/api/admin/cmspro/qzyun/connections/'.$connection->id, [
            'name' => '改名后的账号',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'tester@example.com',
            'password' => '',
            'root_uri' => 'cloudreve://my',
            'status' => 1,
            'sort' => 3,
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $connection->refresh();
        $this->assertSame('改名后的账号', $connection->name);
        $this->assertSame('keep-me', $connection->password);
        $this->assertSame(3, $connection->sort);
    }

    public function test_未登录访问接口返回401(): void
    {
        $this->getJson('/api/admin/cmspro/qzyun/connections')->assertStatus(401);
    }

    public function test_站点地址自动补协议并支持同站点多账号(): void
    {
        $this->actingAdmin();

        Http::fake([
            'https://pan1.example.com/api/v4/session/token' => Http::response($this->loginPayload('token-a')),
        ]);

        $first = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '存储节点1',
            'base_url' => 'pan1.example.com/',
            'email' => 'node1@example.com',
            'password' => 'pass-1',
            'status' => 1,
        ]);
        $first->assertOk()->assertJsonPath('code', 0);

        $second = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '存储节点2',
            'base_url' => 'pan1.example.com',
            'email' => 'node2@example.com',
            'password' => 'pass-2',
            'status' => 1,
        ]);
        $second->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(2, Connection::query()->count());
        $this->assertSame(
            ['https://pan1.example.com', 'https://pan1.example.com'],
            Connection::query()->orderBy('id')->pluck('base_url')->all()
        );
        // 同一站点两个账号各自持有自己的令牌，互不覆盖
        $this->assertSame('token-a', Connection::query()->orderBy('id')->first()->access_token);
    }

    public function test_站点清单按站点聚合并支持按站点筛选(): void
    {
        $this->actingAdmin();
        $this->makeConnection(['name' => '云盘A-账号1', 'base_url' => 'https://pan.qzyun.net', 'email' => 'a@example.com']);
        $this->makeConnection(['name' => '云盘A-账号2', 'base_url' => 'https://pan.qzyun.net', 'email' => 'b@example.com']);
        $this->makeConnection(['name' => '云盘B-账号1', 'base_url' => 'https://pan.cdn.ad', 'email' => 'c@example.com']);

        $sites = $this->getJson('/api/admin/cmspro/qzyun/connections/sites');
        $sites->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(2, count($sites->json('data')));
        $this->assertSame('https://pan.cdn.ad', $sites->json('data.0.base_url'));
        $this->assertSame(2, $sites->json('data.1.total'));

        $filtered = $this->getJson('/api/admin/cmspro/qzyun/connections?base_url='.urlencode('https://pan.cdn.ad'));
        $filtered->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $filtered->json('data.total'));
        $this->assertSame('云盘B-账号1', $filtered->json('data.items.0.name'));
    }

    public function test_用已存凭据重新登录并回写登录时间(): void
    {
        $this->actingAdmin();
        $connection = $this->makeConnection(['password' => 'Secret#2026', 'access_token' => null, 'last_error' => '旧错误']);

        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token' => Http::response($this->loginPayload('refreshed-token')),
            'https://pan.qzyun.net/api/v4/site/config/basic' => Http::response([
                'code' => 0,
                'data' => ['title' => '全栈云盘', 'themes' => 'https://pan.qzyun.net/themes/'],
            ]),
        ]);

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections/'.$connection->id.'/test');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('全栈云盘', $response->json('data.title'));
        $this->assertSame('全栈用户', $response->json('data.user.nickname'));

        $connection->refresh();
        $this->assertNotNull($connection->last_login_at);
        $this->assertNull($connection->last_error);
    }

    public function test_未保存密码的连接重新登录返回可读错误(): void
    {
        $this->actingAdmin();
        $connection = $this->makeConnection(['password' => '']);

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections/'.$connection->id.'/test');

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertStringContainsString('未保存密码', (string) $response->json('message'));
    }

    public function test_删除连接只删本地记录(): void
    {
        $this->actingAdmin();
        $connection = $this->makeConnection();

        $response = $this->deleteJson('/api/admin/cmspro/qzyun/connections/'.$connection->id);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(0, Connection::query()->count());
    }

    public function test_单条详情不存在时返回业务错误而不是404页面(): void
    {
        $this->actingAdmin();

        $response = $this->getJson('/api/admin/cmspro/qzyun/connections/99999');

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertSame('连接不存在或已被删除', $response->json('message'));
    }

    public function test_新增连接必填项置空返回422且不落库(): void
    {
        $this->actingAdmin();

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '',
            'base_url' => '',
            'email' => '',
            'password' => '',
        ]);

        $response->assertStatus(422);
        $errors = (array) $response->json('data');
        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('base_url', $errors);
        $this->assertArrayHasKey('email', $errors);
        $this->assertSame(0, Connection::query()->count());
    }
}

