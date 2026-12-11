<?php

namespace App\Apps\CmsproQzyun\Tests\Unit;

use App\Apps\CmsproQzyun\Services\ConnectionService;
use App\Apps\CmsproQzyun\Services\MirrorUploadService;
use App\Apps\CmsproQzyun\Services\QzyunClient;
use App\Apps\CmsproQzyun\Services\QzyunException;
use Mockery;
use Tests\TestCase;

/**
 * 服务端镜像上传：目录补齐、分片直传、同名版本覆盖与直链生成。
 */
class MirrorUploadServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_按目录分片上传并用版本方式覆盖同名文件(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'qzyun-mirror-');
        file_put_contents($local, 'ABCDEFGH');

        try {
            $client = Mockery::mock(QzyunClient::class);
            $client->shouldReceive('baseUrl')->andReturn('https://pan.qzyun.net');
            $client->shouldReceive('ensureFolder')->times(3)->andReturn([]);

            $client->shouldReceive('info')->andReturn(['id' => 'FILE1', 'type' => 0, 'name' => 'pkg.bin']);

            $client->shouldReceive('createUploadSession')
                ->once()
                ->withArgs(function ($uri, $size, $mime, $modified, $lastModified, $entityType) {
                    return $uri === 'cloudreve://my/cmspro-distribution/test/abc/pkg.bin'
                        && $size === 8
                        && $entityType === 'version';
                })
                ->andReturn([
                    'session_id' => 'S1',
                    'chunk_size' => 4,
                    'upload_urls' => ['https://s3/part-0', 'https://s3/part-1'],
                    'completeURL' => 'https://s3/complete',
                    'callback_secret' => 'secret',
                ]);

            $partContents = [];
            $client->shouldReceive('putPart')->twice()->andReturnUsing(function ($url, $path) use (&$partContents) {
                $partContents[] = file_get_contents($path);
                return 'etag-' . count($partContents);
            });

            $client->shouldReceive('completeMultipart')
                ->once()
                ->withArgs(function ($url, $parts) {
                    return $url === 'https://s3/complete'
                        && $parts === [
                            ['index' => 0, 'etag' => 'etag-1'],
                            ['index' => 1, 'etag' => 'etag-2'],
                        ];
                });

            $client->shouldReceive('notifyUploadCallback')->once()->with('S1', 'secret');
            $client->shouldReceive('directLinks')->once()->with(['cloudreve://my/cmspro-distribution/test/abc/pkg.bin'])->andReturn([['link'=>'https://pan.qzyun.net/f/SHARE1/pkg.bin']]);

            $connections = Mockery::mock(ConnectionService::class);
            $connections->shouldReceive('client')->once()->with(9)->andReturn($client);

            $result = (new MirrorUploadService($connections))->uploadToFolder(
                9,
                'cloudreve://my/cmspro-distribution/test/abc',
                $local,
                'pkg.bin',
                true
            );

            $this->assertTrue($result['success'], $result['message']);
            $this->assertSame('https://pan.qzyun.net/f/d/SHARE1/pkg.bin', $result['url']);
            $this->assertSame('FILE1', $result['file_id']);
            $this->assertSame('ABCD', $partContents[0]);
            $this->assertSame('EFGH', $partContents[1]);
        } finally {
            @unlink($local);
        }
    }

    public function test_零字节文件走内容写入不建上传会话(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'qzyun-empty-');
        file_put_contents($local, '');

        try {
            $client = Mockery::mock(QzyunClient::class);
            $client->shouldReceive('baseUrl')->andReturn('https://pan.qzyun.net');
            $client->shouldReceive('ensureFolder')->never();
            $client->shouldReceive('info')->andReturn(['id' => 'EMPTY1', 'type' => 0, 'name' => 'empty.bin']);
            $client->shouldReceive('putContent')->once()->with('cloudreve://my/empty.bin', '')->andReturn([]);
            $client->shouldReceive('createFile')->never();
            $client->shouldReceive('directLinks')->once()->andReturn([['link'=>'https://pan.qzyun.net/f/EMPTYSHARE/empty.bin']]);
            $client->shouldReceive('createUploadSession')->never();

            $connections = Mockery::mock(ConnectionService::class);
            $connections->shouldReceive('client')->once()->with(3)->andReturn($client);

            $result = (new MirrorUploadService($connections))->uploadToFolder(
                3,
                'cloudreve://my',
                $local,
                'empty.bin'
            );

            $this->assertTrue($result['success'], $result['message']);
            $this->assertSame('https://pan.qzyun.net/f/d/EMPTYSHARE/empty.bin', $result['url']);
        } finally {
            @unlink($local);
        }
    }
}
