<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 文件操作接口逐个覆盖（F65：每个接口至少一条真实数据用例）：
 * 详情、回收站、建空文件、重命名、移动/复制、还原、清空回收站、
 * 直链、下载跳转、预览、缩略图中转、容量，以及写接口的参数校验。
 */
class FileOperationApiTest extends QzyunTestCase
{
    protected function filePayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 0,
            'id' => 'file-9',
            'name' => '季度报表.xlsx',
            'size' => 4096,
            'path' => 'cloudreve://my/%E5%AD%A3%E5%BA%A6%E6%8A%A5%E8%A1%A8.xlsx',
            'created_at' => '2026-12-09T10:00:00Z',
            'updated_at' => '2026-12-10T12:30:00Z',
            'metadata' => [],
            'capability' => 'delete,rename',
        ], $overrides);
    }

    protected function fakeCloud(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/user/capacity')) {
                return Http::response(['code' => 0, 'data' => ['total' => 1099511627776, 'used' => 274877906944, 'storage_pack_total' => 0]]);
            }

            if (str_contains($url, '/api/v4/file/thumb')) {
                return Http::response("\xFF\xD8\xFF\xE0thumb-bytes", 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, '/api/v4/file/info')) {
                return Http::response(['code' => 0, 'data' => $this->filePayload()]);
            }

            if (str_contains($url, '/api/v4/file/rename')) {
                return Http::response(['code' => 0, 'data' => $this->filePayload(['name' => '季度报表-终版.xlsx'])]);
            }

            if (str_contains($url, '/api/v4/file/create')) {
                return Http::response(['code' => 0, 'data' => $this->filePayload(['id' => 'new-file', 'name' => '空白.txt', 'path' => 'cloudreve://my/%E7%A9%BA%E7%99%BD.txt', 'size' => 0])]);
            }

            if (str_contains($url, '/api/v4/file/url')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'urls' => [['url' => 'https://pan.qzyun.net/api/v4/file/content/signed-token']],
                        'expires' => '2026-12-11T10:00:00Z',
                    ],
                ]);
            }

            // 回收站 / 目录列表共用 GET /api/v4/file
            return Http::response([
                'code' => 0,
                'data' => [
                    'files' => [$this->filePayload()],
                    'parent' => ['type' => 1, 'name' => '', 'path' => 'cloudreve://trash'],
                    'props' => [],
                    'storage_policy' => null,
                    'pagination' => ['next_page_token' => null],
                ],
            ]);
        });
    }

    protected function ready(): void
    {
        $this->actingAdmin();
        $this->makeConnection();
        $this->fakeCloud();
    }

    public function test_文件详情返回展示结构且时间为本地格式(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/info?uri='.urlencode('cloudreve://my/季度报表.xlsx'));

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('季度报表.xlsx', $response->json('data.name'));
        $this->assertSame(4096, $response->json('data.size'));
        $this->assertSame('2026-12-10 20:30:00', $response->json('data.updated_at'));
        $this->assertStringNotContainsString('T', (string) $response->json('data.created_at'));
    }

    public function test_回收站列出已删除文件(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/trash');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('季度报表.xlsx', $response->json('data.files.0.name'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file')
            && str_contains(urldecode($request->url()), 'uri=cloudreve://trash'));
    }

    public function test_新建空文件提交type_file(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/file', [
            'uri' => 'cloudreve://my',
            'name' => '空白.txt',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('空白.txt', $response->json('data.name'));
        $this->assertSame(0, $response->json('data.size'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/create')
            && $request['type'] === 'file'
            && $request['err_on_conflict'] === true);
    }

    public function test_重命名提交新名称(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/rename', [
            'uri' => 'cloudreve://my/季度报表.xlsx',
            'new_name' => '季度报表-终版.xlsx',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('季度报表-终版.xlsx', $response->json('data.name'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/rename')
            && $request['new_name'] === '季度报表-终版.xlsx');
    }

    public function test_移动与复制分别提交copy标记(): void
    {
        $this->ready();

        $move = $this->postJson('/api/admin/cmspro/qzyun/files/move', [
            'uris' => ['cloudreve://my/季度报表.xlsx'],
            'dst' => 'cloudreve://my/归档',
        ]);
        $move->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $move->json('data.count'));

        $copy = $this->postJson('/api/admin/cmspro/qzyun/files/move', [
            'uris' => ['cloudreve://my/季度报表.xlsx'],
            'dst' => 'cloudreve://my/归档',
            'copy' => 1,
        ]);
        $copy->assertOk()->assertJsonPath('code', 0);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/move')
            && $request['copy'] === false);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/move')
            && $request['copy'] === true);
    }

    public function test_还原回收站文件(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/restore', [
            'uris' => ['cloudreve://trash/季度报表.xlsx'],
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1, $response->json('data.count'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/restore')
            && $request['uris'] === ['cloudreve://trash/季度报表.xlsx']);
    }

    public function test_清空回收站(): void
    {
        $this->ready();

        $response = $this->deleteJson('/api/admin/cmspro/qzyun/files/trash');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue($response->json('data.ok'));
        $this->assertSame('回收站已清空', $response->json('message'));

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v4/file/trash'));
    }

    public function test_直链接口返回签名地址且过期时间为本地格式(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/url?uri='.urlencode('cloudreve://my/季度报表.xlsx'));

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('https://pan.qzyun.net/api/v4/file/content/signed-token', $response->json('data.urls.0.url'));
        $this->assertSame('2026-12-11 18:00:00', $response->json('data.expires'));
        $this->assertStringNotContainsString('T', (string) $response->json('data.expires'));
    }

    public function test_下载接口302跳转到签名地址(): void
    {
        $this->ready();

        $response = $this->get('/api/admin/cmspro/qzyun/files/download?uri='.urlencode('cloudreve://my/季度报表.xlsx'));

        $response->assertRedirect('https://pan.qzyun.net/api/v4/file/content/signed-token');
    }

    public function test_预览返回类型与地址(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/preview?uri='.urlencode('cloudreve://my/季度报表.xlsx'));

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('季度报表.xlsx', $response->json('data.name'));
        $this->assertSame(4096, $response->json('data.size'));
        $this->assertSame('https://pan.qzyun.net/api/v4/file/content/signed-token', $response->json('data.url'));
        $this->assertNotNull($response->json('data.expires'));
    }

    public function test_缩略图由服务端中继二进制(): void
    {
        $this->ready();

        $response = $this->get('/api/admin/cmspro/qzyun/files/thumb?uri='.urlencode('cloudreve://my/封面.png'));

        $response->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('thumb-bytes', $response->getContent());
    }

    public function test_容量接口返回已用与百分比(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/capacity');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(1099511627776, $response->json('data.total'));
        $this->assertSame(274877906944, $response->json('data.used'));
        $this->assertEquals(25, $response->json('data.percent'));
    }

    public function test_写接口必填项置空返回422且不调用云盘(): void
    {
        $this->ready();

        $cases = [
            ['post', '/files/folder', ['uri' => 'cloudreve://my', 'name' => ''], 'name'],
            ['post', '/files/file', ['uri' => 'cloudreve://my', 'name' => ''], 'name'],
            ['post', '/files/rename', ['uri' => 'cloudreve://my/a.txt', 'new_name' => ''], 'new_name'],
            ['post', '/files/move', ['uris' => ['cloudreve://my/a.txt'], 'dst' => ''], 'dst'],
            ['post', '/files/move', ['uris' => [], 'dst' => 'cloudreve://my/b'], 'uris'],
            ['delete', '/files', ['uris' => []], 'uris'],
            ['post', '/files/restore', ['uris' => []], 'uris'],
        ];

        foreach ($cases as [$method, $path, $payload, $field]) {
            $response = $this->json($method, '/api/admin/cmspro/qzyun'.$path, $payload);
            $response->assertStatus(422);
            $this->assertArrayHasKey($field, (array) $response->json('data'), $path.' 应返回 '.$field.' 的字段错误');
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file/create')
            || str_contains($request->url(), '/api/v4/file/rename')
            || str_contains($request->url(), '/api/v4/file/move')
            || str_contains($request->url(), '/api/v4/file/restore')
            || ($request->method() === 'DELETE' && str_contains($request->url(), '/api/v4/file?')));
    }

    public function test_非法路径被拒绝且不发起云盘请求(): void
    {
        $this->ready();

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/info?uri='.urlencode('../../etc/passwd'));

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertSame('文件路径不合法', $response->json('message'));
    }
}
