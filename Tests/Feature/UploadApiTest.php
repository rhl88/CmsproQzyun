<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 分片上传接口：建立会话、逐片中继、合并回调、取消，以及参数校验。
 *
 * 云盘侧全部用 Http::fake 模拟：建会话（PUT /file/upload）→ 预签名分片 PUT →
 * 合并（completeURL）→ 回调（GET /callback/s3/{id}/{secret}）→ 详情（GET /file/info）。
 */
class UploadApiTest extends QzyunTestCase
{
    protected function fakeCloud(): void
    {
        $uploaded = false;

        Http::fake(function (Request $request) use (&$uploaded) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/file/upload') && $request->method() === 'PUT') {
                $uploaded = true;

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'session_id' => 'sess-1',
                        'upload_id' => 'upload-1',
                        'chunk_size' => 4,
                        'upload_urls' => [
                            'https://s3.example.com/bucket/obj?partNumber=1',
                            'https://s3.example.com/bucket/obj?partNumber=2',
                        ],
                        'completeURL' => 'https://s3.example.com/bucket/obj?uploadId=upload-1',
                        'callback_secret' => 'secret-1',
                        'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN', 'type' => 's3'],
                        'uri' => 'cloudreve://my/demo.bin',
                    ],
                ]);
            }

            if (str_contains($url, '/api/v4/file/upload') && $request->method() === 'DELETE') {
                return Http::response(['code' => 0, 'data' => []]);
            }

            // 预签名分片直传 S3
            if (str_contains($url, 's3.example.com/bucket/obj') && $request->method() === 'PUT') {
                return Http::response('', 200, ['ETag' => '"etag-'.(str_contains($url, 'partNumber=2') ? '2' : '1').'"']);
            }

            // 合并分片
            if (str_contains($url, 's3.example.com/bucket/obj?uploadId')) {
                return Http::response('<CompleteMultipartUploadResult/>', 200);
            }

            if (str_contains($url, '/api/v4/callback/s3/')) {
                return Http::response(['code' => 0, 'data' => []]);
            }

            if (str_contains($url, '/api/v4/file/info')) {
                if (! $uploaded) {
                    return Http::response(['code' => 404, 'msg' => 'not found', 'data' => null]);
                }

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'type' => 0,
                        'id' => 'uploaded-1',
                        'name' => 'demo.bin',
                        'size' => 8,
                        'path' => 'cloudreve://my/demo.bin',
                        'created_at' => '2026-12-11T02:00:00Z',
                        'updated_at' => '2026-12-11T02:00:00Z',
                    ],
                ]);
            }

            if (str_contains($url, '/api/v4/file/create')) {
                return Http::response([
                    'code' => 0,
                    'data' => [
                        'type' => 0,
                        'id' => 'empty-1',
                        'name' => 'empty.txt',
                        'size' => 0,
                        'path' => 'cloudreve://my/empty.txt',
                        'created_at' => '2026-12-11T02:00:00Z',
                        'updated_at' => '2026-12-11T02:00:00Z',
                    ],
                ]);
            }

            // 目录列表（UploadService 取存储策略用）
            return Http::response([
                'code' => 0,
                'data' => [
                    'files' => [],
                    'parent' => ['type' => 1, 'path' => 'cloudreve://my'],
                    'props' => [],
                    'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN', 'type' => 's3'],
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

    public function test_零字节文件直接建空文件不建上传会话(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'empty.txt',
            'size' => 0,
            'mime' => 'text/plain',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue($response->json('data.instant'));
        $this->assertSame('empty.txt', $response->json('data.file.name'));

        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v4/file/upload'));
    }

    public function test_分片上传全流程建立会话浏览器直传并合并回调(): void
    {
        $this->ready();

        $init = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'demo.bin',
            'size' => 8,
            'mime' => 'application/octet-stream',
        ]);

        $init->assertOk()->assertJsonPath('code', 0);
        $this->assertFalse($init->json('data.instant'));
        $token = (string) $init->json('data.token');
        $this->assertNotSame('', $token);
        // 直传模式：浏览器的分片大小与云盘分片对齐，直接 PUT 对象存储
        $this->assertSame('direct', $init->json('data.upload_mode'));
        $this->assertSame(4, $init->json('data.client_chunk_size'));
        $this->assertSame(2, $init->json('data.total_chunks'));
        $this->assertCount(2, $init->json('data.part_urls'));

        $complete = $this->postJson('/api/admin/cmspro/qzyun/files/upload/complete', [
            'token' => $token,
            'parts' => [
                ['index' => 0, 'etag' => '"etag-1"'],
                ['index' => 1, 'etag' => '"etag-2"'],
            ],
        ]);
        $complete->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('demo.bin', $complete->json('data.name'));

        // 合并与回调由后台完成，分片字节不经过 PHP
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'uploadId=upload-1')
            && str_contains((string) $request->body(), '<PartNumber>1</PartNumber>')
            && str_contains((string) $request->body(), '<PartNumber>2</PartNumber>')
            && str_contains((string) $request->body(), 'etag-2'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/callback/s3/sess-1/secret-1'));
    }

    public function test_直传模式缺少分片清单时拒绝合并(): void
    {
        $this->ready();

        $init = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'demo.bin',
            'size' => 8,
        ]);
        $token = (string) $init->json('data.token');

        $complete = $this->postJson('/api/admin/cmspro/qzyun/files/upload/complete', ['token' => $token]);

        $complete->assertOk();
        $this->assertNotSame(0, $complete->json('code'));
        $this->assertStringContainsString('上传尚未完成', (string) $complete->json('message'));
    }

    public function test_分片清单不齐时拒绝合并(): void
    {
        $this->ready();

        $init = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'demo.bin',
            'size' => 8,
        ]);
        $token = (string) $init->json('data.token');

        $complete = $this->postJson('/api/admin/cmspro/qzyun/files/upload/complete', [
            'token' => $token,
            'parts' => [['index' => 0, 'etag' => '"etag-1"']],
        ]);

        $complete->assertOk();
        $this->assertNotSame(0, $complete->json('code'));
        $this->assertStringContainsString('分片数量不一致', (string) $complete->json('message'));
    }

    public function test_取消上传通知云盘并丢弃会话(): void
    {
        $this->ready();

        $init = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'demo.bin',
            'size' => 8,
        ]);
        $token = (string) $init->json('data.token');

        $abort = $this->postJson('/api/admin/cmspro/qzyun/files/upload/abort', ['token' => $token]);
        $abort->assertOk()->assertJsonPath('code', 0);
        $this->assertTrue($abort->json('data.ok'));

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v4/file/upload'));

        // 会话已丢弃，再合并会提示过期
        $again = $this->postJson('/api/admin/cmspro/qzyun/files/upload/complete', ['token' => $token]);
        $again->assertOk();
        $this->assertNotSame(0, $again->json('code'));
        $this->assertStringContainsString('上传任务不存在或已过期', (string) $again->json('message'));
    }

    public function test_上传接口参数缺失返回422(): void
    {
        $this->ready();

        $init = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', ['uri' => 'cloudreve://my']);
        $init->assertStatus(422);
        $this->assertArrayHasKey('name', (array) $init->json('data'));

        $chunk = $this->postJson('/api/admin/cmspro/qzyun/files/upload/chunk', []);
        $chunk->assertStatus(422);

        $complete = $this->postJson('/api/admin/cmspro/qzyun/files/upload/complete', []);
        $complete->assertStatus(422);

        $abort = $this->postJson('/api/admin/cmspro/qzyun/files/upload/abort', []);
        $abort->assertStatus(422);
    }

    public function test_超过单文件上限被拒绝(): void
    {
        $this->ready();

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'big.iso',
            'size' => 10240 * 1024 * 1024 + 1,
        ]);

        $response->assertOk();
        $this->assertNotSame(0, $response->json('code'));
        $this->assertStringContainsString('单文件上传上限', (string) $response->json('message'));
    }
}
