<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 分享接口：分页列表、创建（云盘返回字符串链接）、取消、连接下拉与参数校验。
 */
class ShareApiTest extends QzyunTestCase
{
    protected function fakeCloud(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/share') && $request->method() === 'GET') {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'shares' => [
                            [
                                'id' => 'sh-1',
                                'name' => '项目资料',
                                'url' => 'https://pan.qzyun.net/s/sh-1',
                                'visited' => 12,
                                'password_protected' => true,
                                'password' => 'abcd',
                                'source_type' => 1,
                                'created_at' => '2026-12-10T08:00:00Z',
                                'expired' => false,
                                'size' => 2048,
                            ],
                            [
                                'id' => 'sh-2',
                                'name' => '季度报表.xlsx',
                                'url' => 'https://pan.qzyun.net/s/sh-2',
                                'visited' => 0,
                                'password_protected' => false,
                                'password' => '',
                                'source_type' => 0,
                                'created_at' => '2026-12-11T01:00:00Z',
                                'expired' => false,
                                'size' => 4096,
                            ],
                        ],
                        'pagination' => ['total' => 37, 'page' => 2, 'page_size' => 10, 'is_cursor' => true, 'next_page_token' => 'cursor-2'],
                    ],
                ]);
            }

            if (str_contains($url, '/api/v4/share') && $request->method() === 'PUT') {
                // Cloudreve v4 分享接口 data 直接是链接字符串
                return Http::response(['code' => 0, 'data' => 'https://pan.qzyun.net/s/Abc123xyz']);
            }

            if (str_contains($url, '/api/v4/share') && $request->method() === 'DELETE') {
                return Http::response(['code' => 0, 'data' => []]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });
    }

    protected function ready(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();
    }

    public function test_分享列表按per_page分页并返回total(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/shares?page=2&per_page=10');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(37, $response->json('data.total'));
        $this->assertSame(2, $response->json('data.current_page'));
        $this->assertSame(10, $response->json('data.per_page'));
        $this->assertCount(2, $response->json('data.items'));
        $this->assertSame('项目资料', $response->json('data.items.0.name'));
        $this->assertTrue($response->json('data.items.0.password_protected'));
        $this->assertSame('2026-12-10 16:00:00', $response->json('data.items.0.created_at'));
        // 游标分页：有下一页时下发 token，前端据此「加载更多」
        $this->assertTrue($response->json('data.has_more'));
        $this->assertSame('cursor-2', $response->json('data.next_page_token'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/share')
            && str_contains($request->url(), 'page=2')
            && str_contains($request->url(), 'page_size=10'));
    }

    public function test_分享列表每页条数下限被抬到10(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/shares?page=1&per_page=3');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(10, $response->json('data.per_page'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/share')
            && str_contains($request->url(), 'page_size=10'));
    }

    public function test_分享页连接下拉只暴露id与名称(): void
    {
        $this->actingAdmin();
        $this->makeConnection(['name' => '存储节点1']);

        $response = $this->getJson('/api/admin/cmspro/qzyun/shares/connections');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('存储节点1', $response->json('data.0.name'));
        $this->assertArrayNotHasKey('password', $response->json('data.0'));
        $this->assertArrayNotHasKey('email', $response->json('data.0'));
    }

    public function test_创建分享从返回链接里解析分享ID(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/shares', [
            'uri' => 'cloudreve://my/项目资料',
            'is_private' => 1,
            'password' => 'abcd',
            'expire_days' => 7,
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('Abc123xyz', $response->json('data.id'));
        $this->assertSame('https://pan.qzyun.net/s/Abc123xyz', $response->json('data.url'));

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v4/share')
            && $request['uri'] === 'cloudreve://my/项目资料'
            && $request['password'] === 'abcd'
            && $request['expire'] === 7 * 86400);
    }

    public function test_取消分享调用云盘删除(): void
    {
        $this->ready();

        $response = $this->deleteJson('/api/admin/cmspro/qzyun/shares/sh-1');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('sh-1', $response->json('data.id'));

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v4/share/sh-1'));
    }

    public function test_创建分享缺少路径返回422(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/shares', ['password' => 'abcd']);

        $response->assertStatus(422);
        $this->assertArrayHasKey('uri', (array) $response->json('data'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
    }

    public function test_创建分享非法路径被拒绝(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/shares', ['uri' => 'https://evil.example.com/x']);

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertSame('文件路径不合法', $response->json('message'));
    }
}
