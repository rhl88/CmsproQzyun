<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 文件接口：目录浏览、新建目录、删除与未配置连接的错误口径。
 */
class FileApiTest extends QzyunTestCase
{
    protected function fakeCloud(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/user/capacity')) {
                return Http::response([
                    'code' => 0,
                    'data' => ['total' => 1099511627776, 'used' => 13421772800, 'storage_pack_total' => 0],
                ]);
            }

            if (str_contains($url, '/api/v4/file/create')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'type' => 1,
                        'id' => 'new-folder',
                        'name' => '新目录',
                        'path' => 'cloudreve://my/新目录',
                        'size' => 0,
                        'created_at' => '2026-12-10T02:00:00Z',
                        'updated_at' => '2026-12-10T02:00:00Z',
                    ],
                ]);
            }

            if (str_starts_with($request->method(), 'DELETE') && str_contains($url, '/api/v4/file')) {
                return Http::response(['code' => 0, 'data' => ['deleted' => 1]]);
            }

            if (str_contains($url, '/api/v4/file')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'files' => [
                            [
                                'type' => 1,
                                'id' => 'dir-1',
                                'name' => '文档',
                                'size' => 0,
                                'path' => 'cloudreve://my/文档',
                                'created_at' => '2026-12-09T10:00:00Z',
                                'updated_at' => '2026-12-09T11:00:00Z',
                            ],
                            [
                                'type' => 0,
                                'id' => 'file-1',
                                'name' => '报告 v2.pdf',
                                'size' => 204800,
                                'path' => 'cloudreve://my/报告 v2.pdf',
                                'created_at' => '2026-12-09T10:00:00Z',
                                'updated_at' => '2026-12-09T11:00:00Z',
                            ],
                        ],
                        'parent' => ['type' => 1, 'name' => '', 'path' => 'cloudreve://my'],
                        'props' => ['max_page_size' => 2000, 'order_by_options' => ['name', 'size']],
                        'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN', 'type' => 's3', 'max_size' => 10737418240],
                        'pagination' => ['next_page_token' => null],
                    ],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });
    }

    public function test_目录浏览返回结构化文件并格式化时间(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files?uri=cloudreve://my');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('cloudreve://my', $response->json('data.uri'));
        $this->assertTrue($response->json('data.files.0.is_dir'));
        $this->assertSame('报告 v2.pdf', $response->json('data.files.1.name'));
        $this->assertSame(204800, $response->json('data.files.1.size'));
        $this->assertSame('pdf', $response->json('data.files.1.preview_kind'));
        $this->assertSame('2026-12-09 19:00:00', $response->json('data.files.1.updated_at'));
        $this->assertStringNotContainsString('T', (string) $response->json('data.files.1.updated_at'));
        $this->assertSame('QJcj', $response->json('data.storage_policy.id'));
        $this->assertGreaterThan(0, $response->json('data.capacity.percent'));
    }

    public function test_新建目录按云盘约定提交并返回新目录(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/folder', [
            'uri' => 'cloudreve://my',
            'name' => '新目录',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue($response->json('data.is_dir'));
        $this->assertSame('新目录', $response->json('data.name'));

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST' || ! str_contains($request->url(), '/api/v4/file/create')) {
                return false;
            }

            return $request['type'] === 'folder'
                && $request['uri'] === 'cloudreve://my/%E6%96%B0%E7%9B%AE%E5%BD%95'
                && $request['err_on_conflict'] === true;
        });
    }

    public function test_删除默认走软删除(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();

        $response = $this->deleteJson('/api/admin/cmspro/qzyun/files', [
            'uris' => ['cloudreve://my/%E6%8A%A5%E5%91%8A%20v2.pdf'],
        ]);

        $response->assertOk()->assertJsonPath('code', 0);

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'DELETE' || ! str_contains($request->url(), '/api/v4/file')) {
                return false;
            }

            return $request['uris'] === ['cloudreve://my/%E6%8A%A5%E5%91%8A%20v2.pdf']
                && $request['skip_soft_delete'] === false;
        });
    }

    public function test_未配置连接时返回可读错误而不是500(): void
    {
        $this->actingAdmin();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files?uri=cloudreve://my');

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertStringContainsString('尚未配置云盘账号', (string) $response->json('message'));
    }
}
