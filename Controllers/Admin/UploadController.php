<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin;

use App\Apps\CmsproQzyun\Controllers\Admin\Concerns\PresentsQzyunFiles;
use App\Apps\CmsproQzyun\Controllers\Controller;
use App\Apps\CmsproQzyun\Services\ConnectionService;
use App\Apps\CmsproQzyun\Services\UploadService;
use Illuminate\Http\Request;

/**
 * 后台：分片上传中继（初始化、逐片写入、合并完成、放弃）。
 *
 * 从 FileController 拆出，避免文件管理控制器过长；上传与浏览共用 PresentsQzyunFiles 展示口径。
 */
class UploadController extends Controller
{
    use PresentsQzyunFiles;

    public function __construct(
        protected ConnectionService $connections,
        protected UploadService $uploads,
    ) {
    }

    public function init(Request $request)
    {
        $data = $request->validate([
            'connection_id' => 'nullable|integer|min:0',
            'uri' => 'required|string|max:2000',
            'name' => 'required|string|max:255',
            'size' => 'required|integer|min:0',
            'mime' => 'nullable|string|max:150',
            'last_modified' => 'nullable|integer',
            'overwrite' => 'nullable|boolean',
        ], [
            'name.required' => '缺少文件名',
            'size.required' => '缺少文件大小',
        ]);

        return $this->respond(function () use ($data) {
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
                isset($data['last_modified']) ? (int) $data['last_modified'] : null,
                (bool) ($data['overwrite'] ?? false)
            );

            if (! empty($result['instant'])) {
                $result['file'] = $this->normalizeFile($result['file']);
            }

            return $result;
        }, '上传任务已建立');
    }

    public function chunk(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:64',
            'index' => 'nullable|integer|min:0',
        ], [
            'token.required' => '缺少上传任务标识，请重新发起上传',
        ]);

        return $this->respond(function () use ($request, $data) {
            return $this->uploads->chunk(
                (string) $data['token'],
                (int) ($data['index'] ?? 0),
                (string) $request->getContent(),
                (int) auth('admin')->id()
            );
        }, '分片已接收');
    }

    public function complete(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:64',
            'parts' => 'nullable|array|max:2000',
            'parts.*.index' => 'required_with:parts|integer|min:0',
            'parts.*.etag' => 'required_with:parts|string|max:128',
        ], [
            'token.required' => '缺少上传任务标识，请重新发起上传',
            'parts.*.etag.required_with' => '分片 ETag 不能为空',
        ]);

        return $this->respond(function () use ($data) {
            return $this->normalizeFile($this->uploads->complete(
                (string) $data['token'],
                (int) auth('admin')->id(),
                $data['parts'] ?? []
            ));
        }, '上传完成');
    }

    public function abort(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:64',
        ], [
            'token.required' => '缺少上传任务标识',
        ]);

        return $this->respond(function () use ($data) {
            $this->uploads->abort((string) $data['token'], (int) auth('admin')->id());

            return ['ok' => true];
        }, '已取消上传');
    }

    protected function normalizeUri(string $uri, ?string $fallback = null): string
    {
        $uri = trim($uri);
        if ($uri === '' || ! str_starts_with($uri, 'cloudreve://') || str_contains($uri, '..')) {
            $uri = $fallback ?: 'cloudreve://my';
        }

        return rtrim($uri, '/') ?: 'cloudreve://my';
    }
}
