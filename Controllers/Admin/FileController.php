<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin;

use App\Apps\CmsproQzyun\Controllers\Admin\Concerns\PresentsQzyunFiles;
use App\Apps\CmsproQzyun\Controllers\Controller;
use App\Apps\CmsproQzyun\Services\ConnectionService;
use App\Apps\CmsproQzyun\Services\QzyunClient;
use App\Apps\CmsproQzyun\Services\QzyunException;
use App\Apps\CmsproQzyun\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 后台：云盘文件浏览与文件操作（上传见 UploadController）。
 */
class FileController extends Controller
{
    use PresentsQzyunFiles;

    public function __construct(
        protected ConnectionService $connections,
        protected SettingService $settings,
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
     * 列目录；category=image|video|audio|document 时按网页端「分类视图」查询全盘。
     */
    public function browse(Request $request)
    {
        return $this->respond(function () use ($request) {
            $connection = $this->connections->resolve($this->connectionId($request));
            $client = $this->connections->client((int) $connection->id);

            $uri = $this->normalizeUri((string) $request->input('uri', ''), $connection->root_uri);
            $category = $this->normalizeCategory((string) $request->input('category', ''));
            $listUri = $category ? $this->categoryUri($uri, $category) : $uri;

            $pageSize = (int) $this->settings->get('page_size', 100);

            $listing = $client->listFiles(
                $listUri,
                $pageSize,
                (string) $request->input('order_by', 'name'),
                (string) $request->input('order_direction', 'asc')
            );

            return [
                'connection' => $connection->toSafeArray(),
                'uri' => $uri,
                'category' => $category,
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
            'uri' => 'nullable|string|max:2000',
            'name' => 'required|string|max:255',
        ], [
            'name.required' => '请填写文件夹名称',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $parent = $this->normalizeUri((string) ($data['uri'] ?? ''), 'cloudreve://my');
            $uri = QzyunClient::childUri($parent, trim($data['name']));

            return $this->normalizeFile($client->createFolder($uri));
        }, '文件夹已创建');
    }

    public function createFile(Request $request)
    {
        $data = $request->validate([
            'uri' => 'nullable|string|max:2000',
            'name' => 'required|string|max:255',
            'content' => 'nullable|string|max:100000',
        ], [
            'name.required' => '请填写文件名称',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $parent = $this->normalizeUri((string) ($data['uri'] ?? ''), 'cloudreve://my');
            $uri = QzyunClient::childUri($parent, trim($data['name']));
            $file = $client->createFile($uri);

            if (array_key_exists('content', $data) && $data['content'] !== null && $data['content'] !== '') {
                $client->putContent($uri, (string) $data['content']);
                $file = $client->info($uri);
            }

            return $this->normalizeFile($file);
        }, '文件已创建');
    }

    /**
     * 逐级补齐目录（上传目录时使用），返回最终目录 URI。
     */
    public function ensureFolder(Request $request)
    {
        $data = $request->validate([
            'uri' => 'nullable|string|max:2000',
            'names' => 'required|array|min:1|max:20',
            'names.*' => 'string|max:255',
        ], [
            'names.required' => '缺少目录名称',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $uri = $this->normalizeUri((string) ($data['uri'] ?? ''), 'cloudreve://my');
            $created = 0;

            foreach ($data['names'] as $name) {
                $name = trim((string) $name);
                if ($name === '' || $name === '.' || $name === '..') {
                    continue;
                }
                $uri = QzyunClient::childUri($uri, $name);
                try {
                    $client->ensureFolder($uri);
                    $created++;
                } catch (QzyunException $e) {
                    throw new QzyunException('创建目录「'.$name.'」失败：'.$e->getMessage());
                }
            }

            return ['uri' => $uri, 'created' => $created];
        }, '目录已就绪');
    }

    /* ------------------------------------------------------------------
     | 直链 / 标签 / 版本 / 活动记录
     * ------------------------------------------------------------------ */

    /**
     * 直链列表（含浏览次数、创建时间）。
     */
    public function directLinks(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);
            $uri = $this->requireUri($request);

            return ['links' => $this->extractDirectLinks($client->extendedInfo($uri))];
        });
    }

    /**
     * 生成（或取回）直链；网页端「获取直链」使用 /file/source。
     */
    public function createDirectLink(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);
            $uri = $this->requireUri($request);
            $client->directLinks([$uri]);

            return ['links' => $this->extractDirectLinks($client->extendedInfo($uri))];
        }, '直链已生成');
    }

    public function deleteDirectLink(Request $request, string $id)
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw new QzyunException('直链标识不合法');
        }

        return $this->respond(function () use ($request, $id) {
            $this->client($request)->deleteDirectLink($id);

            return ['id' => $id];
        }, '直链已删除');
    }

    /**
     * 标签 / 自定义图标 / 重置缩略图：统一走云盘元数据补丁接口。
     *
     * 标签在云盘中就是 `tag:<名称>` 元数据，值为颜色；图标为 customize:emoji / customize:icon_color。
     */
    public function metadata(Request $request)
    {
        $data = $request->validate([
            'uri' => 'required|string|max:2000',
            'tags' => 'nullable|string|max:500',
            'color' => 'nullable|string|max:16',
            'emoji' => 'nullable|string|max:32',
            'reset_thumb' => 'nullable|boolean',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $uri = $this->requireCloudreveUri($data['uri']);
            $info = $client->info($uri);
            $metadata = is_array($info['metadata'] ?? null) ? $info['metadata'] : [];

            $patches = [];

            // 标签：对比现有 tag:* 与目标集合，缺少的新增、多余的移除
            if (array_key_exists('tags', $data) && $data['tags'] !== null) {
                $desired = collect(explode(',', (string) $data['tags']))
                    ->map(fn ($tag) => trim($tag))
                    ->filter(fn ($tag) => $tag !== '' && mb_strlen($tag) <= 32)
                    ->unique()
                    ->values();
                $color = $this->safeColor((string) ($data['color'] ?? '')) ?: '#3b82f6';

                foreach ($metadata as $key => $value) {
                    if (str_starts_with((string) $key, 'tag:') && ! $desired->contains(substr((string) $key, 4))) {
                        $patches[] = ['key' => (string) $key, 'remove' => true];
                    }
                }
                foreach ($desired as $tag) {
                    $patches[] = ['key' => 'tag:'.$tag, 'value' => $color];
                }
            }

            if (array_key_exists('emoji', $data) && $data['emoji'] !== null) {
                $emoji = trim((string) $data['emoji']);
                $patches[] = $emoji === ''
                    ? ['key' => 'customize:emoji', 'remove' => true]
                    : ['key' => 'customize:emoji', 'value' => $emoji];
            }

            if (array_key_exists('color', $data) && $data['color'] !== null) {
                $color = $this->safeColor((string) $data['color']);
                $patches[] = $color === ''
                    ? ['key' => 'customize:icon_color', 'remove' => true]
                    : ['key' => 'customize:icon_color', 'value' => $color];
            }

            if (! empty($data['reset_thumb']) && array_key_exists('thumb:disabled', $metadata)) {
                $patches[] = ['key' => 'thumb:disabled', 'remove' => true];
            }

            if ($patches) {
                $client->patchMetadata([$uri], $patches);
                $info = $client->info($uri);
            }

            return [
                'uri' => $uri,
                'metadata' => is_array($info['metadata'] ?? null) ? $info['metadata'] : [],
                'tags' => $this->extractTags(is_array($info['metadata'] ?? null) ? $info['metadata'] : []),
            ];
        }, '文件信息已更新');
    }

    /**
     * 版本列表：当前版本 + 历史版本（文件 Blob）。
     */
    public function versions(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);
            $uri = $this->requireUri($request);
            $info = $client->extendedInfo($uri);
            $current = (string) ($info['primary_entity'] ?? '');
            $versions = [];

            foreach (($info['extended_info']['entities'] ?? []) as $entity) {
                $id = (string) ($entity['id'] ?? '');
                $versions[] = [
                    'id' => $id,
                    'size' => (int) ($entity['size'] ?? 0),
                    'created_at' => $this->timeText(isset($entity['created_at']) ? (string) $entity['created_at'] : null),
                    'creator' => (string) ($entity['created_by']['nickname'] ?? ''),
                    'policy' => (string) ($entity['storage_policy']['name'] ?? ''),
                    'current' => $id !== '' && $id === $current,
                ];
            }

            usort($versions, static fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

            return ['uri' => $uri, 'current' => $current, 'versions' => $versions];
        });
    }

    public function setVersion(Request $request)
    {
        $data = $request->validate([
            'uri' => 'required|string|max:2000',
            'version' => 'required|string|max:64',
        ], [
            'version.required' => '缺少版本标识',
        ]);

        return $this->respond(function () use ($request, $data) {
            $this->client($request)->setCurrentVersion(
                $this->requireCloudreveUri($data['uri']),
                (string) $data['version']
            );

            return ['version' => (string) $data['version']];
        }, '已切换到该版本');
    }

    public function deleteVersion(Request $request)
    {
        $data = $request->validate([
            'uri' => 'required|string|max:2000',
            'version' => 'required|string|max:64',
        ], [
            'version.required' => '缺少版本标识',
        ]);

        return $this->respond(function () use ($request, $data) {
            $this->client($request)->deleteVersion(
                $this->requireCloudreveUri($data['uri']),
                (string) $data['version']
            );

            return ['version' => (string) $data['version']];
        }, '版本已删除');
    }

    /**
     * 活动记录：把云盘的类型码与内容翻译成可读文案。
     */
    public function activities(Request $request)
    {
        return $this->respond(function () use ($request) {
            $client = $this->client($request);
            $uri = $this->requireUri($request);
            $data = $client->activities($uri, (int) $request->input('page_size', 20), $request->input('next_page_token'));

            $items = [];
            foreach (($data['activities'] ?? []) as $activity) {
                $items[] = [
                    'id' => (string) ($activity['id'] ?? ''),
                    'at' => $this->timeText(isset($activity['created_at']) ? (string) $activity['created_at'] : null),
                    'type' => (int) ($activity['type'] ?? 0),
                    'action' => $this->activityText($activity),
                    'user' => (string) ($activity['edges']['user']['nick'] ?? '匿名访问者'),
                    'ip' => (string) ($activity['ip'] ?? ''),
                ];
            }

            return [
                'activities' => $items,
                'next_page_token' => (string) ($data['pagination']['next_page_token'] ?? ''),
            ];
        });
    }

    protected function activityText(array $activity): string
    {
        $content = is_array($activity['content'] ?? null) ? $activity['content'] : [];

        if (! empty($content['direct_link_id'])) {
            return '获取了直链';
        }
        if (! empty($content['share_id']) || ! empty($content['share'])) {
            return '访问了分享链接';
        }
        if (isset($content['prev_entity']) || isset($content['previous'])) {
            return '更新文件内容';
        }

        $map = [
            1 => '创建了文件',
            2 => '上传了文件',
            3 => '删除了文件',
            4 => '重命名了文件',
            5 => '移动了文件',
            6 => '复制了文件',
            7 => '还原了文件',
            8 => '下载了文件',
        ];

        return $map[(int) ($activity['type'] ?? 0)] ?? '操作记录（类型 '.(int) ($activity['type'] ?? 0).'）';
    }

    /**
     * @return array<int, array{id: string, url: string, downloaded: int, created_at: string}>
     */
    protected function extractDirectLinks(array $info): array
    {
        $links = [];

        foreach (($info['extended_info']['direct_links'] ?? []) as $link) {
            $links[] = [
                'id' => (string) ($link['id'] ?? ''),
                'url' => (string) ($link['url'] ?? ''),
                'downloaded' => (int) ($link['downloaded'] ?? 0),
                'created_at' => $this->timeText(isset($link['created_at']) ? (string) $link['created_at'] : null),
            ];
        }

        return $links;
    }

    /**
     * @return array<int, array{name: string, color: string}>
     */
    protected function extractTags(array $metadata): array
    {
        $tags = [];

        foreach ($metadata as $key => $value) {
            if (str_starts_with((string) $key, 'tag:')) {
                $tags[] = ['name' => substr((string) $key, 4), 'color' => (string) $value];
            }
        }

        return $tags;
    }

    protected function safeColor(string $color): string
    {
        $color = trim($color);

        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : '';
    }

    protected function normalizeCategory(string $category): string
    {
        return in_array($category, ['image', 'video', 'audio', 'document'], true) ? $category : '';
    }

    /**
     * 分类视图 URI：仅根目录支持（与网页端一致，分类是跨目录检索）。
     */
    protected function categoryUri(string $uri, string $category): string
    {
        $rest = trim((string) Str::after($uri, 'cloudreve://'), '/');
        if (str_contains($rest, '/')) {
            return $uri;
        }

        return rtrim($uri, '/').'/?category='.$category;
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

    /**
     * 强制解除文件占用：用删除失败响应里返回的锁定 token 释放上传会话等遗留锁。
     */
    public function unlock(Request $request)
    {
        $data = $request->validate([
            'tokens' => 'required|array|min:1',
            'tokens.*' => 'string|max:200',
        ], [
            'tokens.required' => '没有可解除的占用',
        ]);

        return $this->respond(function () use ($request, $data) {
            $client = $this->client($request);
            $tokens = array_values(array_filter(array_map('strval', $data['tokens'])));

            $client->unlock($tokens);

            return ['count' => count($tokens)];
        }, '已解除占用');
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
}
