<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin;

use App\Apps\CmsproQzyun\Controllers\Controller;
use App\Apps\CmsproQzyun\Services\SettingService;
use Illuminate\Http\Request;

/**
 * 后台：应用设置（上传与显示偏好）。
 */
class SettingController extends Controller
{
    public function __construct(protected SettingService $settings)
    {
    }

    public function index()
    {
        return view('cmspro.qzyun::Admin.settings.index', [
            'settings' => $this->settings->all(),
        ]);
    }

    public function show()
    {
        return $this->respond(fn () => $this->settings->all());
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'client_chunk_mb' => 'required|integer|min:1|max:64',
            'max_upload_mb' => 'required|integer|min:1|max:102400',
            'default_view' => 'required|string|in:list,grid',
            'page_size' => 'required|integer|min:10|max:2000',
            'show_thumbnail' => 'nullable|boolean',
        ], [
            'client_chunk_mb.*' => '上传切片大小需在 1–64 MB 之间',
            'max_upload_mb.*' => '单文件上限需在 1–102400 MB 之间',
            'page_size.*' => '每页条数需在 10–2000 之间',
        ]);

        return $this->respond(fn () => $this->settings->save($data), '设置已保存');
    }
}
