<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Tests\QzyunTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 1.1.0 新增能力：直链、标签/图标、版本、活动记录、覆盖上传、目录补齐、模板新建文件、分类视图。
 */
class FileEnhancementApiTest extends QzyunTestCase
{
    private function baseFile(array $metadata = []): array
    {
        return [
            'type' => 0,
            'id' => 'file-1',
            'name' => 'note.md',
            'size' => 12,
            'path' => 'cloudreve://my/note.md',
            'metadata' => $metadata,
            'primary_entity' => 'ent-1',
            'created_at' => '2026-12-10T02:00:00Z',
            'updated_at' => '2026-12-10T03:00:00Z',
        ];
    }

    public function test_获取直链返回可访问链接(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($request->method() === 'PUT' && str_contains($url, '/api/v4/file/source')) {
                return Http::response(['code' => 0, 'data' => [
                    ['link' => 'https://pan.qzyun.net/f/A4JnTe/note.md', 'file_url' => 'cloudreve://my/note.md'],
                ]]);
            }

            if (str_contains($url, '/api/v4/file/info')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile() + [
                    'extended_info' => [
                        'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN'],
                        'entities' => [
                            ['id' => 'ent-1', 'size' => 12, 'created_at' => '2026-12-10T02:00:00Z', 'created_by' => ['nickname' => '715287']],
                        ],
                        'direct_links' => [
                            ['id' => 'A4JnTe', 'url' => 'https://pan.qzyun.net/f/A4JnTe/note.md', 'downloaded' => 3, 'created_at' => '2026-12-10T04:00:00Z'],
                        ],
                    ],
                ]]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/direct-links', [
            'uri' => 'cloudreve://my/note.md',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('https://pan.qzyun.net/f/A4JnTe/note.md', $response->json('data.links.0.url'));
        $this->assertSame(3, $response->json('data.links.0.downloaded'));
        $this->assertSame('2026-12-10 12:00:00', $response->json('data.links.0.created_at'));

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v4/file/source')
            && $request['uris'] === ['cloudreve://my/note.md']);
    }

    public function test_删除锁定文件返回token并可解除占用(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($request->method() === 'DELETE' && str_contains($url, '/api/v4/file/lock')) {
                return Http::response(['code' => 0, 'data' => []]);
            }

            if ($request->method() === 'DELETE' && str_ends_with($url, '/api/v4/file')) {
                return Http::response([
                    'code' => 40073,
                    'msg' => '文件正在上传或锁定中，请稍后重试',
                    'data' => [[
                        'path' => 'cloudreve://my/locked.txt',
                        'token' => 'lock-token-1',
                        'owner' => ['application' => ['type' => 'upload']],
                        'type' => 0,
                    ]],
                ]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $failed = $this->deleteJson('/api/admin/cmspro/qzyun/files', [
            'uris' => ['cloudreve://my/locked.txt'],
            'hard' => 1,
        ]);

        $failed->assertOk()
            ->assertJsonPath('code', 40073)
            ->assertJsonPath('data.0.token', 'lock-token-1')
            ->assertJsonPath('data.0.owner.application.type', 'upload');

        $unlocked = $this->deleteJson('/api/admin/cmspro/qzyun/files/lock', [
            'tokens' => ['lock-token-1'],
        ]);

        $unlocked->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.count', 1);

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v4/file/lock')
            && $request['tokens'] === ['lock-token-1']);
    }

    public function test_删除直链调用云盘删除接口(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(fn () => Http::response(['code' => 0, 'data' => []]));

        $response = $this->deleteJson('/api/admin/cmspro/qzyun/files/direct-links/A4JnTe');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('A4JnTe', $response->json('data.id'));

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v4/file/source/A4JnTe'));
    }

    public function test_删除直链拒绝非法标识(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(fn () => Http::response(['code' => 0, 'data' => []]));

        $response = $this->deleteJson('/api/admin/cmspro/qzyun/files/direct-links/..%2Fbad');

        $response->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_标签保存新增并移除多余标签(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($request->method() === 'PATCH' && str_contains($url, '/api/v4/file/metadata')) {
                return Http::response(['code' => 0, 'data' => []]);
            }

            if (str_contains($url, '/api/v4/file/info')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile([
                    'tag:旧标签' => '#111111',
                    'tag:保留' => '#222222',
                ])]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/metadata', [
            'uri' => 'cloudreve://my/note.md',
            'tags' => '保留,新增',
            'color' => '#16b777',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'PATCH' || ! str_contains($request->url(), '/api/v4/file/metadata')) {
                return false;
            }

            $patches = $request['patches'] ?? [];

            return $request['uris'] === ['cloudreve://my/note.md']
                && in_array(['key' => 'tag:旧标签', 'remove' => true], $patches, true)
                && in_array(['key' => 'tag:保留', 'value' => '#16b777'], $patches, true)
                && in_array(['key' => 'tag:新增', 'value' => '#16b777'], $patches, true);
        });
    }

    public function test_版本列表标记当前版本并按时间倒序(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(fn () => Http::response(['code' => 0, 'data' => $this->baseFile() + [
            'extended_info' => [
                'entities' => [
                    ['id' => 'ent-1', 'size' => 12, 'created_at' => '2026-12-10T02:00:00Z', 'created_by' => ['nickname' => '715287']],
                    ['id' => 'ent-2', 'size' => 24, 'created_at' => '2026-12-11T02:00:00Z', 'created_by' => ['nickname' => '715287']],
                ],
                'direct_links' => [],
            ],
        ]]));

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/versions?uri=cloudreve://my/note.md');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertCount(2, $response->json('data.versions'));
        $this->assertSame('ent-2', $response->json('data.versions.0.id'));
        $this->assertFalse($response->json('data.versions.0.current'));
        $this->assertTrue($response->json('data.versions.1.current'));
    }

    public function test_切换版本提交版本标识(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(fn () => Http::response(['code' => 0, 'data' => []]));

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/versions/current', [
            'uri' => 'cloudreve://my/note.md',
            'version' => 'ent-2',
        ]);

        $response->assertOk()->assertJsonPath('code', 0);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), '/api/v4/file/version/current')
            && $request['version'] === 'ent-2');
    }

    public function test_活动记录翻译为可读文案并返回游标(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(fn () => Http::response(['code' => 0, 'data' => [
            'activities' => [
                [
                    'id' => 'act-1',
                    'type' => 43,
                    'created_at' => '2026-12-11T01:00:00Z',
                    'ip' => '203.0.113.9',
                    'content' => ['direct_link_id' => 'A4JnTe'],
                    'edges' => ['user' => ['nick' => '715287']],
                ],
            ],
            'pagination' => ['next_page_token' => 'cursor-2'],
        ]]));

        $response = $this->getJson('/api/admin/cmspro/qzyun/files/activities?uri=cloudreve://my/note.md');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('获取了直链', $response->json('data.activities.0.action'));
        $this->assertSame('cursor-2', $response->json('data.next_page_token'));
    }

    public function test_同名文件未勾选覆盖时给出明确提示(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/api/v4/file/info')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile()]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'note.md',
            'size' => 20,
            'mime' => 'text/markdown',
        ]);

        $response->assertOk();
        $this->assertSame(40901, $response->json('code'));
        $this->assertStringContainsString('同名文件已存在', (string) $response->json('message'));
    }

    public function test_勾选覆盖上传以版本方式建会话且保留文件ID(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/file/info')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile()]);
            }

            if (str_contains($url, '/api/v4/file/upload') && $request->method() === 'PUT') {
                return Http::response(['code' => 0, 'data' => [
                    'session_id' => 'sess-1',
                    'upload_id' => 'up-1',
                    'chunk_size' => 5242880,
                    'expires' => '2026-12-11T10:00:00Z',
                    'upload_urls' => ['https://s3.example.com/part1'],
                    'completeURL' => 'https://s3.example.com/complete',
                    'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN'],
                    'uri' => 'cloudreve://my/note.md',
                    'callback_secret' => 'secret',
                ]]);
            }

            if (str_contains($url, '/api/v4/file')) {
                return Http::response(['code' => 0, 'data' => [
                    'files' => [],
                    'parent' => ['type' => 1, 'path' => 'cloudreve://my'],
                    'props' => ['max_page_size' => 2000],
                    'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN'],
                    'pagination' => ['next_page_token' => null],
                ]]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/upload/init', [
            'uri' => 'cloudreve://my',
            'name' => 'note.md',
            'size' => 20,
            'mime' => 'text/markdown',
            'overwrite' => 1,
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('cloudreve://my/note.md', $response->json('data.uri'));

        // 覆盖必须在旧文件上追加版本（entity_type=version），而不是先删除再新建，
        // 否则文件 ID 与直链都会变化。
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v4/file/upload')
            && $request['entity_type'] === 'version'
            && $request['uri'] === 'cloudreve://my/note.md');

        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v4/file'));
    }

    public function test_目录补齐逐级创建子目录(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/file/info')) {
                return Http::response(['code' => 404, 'msg' => 'not found', 'data' => null]);
            }

            if (str_contains($url, '/api/v4/file/create')) {
                return Http::response(['code' => 0, 'data' => [
                    'type' => 1, 'id' => 'dir-x', 'name' => 'x',
                    'path' => 'cloudreve://my/probe', 'size' => 0,
                ]]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/folder/ensure', [
            'uri' => 'cloudreve://my',
            'names' => ['probe', 'sub'],
        ]);

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('cloudreve://my/probe/sub', $response->json('data.uri'));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), '/api/v4/file/create')
            && str_contains((string) $request['uri'], 'cloudreve://my/probe/sub'));
    }

    public function test_模板新建文件写入初始内容(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/v4/file/create')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile()]);
            }

            if (str_contains($url, '/api/v4/file/content')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile()]);
            }

            if (str_contains($url, '/api/v4/file/info')) {
                return Http::response(['code' => 0, 'data' => $this->baseFile()]);
            }

            return Http::response(['code' => 0, 'data' => []]);
        });

        $response = $this->postJson('/api/admin/cmspro/qzyun/files/file', [
            'uri' => 'cloudreve://my',
            'name' => 'note.md',
            'content' => "# note\n\n",
        ]);

        $response->assertOk()->assertJsonPath('code', 0);

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v4/file/content')
            && str_contains($request->body(), '# note'));
    }

    public function test_分类视图把分类拼到根目录查询(): void
    {
        $this->actingAdmin();
        $this->makeConnection();

        Http::fake(fn () => Http::response(['code' => 0, 'data' => [
            'files' => [], 'parent' => ['type' => 1, 'path' => 'cloudreve://my'],
            'props' => ['max_page_size' => 2000],
            'storage_policy' => ['id' => 'QJcj', 'name' => 'QZYUN-CN'],
            'pagination' => ['next_page_token' => null],
        ]]));

        $response = $this->getJson('/api/admin/cmspro/qzyun/files?uri=cloudreve://my&category=image');

        $response->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('image', $response->json('data.category'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v4/file')
            && str_contains(urldecode($request->url()), 'uri=cloudreve://my/?category=image'));
    }
}
