<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>分享管理 - 全栈云盘</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .qz-share-tip { color: #5f5f5f; font-size: 12px; padding-bottom: 10px; }
    </style>
    @include('admin.partials.permission-script')
</head>
<body>
<div class="pear-container" style="padding: 15px;">
    <div class="layui-row layui-col-space15">
        <div class="layui-col-md12">
            <div class="layui-card">
                <div class="layui-card-body">
                    <div class="qz-share-tip">分享在「文件管理」中右键文件创建；此处用于查看已创建的分享链接、复制链接或取消分享。</div>
                    <form class="layui-form" id="qzShareSearch" lay-filter="qzShareSearch" action="">
                        <div class="layui-inline">
                            <div class="layui-input-inline" style="width: 220px;">
                                <select id="qzShareConn" lay-filter="qzShareConnFilter" aria-label="选择账号"></select>
                            </div>
                        </div>
                        <div class="layui-inline">
                            <button type="button" class="layui-btn layui-btn-sm" id="qzShareReload">刷新</button>
                            <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzShareMore" style="display:none;">加载更多</button>
                            <span class="qz-share-tip" id="qzShareLoaded" style="padding-left:8px;"></span>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="layui-col-md12">
            <div class="layui-card">
                <div class="layui-card-body">
                    <table id="qzShareTable" lay-filter="qzShareTable"></table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['table', 'form', 'layer', 'jquery'], function () {
    var table = layui.table, form = layui.form, layer = layui.layer, $ = layui.jquery;
    var API = '/api/admin/cmspro/qzyun';
    var PERM = 'cmspro.qzyun.share';
    var tableReady = false;
    var connectionId = 0;
    var rows = [];
    var nextToken = '';
    var perPage = 20;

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

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : value).html();
    }

    function hasPerm(code) { return window.hasPermission && window.hasPermission(code); }
    function assertPerm() {
        if (hasPerm(PERM)) { return true; }
        layer.msg('无操作权限', { icon: 2, time: 1000 });
        return false;
    }

    function hidePermButtons() {
        $('td [data-permission], button[data-permission]').each(function () {
            if (!hasPerm($(this).data('permission'))) { $(this).hide(); }
        });
    }

    function request(method, url, payload, done, okMessage, onFinally) {
        $.ajax({ url: API + url, type: method, data: payload, dataType: 'json' })
            .done(function (res) {
                if (res.code !== 0) { layer.msg(res.message || '操作失败', { icon: 2, time: 3000 }); return; }
                if (okMessage) { layer.msg(okMessage, { icon: 1 }); }
                if (done) { done(res.data || {}); }
            })
            .fail(function (xhr) {
                if (xhr.status === 401) { return; }
                layer.msg((xhr.responseJSON && xhr.responseJSON.message) || '请求失败', { icon: 2, time: 3000 });
            })
            .always(function () { if (onFinally) { onFinally(); } });
    }

    var cols = [[
        { field: 'name', title: '分享名称', minWidth: 220, templet: function (d) { return esc(d.name); } },
        { field: 'source_type', title: '类型', width: 90, align: 'center', templet: function (d) {
            return d.source_type === 1 ? '文件夹' : '文件';
        } },
        { field: 'password_protected', title: '密码', width: 130, align: 'center', templet: function (d) {
            return d.password_protected ? esc(d.password || '已设置') : '无';
        } },
        { field: 'visited', title: '访问量', width: 90, align: 'center' },
        { field: 'expired', title: '状态', width: 100, align: 'center', templet: function (d) {
            return d.expired ? '<span class="layui-badge layui-bg-gray">已过期</span>' : '<span class="layui-badge layui-bg-green">有效</span>';
        } },
        { field: 'created_at', title: '创建时间', width: 170, align: 'center', templet: function (d) { return esc(d.created_at || '-'); } },
        { title: '操作', width: 230, align: 'center', fixed: 'right', templet: function () {
            return '<a class="layui-btn layui-btn-xs" lay-event="open">打开</a>'
                + '<a class="layui-btn layui-btn-xs layui-btn-normal" lay-event="copy">复制链接</a>'
                + '<a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="del" data-permission="' + PERM + '">取消</a>';
        } }
    ]];

    function renderTable() {
        if (tableReady) {
            table.reload('qzShareTable', { data: rows, page: { curr: 1 } });
            updateMore();
            return;
        }

        table.render({
            elem: '#qzShareTable',
            id: 'qzShareTable',
            data: rows,
            page: { layout: ['count', 'prev', 'page', 'next', 'limit'], groups: 5, limit: 20, limits: [20, 50, 100] },
            cols: cols,
            skin: false,
            text: { none: '暂无分享，去「文件管理」右键文件创建' },
            done: function () { hidePermButtons(); }
        });
        tableReady = true;
        updateMore();
    }

    function updateMore() {
        var more = $('#qzShareMore');
        if (!more.length) { return; }
        more.toggle(nextToken !== '');
        $('#qzShareLoaded').text(rows.length ? '已加载 ' + rows.length + ' 条' : '');
    }

    function fetchShares(reset) {
        var payload = { connection_id: connectionId, per_page: perPage };
        if (!reset && nextToken) { payload.next_page_token = nextToken; }

        var loading = layer.load(1, { shade: [0.1, '#000'] });
        request('GET', '/shares', payload, function (data) {
            var items = data.items || [];
            rows = reset ? items : rows.concat(items);
            nextToken = data.next_page_token || '';
            renderTable();
        }, null, function () { layer.close(loading); });
    }

    function reload() {
        rows = [];
        nextToken = '';
        fetchShares(true);
    }

    function loadConnections() {
        request('GET', '/shares/connections', {}, function (data) {
            var list = data || [];
            var html = '';
            list.forEach(function (item) { html += '<option value="' + item.id + '">' + esc(item.name) + '</option>'; });
            $('#qzShareConn').html(html || '<option value="0">未配置账号</option>');
            connectionId = list.length ? list[0].id : 0;
            form.render('select', 'qzShareSearch');
            reload();
        });
    }

    form.on('select(qzShareConnFilter)', function (data) {
        connectionId = parseInt(data.value, 10) || 0;
        reload();
    });
    $('#qzShareReload').on('click', reload);
    $('#qzShareMore').on('click', function () { fetchShares(false); });

    table.on('tool(qzShareTable)', function (obj) {
        var row = obj.data;
        if (obj.event === 'open') { window.open(row.url, '_blank'); }
        if (obj.event === 'copy') {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(row.url).then(function () { layer.msg('已复制', { icon: 1 }); });
            } else {
                layer.prompt({ title: '复制链接', value: row.url, formType: 0 }, function () { layer.closeAll('prompt'); });
            }
        }
        if (obj.event === 'del') {
            if (!assertPerm()) { return; }
            layer.confirm('确定取消分享「' + esc(row.name) + '」吗？取消后原链接立即失效。', { icon: 3, shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
                var loading = layer.load(1, { shade: [0.1, '#000'] });
                request('DELETE', '/shares/' + row.id, { connection_id: connectionId }, function () {
                    layer.close(index);
                    layer.msg('已取消分享', { icon: 1 });
                    reload();
                }, null, function () { layer.close(loading); });
            });
        }
    });

    loadConnections();
});
</script>
</body>
</html>
