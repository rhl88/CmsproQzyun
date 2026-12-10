<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin;

use App\Apps\CmsproQzyun\Controllers\Controller;
use App\Apps\CmsproQzyun\Services\ConnectionService;
use Illuminate\Http\Request;

/**
 * 后台：云盘分享管理（创建、查看、取消）。
 */
class ShareController extends Controller
{
    public function __construct(protected ConnectionService $connections)
    {
    }

    public function index()
    {
        return view('cmspro.qzyun::Admin.shares.index');
    }

    /**
     * 分享页的轻量连接列表（分享权限即可读取，不要求账号管理权限）。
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
                ])
                ->all();
        });
    }

    /**
     * 分享列表：站点用游标分页（不返回总数），接口返回本页条目 + next_page_token，
     * 前端按「加载更多」追加；per_page 最低 10（云盘限制）。
     */
    public function list(Request $request)
    {
        return $this->respond(function () use ($request) {
            $connection = $this->connections->resolve((int) $request->input('connection_id', 0) ?: null);
            $client = $this->connections->client((int) $connection->id);

            $page = max(1, (int) $request->input('page', 1));
            $perPage = (int) $request->input('per_page', $request->input('page_size', 20));
            $perPage = max(10, min(100, $perPage));
            $nextToken = trim((string) $request->input('next_page_token', ''));

            $data = $client->shares($page, $perPage, $nextToken ?: null);

            $shares = [];
            foreach (($data['shares'] ?? []) ?: [] as $share) {
                $shares[] = [
                    'id' => (string) ($share['id'] ?? ''),
                    'name' => (string) ($share['name'] ?? ''),
                    'url' => (string) ($share['url'] ?? ''),
                    'visited' => (int) ($share['visited'] ?? 0),
                    'unlocked' => (bool) ($share['unlocked'] ?? false),
                    'password_protected' => (bool) ($share['password_protected'] ?? false),
                    'password' => (string) ($share['password'] ?? ''),
                    'source_type' => (int) ($share['source_type'] ?? 0),
                    'created_at' => $this->timeText(isset($share['created_at']) ? (string) $share['created_at'] : null),
                    'expired' => (bool) ($share['expired'] ?? false),
                    'size' => (int) ($share['size'] ?? 0),
                    'is_private' => (bool) ($share['is_private'] ?? false),
                    'share_view' => (bool) ($share['share_view'] ?? false),
                ];
            }

            $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];
            $nextPageToken = (string) ($pagination['next_page_token'] ?? '');
            $total = (int) ($pagination['total'] ?? $pagination['total_items'] ?? count($shares));

            return [
                'connection' => $connection->toSafeArray(),
                'items' => $shares,
                'total' => $total,
                'current_page' => $page,
                'per_page' => $perPage,
                'pagination' => $pagination,
                'next_page_token' => $nextPageToken,
                'has_more' => $nextPageToken !== '',
            ];
        });
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'connection_id' => 'nullable|integer|min:0',
            'uri' => 'required|string|max:2000',
            'is_private' => 'nullable|boolean',
            'password' => 'nullable|string|max:32',
            'expire_days' => 'nullable|integer|min:0|max:3650',
            'downloads' => 'nullable|integer|min:0',
            'share_view' => 'nullable|boolean',
        ], [
            'uri.required' => '请先选择要分享的文件',
        ]);

        return $this->respond(function () use ($data, $request) {
            if (! str_starts_with((string) $data['uri'], 'cloudreve://')) {
                throw new \App\Apps\CmsproQzyun\Services\QzyunException('文件路径不合法');
            }

            $connection = $this->connections->resolve((int) ($data['connection_id'] ?? 0) ?: null);
            $client = $this->connections->client((int) $connection->id);

            $url = $client->createShare([
                'uri' => $data['uri'],
                'is_private' => (bool) ($data['is_private'] ?? false),
                'password' => (string) ($data['password'] ?? ''),
                'share_view' => (bool) ($data['share_view'] ?? true),
                'downloads' => (int) ($data['downloads'] ?? 0),
                'expire' => (int) ($data['expire_days'] ?? 0) * 86400,
                'price' => 0,
            ]);

            $url = is_string($url) ? $url : (string) (($url['url'] ?? ''));
            $id = '';
            // 分享 ID 可能是字母数字，也可能带连字符（如 sh-1）
            if (preg_match('#/s/([A-Za-z0-9_-]+)#', $url, $matches)) {
                $id = $matches[1];
            }

            return ['id' => $id, 'url' => $url];
        }, '分享已创建');
    }

    public function destroy(Request $request, $id)
    {
        return $this->respond(function () use ($request, $id) {
            $connection = $this->connections->resolve((int) $request->input('connection_id', 0) ?: null);
            $client = $this->connections->client((int) $connection->id);

            $client->deleteShare((string) $id);

            return ['id' => (string) $id];
        }, '分享已取消');
    }
}
