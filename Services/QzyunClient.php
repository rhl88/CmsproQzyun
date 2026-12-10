<?php

namespace App\Apps\CmsproQzyun\Services;

use App\Apps\CmsproQzyun\Models\Connection;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * 全栈云盘（Cloudreve v4）接口客户端。
 *
 * 覆盖本站点开放的能力：会话登录 / 令牌刷新、目录浏览、文件增删改、
 * 直链与缩略图、回收站、分享、容量统计，以及 S3 存储策略下的分片上传
 * （建会话 → 预签名分片 PUT → 合并分片 → 回调云盘落库）。
 *
 * 令牌过期前 60 秒自动刷新；云盘返回 40020（凭据无效）时也会刷新后重试一次。
 */
class QzyunClient
{
    /** 云盘业务码：凭据无效 */
    public const CODE_CREDENTIAL_INVALID = 40020;

    /** 云盘业务码：密码错误 */
    public const CODE_INCORRECT_PASSWORD = 40069;

    /** 云盘业务码：邮箱或密码错误（v4 部分版本使用 40080） */
    public const CODE_INCORRECT_CREDENTIAL = 40080;

    /** 云盘业务码：锁定冲突（如上传会话未结束） */
    public const CODE_LOCK_CONFLICT = 40073;

    protected ?string $accessToken;

    protected ?string $refreshToken;

    protected ?CarbonInterface $expiresAt;

    /** @var callable|null 令牌更新回调，用于持久化到连接记录 */
    protected $onTokenUpdated;

    public function __construct(
        protected string $baseUrl,
        ?string $accessToken = null,
        ?string $refreshToken = null,
        CarbonInterface|string|null $expiresAt = null,
        ?callable $onTokenUpdated = null,
        protected int $timeout = 20,
        protected int $transferTimeout = 600,
    ) {
        $this->accessToken = $accessToken ?: null;
        $this->refreshToken = $refreshToken ?: null;
        $this->expiresAt = $expiresAt instanceof CarbonInterface
            ? $expiresAt
            : (filled($expiresAt) ? Carbon::parse($expiresAt) : null);
        $this->onTokenUpdated = $onTokenUpdated;
    }

    /**
     * 由连接记录构造客户端；令牌变化时回写连接记录。
     */
    public static function forConnection(Connection $connection): self
    {
        return new self(
            baseUrl: $connection->base_url ?: (string) (SettingService::defaults()['default_base_url'] ?? 'https://pan.qzyun.net'),
            accessToken: $connection->access_token,
            refreshToken: $connection->refresh_token,
            expiresAt: $connection->token_expires_at,
            onTokenUpdated: function (array $token) use ($connection): void {
                $connection->forceFill([
                    'access_token' => $token['access_token'] ?? null,
                    'refresh_token' => $token['refresh_token'] ?? $connection->refresh_token,
                    'token_expires_at' => $token['access_expires'] ?? null,
                ])->save();
            },
            timeout: (int) (SettingService::defaults()['timeout'] ?? 20),
            transferTimeout: (int) (SettingService::defaults()['transfer_timeout'] ?? 600),
        );
    }

    public function baseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    /**
     * 浏览器口径请求头：部分站点前置 WAF 会拦默认的 GuzzleHttp UA 或缺少来源头的请求，
     * 带上与网页端一致的 UA / Origin / Referer 可显著降低空响应（cURL 52）与 403 概率。
     *
     * @return array<string, string>
     */
    protected function browserHeaders(): array
    {
        return [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Accept' => 'application/json, text/plain, */*',
            'Accept-Language' => 'zh-CN,zh;q=0.9',
            'Origin' => $this->baseUrl(),
            'Referer' => $this->baseUrl().'/home',
        ];
    }

    /* ------------------------------------------------------------------
     | 会话
     * ------------------------------------------------------------------ */

    /**
     * 账号密码登录，成功返回 ['user' => array, 'token' => array]。
     *
     * @throws QzyunException
     */
    public function login(string $email, string $password): array
    {
        $response = Http::acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(10)
            ->withHeaders($this->browserHeaders())
            ->post($this->baseUrl().'/api/v4/session/token', [
                'email' => $email,
                'password' => $password,
            ]);

        $data = $this->decode($response);

        $token = $data['token'] ?? [];
        if (empty($token['access_token'])) {
            throw new QzyunException('云盘未返回访问令牌，请确认站点地址是否正确', 0, $response->status());
        }

        $this->applyToken($token);

        return [
            'user' => $data['user'] ?? [],
            'token' => $token,
        ];
    }

    /**
     * 用刷新令牌换取新的访问令牌。
     *
     * @throws QzyunException
     */
    public function refresh(): void
    {
        if (! $this->refreshToken) {
            throw new QzyunException('登录状态已失效，请在账号管理中重新测试连接', self::CODE_CREDENTIAL_INVALID);
        }

        $response = Http::acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(10)
            ->withHeaders($this->browserHeaders())
            ->post($this->baseUrl().'/api/v4/session/token/refresh', [
                'refresh_token' => $this->refreshToken,
            ]);

        try {
            $data = $this->decode($response);
        } catch (QzyunException $e) {
            $this->accessToken = null;
            $this->refreshToken = null;

            throw new QzyunException('登录状态已失效，请在账号管理中重新测试连接', self::CODE_CREDENTIAL_INVALID, $response->status());
        }

        $this->applyToken($data);
    }

    public function accessToken(): ?string
    {
        return $this->accessToken;
    }

    protected function applyToken(array $token): void
    {
        $this->accessToken = $token['access_token'] ?? $this->accessToken;
        $this->refreshToken = $token['refresh_token'] ?? $this->refreshToken;
        $this->expiresAt = isset($token['access_expires'])
            ? Carbon::parse($token['access_expires'])
            : null;

        if ($this->onTokenUpdated) {
            ($this->onTokenUpdated)([
                'access_token' => $this->accessToken,
                'refresh_token' => $this->refreshToken,
                'access_expires' => $this->expiresAt?->format('Y-m-d H:i:s'),
            ]);
        }
    }

    protected function ensureToken(): void
    {
        if (! $this->accessToken && ! $this->refreshToken) {
            throw new QzyunException('当前连接尚未登录，请先在账号管理中测试连接以完成模拟登录', self::CODE_CREDENTIAL_INVALID);
        }

        if ($this->expiresAt && now()->addSeconds(60)->greaterThan($this->expiresAt)) {
            $this->refresh();
        }
    }

    /* ------------------------------------------------------------------
     | 通用请求
     * ------------------------------------------------------------------ */

    /**
     * 发起云盘请求并返回 data 原值（可能是数组，也可能是字符串，如分享链接）。
     *
     * @throws QzyunException
     */
    public function apiRaw(string $method, string $path, array $query = [], mixed $body = null, bool $canRetry = true): mixed
    {
        $this->ensureToken();

        $url = $this->baseUrl().'/api/v4/'.ltrim($path, '/');
        if ($query) {
            $url .= '?'.http_build_query($query);
        }

        $request = Http::acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(10)
            ->withHeaders($this->browserHeaders())
            ->withToken((string) $this->accessToken);

        $response = match (strtoupper($method)) {
            'GET' => $request->get($url),
            'POST' => $request->post($url, $body ?? []),
            'PUT' => $request->put($url, $body ?? []),
            'PATCH' => $request->patch($url, $body ?? []),
            'DELETE' => $request->delete($url, $body ?? []),
            default => throw new QzyunException('不支持的请求方法：'.$method),
        };

        $json = json_decode($response->body(), true);
        $code = is_array($json) && array_key_exists('code', $json) ? (int) $json['code'] : null;

        if ($code === 0) {
            return $json['data'] ?? [];
        }

        // 凭据失效：刷新后重试一次
        if ($canRetry && ($code === self::CODE_CREDENTIAL_INVALID || $response->status() === 401)) {
            $this->refresh();

            return $this->apiRaw($method, $path, $query, $body, false);
        }

        if ($code !== null) {
            throw new QzyunException(
                $this->translate($code, (string) ($json['msg'] ?? '')),
                $code,
                $response->status(),
                is_array($json['data'] ?? null) ? $json['data'] : []
            );
        }

        throw new QzyunException(
            $response->successful() ? '云盘返回了无法识别的响应' : '云盘接口请求失败（HTTP '.$response->status().'）',
            0,
            $response->status()
        );
    }

    /**
     * 同 apiRaw，但把 data 规整为数组（标量包成 ['value' => ...]），供结构化接口使用。
     *
     * @throws QzyunException
     */
    public function api(string $method, string $path, array $query = [], mixed $body = null, bool $canRetry = true): array
    {
        $data = $this->apiRaw($method, $path, $query, $body, $canRetry);

        if (is_array($data)) {
            return $data;
        }

        return filled($data) ? ['value' => $data] : [];
    }

    /**
     * 解析登录类接口响应（不依赖 Bearer 令牌）。
     *
     * @throws QzyunException
     */
    protected function decode(Response $response): array
    {
        $json = json_decode($response->body(), true);

        if (! is_array($json)) {
            throw new QzyunException('云盘返回了无法识别的响应，请确认站点地址是否正确', 0, $response->status());
        }

        if (($json['code'] ?? null) === 0) {
            return is_array($json['data'] ?? null) ? $json['data'] : [];
        }

        $code = (int) ($json['code'] ?? 0);
        $msg = (string) ($json['msg'] ?? '');

        throw new QzyunException(
            $this->translate($code, $msg) ?: '云盘请求失败（HTTP '.$response->status().'）',
            $code,
            $response->status()
        );
    }

    protected function translate(int $code, string $msg): string
    {
        $map = [
            self::CODE_CREDENTIAL_INVALID => '登录状态已失效，请重新测试连接',
            self::CODE_INCORRECT_PASSWORD => '账号或密码错误',
            self::CODE_LOCK_CONFLICT => '文件正在上传或锁定中，请稍后重试',
            40001 => '请求参数有误',
            403 => '当前账号无此操作权限',
            404 => '文件或目录不存在',
            40019 => '该功能未在云盘站点开启',
            40069 => '账号或密码错误',
            self::CODE_INCORRECT_CREDENTIAL => '账号或密码错误',
        ];

        if ($msg !== '' && ! preg_match('/^[\x00-\x7F]+$/', $msg)) {
            return $msg;
        }

        return $map[$code] ?? ($msg !== '' ? $msg : '云盘操作失败（错误码 '.$code.'）');
    }

    /* ------------------------------------------------------------------
     | 站点与用户
     * ------------------------------------------------------------------ */

    public function siteBasic(): array
    {
        $response = Http::acceptJson()->timeout($this->timeout)->get($this->baseUrl().'/api/v4/site/config/basic');

        return $this->decode($response);
    }

    public function capacity(): array
    {
        return $this->api('GET', '/user/capacity');
    }

    public function policies(): array
    {
        return $this->api('GET', '/user/setting/policies');
    }

    /* ------------------------------------------------------------------
     | 文件浏览与操作
     * ------------------------------------------------------------------ */

    /**
     * 列出目录；自动跟随游标分页。
     *
     * @return array{files: array, parent: array|null, props: array, storage_policy: array|null}
     */
    public function listFiles(string $uri, int $pageSize = 200, string $orderBy = 'name', string $orderDirection = 'asc'): array
    {
        $files = [];
        $parent = null;
        $props = [];
        $policy = null;
        $next = null;
        $pages = 0;

        do {
            $query = [
                'uri' => $uri,
                'page_size' => max(10, min(2000, $pageSize)),
                'order_by' => in_array($orderBy, ['name', 'size', 'updated_at', 'created_at'], true) ? $orderBy : 'name',
                'order_direction' => $orderDirection === 'desc' ? 'desc' : 'asc',
            ];
            if ($next) {
                $query['next_page_token'] = $next;
            }

            $data = $this->api('GET', '/file', $query);

            foreach (($data['files'] ?? []) as $file) {
                $files[] = $file;
            }
            $parent = $data['parent'] ?? $parent;
            $props = $data['props'] ?? $props;
            $policy = $data['storage_policy'] ?? $policy;
            $next = $data['pagination']['next_page_token'] ?? null;
            $pages++;
        } while ($next && $pages < 50);

        return [
            'files' => $files,
            'parent' => $parent,
            'props' => $props,
            'storage_policy' => $policy,
        ];
    }

    public function info(string $uri): array
    {
        return $this->api('GET', '/file/info', ['uri' => $uri]);
    }

    public function createFolder(string $uri): array
    {
        return $this->api('POST', '/file/create', [], [
            'type' => 'folder',
            'uri' => $uri,
            'err_on_conflict' => true,
        ]);
    }

    public function createFile(string $uri): array
    {
        return $this->api('POST', '/file/create', [], [
            'type' => 'file',
            'uri' => $uri,
            'err_on_conflict' => true,
        ]);
    }

    /**
     * 幂等建目录：已存在则直接返回目录信息（上传目录时逐级补齐路径）。
     */
    public function ensureFolder(string $uri): array
    {
        try {
            return $this->api('GET', '/file/info', ['uri' => $uri]);
        } catch (QzyunException) {
            // 不存在（或不可读）时尝试创建
        }

        try {
            return $this->createFolder($uri);
        } catch (QzyunException) {
            // 并发创建或名称冲突时再取一次
            return $this->api('GET', '/file/info', ['uri' => $uri]);
        }
    }

    public function rename(string $uri, string $newName): array
    {
        return $this->api('POST', '/file/rename', [], [
            'uri' => $uri,
            'new_name' => $newName,
        ]);
    }

    /**
     * 移动 / 复制到目标目录。
     */
    public function move(array $uris, string $dstUri, bool $copy = false): array
    {
        return $this->api('POST', '/file/move', [], [
            'uris' => array_values($uris),
            'dst' => $dstUri,
            'copy' => $copy,
        ]);
    }

    /**
     * 删除：默认软删除（进回收站），$hard=true 时彻底删除。
     */
    public function delete(array $uris, bool $hard = false): array
    {
        return $this->api('DELETE', '/file', [], [
            'uris' => array_values($uris),
            'skip_soft_delete' => $hard,
        ]);
    }

    /**
     * 强制解除文件占用（上传会话 / 重命名 / 删除等遗留锁）。
     *
     * @param  string[]  $tokens  锁定冲突响应里返回的 token
     */
    public function unlock(array $tokens): array
    {
        return $this->api('DELETE', '/file/lock', [], [
            'tokens' => array_values($tokens),
        ]);
    }

    public function restore(array $uris): array
    {
        return $this->api('POST', '/file/restore', [], ['uris' => array_values($uris)]);
    }

    public function trash(): array
    {
        return $this->listFiles('cloudreve://trash', 200);
    }

    public function emptyTrash(): array
    {
        return $this->api('DELETE', '/file/trash');
    }

    /**
     * 获取访问链接：单文件直链 / 多文件打包下载。
     *
     * @return array{urls: array, expires?: string}
     */
    public function urls(array $uris, bool $download = false, bool $archive = false): array
    {
        return $this->api('POST', '/file/url', [], array_filter([
            'uris' => array_values($uris),
            'download' => $download ?: null,
            'archive' => $archive ?: null,
        ], static fn ($v) => $v !== null));
    }

    /**
     * 缩略图原始响应（二进制）。
     */
    public function thumbResponse(string $uri): Response
    {
        $this->ensureToken();

        return Http::timeout($this->timeout)
            ->connectTimeout(10)
            ->withToken((string) $this->accessToken)
            ->get($this->baseUrl().'/api/v4/file/thumb', ['uri' => $uri]);
    }

    /* ------------------------------------------------------------------
     | 分享
     * ------------------------------------------------------------------ */

    /**
     * 分享列表。v4 站点使用游标分页（pagination.is_cursor=true，不返回总数），
     * 因此 page 仅作兼容参数，翻页要带上一页返回的 next_page_token。
     */
    public function shares(int $page = 1, int $pageSize = 20, ?string $nextPageToken = null): array
    {
        $query = [
            'page' => max(1, $page),
            'page_size' => max(10, min(100, $pageSize)),
        ];
        if (filled($nextPageToken)) {
            $query['next_page_token'] = $nextPageToken;
        }

        return $this->api('GET', '/share', $query);
    }

    /**
     * 创建分享；云盘 v4 返回的 data 是分享链接字符串。
     */
    public function createShare(array $payload): array
    {
        $data = $this->apiRaw('PUT', '/share', [], $payload);

        if (is_string($data)) {
            return ['url' => $data];
        }

        return is_array($data) ? $data : [];
    }

    public function deleteShare(string $id): array
    {
        return $this->api('DELETE', '/share/'.rawurlencode($id));
    }

    /* ------------------------------------------------------------------
     | 分片上传（S3 直传策略）
     * ------------------------------------------------------------------ */

    /**
     * 建立上传会话。
     *
     * @return array{session_id: string, upload_id: string, chunk_size: int, upload_urls: array, completeURL: string, callback_secret: string, storage_policy: array, uri: string}
     */
    public function createUploadSession(string $uri, int $size, string $mime, ?int $lastModifiedMs = null, ?string $policyId = null, ?string $entityType = null): array
    {
        $body = [
            'uri' => $uri,
            'size' => $size,
            'mime_type' => $mime ?: 'application/octet-stream',
            'last_modified' => $lastModifiedMs ?: (int) round(microtime(true) * 1000),
        ];
        if ($policyId) {
            $body['policy_id'] = $policyId;
        }
        // entity_type=version 表示在已有文件上追加一个新版本，文件 ID 与直链保持不变；
        // 网页端「覆盖已有文件」即走该参数，而不是先删除再新建。
        if ($entityType) {
            $body['entity_type'] = $entityType;
        }

        // 云盘建会话会同步向对象存储申请预签名地址，偶发上游直接断开连接（cURL 52）。
        // 该接口是幂等创会话（未合并前不落库），重试一次即可消化大部分抖动。
        $attempt = 0;
        while (true) {
            try {
                return $this->api('PUT', '/file/upload', [], $body);
            } catch (ConnectionException $e) {
                if (++$attempt >= 3) {
                    throw new QzyunException('云盘建上传会话失败：'.$e->getMessage().'；请重试，或改用浏览器直传模式', 50001);
                }
                usleep(400000 * $attempt);
            }
        }
    }

    /**
     * 上传单个预签名分片，返回 ETag。
     */
    public function putPart(string $url, string $filePath): string
    {
        $stream = fopen($filePath, 'rb');
        if ($stream === false) {
            throw new QzyunException('无法读取待上传的临时文件');
        }

        try {
            $response = Http::timeout($this->transferTimeout)
                ->withHeaders(['Content-Type' => 'application/octet-stream'])
                ->withBody($stream, 'application/octet-stream')
                ->put($url);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $response->successful()) {
            throw new QzyunException('分片上传失败（HTTP '.$response->status().'）', 0, $response->status());
        }

        $etag = $response->header('ETag');
        if (! $etag) {
            throw new QzyunException('云盘未返回分片 ETag，无法合并文件');
        }

        return $etag;
    }

    /**
     * 合并 S3 分片。
     *
     * @param  array<int, array{index: int, etag: string}>  $parts
     */
    public function completeMultipart(string $completeUrl, array $parts): void
    {
        usort($parts, static fn ($a, $b) => $a['index'] <=> $b['index']);

        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $part) {
            $xml .= '<Part><PartNumber>'.((int) $part['index'] + 1).'</PartNumber><ETag>'
                .htmlspecialchars($part['etag'], ENT_XML1)
                .'</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';

        $response = Http::timeout($this->transferTimeout)
            ->withHeaders(['Content-Type' => 'application/xml'])
            ->withBody($xml, 'application/xml')
            ->post($completeUrl);

        if (! $response->successful()) {
            throw new QzyunException('合并分片失败（HTTP '.$response->status().'）', 0, $response->status());
        }
    }

    /**
     * 回调云盘，让上传会话落库为文件记录。
     */
    public function notifyUploadCallback(string $sessionId, string $secret, string $type = 's3'): void
    {
        $this->api('GET', '/callback/'.rawurlencode($type).'/'.rawurlencode($sessionId).'/'.rawurlencode($secret));
    }

    /**
     * 取消上传会话（清理未完成的分片）。
     */
    public function abortUpload(string $sessionId, string $uri): array
    {
        return $this->api('DELETE', '/file/upload', [], [
            'id' => $sessionId,
            'uri' => $uri,
        ]);
    }

    /* ------------------------------------------------------------------
     | 直链（/f/{id} 永久链接）
     * ------------------------------------------------------------------ */

    /**
     * 创建或取回文件直链。
     *
     * @param  string[]  $uris
     * @return array<int, array{link: string, file_url: string}>
     */
    public function directLinks(array $uris): array
    {
        $data = $this->apiRaw('PUT', '/file/source', [], ['uris' => array_values($uris)]);

        if (! is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static fn ($item) => is_array($item)));
    }

    public function deleteDirectLink(string $id): array
    {
        return $this->api('DELETE', '/file/source/'.rawurlencode($id));
    }

    /* ------------------------------------------------------------------
     | 元数据、版本、活动
     * ------------------------------------------------------------------ */

    /**
     * 批量修改文件元数据（标签 / 自定义图标 / 重置缩略图均走这里）。
     *
     * @param  string[]  $uris
     * @param  array<int, array{key: string, value?: string, remove?: bool}>  $patches
     */
    public function patchMetadata(array $uris, array $patches): array
    {
        return $this->api('PATCH', '/file/metadata', [], [
            'uris' => array_values($uris),
            'patches' => array_values($patches),
        ]);
    }

    /**
     * 文件版本与直链明细（/file/info?extended=true）。
     */
    public function extendedInfo(string $uri, int $pageSize = 100, ?string $nextPageToken = null): array
    {
        $query = ['uri' => $uri, 'extended' => 'true', 'page_size' => max(10, min(200, $pageSize))];
        if (filled($nextPageToken)) {
            $query['next_page_token'] = $nextPageToken;
        }

        return $this->api('GET', '/file/info', $query);
    }

    public function setCurrentVersion(string $uri, string $version): array
    {
        return $this->api('POST', '/file/version/current', [], [
            'uri' => $uri,
            'version' => $version,
        ]);
    }

    public function deleteVersion(string $uri, string $version): array
    {
        return $this->api('DELETE', '/file/version', [], [
            'uri' => $uri,
            'version' => $version,
        ]);
    }

    /**
     * 文件活动记录（游标分页）。
     */
    public function activities(string $uri, int $pageSize = 20, ?string $nextPageToken = null): array
    {
        $query = [
            'uri' => $uri,
            'page_size' => max(10, min(100, $pageSize)),
            'order_direction' => 'desc',
        ];
        if (filled($nextPageToken)) {
            $query['next_page_token'] = $nextPageToken;
        }

        return $this->api('GET', '/file/activities', $query);
    }

    /**
     * 在线写入文件内容（新建模板文件用），body 为原始字节流。
     */
    public function putContent(string $uri, string $content, ?string $previous = null): array
    {
        $this->ensureToken();

        $query = ['uri' => $uri];
        if (filled($previous)) {
            $query['previous'] = $previous;
        }

        $response = Http::acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(10)
            ->withToken((string) $this->accessToken)
            ->withHeaders(['Content-Type' => 'application/octet-stream'])
            ->withBody($content, 'application/octet-stream')
            ->put($this->baseUrl().'/api/v4/file/content?'.http_build_query($query));

        $json = json_decode($response->body(), true);
        $code = is_array($json) && array_key_exists('code', $json) ? (int) $json['code'] : null;

        if ($code === 0) {
            return is_array($json['data'] ?? null) ? $json['data'] : [];
        }

        if ($code === self::CODE_CREDENTIAL_INVALID || $response->status() === 401) {
            $this->refresh();

            return $this->putContent($uri, $content, $previous);
        }

        if ($code !== null) {
            throw new QzyunException($this->translate($code, (string) ($json['msg'] ?? '')), $code, $response->status());
        }

        throw new QzyunException('写入文件内容失败（HTTP '.$response->status().'）', 0, $response->status());
    }

    /**
     * 拼接子节点 URI：父 URI 已是编码形态，仅对名称做编码。
     */
    public static function childUri(string $parentUri, string $name): string
    {
        $parent = rtrim($parentUri, '/');

        return $parent.'/'.rawurlencode($name);
    }
}
