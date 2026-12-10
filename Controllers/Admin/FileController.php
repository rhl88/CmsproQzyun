<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin;

use App\Apps\CmsproQzyun\Controllers\Controller;
use App\Apps\CmsproQzyun\Services\ConnectionService;
use App\Apps\CmsproQzyun\Services\QzyunClient;
use App\Apps\CmsproQzyun\Services\QzyunException;
use App\Apps\CmsproQzyun\Services\SettingService;
use App\Apps\CmsproQzyun\Services\UploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 后台：云盘文件管理与分片上传中继。
 */
class FileController extends Controller
{
    protected const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'ico', 'avif'];

    protected const VIDEO_EXT = ['mp4', 'webm', 'mkv', 'mov', 'm4v', 'avi', 'flv', 'ts'];

    protected const AUDIO_EXT = ['mp3', 'wav', 'flac', 'aac', 'ogg', 'm4a', 'wma'];

    protected const TEXT_EXT = ['txt', 'md', 'json', 'xml', 'csv', 'log', 'ini', 'yml', 'yaml', 'php', 'js', 'css', 'html', 'htm', 'sql', 'conf'];

    public function __construct(
        protected ConnectionService $connections,
        protected SettingService $settings,
        protected UploadService $uploads,
    ) {
    }

    public function index()
    {
        return view('cmspro.qzyun::Admin.files.index', [
            'settings' => $this->settings->all(),
        ]);
    }

    /**
     * 目录页用的轻量连接列表：只暴露 id / 名称 / 邮箱，避免把凭据字段带到文件权限下。
     */
    public function connections()
    {
        return $this->respond(function () {
            return \App\Apps\CmsproQzyun\Models\Connection::query()
                ->enabled()
                ->orderBy('sort')
                ->orderBy('id')
                ->get()
                ->map(fn ($connection) => [
                    'id' => (int) $connection->id,
                    'name' => $connection->name,
                    'email' => $connection->email,
                    'root_uri' => $connection->root_uri ?: 'cloudreve://my',
                ])
                ->all();
        });
    }

    /**
     * 列目录。
     */
    public function browse(Request $request)
    {
        return $this->respond(function () use ($request) {
            $connection = $this->connections->resolve($this->connectionId($request));
            $client = $this->connections->client((int) $connection->id);

            $uri = $this->normalizeUri((string) $request->input('uri', ''), $connection->root_uri);
            $pageSize = (int) $this->settings->get('page_size', 100);

            $listing = $client->listFiles(
                $uri,
                $pageSize,
                (string) $request->input('order_by', 'name'),
                (string) $request->input('order_direction', 'asc')
            );

            return [
                'connection' => $connection->toSafeArray(),
                'uri' => $uri,
                'breadcrumb' => $this->breadcrumb($uri),
                'parent' => $this->normalizeFile($listing['parent']),
                'files' => array_map(fn (array $file) => $this->normalizeFile($file), $listing['files']),
                'storage_policy' => $listing['storage_policy'],
                'props' => $listing['props'],
                'capacity' => $this->capacityOf($client),
            ];
        });
    }

    public function info(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);
            $uri = $this->requireUri($request);

            return $this->normalizeFile($client->info($uri));
        });
    }

    public function trash(Request $request)
    {
        return $this->respond(function () use ($request) {
            $connection = $this->connections->resolve($this->connectionId($request));
            $client = $this->connections->client((int) $connection->id);
            $listing = $client->trash();

            return [
                'connection' => $connection->toSafeArray(),
                'files' => array_map(fn (array $file) => $this->normalizeFile($file), $listing['files']),
            ];
        });
    }

    public function createFolder(Request $request)
    {
        $data = $request->validate([
            'uri' => 'required|string|max:2000',
            'name' => 'required|string|max:255',
        ], [
            'name.required' => '请填写文件夹名称',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $parent = $this->normalizeUri($data['uri'], 'cloudreve://my');
            $uri = QzyunClient::childUri($parent, trim($data['name']));

            return $this->normalizeFile($client->createFolder($uri));
        }, '文件夹已创建');
    }

    public function createFile(Request $request)
    {
        $data = $request->validate([
            'uri' => 'required|string|max:2000',
            'name' => 'required|string|max:255',
        ], [
            'name.required' => '请填写文件名称',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $parent = $this->normalizeUri($data['uri'], 'cloudreve://my');

            return $this->normalizeFile($client->createFile(QzyunClient::childUri($parent, trim($data['name']))));
        }, '文件已创建');
    }

    public function rename(Request $request)
    {
        $data = $request->validate([
            'uri' => 'required|string|max:2000',
            'new_name' => 'required|string|max:255',
        ], [
            'new_name.required' => '请填写新名称',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);

            return $this->normalizeFile($client->rename($this->requireCloudreveUri($data['uri']), trim($data['new_name'])));
        }, '重命名成功');
    }

    /**
     * 移动 / 复制（copy=1 为复制）。
     */
    public function move(Request $request)
    {
        $data = $request->validate([
            'uris' => 'required|array|min:1',
            'uris.*' => 'string|max:2000',
            'dst' => 'required|string|max:2000',
            'copy' => 'nullable|boolean',
        ], [
            'uris.required' => '请先选择要操作的文件',
            'dst.required' => '缺少目标目录',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $uris = array_map(fn ($uri) => $this->requireCloudreveUri((string) $uri), $data['uris']);
            $dst = $this->requireCloudreveUri($data['dst']);

            $client->move($uris, $dst, (bool) ($data['copy'] ?? false));

            return ['count' => count($uris)];
        }, '操作完成');
    }

    /**
     * 删除：默认进回收站，hard=1 彻底删除。
     */
    public function destroy(Request $request)
    {
        $data = $request->validate([
            'uris' => 'required|array|min:1',
            'uris.*' => 'string|max:2000',
            'hard' => 'nullable|boolean',
        ], [
            'uris.required' => '请先选择要删除的文件',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $uris = array_map(fn ($uri) => $this->requireCloudreveUri((string) $uri), $data['uris']);

            $client->delete($uris, (bool) ($data['hard'] ?? false));

            return ['count' => count($uris)];
        }, '删除成功');
    }

    public function restore(Request $request)
    {
        $data = $request->validate([
            'uris' => 'required|array|min:1',
            'uris.*' => 'string|max:2000',
        ], [
            'uris.required' => '请先选择要还原的文件',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $uris = array_map(fn ($uri) => $this->requireCloudreveUri((string) $uri), $data['uris']);

            $client->restore($uris);

            return ['count' => count($uris)];
        }, '已还原');
    }

    public function emptyTrash(Request $request)
    {
        return $this->respond(function () use ($request) {
            $this->client($request)->emptyTrash();

            return ['ok' => true];
        }, '回收站已清空');
    }

    /**
     * 取访问链接（JSON）：下载 / 预览 / 打包下载都走这里。
     */
    public function url(Request $request)
    {
        $data = $request->validate([
            'uri' => 'nullable|string|max:2000',
            'uris' => 'nullable|array',
            'uris.*' => 'string|max:2000',
            'download' => 'nullable|boolean',
            'archive' => 'nullable|boolean',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $uris = $this->collectUris($data, $request);
            $result = $client->urls($uris, (bool) ($data['download'] ?? false), (bool) ($data['archive'] ?? false));

            return [
                'urls' => $result['urls'] ?? [],
                'expires' => $this->timeText(isset($result['expires']) ? (string) $result['expires'] : null),
            ];
        });
    }

    /**
     * 浏览器直下：302 到云盘签名地址。
     */
    public function download(Request $request)
    {
        try {
            $client = $this->client($request);
            $uris = $this->collectUris([], $request);
            $archive = count($uris) > 1 || $request->boolean('archive');
            $result = $client->urls($uris, true, $archive);
            $url = $result['urls'][0]['url'] ?? null;

            if (! $url) {
                return response()->json(['code' => 41000, 'message' => '云盘未返回下载地址'], 400);
            }

            return redirect()->away($url);
        } catch (QzyunException $e) {
            return response()->json(['code' => $e->bizCode() ?: 41000, 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * 预览信息：返回签名地址与预览类型，前端据此选择图片/视频/音频/PDF/文本渲染。
     */
    public function preview(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);
            $uri = $this->requireUri($request);
            $info = $client->info($uri);
            $name = (string) ($info['name'] ?? '');
            $result = $client->urls([$uri], false, false);
            $url = $result['urls'][0]['url'] ?? null;

            if (! $url) {
                throw new QzyunException('云盘未返回预览地址');
            }

            return [
                'url' => $url,
                'expires' => $this->timeText(isset($result['expires']) ? (string) $result['expires'] : null),
                'name' => $name,
                'size' => (int) ($info['size'] ?? 0),
                'kind' => $this->previewKind($name),
            ];
        });
    }

    /**
     * 缩略图中继：云盘需要 Bearer 令牌，浏览器拿不到，故由服务端转发。
     */
    public function thumb(Request $request)
    {
        try {
            $client = $this->client($request);
            $uri = $this->requireUri($request);
            $response = $client->thumbResponse($uri);

            if (! $response->successful()) {
                return response('', 404);
            }

            return response($response->body(), 200, [
                'Content-Type' => $response->header('Content-Type') ?: 'image/jpeg',
                'Cache-Control' => 'private, max-age=3600',
            ]);
        } catch (\Throwable) {
            return response('', 404);
        }
    }

    public function capacity(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);

            return $this->capacityOf($client);
        });
    }

    /* ------------------------------------------------------------------
     | 分片上传
     * ------------------------------------------------------------------ */

    public function uploadInit(Request $request)
    {
        $data = $request->validate([
            'connection_id' => 'nullable|integer|min:0',
            'uri' => 'required|string|max:2000',
            'name' => 'required|string|max:255',
            'size' => 'required|integer|min:0',
            'mime' => 'nullable|string|max:150',
            'last_modified' => 'nullable|integer',
        ], [
            'name.required' => '缺少文件名',
            'size.required' => '缺少文件大小',
        ]);

        return $this->respond(function () use ($data, $request) {
            $parent = $this->normalizeUri($data['uri'], 'cloudreve://my');
            $connectionId = (int) ($data['connection_id'] ?? 0);
            if (! $connectionId) {
                $connectionId = (int) $this->connections->resolve(null)->id;
            }

            $result = $this->uploads->init(
                $connectionId,
                $parent,
                (string) $data['name'],
                (int) $data['size'],
                (string) ($data['mime'] ?? 'application/octet-stream'),
                isset($data['last_modified']) ? (int) $data['last_modified'] : null
            );

            if (! empty($result['instant'])) {
                $result['file'] = $this->normalizeFile($result['file']);
            }

            return $result;
        }, '上传任务已建立');
    }

    public function uploadChunk(Request $request)
    {
        return $this->respond(function () use ($request) {
            $token = (string) $request->input('token', '');
            $index = (int) $request->input('index', 0);

            if ($token === '') {
                throw new QzyunException('缺少上传任务标识');
            }

            return $this->uploads->chunk($token, $index, (string) $request->getContent(), (int) auth('admin')->id());
        }, '分片已接收');
    }

    public function uploadComplete(Request $request)
    {
        return $this->respond(function () use ($request) {
            $token = (string) $request->input('token', '');
            if ($token === '') {
                throw new QzyunException('缺少上传任务标识');
            }

            return $this->normalizeFile($this->uploads->complete($token, (int) auth('admin')->id()));
        }, '上传完成');
    }

    public function uploadAbort(Request $request)
    {
        return $this->respond(function () use ($request) {
            $this->uploads->abort((string) $request->input('token', ''), (int) auth('admin')->id());

            return ['ok' => true];
        }, '已取消上传');
    }

    /* ------------------------------------------------------------------
     | 内部工具
     * ------------------------------------------------------------------ */

    protected function client(Request $request): QzyunClient
    {
        return $this->connections->client($this->connectionId($request));
    }

    protected function connectionId(Request $request): ?int
    {
        $id = (int) $request->input('connection_id', 0);

        return $id > 0 ? $id : null;
    }

    protected function requireUri(Request $request): string
    {
        return $this->requireCloudreveUri((string) $request->input('uri', ''));
    }

    protected function requireCloudreveUri(string $uri): string
    {
        $uri = trim($uri);
        if (! str_starts_with($uri, 'cloudreve://') || str_contains($uri, '..')) {
            throw new QzyunException('文件路径不合法');
        }

        return $uri;
    }

    protected function normalizeUri(string $uri, ?string $fallback = null): string
    {
        $uri = trim($uri);
        if ($uri === '' || ! str_starts_with($uri, 'cloudreve://') || str_contains($uri, '..')) {
            $uri = $fallback ?: 'cloudreve://my';
        }

        return rtrim($uri, '/') ?: 'cloudreve://my';
    }

    /**
     * @return string[]
     */
    protected function collectUris(array $data, Request $request): array
    {
        if (! empty($data['uris']) && is_array($data['uris'])) {
            $uris = $data['uris'];
        } elseif (is_array($request->input('uris'))) {
            $uris = $request->input('uris');
        } elseif (filled($request->input('uri'))) {
            $uris = [$request->input('uri')];
        } else {
            throw new QzyunException('缺少文件路径');
        }

        return array_values(array_map(fn ($uri) => $this->requireCloudreveUri((string) $uri), $uris));
    }

    protected function breadcrumb(string $uri): array
    {
        $rest = Str::after($uri, 'cloudreve://');
        $segments = array_values(array_filter(explode('/', $rest), static fn ($s) => $s !== ''));
        $root = array_shift($segments) ?: 'my';

        $crumbs = [[
            'name' => $root === 'trash' ? '回收站' : '我的文件',
            'uri' => 'cloudreve://'.$root,
        ]];

        $acc = 'cloudreve://'.$root;
        foreach ($segments as $segment) {
            $acc .= '/'.$segment;
            $crumbs[] = ['name' => rawurldecode($segment), 'uri' => $acc];
        }

        return $crumbs;
    }

    protected function normalizeFile(?array $file): ?array
    {
        if (! $file) {
            return null;
        }

        $metadata = is_array($file['metadata'] ?? null) ? $file['metadata'] : [];
        $name = (string) ($file['name'] ?? '');

        return [
            'id' => (string) ($file['id'] ?? ''),
            'name' => $name,
            'uri' => (string) ($file['path'] ?? ''),
            'is_dir' => ((int) ($file['type'] ?? 0)) === 1,
            'size' => (int) ($file['size'] ?? 0),
            'created_at' => $this->timeText(isset($file['created_at']) ? (string) $file['created_at'] : null),
            'updated_at' => $this->timeText(isset($file['updated_at']) ? (string) $file['updated_at'] : null),
            'metadata' => $metadata,
            'owned' => (bool) ($file['owned'] ?? true),
            'capability' => (string) ($file['capability'] ?? ''),
            'primary_entity' => (string) ($file['primary_entity'] ?? ''),
            'thumb' => ! array_key_exists('thumb:disabled', $metadata),
            'preview_kind' => $this->previewKind($name),
            'restore_uri' => (string) ($metadata['sys:restore_uri'] ?? ''),
        ];
    }

    protected function previewKind(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            in_array($ext, self::IMAGE_EXT, true) => 'image',
            in_array($ext, self::VIDEO_EXT, true) => 'video',
            in_array($ext, self::AUDIO_EXT, true) => 'audio',
            $ext === 'pdf' => 'pdf',
            in_array($ext, self::TEXT_EXT, true) => 'text',
            default => null,
        };
    }

    protected function capacityOf(QzyunClient $client): array
    {
        try {
            $capacity = $client->capacity();
        } catch (\Throwable) {
            return ['total' => 0, 'used' => 0, 'storage_pack_total' => 0, 'percent' => 0];
        }

        $total = (int) ($capacity['total'] ?? 0);
        $used = (int) ($capacity['used'] ?? 0);

        return [
            'total' => $total,
            'used' => $used,
            'storage_pack_total' => (int) ($capacity['storage_pack_total'] ?? 0),
            'percent' => $total > 0 ? round($used / $total * 100, 2) : 0,
        ];
    }
}
