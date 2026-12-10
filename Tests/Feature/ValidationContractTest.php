<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Models\Connection;
use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 校验契约（F52 / F61 / F62）：
 * 1. 普通 post()（不带 JSON Accept 头）校验失败也必须返回 422 JSON，不得 302；
 * 2. 必填置空被拦截且不落库，更新时原记录不变；
 * 3. 合法空值走默认值（根目录、状态、排序、MIME）。
 */
class ValidationContractTest extends QzyunTestCase
{
    protected function fakeCloud(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/session/token')) {
                return Http::response($this->loginPayload());
            }

            if (str_contains($url, '/api/v4/file/create')) {
                return Http::response(['code' => 0, 'data' => [
                    'type' => 1,
                    'id' => 'dir-1',
                    'name' => '新目录',
                    'path' => 'cloudreve://my/新目录',
                    'size' => 0,
                ]]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });
    }

    public function test_普通表单post校验失败返回422json而不是302(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        // 普通 post()：不带 Accept: application/json，暴露 302 重定向风险
        $response = $this->post('/api/admin/cmspro/qzyun/files/folder', [
            'uri' => 'cloudreve://my',
            'name' => '',
        ]);

        $response->assertStatus(422);
        // 422 属于 4xx，明确不是 302 跳转
        $this->assertGreaterThanOrEqual(400, $response->status());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($body);
        $this->assertSame(40201, $body['code']);
        $this->assertArrayHasKey('name', $body['data']);
        $this->assertSame('请填写文件夹名称', $body['data']['name'][0]);
    }

    public function test_普通表单post非法路径返回可decoded的业务json(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->post('/api/admin/cmspro/qzyun/files/rename', [
            'uri' => '../../etc/passwd',
            'new_name' => 'x.txt',
        ]);

        $response->assertOk();
        $body = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($body);
        $this->assertNotSame(0, $body['code']);
        $this->assertSame('文件路径不合法', $body['message']);
    }

    public function test_新增连接合法空值走默认根目录与排序(): void
    {
        $this->actingAdmin();
        $this->fakeCloud();

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '默认值账号',
            'base_url' => 'pan1.example.com/',
            'email' => 'default@example.com',
            'password' => 'Secret#2026',
            'root_uri' => '',
            'status' => '',
            'sort' => '',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);

        $connection = Connection::query()->firstOrFail();
        $this->assertSame('cloudreve://my', $connection->root_uri);
        $this->assertSame(1, $connection->status);
        $this->assertSame(0, $connection->sort);
        $this->assertSame('https://pan1.example.com', $connection->base_url);
    }

    public function test_新增目录路径为空时落到根目录(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/folder', [
            'uri' => '',
            'name' => '新目录',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/create')
            && $request['uri'] === 'cloudreve://my/'.rawurlencode('新目录'));
    }

    public function test_更新连接必填置空被拦截且原记录不变(): void
    {
        $this->actingAdmin();
        $connection = $this->makeConnection(['name' => '原名称', 'sort' => 2]);

        $response = $this->putJson('/api/admin/cmspro/qzyun/connections/'.$connection->id, [
            'name' => '',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'tester@example.com',
            'password' => '',
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('name', (array) $response->json('data'));

        $connection->refresh();
        $this->assertSame('原名称', $connection->name);
        $this->assertSame(2, $connection->sort);
    }

    public function test_连接状态非法值被拒绝(): void
    {
        $this->actingAdmin();

        $response = $this->postJson('/api/admin/cmspro/qzyun/connections', [
            'name' => '非法状态',
            'base_url' => 'https://pan.qzyun.net',
            'email' => 'bad@example.com',
            'password' => 'Secret#2026',
            'status' => 5,
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('status', (array) $response->json('data'));
        $this->assertSame(0, Connection::query()->count());
    }

    public function test_分享有效期超范围被拒绝(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->postJson('/api/admin/cmspro/qzyun/shares', [
            'uri' => 'cloudreve://my/a.txt',
            'expire_days' => 99999,
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('expire_days', (array) $response->json('data'));

        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v4/share'));
    }

    public function test_分片上传缺任务标识时返回业务错误(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/upload/chunk', ['token' => 'not-exists']);

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertSame('上传任务不存在或已过期，请重新上传', $response->json('message'));
    }

    public function test_文件页账号下拉只暴露必要字段(): void
    {
        $this->actingAdmin();
        $this->makeConnection(['name' => '存储节点1', 'email' => 'node1@example.com']);

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/connections');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('存储节点1', $response->json('data.0.name'));
        $this->assertSame('cloudreve://my', $response->json('data.0.root_uri'));
        $this->assertArrayNotHasKey('password', $response->json('data.0'));
        $this->assertArrayNotHasKey('access_token', $response->json('data.0'));
    }
}
