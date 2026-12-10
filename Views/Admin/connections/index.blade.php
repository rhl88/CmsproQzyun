<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>账号管理 - 全栈云盘</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .qz-url { max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .qz-page-tip { color: #5f5f5f; font-size: 12px; padding-bottom: 10px; }
    </style>
    @include('admin.partials.permission-script')
</head>
<body>
<div class="pear-container" style="padding: 15px;">
    <div class="layui-row layui-col-space15">
        <div class="layui-col-md12">
            <div class="layui-card">
                <div class="layui-card-body">
                    <div class="qz-page-tip">支持多个站点、每个站点多个账号：站点地址 + 登录邮箱 + 登录密码保存后自动模拟登录，令牌失效会自动续期；续期失败请点「测试登录」重新登录。</div>
                    <form class="layui-form" id="qzSearchForm" lay-filter="qzSearchForm" action="">
                        <div class="layui-inline">
                            <div class="layui-input-inline" style="width: 230px;">
                                <select id="qzSite" lay-filter="qzSiteFilter" aria-label="按站点筛选"></select>
                            </div>
                        </div>
                        <div class="layui-inline">
                            <div class="layui-input-inline" style="width: 240px;">
                                <input type="text" name="keyword" id="qzKeyword" placeholder="连接名称 / 站点 / 邮箱" class="layui-input" autocomplete="off">
                            </div>
                        </div>
                        <div class="layui-inline">
                            <button type="button" class="layui-btn layui-btn-sm" id="qzSearch">查询</button>
                            <button type="reset" class="layui-btn layui-btn-sm layui-btn-primary" id="qzReset">重置</button>
                            <button type="button" class="layui-btn layui-btn-sm layui-btn-normal" id="qzAdd" data-permission="cmspro.qzyun.connection">
                                <i class="fa fa-plus" aria-hidden="true"></i> 新增账号
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="layui-col-md12">
            <div class="layui-card">
                <div class="layui-card-body">
                    <table id="qzConnTable" lay-filter="qzConnTable"></table>
                </div>
            </div>
        </div>
    </div>
</div>

@include('cmspro.qzyun::Admin.connections.form')

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['table', 'form', 'layer', 'jquery'], function () {
    var table = layui.table, form = layui.form, layer = layui.layer, $ = layui.jquery;
    var API = '/api/admin/cmspro/qzyun';
    var PERM = 'cmspro.qzyun.connection';
    var tableReady = false;
    var currentId = 0;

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
        $('button[data-permission], td [data-permission]').each(function () {
            if (!hasPerm($(this).data('permission'))) { $(this).hide(); }
        });
    }
    hidePermButtons();

    function busy() {
        var index = layer.load(1, { shade: [0.1, '#000'] });
        return function () { layer.close(index); };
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
        { field: 'id', title: 'ID', width: 70, align: 'center' },
        { field: 'name', title: '连接名称', minWidth: 150, templet: function (d) { return esc(d.name); } },
        { field: 'base_url', title: '站点地址', minWidth: 220, templet: function (d) {
            return '<div class="qz-url" title="' + esc(d.base_url) + '">' + esc(d.base_url) + '</div>';
        } },
        { field: 'email', title: '登录邮箱', width: 190, templet: function (d) { return esc(d.email); } },
        { field: 'status', title: '状态', width: 80, align: 'center', templet: function (d) {
            return d.status === 1 ? '<span class="layui-badge layui-bg-green">启用</span>' : '<span class="layui-badge layui-bg-gray">禁用</span>';
        } },
        { field: 'last_login_at', title: '最近登录', width: 170, align: 'center', templet: function (d) { return esc(d.last_login_at || '-'); } },
        { field: 'last_error', title: '最近错误', minWidth: 160, templet: function (d) { return esc(d.last_error || '-'); } },
        { title: '操作', width: 190, align: 'center', fixed: 'right', templet: function () {
            return '<a class="layui-btn layui-btn-xs" lay-event="test" data-permission="' + PERM + '">测试</a>'
                + '<a class="layui-btn layui-btn-xs layui-btn-normal" lay-event="edit" data-permission="' + PERM + '">编辑</a>'
                + '<a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="del" data-permission="' + PERM + '">删除</a>';
        } }
    ]];

    function searchWhere() {
        return { keyword: $('#qzKeyword').val(), base_url: $('#qzSite').val() || '' };
    }

    function reload() {
        var where = searchWhere();
        if (tableReady) {
            table.reload('qzConnTable', { where: where, page: { curr: 1 } });
            loadSites();
            return;
        }
        table.render({
            elem: '#qzConnTable',
            id: 'qzConnTable',
            url: API + '/connections',
            where: where,
            request: { pageName: 'page', limitName: 'per_page' },
            parseData: function (res) {
                return {
                    code: res.code,
                    msg: res.message,
                    count: (res.data && res.data.total) || 0,
                    data: (res.data && res.data.items) || []
                };
            },
            page: { layout: ['count', 'prev', 'page', 'next', 'limit'], groups: 5, limit: 15, limits: [15, 30, 50] },
            cols: cols,
            skin: false,
            done: function () { hidePermButtons(); }
        });
        tableReady = true;
        loadSites();
    }
    function loadSites() {
        request('GET', '/connections/sites', {}, function (data) {
            var current = $('#qzSite').val() || '';
            var html = '<option value="">全部站点</option>';
            (data || []).forEach(function (site) {
                html += '<option value="' + esc(site.base_url) + '">' + esc(site.base_url) + '（' + site.total + ' 个账号）</option>';
            });
            $('#qzSite').html(html);
            if (current && $('#qzSite option').filter(function () { return this.value === current; }).length) {
                $('#qzSite').val(current);
            }
            form.render('select', 'qzSearchForm');
        });
    }

    form.on('select(qzSiteFilter)', function () { reload(); });
    $('#qzSearch').on('click', reload);
    $('#qzReset').on('click', function () {
        setTimeout(function () {
            $('#qzSite').val('');
            form.render('select', 'qzSearchForm');
            reload();
        }, 10);
    });

    reload();

    function openForm(title, row) {
        if (!assertPerm()) { return; }
        currentId = row ? row.id : 0;

        if (!row) {
            fillForm(null);
            showFormLayer(title);
            return;
        }

        // 列表只给掩码密码，编辑时按单条详情取明文回填
        var release = busy();
        request('GET', '/connections/' + row.id, {}, function (data) {
            fillForm(data);
            showFormLayer(title);
        }, null, release);
    }

    function fillForm(row) {
        $('#qzConnForm')[0].reset();
        $('#qzConnId').val(row ? row.id : 0);
        $('#qzConnForm input[name=name]').val(row ? row.name : '');
        $('#qzConnForm input[name=base_url]').val(row ? row.base_url : 'https://pan.qzyun.net');
        $('#qzConnForm input[name=email]').val(row ? row.email : '');
        $('#qzConnForm input[name=password]').val(row ? (row.password || '') : '');
        $('#qzConnForm input[name=root_uri]').val(row ? (row.root_uri || 'cloudreve://my') : 'cloudreve://my');
        $('#qzConnForm input[name=sort]').val(row ? row.sort : 0);
        $('#qzConnForm textarea[name=remark]').val(row ? (row.remark || '') : '');
        $('#qzConnForm input[name=status]').prop('checked', row ? row.status === 1 : true);
        form.render(null, 'qzConnForm');
    }

    function showFormLayer(title) {
        layer.open({
            type: 1,
            title: title,
            area: ['640px', '580px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: $('#qzConnBox'),
            btn: ['保存', '测试登录', '取消'],
            yes: function (index) { submitForm(index); },
            btn2: function () { testForm(); return false; },
            success: function () { $('#qzConnBox').show(); hidePermButtons(); },
            end: function () { $('#qzConnBox').hide(); }
        });
    }

    function formPayload() {
        return {
            name: $('#qzConnForm input[name=name]').val(),
            base_url: $('#qzConnForm input[name=base_url]').val(),
            email: $('#qzConnForm input[name=email]').val(),
            password: $('#qzConnForm input[name=password]').val(),
            root_uri: $('#qzConnForm input[name=root_uri]').val(),
            status: $('#qzConnForm input[name=status]').prop('checked') ? 1 : 0,
            sort: $('#qzConnForm input[name=sort]').val() || 0,
            remark: $('#qzConnForm textarea[name=remark]').val()
        };
    }

    function testForm() {
        if (!assertPerm()) { return; }
        var payload = formPayload();
        if (!payload.base_url || !payload.email || !payload.password) {
            layer.msg('请先填写站点地址、邮箱与密码', { icon: 2 });
            return;
        }
        var release = busy();
        request('POST', '/connections/test', payload, function (data) {
            var name = data.user && (data.user.nickname || data.user.email) || '';
            layer.msg('登录成功' + (data.title ? '：' + data.title : '') + (name ? '（' + name + '）' : ''), { icon: 1, time: 2500 });
        }, null, release);
    }

    function submitForm(index) {
        if (!assertPerm()) { return false; }
        var payload = formPayload();
        var method = currentId ? 'PUT' : 'POST';
        var url = currentId ? '/connections/' + currentId : '/connections';

        var release = busy();
        request(method, url, payload, function (data) {
            layer.close(index);
            if (data.login_error) {
                layer.msg('账号已保存，但自动登录失败：' + data.login_error, { icon: 0, time: 4000 });
            } else {
                layer.msg('账号已保存并登录成功', { icon: 1 });
            }
            reload();
        }, null, release);
        return false;
    }

    $('#qzAdd').on('click', function () { openForm('新增云盘账号', null); });

    table.on('tool(qzConnTable)', function (obj) {
        if (!assertPerm()) { return; }
        var row = obj.data;
        if (obj.event === 'edit') { openForm('编辑云盘账号', row); }
        if (obj.event === 'test') {
            var release = busy();
            request('POST', '/connections/' + row.id + '/test', {}, function (data) {
                layer.msg('登录成功' + (data.title ? '：' + data.title : ''), { icon: 1 });
                reload();
            }, null, release);
        }
        if (obj.event === 'del') {
            layer.confirm('确定删除连接「' + esc(row.name) + '」吗？仅删除本地配置，不影响云盘文件。', { icon: 3, shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
                var release = busy();
                request('DELETE', '/connections/' + row.id, {}, function () {
                    layer.close(index);
                    layer.msg('已删除', { icon: 1 });
                    reload();
                }, null, release);
            });
        }
    });
});
</script>
</body>
</html>
