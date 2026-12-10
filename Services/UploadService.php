<?php

namespace App\Apps\CmsproQzyun\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * 分片上传中继：浏览器按小片上传到本应用，服务端按云盘要求的分片大小
 * 聚合并直传 S3 预签名地址，最后合并分片并回调云盘落库。
 *
 * 设计动机：云盘的上传会话给出的是 S3 预签名地址，浏览器直传需要额外处理跨域与
 * 签名头；改为服务端中转后，前端只需要按 PHP 允许的大小切片上传，兼容性最好。
 * 每个云盘分片落一个临时文件，聚合完成即删除，磁盘占用不超过一个分片。
 */
class UploadService
{
    protected const CACHE_PREFIX = 'cmspro.qzyun.upload.';

    protected const CACHE_TTL = 86400;

    /** 同名文件冲突：前端据此在队列行内给出「重命名 / 覆盖 / 删除」操作。 */
    public const CODE_FILE_CONFLICT = 40901;

    /** 同名目录冲突：目录不能覆盖。 */
    public const CODE_DIR_CONFLICT = 40902;

    public function __construct(
        protected ConnectionService $connections,
        protected SettingService $settings,
    ) {
    }

    /**
     * 建立上传会话。
     *
     * @return array{instant: bool, token?: string, file?: array, uri?: string, client_chunk_size?: int, cloud_chunk_size?: int, total_chunks?: int}
     *
     * @throws QzyunException
     */
    public function init(int $connectionId, string $parentUri, string $name, int $size, string $mime, ?int $lastModified = null, bool $overwrite = false): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new QzyunException('文件名不能为空');
        }

        $maxBytes = (int) $this->settings->get('max_upload_mb', 10240) * 1024 * 1024;
        if ($maxBytes > 0 && $size > $maxBytes) {
            throw new QzyunException('文件超过单文件上传上限（'.(int) $this->settings->get('max_upload_mb', 10240).' MB）');
        }

        $client = $this->connections->client($connectionId);
        $uri = QzyunClient::childUri($parentUri, $name);

        // 同名冲突：云盘建会话阶段会直接拒绝，这里先判定。
        // 勾选覆盖时以 entity_type=version 建会话，在旧文件上追加新版本，
        // 文件 ID / 直链保持不变（网页端「覆盖已有文件」同样是这个语义）；
        // 注意不能先删旧文件再新建，那样会换掉文件 ID，直链也会跟着变。
        $existing = null;
        try {
            $existing = $client->info($uri);
        } catch (\Throwable) {
            // 不存在即可正常创建
        }

        $entityType = null;
        if ($existing) {
            if (((int) ($existing['type'] ?? 0)) === 1) {
                throw new QzyunException('同名目录已存在，请更换文件名或删除目录后重试', self::CODE_DIR_CONFLICT);
            }

            if (! $overwrite) {
                throw new QzyunException('同名文件已存在', self::CODE_FILE_CONFLICT);
            }

            $entityType = 'version';
        }

        // 空文件直接建 0 字节文件，S3 分片不接受 0 字节分片；
        // 覆盖场景走内容更新接口，同样保留原文件 ID 与直链。
        if ($size === 0) {
            $file = $existing ? $client->putContent($uri, '') : $client->createFile($uri);

            return ['instant' => true, 'file' => $file, 'uri' => $uri];
        }

        $session = $client->createUploadSession(
            $uri,
            $size,
            $mime,
            $lastModified,
            $this->policyId($client, $parentUri),
            $entityType
        );

        $sessionId = (string) ($session['session_id'] ?? '');
        $uploadUrls = $session['upload_urls'] ?? [];
        if ($sessionId === '' || empty($uploadUrls)) {
            throw new QzyunException('云盘未返回可用的上传地址，请确认存储策略是否支持直传');
        }

        $cloudChunk = max(1, (int) ($session['chunk_size'] ?? 0));
        $clientChunk = max(1, (int) $this->settings->get('client_chunk_mb', 4)) * 1024 * 1024;
        $clientChunk = min($clientChunk, $cloudChunk, $size);

        // 直传模式：浏览器把每个分片直接 PUT 到对象存储预签名地址，
        // PHP 只负责建会话、合并与回调，避免「浏览器→PHP→S3」双倍流量和 PHP 出口受限。
        $partCount = (int) ceil($size / $cloudChunk);
        $direct = count($uploadUrls) === $partCount && $partCount > 0;

        $token = (string) Str::uuid();
        $tempDir = storage_path('app/qzyun-uploads/'.$token);
        File::ensureDirectoryExists($tempDir);

        Cache::put(self::CACHE_PREFIX.$token, [
            'connection_id' => $connectionId,
            'admin_id' => (int) (auth('admin')->id() ?? 0),
            'uri' => $uri,
            'name' => $name,
            'size' => $size,
            'mime' => $mime,
            'session_id' => $sessionId,
            'callback_secret' => (string) ($session['callback_secret'] ?? ''),
            'complete_url' => (string) ($session['completeURL'] ?? ''),
            'chunk_size' => $cloudChunk,
            'upload_urls' => $uploadUrls,
            'received' => 0,
            'parts' => [],
            'temp_dir' => $tempDir,
            'mode' => $direct ? 'direct' : 'relay',
        ], self::CACHE_TTL);

        return [
            'instant' => false,
            'upload_mode' => $direct ? 'direct' : 'relay',
            'token' => $token,
            'uri' => $uri,
            'client_chunk_size' => $direct ? $cloudChunk : $clientChunk,
            'cloud_chunk_size' => $cloudChunk,
            'total_chunks' => $direct ? $partCount : (int) ceil($size / $clientChunk),
            'part_urls' => $direct ? array_values($uploadUrls) : [],
            'name' => $name,
            'size' => $size,
        ];
    }

    /**
     * 写入一片数据；满一个云盘分片时立刻直传并记录 ETag。
     *
     * @return array{received: int, size: int, parts: int, done: bool}
     *
     * @throws QzyunException
     */
    public function chunk(string $token, int $index, string $bytes, int $adminId): array
    {
        $state = $this->state($token, $adminId);

        $chunkSize = (int) $state['chunk_size'];
        $bufferFile = $state['temp_dir'].'/buffer';
        $length = strlen($bytes);

        if ($state['received'] + $length > (int) $state['size']) {
            throw new QzyunException('上传数据超出声明的大小，已中止本次上传');
        }

        file_put_contents($bufferFile, $bytes, FILE_APPEND);
        $state['received'] += $length;

        // 满一个云盘分片（或最后一片）就上传
        $partIndex = count($state['parts']);
        $expected = min($chunkSize, (int) $state['size'] - $partIndex * $chunkSize);
        $bufferSize = (int) @filesize($bufferFile);

        if ($bufferSize >= $expected && $expected > 0) {
            $this->flushPart($state, $partIndex, $bufferFile, $expected);
        }

        $this->persist($token, $state);

        return [
            'received' => $state['received'],
            'size' => (int) $state['size'],
            'parts' => count($state['parts']),
            'done' => $state['received'] >= (int) $state['size'],
        ];
    }

    /**
     * 合并分片并回调云盘，返回文件信息。
     *
     * @throws QzyunException
     */
    public function complete(string $token, int $adminId, array $parts = []): array
    {
        $state = $this->state($token, $adminId);

        // 浏览器直传模式：分片已由浏览器写入对象存储，这里只接收 ETag 清单
        if ($parts) {
            $state['parts'] = $this->normalizeParts($state, $parts);
            $state['received'] = (int) $state['size'];
            $this->persist($token, $state);
        }

        if ((int) $state['received'] < (int) $state['size']) {
            throw new QzyunException('上传尚未完成，已接收 '.$state['received'].' / '.$state['size'].' 字节');
        }

        $bufferFile = $state['temp_dir'].'/buffer';
        if (is_file($bufferFile) && filesize($bufferFile) > 0) {
            $partIndex = count($state['parts']);
            $this->flushPart($state, $partIndex, $bufferFile, (int) filesize($bufferFile));
        }

        $client = $this->connections->client((int) $state['connection_id']);

        try {
            $client->completeMultipart((string) $state['complete_url'], $state['parts']);
            $client->notifyUploadCallback((string) $state['session_id'], (string) $state['callback_secret']);
        } catch (\Throwable $e) {
            $this->cleanupTemp($state);

            throw $e instanceof QzyunException ? $e : new QzyunException('合并分片失败：'.$e->getMessage());
        }

        $file = [];
        try {
            $file = $client->info((string) $state['uri']);
        } catch (\Throwable) {
            // 落库有延迟时不影响上传成功判定，前端刷新即可看到文件
        }

        $this->cleanupTemp($state);
        Cache::forget(self::CACHE_PREFIX.$token);

        return $file;
    }

    /**
     * 取消上传：通知云盘回收分片并清理本地临时文件。
     */
    public function abort(string $token, int $adminId): void
    {
        $key = self::CACHE_PREFIX.$token;
        $state = Cache::get($key);

        if (! is_array($state)) {
            return;
        }

        if ((int) ($state['admin_id'] ?? 0) !== $adminId) {
            throw new QzyunException('无权操作该上传任务');
        }

        try {
            $client = $this->connections->client((int) $state['connection_id']);
            $client->abortUpload((string) $state['session_id'], (string) $state['uri']);
        } catch (\Throwable) {
            // 会话可能已过期，忽略即可
        }

        $this->cleanupTemp($state);
        Cache::forget($key);
    }

    /* ------------------------------------------------------------------ */

    /**
     * 校验浏览器直传返回的分片 ETag 清单。
     *
     * @param  array<int, array{index?: int, etag?: string}>  $parts
     * @return array<int, array{index: int, etag: string}>
     */
    protected function normalizeParts(array $state, array $parts): array
    {
        $expected = count($state['upload_urls']);
        $normalized = [];

        foreach ($parts as $part) {
            $index = (int) ($part['index'] ?? -1);
            $etag = trim((string) ($part['etag'] ?? ''));

            if ($index < 0 || $index >= $expected || $etag === '' || strlen($etag) > 128) {
                throw new QzyunException('分片 ETag 清单不完整，请重新上传');
            }

            $normalized[$index] = ['index' => $index, 'etag' => $etag];
        }

        if (count($normalized) !== $expected) {
            throw new QzyunException('分片数量不一致（应有 '.$expected.' 片，实际 '.count($normalized).' 片），请重新上传');
        }

        ksort($normalized);

        return array_values($normalized);
    }

    protected function flushPart(array &$state, int $partIndex, string $bufferFile, int $length): void
    {
        $partFile = $state['temp_dir'].'/part_'.$partIndex;
        @rename($bufferFile, $partFile);

        if (! is_file($partFile)) {
            throw new QzyunException('整理上传分片失败，请重试');
        }

        // 只保留期望长度（防止多写）
        if (filesize($partFile) > $length) {
            $handle = fopen($partFile, 'r+');
            ftruncate($handle, $length);
            fclose($handle);
        }

        $url = $state['upload_urls'][$partIndex] ?? null;
        if (! $url) {
            throw new QzyunException('云盘分片地址不足，请重新发起上传');
        }

        $client = $this->connections->client((int) $state['connection_id']);
        $etag = $client->putPart($url, $partFile);

        $state['parts'][] = ['index' => $partIndex, 'etag' => $etag];

        @unlink($partFile);
    }

    protected function state(string $token, int $adminId): array
    {
        $key = self::CACHE_PREFIX.$token;
        $state = Cache::get($key);

        if (! is_array($state)) {
            throw new QzyunException('上传任务不存在或已过期，请重新上传');
        }

        if ((int) ($state['admin_id'] ?? 0) !== $adminId) {
            throw new QzyunException('无权操作该上传任务');
        }

        return $state;
    }

    protected function persist(string $token, array $state): void
    {
        Cache::put(self::CACHE_PREFIX.$token, $state, self::CACHE_TTL);
    }

    protected function cleanupTemp(array $state): void
    {
        $dir = $state['temp_dir'] ?? '';
        if ($dir && is_dir($dir)) {
            File::deleteDirectory($dir);
        }
    }

    /**
     * 取目录所在存储策略 ID；取不到时交给云盘按默认策略处理。
     */
    protected function policyId(QzyunClient $client, string $parentUri): ?string
    {
        try {
            $listing = $client->listFiles($parentUri, 10);

            return $listing['storage_policy']['id'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }
}
