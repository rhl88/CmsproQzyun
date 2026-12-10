<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>应用设置 - 全栈云盘</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .qz-settings-wrap { padding-bottom: 70px; }
        .qz-setting-card { background: #fff; border-radius: var(--global-border-radius); padding: 20px 24px 10px; }
        .qz-setting-card .layui-form-label { white-space: nowrap; }
        .field-tips { font-size: 14px; color: #5f5f5f; cursor: help; margin-left: 4px; vertical-align: middle; }
        .field-tips:hover { color: #1e9fff; }
        .qz-bottom-bar { position: fixed; left: 0; right: 0; bottom: 0; height: 52px; background: #fff; border-top: 1px solid #e6e6e6; z-index: 999; text-align: right; }
        .qz-bottom-bar .layui-btn { margin: 9px 15px 0 0; }
        .qz-setting-tip { font-size: 12px; color: #5f5f5f; padding-bottom: 10px; }
    </style>
    @include('admin.partials.permission-script')
</head>
<body>
<div class="pear-container qz-settings-wrap" style="padding: 15px;">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="qz-setting-card">
                <div class="qz-setting-tip">这里的设置对全部云盘账号生效；保存后立即作用于文件管理页。</div>
                <form class="layui-form" id="qzSettingForm" lay-filter="qzSettingForm" action="">
                    <div class="layui-tab layui-tab-brief" lay-filter="qzSettingTab">
                        <ul class="layui-tab-title">
                            <li class="layui-this">上传设置</li>
                            <li>显示设置</li>
                        </ul>
                        <div class="layui-tab-content">
                            <div class="layui-tab-item layui-show">
                                <div class="layui-form-item">
                                    <label class="layui-form-label" for="qzChunkMb">切片大小<i class="layui-icon layui-icon-tips field-tips" data-tips="回退中继模式下浏览器每次上传的分片大小（MB），需小于服务器 post_max_size；直传模式按云盘分片大小对齐"></i></label>
                                    <div class="layui-input-inline" style="width: 160px;">
                                        <input type="number" name="client_chunk_mb" id="qzChunkMb" class="layui-input" min="1" max="64" value="{{ (int) $settings['client_chunk_mb'] }}">
                                    </div>
                                    <div class="layui-form-mid" style="color:#999;">MB</div>
                                </div>
                                <div class="layui-form-item">
                                    <label class="layui-form-label" for="qzMaxUpload">文件上限<i class="layui-icon layui-icon-tips field-tips" data-tips="单文件上传上限（MB），云盘存储策略自身也有上限，以两者较小值为准"></i></label>
                                    <div class="layui-input-inline" style="width: 160px;">
                                        <input type="number" name="max_upload_mb" id="qzMaxUpload" class="layui-input" min="1" max="102400" value="{{ (int) $settings['max_upload_mb'] }}">
                                    </div>
                                    <div class="layui-form-mid" style="color:#999;">MB</div>
                                </div>
                                <div class="layui-form-item">
                                    <label class="layui-form-label" for="qzPageSize">每页条数<i class="layui-icon layui-icon-tips field-tips" data-tips="目录一次加载的条目数，范围 10–2000；过大将增加接口耗时"></i></label>
                                    <div class="layui-input-inline" style="width: 160px;">
                                        <input type="number" name="page_size" id="qzPageSize" class="layui-input" min="10" max="2000" value="{{ (int) $settings['page_size'] }}">
                                    </div>
                                </div>
                            </div>
                            <div class="layui-tab-item">
                                <div class="layui-form-item">
                                    <label class="layui-form-label" for="qzDefaultView">默认视图</label>
                                    <div class="layui-input-inline" style="width: 200px;">
                                        <select name="default_view" id="qzDefaultView">
                                            <option value="list" @if($settings['default_view'] === 'list') selected @endif>列表视图</option>
                                            <option value="grid" @if($settings['default_view'] === 'grid') selected @endif>网格视图</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="layui-form-item">
                                    <label class="layui-form-label" for="qzThumb">图片缩略<i class="layui-icon layui-icon-tips field-tips" data-tips="开启后列表与网格展示图片缩略图，缩略图由服务端中转，会略微增加流量"></i></label>
                                    <div class="layui-input-inline">
                                        <input type="checkbox" name="show_thumbnail" id="qzThumb" value="1" lay-skin="switch" lay-text="开启|关闭" @if($settings['show_thumbnail']) checked @endif>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="qz-bottom-bar">
                        <button type="button" class="layui-btn layui-btn-sm" id="qzSaveSetting" lay-submit lay-filter="qzSettingSave" data-permission="cmspro.qzyun.setting">保存设置</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['form', 'layer', 'jquery'], function () {
    var form = layui.form, layer = layui.layer, $ = layui.jquery;

    $.ajaxSetup({
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        statusCode: {
            401: function () {
                layer.msg('登录已过期，请重新登录', { icon: 2, time: 1500 }, function () {
                    top.location.href = '/admin/login';
                });
            }
        }
    });

    $(document).on('mouseenter', '.field-tips', function () {
        var tips = $(this).attr('data-tips');
        if (tips) { layer.tips(tips, this, { tips: [1, '#5f5f5f'], time: 8000, maxWidth: 320 }); }
    }).on('mouseleave', '.field-tips', function () { layer.closeAll('tips'); });

    form.on('submit(qzSettingSave)', function (data) {
        var field = data.field;
        var payload = {
            client_chunk_mb: field.client_chunk_mb,
            max_upload_mb: field.max_upload_mb,
            page_size: field.page_size,
            default_view: field.default_view,
            show_thumbnail: field.show_thumbnail ? 1 : 0
        };

        var index = layer.load(1, { shade: [0.1, '#000'] });

        $.ajax({ url: '/api/admin/cmspro/qzyun/settings', type: 'PUT', data: payload, dataType: 'json' })
            .done(function (res) {
                if (res.code !== 0) { layer.msg(res.message || '保存失败', { icon: 2, time: 3000 }); return; }
                layer.msg('设置已保存', { icon: 1 });
            })
            .fail(function (xhr) {
                if (xhr.status === 401) { return; }
                layer.msg((xhr.responseJSON && xhr.responseJSON.message) || '保存失败', { icon: 2, time: 3000 });
            })
            .always(function () { layer.close(index); });

        return false;
    });
});
</script>
</body>
</html>
