<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin;

use App\Apps\CmsproQzyun\Controllers\Controller;
use App\Apps\CmsproQzyun\Services\ConnectionService;
use Illuminate\Http\Request;

/**
 * 后台：云盘账号连接管理（站点地址 + 登录邮箱 + 登录密码）。
 */
class ConnectionController extends Controller
{
    public function __construct(protected ConnectionService $connections)
    {
    }

    public function index()
    {
        return view('cmspro.qzyun::Admin.connections.index');
    }

    public function list(Request $request)
    {
        return $this->respond(function () use ($request) {
            $paginator = $this->connections->paginateForAdmin(
                trim((string) $request->input('keyword', '')),
                max(1, min(100, (int) $request->input('per_page', 15))),
                trim((string) $request->input('base_url', ''))
            );

            return [
                'items' => collect($paginator->items())
                    ->map(fn ($connection) => $connection->toEditArray())
                    ->all(),
                'total' => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
            ];
        });
    }

    /**
     * 已配置的站点清单，供列表按站点筛选（一个站点下可以有多个账号）。
     */
    public function sites()
    {
        return $this->respond(fn () => $this->connections->sites());
    }

    public function show($id)
    {
        return $this->respond(fn () => $this->connections->findOrFailForAdmin((int) $id)->toEditArray());
    }

    public function store(Request $request)
    {
        $data = $this->validateConnection($request, true);

        return $this->respond(function () use ($data) {
            [$connection, $error] = $this->connections->create($data);

            return ['connection' => $connection->toEditArray(), 'login_error' => $error];
        }, '连接已添加');
    }

    public function update($id, Request $request)
    {
        $data = $this->validateConnection($request, false);

        return $this->respond(function () use ($id, $data) {
            [$connection, $error] = $this->connections->update((int) $id, $data);

            return ['connection' => $connection->toEditArray(), 'login_error' => $error];
        }, '连接已更新');
    }

    public function destroy($id)
    {
        return $this->respond(function () use ($id) {
            $this->connections->delete((int) $id);

            return ['id' => (int) $id];
        }, '连接已删除');
    }

    /**
     * 用已保存的凭据重新模拟登录。
     */
    public function test($id)
    {
        return $this->respond(fn () => $this->connections->testSaved((int) $id), '登录成功');
    }

    /**
     * 用表单里尚未保存的参数测试登录。
     */
    public function testParams(Request $request)
    {
        $data = $this->validateConnection($request, true);

        return $this->respond(fn () => $this->connections->test($data), '登录成功');
    }

    protected function validateConnection(Request $request, bool $requirePassword): array
    {
        return $request->validate([
            'name' => 'required|string|max:100',
            'base_url' => 'required|string|max:255',
            'email' => 'required|string|max:190',
            'password' => ($requirePassword ? 'required' : 'nullable').'|string|max:190',
            'root_uri' => 'nullable|string|max:255',
            'status' => 'nullable|integer|in:0,1',
            'sort' => 'nullable|integer|min:0|max:99999',
            'remark' => 'nullable|string|max:500',
        ], [
            'name.required' => '请填写连接名称',
            'base_url.required' => '请填写云盘站点地址',
            'email.required' => '请填写登录邮箱',
            'password.required' => '请填写登录密码',
        ]);
    }
}
