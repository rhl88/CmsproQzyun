<?php

namespace App\Apps\CmsproQzyun\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * 全栈云盘 · 服务端镜像上传
 *
 * 与后台「文件上传」不同，本服务不依赖 auth('admin') 和前端缓存状态，
 * 供托管服务在发布/覆盖时把当前版本同步到 Qzyun。
 *
 * 关键语义：
 * - 同名文件存在时走 entity_type=version，保留文件 ID 与直链；
 * - 上传目录逐级 ensureFolder；
 * - 合并失败自动整单重传一次（最多两次完整尝试）；
 * - 返回 `directLinks` 的分享短链并替换为 `/f/d/{分享短ID}/{name}` 强制下载直链。
 */
class MirrorUploadService
{
    public function __construct(protected ConnectionService $connections)
    {
    }

    /**
     * @return array{success:bool,message:string,remote_uri?:string,url?:string,size?:int,sha256?:string,etag?:string,file_id?:string}
     */
    public function uploadToFolder(
        int $connectionId,
        string $folderUri,
        string $localPath,
        string $name,
        bool $overwrite = true
    ): array {
        @set_time_limit(0);

        if (! is_file($localPath)) {
            return ['success' => false, 'message' => '本地文件不存在：' . $localPath];
        }

        $name = trim($name);
        if ($name === '') {
            return ['success' => false, 'message' => '镜像文件名不能为空'];
        }

        $lastError = '';

        // 合并/回调失败时整单重传一次，避免一次上游抖动留下半成品
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                return $this->doUpload($connectionId, $folderUri, $localPath, $name, $overwrite);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                Log::warning('[qzyun] 镜像上传失败，准备重试', [
                    'attempt' => $attempt,
                    'file' => $name,
                    'message' => $lastError,
                ]);

                if ($attempt < 2) {
                    usleep(600000);
                }
            }
        }

        return ['success' => false, 'message' => '镜像上传失败：' . $lastError];
    }

    /**
     * @return array{success:bool,message:string,remote_uri:string,url:string,size:int,sha256:string,etag:string,file_id:string}
     *
     * @throws QzyunException
     */
    protected function doUpload(
        int $connectionId,
        string $folderUri,
        string $localPath,
        string $name,
        bool $overwrite
    ): array {
        $client = $this->connections->client($connectionId);
        $folder = $this->ensureFolderPath($client, $folderUri);
        $uri = QzyunClient::childUri($folder, $name);

        $existing = null;
        try {
            $existing = $client->info($uri);
        } catch (\Throwable) {
            // 不存在即正常创建
        }

        if ($existing && (int) ($existing['type'] ?? 0) === 1) {
            throw new QzyunException('镜像路径上存在同名目录：' . $uri);
        }

        if ($existing && ! $overwrite) {
            throw new QzyunException('镜像文件已存在且未允许覆盖：' . $uri);
        }

        $size = (int) filesize($localPath);
        $sha256 = (string) hash_file('sha256', $localPath);
        $mime = $this->detectMime($localPath);
        $etag = '';

        if ($size === 0) {
            if ($existing) {
                $client->putContent($uri, '');
            } else {
                $client->createFile($uri);
            }
        } else {
            $session = $client->createUploadSession(
                $uri,
                $size,
                $mime,
                (int) round(filemtime($localPath) * 1000),
                null,
                $existing ? 'version' : null
            );

            $sessionId = (string) ($session['session_id'] ?? '');
            $urls = array_values((array) ($session['upload_urls'] ?? []));
            $chunkSize = max(1, (int) ($session['chunk_size'] ?? 0));

            if ($sessionId === '' || $urls === []) {
                throw new QzyunException('云盘未返回可用的上传地址');
            }

            $partCount = (int) ceil($size / $chunkSize);
            if (count($urls) !== $partCount) {
                throw new QzyunException(sprintf(
                    '云盘返回的分片地址数量不一致（需要 %d，实际 %d）',
                    $partCount,
                    count($urls)
                ));
            }

            $parts = [];
            $handle = fopen($localPath, 'rb');
            if ($handle === false) {
                throw new QzyunException('无法读取本地镜像文件');
            }

            $tempDir = storage_path('app/qzyun-mirror');
            File::ensureDirectoryExists($tempDir);

            try {
                for ($index = 0; $index < $partCount; $index++) {
                    $bytes = fread($handle, $chunkSize);
                    if ($bytes === false) {
                        throw new QzyunException('读取本地镜像分片失败');
                    }

                    $temp = $tempDir . '/part-' . $sessionId . '-' . $index;
                    file_put_contents($temp, $bytes);

                    try {
                        $etag = $client->putPart($urls[$index], $temp);
                    } finally {
                        @unlink($temp);
                    }

                    $parts[] = ['index' => $index, 'etag' => $etag];
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            $completeUrl = (string) ($session['completeURL'] ?? '');
            if ($completeUrl === '') {
                throw new QzyunException('云盘未返回合并地址');
            }

            $client->completeMultipart($completeUrl, $parts);

            $secret = (string) ($session['callback_secret'] ?? '');
            if ($secret !== '') {
                $client->notifyUploadCallback($sessionId, $secret);
            }
        }

        $links = $client->directLinks([$uri]);
        $url = (string) ($links[0]['link'] ?? '');
        if ($url === '') {
            throw new QzyunException('镜像上传完成但云盘未返回直链');
        }

        if (str_starts_with($url, '/')) {
            $url = rtrim($client->baseUrl(), '/') . $url;
        }

        // 云盘直链是 /f/{分享短ID}/{文件名}；换成 /f/d/ 才会带
        // Content-Disposition，下载文件名不会变成对象 ID。
        $url = (string) preg_replace('#/f/(?!d/)#', '/f/d/', $url, 1);

        $file = $this->waitForFile($client, $uri);
        $fileId = (string) ($file['id'] ?? '');

        if ($fileId === '') {
            throw new QzyunException('镜像上传完成但未取得文件 ID');
        }

        return [
            'success' => true,
            'message' => '镜像上传成功',
            'remote_uri' => $uri,
            'url' => $url,
            'size' => $size,
            'sha256' => $sha256,
            'etag' => $etag,
            'file_id' => $fileId,
        ];
    }

    /**
     * 逐级补齐目录；返回最终目录 URI。
     */
    protected function ensureFolderPath(QzyunClient $client, string $folderUri): string
    {
        $folderUri = trim($folderUri);
        if ($folderUri === '') {
            $folderUri = 'cloudreve://my';
        }

        // 以 cloudreve:// 后的路径分段，避免把 scheme 当目录
        $parts = preg_split('#/+#', trim($folderUri, '/')) ?: [];

        if (str_starts_with($folderUri, 'cloudreve://')) {
            $root = 'cloudreve://' . (explode('/', substr($folderUri, strlen('cloudreve://')), 2)[0] ?? 'my');
            $rest = explode('/', substr($folderUri, strlen($root)), 2)[1] ?? '';
            $current = $root;
            $segments = array_values(array_filter(explode('/', $rest), static fn ($v) => $v !== ''));
        } else {
            $segments = array_values(array_filter($parts, static fn ($v) => $v !== ''));
            $current = array_shift($segments) ?: 'cloudreve://my';
        }

        foreach ($segments as $segment) {
            $current = QzyunClient::childUri($current, $segment);
            $client->ensureFolder($current);
        }

        return $current;
    }

    /**
     * 合并回调后文件记录可能延迟数百毫秒可见。
     */
    protected function waitForFile(QzyunClient $client, string $uri): array
    {
        $last = [];

        for ($i = 0; $i < 5; $i++) {
            try {
                $last = $client->info($uri);
                if (! empty($last['id'])) {
                    return $last;
                }
            } catch (\Throwable) {
                // 继续等待
            }

            usleep(300000);
        }

        return $last;
    }

    protected function detectMime(string $path): string
    {
        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }

        return 'application/octet-stream';
    }
}
