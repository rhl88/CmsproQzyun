<script>
/* 全栈云盘后台文件管理交互层：列表/网格视图、右键菜单、分片上传、预览、分享、回收站。 */
window.QZFiles = (function () {
    var form = layui.form, layer = layui.layer, $ = layui.jquery;
    var API = '/api/admin/cmspro/qzyun';
    var CFG = {
        chunkSize: {{ (int) $settings['client_chunk_mb'] }} * 1024 * 1024,
        maxMb: {{ (int) $settings['max_upload_mb'] }},
        view: '{{ $settings['default_view'] }}',
        thumb: {{ $settings['show_thumbnail'] ? 'true' : 'false' }}
    };
    var PERM = 'cmspro.qzyun.manage';

    var S = {
        connectionId: 0,
        uri: 'cloudreve://my',
        rootUri: 'cloudreve://my',
        files: [],
        crumbs: [],
        trash: false,
        view: CFG.view === 'grid' ? 'grid' : 'list',
        selected: {},
        sort: 'name',
        sortDir: 'asc',
        picker: { mode: 'move', uri: 'cloudreve://my' },
        conns: [],
        uploading: false,
        uploadQueue: []
    };

    /* ---------------- 基础工具 ---------------- */

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : value).html();
    }

    function sizeText(size) {
        size = Number(size) || 0;
        if (size <= 0) { return '0 B'; }
        if (size < 1024) { return size + ' B'; }
        if (size < 1048576) { return (size / 1024).toFixed(1) + ' KB'; }
        if (size < 1073741824) { return (size / 1048576).toFixed(1) + ' MB'; }
        return (size / 1073741824).toFixed(2) + ' GB';
    }

    function errorText(xhr) {
        if (xhr.status === 401) { return ''; }
        return (xhr.responseJSON && xhr.responseJSON.message) || '请求失败';
    }

    // 统一异步封装：默认带全局 loading（关掉重复点击），opts.silent 可跳过
    function api(method, path, data, opts) {
        opts = opts || {};
        var loading = opts.silent ? null : layer.load(1, { shade: [0.1, '#000'] });

        return new Promise(function (resolve, reject) {
            $.ajax({ url: API + path, type: method, data: data || {}, dataType: 'json' })
                .done(function (res) {
                    if (!res || res.code !== 0) {
                        layer.msg((res && res.message) || '操作失败', { icon: 2, time: 3000 });
                        reject(res);
                        return;
                    }
                    resolve(res.data || {});
                })
                .fail(function (xhr) {
                    if (xhr.status === 401) {
                        layer.msg('登录已过期，请重新登录', { icon: 2, time: 1500 }, function () {
                            top.location.href = '/admin/login';
                        });
                        reject(xhr);
                        return;
                    }
                    layer.msg(errorText(xhr), { icon: 2, time: 3000 });
                    reject(xhr);
                })
                .always(function () { if (loading !== null) { layer.close(loading); } });
        });
    }

    function hasPerm(code) {
        return !code || (window.hasPermission && window.hasPermission(code));
    }

    function hidePermButtons() {
        $('[data-permission]').each(function () {
            var el = $(this);
            if (!hasPerm(el.data('permission'))) { el.hide(); }
        });
    }

    function assertPerm() {
        if (hasPerm(PERM)) { return true; }
        layer.msg('无操作权限', { icon: 2, time: 1000 });
        return false;
    }

    function selectedList() {
        return S.files.filter(function (f) { return !!S.selected[f.uri]; });
    }

    /* ---------------- 连接与导航 ---------------- */

    function init() {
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

        $('#qzUploadHint').text('单文件上限 ' + CFG.maxMb + ' MB，超过 10 GB 请使用云盘客户端');
        hidePermButtons();
        bindEvents();
        loadConnections();
    }

    // 记住上次选中的账号，多站点 / 多账号切换后刷新不丢失上下文
    var CONN_STORAGE_KEY = 'cmspro.qzyun.connection';

    function savedConnectionId() {
        try { return parseInt(window.localStorage.getItem(CONN_STORAGE_KEY), 10) || 0; } catch (e) { return 0; }
    }

    function rememberConnectionId(id) {
        try { window.localStorage.setItem(CONN_STORAGE_KEY, String(id)); } catch (e) {}
    }

    function loadConnections() {
        api('GET', '/files/connections').then(function (list) {
            var html = '';
            list.forEach(function (item) { html += '<option value="' + item.id + '">' + esc(item.name) + '</option>'; });
            if (!list.length) {
                $('#qzCapacity').text('');
                layer.msg('尚未配置云盘账号，请先在「账号管理」中添加并测试连接', { icon: 0, time: 4000 });
                return;
            }
            $('#qzConnection').html(html);
            S.conns = list;

            var preferred = savedConnectionId();
            var picked = null;
            list.forEach(function (conn) { if (conn.id === preferred) { picked = conn; } });
            if (!picked) { picked = list[0]; }

            S.connectionId = picked.id;
            S.rootUri = picked.root_uri || 'cloudreve://my';
            $('#qzConnection').val(String(picked.id));
            browse(S.rootUri);
        }).catch(function () {});
    }

    function browse(uri) {
        S.trash = String(uri).indexOf('cloudreve://trash') === 0;

        var promise = S.trash
            ? api('GET', '/files/trash', { connection_id: S.connectionId })
            : api('GET', '/files', {
                connection_id: S.connectionId,
                uri: uri,
                order_by: S.sort,
                order_direction: S.sortDir
            });

        promise.then(function (data) {
            S.connectionId = (data.connection && data.connection.id) || S.connectionId;
            S.uri = data.uri || uri;
            S.files = data.files || [];
            S.crumbs = S.trash
                ? [{ name: '回收站', uri: 'cloudreve://trash' }]
                : (data.breadcrumb || []);
            S.selected = {};
            syncTrashMode();
            renderCrumbs();
            renderRows();
            if (data.capacity) { renderCapacity(data.capacity); }
        }).catch(function () {});
    }

    function syncTrashMode() {
        var isTrash = S.trash;
        $('#qzUpload, #qzNewFolder, #qzNewFile').toggle(!isTrash);
        $('#qzTrashBtn').html(isTrash
            ? '<i class="fa fa-home" aria-hidden="true"></i> 返回文件'
            : '<i class="fa fa-trash-o" aria-hidden="true"></i> 回收站');
        $('#qzRestoreBtn, #qzPurgeBtn, #qzEmptyTrash').toggle(isTrash);
        hidePermButtons();
    }

    function renderCrumbs() {
        var html = '';
        S.crumbs.forEach(function (crumb, index) {
            if (index > 0) { html += '<span class="qz-crumb-sep">/</span>'; }
            var current = index === S.crumbs.length - 1;
            html += '<button type="button" class="qz-crumb-item' + (current ? ' current' : '') + '" data-uri="' + esc(crumb.uri) + '">' + esc(crumb.name) + '</button>';
        });
        $('#qzCrumb').html(html);
    }

    function renderCapacity(capacity) {
        var total = Number(capacity.total) || 0;
        var used = Number(capacity.used) || 0;
        if (!total) { $('#qzCapacity').text('容量：未获取'); return; }
        $('#qzCapacity').html('已用 <b>' + sizeText(used) + '</b> / ' + sizeText(total) + '（' + (capacity.percent || 0) + '%）');
    }

    /* ---------------- 渲染 ---------------- */

    function visibleFiles() {
        var keyword = $.trim($('#qzFilter').val() || '').toLowerCase();
        if (!keyword) { return S.files; }
        return S.files.filter(function (f) { return String(f.name).toLowerCase().indexOf(keyword) >= 0; });
    }

    function fileIcon(file) {
        if (file.is_dir) { return 'fa-folder'; }
        var kind = file.preview_kind;
        if (kind === 'image') { return 'fa-file-image-o'; }
        if (kind === 'video') { return 'fa-file-video-o'; }
        if (kind === 'audio') { return 'fa-file-audio-o'; }
        if (kind === 'pdf') { return 'fa-file-pdf-o'; }
        if (kind === 'text') { return 'fa-file-text-o'; }
        var name = String(file.name).toLowerCase();
        if (/\.(zip|rar|7z|tar|gz|bz2)$/.test(name)) { return 'fa-file-archive-o'; }
        return 'fa-file-o';
    }

    function thumbUrl(file) {
        return API + '/files/thumb?connection_id=' + S.connectionId + '&uri=' + encodeURIComponent(file.uri);
    }

    function renderRows() {
        var list = visibleFiles();
        var tbody = $('#qzTableBody').empty();

        list.forEach(function (file) {
            var checked = S.selected[file.uri] ? ' checked' : '';
            var icon = file.is_dir
                ? '<i class="fa ' + fileIcon(file) + '" aria-hidden="true"></i>'
                : (CFG.thumb && file.thumb && file.preview_kind === 'image'
                    ? '<img class="qz-thumb" src="' + thumbUrl(file) + '" alt="" onerror="this.style.display=\'none\'">'
                    : '<i class="fa ' + fileIcon(file) + '" aria-hidden="true"></i>');

            var actions = S.trash
                ? '<a class="qz-act" data-action="restore" data-uri="' + esc(file.uri) + '">还原</a>'
                    + '<a class="qz-act danger" data-action="purge" data-uri="' + esc(file.uri) + '">彻底删除</a>'
                : (file.is_dir ? '' : '<a class="qz-act" data-action="download" data-uri="' + esc(file.uri) + '">下载</a>')
                    + '<a class="qz-act" data-action="rename" data-uri="' + esc(file.uri) + '">重命名</a>'
                    + '<a class="qz-act danger" data-action="delete" data-uri="' + esc(file.uri) + '">删除</a>';

            tbody.append('<tr data-uri="' + esc(file.uri) + '" class="' + (S.selected[file.uri] ? 'selected' : '') + '">'
                + '<td><input type="checkbox" class="qz-check qz-row-check" data-uri="' + esc(file.uri) + '"' + checked + ' aria-label="选择文件"></td>'
                + '<td><div class="qz-name ' + (file.is_dir ? 'dir' : '') + '" data-uri="' + esc(file.uri) + '">' + icon
                + '<span class="qz-name-text" title="' + esc(file.name) + '">' + esc(file.name) + '</span></div></td>'
                + '<td>' + (file.is_dir ? '-' : sizeText(file.size)) + '</td>'
                + '<td>' + esc(file.updated_at || '-') + '</td>'
                + '<td>' + actions + '</td>'
                + '</tr>');
        });

        renderGrid(list);
        updateStats(list);
        $('#qzEmpty').toggle(list.length === 0);
        $('#qzTableWrap').toggle(S.view === 'list');
        $('#qzGrid').toggle(S.view === 'grid');
    }

    function renderGrid(list) {
        if (S.view !== 'grid') { return; }
        var grid = $('#qzGrid').empty();
        list.forEach(function (file) {
            var thumb = (CFG.thumb && file.thumb && file.preview_kind === 'image')
                ? '<img src="' + thumbUrl(file) + '" alt="" onerror="this.style.visibility=\'hidden\'">'
                : '<i class="fa ' + fileIcon(file) + '" aria-hidden="true"></i>';
            grid.append('<div class="qz-card ' + (file.is_dir ? 'dir' : '') + (S.selected[file.uri] ? ' selected' : '') + '" data-uri="' + esc(file.uri) + '">'
                + '<div class="qz-card-thumb">' + thumb + '</div>'
                + '<div class="qz-card-name" title="' + esc(file.name) + '">' + esc(file.name) + '</div>'
                + '</div>');
        });
    }

    function updateStats(list) {
        var dirs = 0, files = 0, total = 0;
        (list || S.files).forEach(function (file) {
            if (file.is_dir) { dirs++; } else { files++; total += Number(file.size) || 0; }
        });
        $('#qzStatDirs').text(dirs);
        $('#qzStatFiles').text(files);
        $('#qzStatSize').text(sizeText(total));

        var count = selectedList().length;
        $('#qzStatSelected').text(count ? '，已选中 ' + count + ' 项' : '');
        $('#qzBatchDownload, #qzBatchMove, #qzBatchCopy, #qzBatchDelete').toggle(count > 0 && !S.trash);
        $('#qzCheckAll').prop('checked', count > 0 && count === visibleFiles().length);
    }

    /* ---------------- 选择 ---------------- */

    function toggleSelect(uri, checked) {
        if (checked) { S.selected[uri] = true; } else { delete S.selected[uri]; }
        $('tr[data-uri="' + uri + '"], .qz-card[data-uri="' + uri + '"]').toggleClass('selected', !!checked);
        $('.qz-row-check[data-uri="' + uri + '"]').prop('checked', !!checked);
        updateStats(visibleFiles());
    }

    function findFile(uri) {
        var found = null;
        S.files.forEach(function (file) { if (file.uri === uri) { found = file; } });
        return found;
    }

    /* ---------------- 操作 ---------------- */

    function openFile(file) {
        if (!file) { return; }
        if (file.is_dir) { browse(file.uri); return; }
        preview(file);
    }

    function preview(file) {
        api('GET', '/files/preview', { connection_id: S.connectionId, uri: file.uri }).then(function (data) {
            var html;
            var url = data.url;
            if (data.kind === 'image') {
                html = '<img src="' + esc(url) + '" alt="' + esc(data.name) + '">';
            } else if (data.kind === 'video') {
                html = '<video src="' + esc(url) + '" controls autoplay></video>';
            } else if (data.kind === 'audio') {
                html = '<audio src="' + esc(url) + '" controls autoplay></audio>';
            } else if (data.kind === 'pdf' || data.kind === 'text') {
                html = '<iframe src="' + esc(url) + '" title="' + esc(data.name) + '"></iframe>';
            } else {
                layer.msg('该类型暂不支持在线预览，请下载后查看', { icon: 0, time: 2500 });
                return;
            }
            layer.open({
                type: 1,
                title: esc(data.name),
                area: ['80%', '80%'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '<div class="qz-preview">' + html + '</div>'
            });
        }).catch(function () {});
    }

    function downloadOne(file) {
        if (!file || file.is_dir) { return; }
        window.location.href = API + '/files/download?connection_id=' + S.connectionId + '&uri=' + encodeURIComponent(file.uri);
    }

    function batchDownload() {
        var list = selectedList();
        if (!list.length) { return; }
        api('POST', '/files/url', {
            connection_id: S.connectionId,
            uris: list.map(function (f) { return f.uri; }),
            download: 1,
            archive: list.length > 1 ? 1 : 0
        }).then(function (data) {
            var url = data.urls && data.urls[0] && data.urls[0].url;
            if (!url) { layer.msg('云盘未返回下载地址', { icon: 2 }); return; }
            window.open(url, '_blank');
        }).catch(function () {});
    }

    function createFolder() {
        if (!assertPerm()) { return; }
        layer.prompt({ title: '新建文件夹', formType: 0, shade: [0.5, '#000'], shadeClose: 0 }, function (value, index) {
            var name = $.trim(value || '');
            if (!name) { return; }
            api('POST', '/files/folder', { connection_id: S.connectionId, uri: S.uri, name: name }).then(function () {
                layer.close(index);
                layer.msg('文件夹已创建', { icon: 1 });
                browse(S.uri);
            }).catch(function () {});
        });
    }

    function createFile() {
        if (!assertPerm()) { return; }
        layer.prompt({ title: '新建文件', formType: 0, shade: [0.5, '#000'], shadeClose: 0 }, function (value, index) {
            var name = $.trim(value || '');
            if (!name) { return; }
            api('POST', '/files/file', { connection_id: S.connectionId, uri: S.uri, name: name }).then(function () {
                layer.close(index);
                layer.msg('文件已创建', { icon: 1 });
                browse(S.uri);
            }).catch(function () {});
        });
    }

    function renameFile(file) {
        if (!file || !assertPerm()) { return; }
        layer.prompt({ title: '重命名', value: file.name, formType: 0, shade: [0.5, '#000'], shadeClose: 0 }, function (value, index) {
            var name = $.trim(value || '');
            if (!name || name === file.name) { layer.close(index); return; }
            api('POST', '/files/rename', { connection_id: S.connectionId, uri: file.uri, new_name: name }).then(function () {
                layer.close(index);
                layer.msg('重命名成功', { icon: 1 });
                browse(S.uri);
            }).catch(function () {});
        });
    }

    function deleteFiles(files, hard) {
        if (!files.length || !assertPerm()) { return; }
        var tip = hard
            ? '确定彻底删除选中的 ' + files.length + ' 项吗？该操作不可恢复。'
            : '确定删除选中的 ' + files.length + ' 项吗？删除后可在回收站还原。';
        layer.confirm(tip, { icon: 3, title: '删除确认', shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
            api('DELETE', '/files', {
                connection_id: S.connectionId,
                uris: files.map(function (f) { return f.uri; }),
                hard: hard ? 1 : 0
            }).then(function () {
                layer.close(index);
                layer.msg(hard ? '已彻底删除' : '已移入回收站', { icon: 1 });
                browse(S.uri);
            }).catch(function () {});
        });
    }

    function restoreFiles(files) {
        if (!files.length || !assertPerm()) { return; }
        api('POST', '/files/restore', {
            connection_id: S.connectionId,
            uris: files.map(function (f) { return f.uri; })
        }).then(function () {
            layer.msg('已还原', { icon: 1 });
            browse(S.uri);
        }).catch(function () {});
    }

    function emptyTrash() {
        if (!assertPerm()) { return; }
        layer.confirm('确定清空回收站吗？所有文件将被永久删除。', { icon: 3, title: '清空确认', shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
            api('DELETE', '/files/trash', { connection_id: S.connectionId }).then(function () {
                layer.close(index);
                layer.msg('回收站已清空', { icon: 1 });
                browse('cloudreve://trash');
            }).catch(function () {});
        });
    }

    function showInfo(file) {
        if (!file) { return; }
        var rows = [
            ['名称', file.name],
            ['类型', file.is_dir ? '文件夹' : '文件'],
            ['大小', file.is_dir ? '-' : sizeText(file.size)],
            ['创建时间', file.created_at || '-'],
            ['修改时间', file.updated_at || '-'],
            ['位置', file.uri],
            ['可预览', file.preview_kind ? '是（' + file.preview_kind + '）' : '否']
        ];
        $('#qzInfoTable').html(rows.map(function (row) {
            return '<tr><td>' + esc(row[0]) + '</td><td>' + esc(row[1]) + '</td></tr>';
        }).join(''));
        layer.open({
            type: 1,
            title: '属性',
            area: ['520px', '400px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: $('#qzInfoBox'),
            success: function () { $('#qzInfoBox').show(); },
            end: function () { $('#qzInfoBox').hide(); }
        });
    }

    /* ---------------- 分享 ---------------- */

    function openShare(file) {
        if (!file) { return; }
        if (!hasPerm('cmspro.qzyun.share')) {
            layer.msg('无分享权限', { icon: 2 });
            return;
        }
        $('#qzShareName').val(file.name);
        $('#qzSharePassword').val('');
        $('#qzShareExpire').val(7);
        $('#qzShareDownloads').val(0);
        $('#qzSharePrivate').prop('checked', false);
        $('#qzShareResult').hide();
        $('#qzShareUrl').val('');
        form.render(null, 'qzShareForm');

        layer.open({
            type: 1,
            title: '创建分享',
            area: ['560px', '520px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: $('#qzShareBox'),
            btn: ['创建分享', '关闭'],
            yes: function (index) {
                api('POST', '/shares', {
                    connection_id: S.connectionId,
                    uri: file.uri,
                    is_private: $('#qzSharePrivate').prop('checked') ? 1 : 0,
                    password: $('#qzSharePassword').val(),
                    expire_days: $('#qzShareExpire').val() || 0,
                    downloads: $('#qzShareDownloads').val() || 0
                }).then(function (data) {
                    $('#qzShareUrl').val(data.url || '');
                    $('#qzShareResult').show();
                    layer.msg('分享已创建', { icon: 1 });
                }).catch(function () {});
                return false;
            },
            success: function () { $('#qzShareBox').show(); },
            end: function () { $('#qzShareBox').hide(); }
        });
    }

    function copyShareUrl() {
        var input = document.getElementById('qzShareUrl');
        if (!input || !input.value) { return; }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(input.value).then(function () { layer.msg('已复制', { icon: 1 }); });
            return;
        }
        input.select();
        document.execCommand('copy');
        layer.msg('已复制', { icon: 1 });
    }

    /* ---------------- 移动 / 复制 ---------------- */

    function openPicker(mode, files) {
        if (!files.length || !assertPerm()) { return; }
        S.picker = { mode: mode, uri: S.uri, target: files };
        loadPicker(S.uri);
        layer.open({
            type: 1,
            title: mode === 'copy' ? '复制到' : '移动到',
            area: ['620px', '520px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: $('#qzPickerBox'),
            btn: [mode === 'copy' ? '复制到这里' : '移动到这里', '取消'],
            yes: function (index) {
                var dst = S.picker.uri;
                var invalid = S.picker.target.some(function (file) {
                    if (file.is_dir) {
                        return dst === file.uri || dst.indexOf(file.uri + '/') === 0 || file.uri.indexOf(dst + '/') === 0;
                    }
                    return false;
                });
                if (invalid) {
                    layer.msg('目标目录不能是源目录或其子目录', { icon: 2 });
                    return false;
                }
                api('POST', '/files/move', {
                    connection_id: S.connectionId,
                    uris: S.picker.target.map(function (f) { return f.uri; }),
                    dst: dst,
                    copy: S.picker.mode === 'copy' ? 1 : 0
                }).then(function () {
                    layer.close(index);
                    layer.msg(S.picker.mode === 'copy' ? '复制完成' : '移动完成', { icon: 1 });
                    browse(S.uri);
                }).catch(function () {});
                return false;
            },
            success: function () { $('#qzPickerBox').show(); },
            end: function () { $('#qzPickerBox').hide(); }
        });
    }

    function loadPicker(uri) {
        S.picker.uri = uri;
        api('GET', '/files', { connection_id: S.connectionId, uri: uri, order_by: 'name', order_direction: 'asc' }).then(function (data) {
            var crumbs = data.breadcrumb || [];
            var crumbHtml = '';
            crumbs.forEach(function (crumb, index) {
                if (index > 0) { crumbHtml += ' / '; }
                crumbHtml += '<a href="javascript:;" class="qz-picker-crumb-item" data-uri="' + esc(crumb.uri) + '" style="color:inherit;">' + esc(crumb.name) + '</a>';
            });
            $('#qzPickerCrumb').html(crumbHtml);

            var list = $('#qzPickerList').empty();
            (data.files || []).filter(function (f) { return f.is_dir; }).forEach(function (dir) {
                list.append('<div class="qz-picker-row" data-uri="' + esc(dir.uri) + '"><i class="fa fa-folder" aria-hidden="true"></i><span>' + esc(dir.name) + '</span></div>');
            });
            if (!list.children().length) {
                list.append('<div style="padding:20px;text-align:center;color:#999;font-size:12px;">该目录没有子文件夹</div>');
            }
        }).catch(function () {});
    }

    /* ---------------- 上传 ---------------- */

    function openUpload(presetFiles) {
        if (!assertPerm() || S.uploading) { return; }
        S.uploadQueue = [];
        $('#qzUploadList').empty();
        $('#qzFileInput').val('');
        $('#qzDropArea').show();

        layer.open({
            type: 1,
            title: '上传到「' + currentFolderName() + '」',
            area: ['640px', '520px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: $('#qzUploadBox'),
            btn: ['开始上传', '关闭'],
            yes: function (index) {
                if (S.uploading) { return false; }
                if (!S.uploadQueue.length) { layer.msg('请先选择文件', { icon: 2 }); return false; }
                startUpload();
                return false;
            },
            success: function () {
                $('#qzUploadBox').show();
                if (presetFiles && presetFiles.length) { addFiles(presetFiles); }
            },
            end: function () { $('#qzUploadBox').hide(); }
        });
    }

    function currentFolderName() {
        return S.crumbs.length ? S.crumbs[S.crumbs.length - 1].name : '我的文件';
    }

    function addFiles(files) {
        if (S.uploading) { return; }
        Array.prototype.slice.call(files || []).forEach(function (file) { S.uploadQueue.push(file); });
        renderQueue();
    }

    function renderQueue() {
        var list = $('#qzUploadList').empty();
        S.uploadQueue.forEach(function (file, index) {
            list.append('<div class="qz-upload-item" data-index="' + index + '">'
                + '<span class="qz-upload-name">' + esc(file.name) + '</span>'
                + '<span class="qz-upload-state">' + sizeText(file.size) + '</span>'
                + '<i class="fa fa-times qz-upload-remove" style="cursor:pointer;color:#ff5722;" aria-hidden="true"></i>'
                + '</div>');
        });
    }

    function startUpload() {
        S.uploading = true;
        var queue = S.uploadQueue.slice();
        var index = 0, ok = 0, failed = 0;

        function next() {
            if (index >= queue.length) {
                S.uploading = false;
                S.uploadQueue = [];
                layer.msg('上传结束：成功 ' + ok + ' 个，失败 ' + failed + ' 个', { icon: failed ? 0 : 1 });
                browse(S.uri);
                return;
            }
            var file = queue[index++];
            var row = $('.qz-upload-item[data-index="' + (index - 1) + '"] .qz-upload-state');
            uploadOne(file, row, function (good, message) {
                if (good) { ok++; row.addClass('ok').text('完成'); }
                else { failed++; row.addClass('err').text(message || '失败'); }
                next();
            });
        }
        next();
    }

    function uploadOne(file, row, done) {
        if (file.size > CFG.maxMb * 1024 * 1024) {
            done(false, '超过上限');
            return;
        }

        api('POST', '/files/upload/init', {
            connection_id: S.connectionId,
            uri: S.uri,
            name: file.name,
            size: file.size,
            mime: file.type || 'application/octet-stream',
            last_modified: file.lastModified || Date.now()
        }).then(function (data) {
            if (data.instant) { done(true); return; }

            var chunkSize = data.client_chunk_size;
            var total = data.total_chunks;
            var token = data.token;
            var index = 0;

            function sendChunk() {
                if (index >= total) {
                    row.text('合并分片…');
                    api('POST', '/files/upload/complete', { token: token })
                        .then(function () { done(true); })
                        .catch(function () { done(false, '合并失败'); });                    return;
                }

                var start = index * chunkSize;
                var blob = file.slice(start, Math.min(start + chunkSize, file.size));
                var xhr = new XMLHttpRequest();
                xhr.open('POST', API + '/files/upload/chunk?token=' + encodeURIComponent(token) + '&index=' + index, true);
                xhr.setRequestHeader('Content-Type', 'application/octet-stream');
                xhr.setRequestHeader('X-CSRF-TOKEN', '{{ csrf_token() }}');
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.onload = function () {
                    var res = null;
                    try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
                    if (xhr.status === 200 && res && res.code === 0) {
                        index++;
                        row.text('上传中 ' + Math.round(index / total * 100) + '%');
                        sendChunk();
                    } else {
                        done(false, (res && res.message) || ('分片失败 ' + xhr.status));
                    }
                };
                xhr.onerror = function () { done(false, '网络错误'); };
                xhr.send(blob);
            }
            sendChunk();
        }).catch(function (res) {
            done(false, (res && res.message) || '初始化失败');
        });
    }

    /* ---------------- 右键菜单 ---------------- */

    function showMenu(e, file) {
        var isTrash = S.trash;
        $('#qzMenu .qz-menu-item, #qzMenu .qz-menu-sep').each(function () {
            var el = $(this);
            var scope = el.data('for');
            var action = el.data('action') || '';
            var show = true;

            if (scope === 'row' && !file) { show = false; }
            if (scope === 'blank' && file) { show = false; }
            if (isTrash && ['upload', 'mkdir', 'rename', 'move', 'copy', 'delete', 'share'].indexOf(action) >= 0) { show = false; }
            if (isTrash && ['restore', 'purge'].indexOf(action) >= 0 && !file) { show = false; }
            if (!isTrash && ['restore', 'purge'].indexOf(action) >= 0) { show = false; }
            if (action === 'download' && (!file || file.is_dir)) { show = false; }
            if (action === 'open' && !file) { show = false; }
            if (el.data('permission') && !hasPerm(el.data('permission'))) { show = false; }

            el.toggle(show);
        });

        var menu = $('#qzMenu').css({ left: 0, top: 0, display: 'block' });
        var width = menu.outerWidth(), height = menu.outerHeight();
        var x = e.clientX, y = e.clientY;
        if (x + width > $(window).width()) { x = Math.max(0, $(window).width() - width - 4); }
        if (y + height > $(window).height()) { y = Math.max(0, $(window).height() - height - 4); }
        menu.css({ left: x, top: y });
    }

    function hideMenu() { $('#qzMenu').hide(); }

    function dispatchMenu(action) {
        var file = findFile($('#qzMenu').data('uri')) || null;
        var files = file ? [file] : selectedList();

        switch (action) {
            case 'open': openFile(file); break;
            case 'download': downloadOne(file); break;
            case 'share': openShare(file); break;
            case 'rename': renameFile(file); break;
            case 'move': openPicker('move', files); break;
            case 'copy': openPicker('copy', files); break;
            case 'delete': deleteFiles(files, false); break;
            case 'restore': restoreFiles(files); break;
            case 'purge': deleteFiles(files, true); break;
            case 'info': showInfo(file); break;
            case 'refresh': browse(S.uri); break;
            case 'upload': openUpload(); break;
            case 'mkdir': createFolder(); break;
        }
    }

    /* ---------------- 事件 ---------------- */

    function bindEvents() {
        $('#qzConnection').on('change', function () {
            S.connectionId = parseInt($(this).val(), 10) || 0;
            rememberConnectionId(S.connectionId);
            var match = null;
            S.conns.forEach(function (conn) { if (conn.id === S.connectionId) { match = conn; } });
            S.rootUri = (match && match.root_uri) || 'cloudreve://my';
            browse(S.rootUri);
        });

        $('#qzRefresh').on('click', function () { browse(S.uri); });
        $('#qzTrashBtn').on('click', function () {
            browse(S.trash ? S.rootUri : 'cloudreve://trash');
        });
        $('#qzUpload').on('click', function () { openUpload(); });
        $('#qzNewFolder').on('click', createFolder);
        $('#qzNewFile').on('click', createFile);
        $('#qzRestoreBtn').on('click', function () { restoreFiles(selectedList()); });
        $('#qzPurgeBtn').on('click', function () { deleteFiles(selectedList(), true); });
        $('#qzEmptyTrash').on('click', emptyTrash);
        $('#qzBatchDownload').on('click', batchDownload);
        $('#qzBatchMove').on('click', function () { openPicker('move', selectedList()); });
        $('#qzBatchCopy').on('click', function () { openPicker('copy', selectedList()); });
        $('#qzBatchDelete').on('click', function () { deleteFiles(selectedList(), false); });

        $('#qzFilter').on('input', renderRows);

        $('.qz-table th.sortable').on('click', function () {
            var field = $(this).data('sort');
            if (S.sort === field) { S.sortDir = S.sortDir === 'asc' ? 'desc' : 'asc'; }
            else { S.sort = field; S.sortDir = 'asc'; }
            $('.qz-table th.sortable .fa').attr('class', 'fa');
            var icon = S.sortDir === 'asc' ? 'fa-sort-asc' : 'fa-sort-desc';
            $(this).find('.fa').attr('class', 'fa ' + icon);
            browse(S.uri);
        });

        $('#qzViewList').on('click', function () {
            S.view = 'list';
            $('#qzViewList').addClass('active');
            $('#qzViewGrid').removeClass('active');
            renderRows();
        });
        $('#qzViewGrid').on('click', function () {
            S.view = 'grid';
            $('#qzViewGrid').addClass('active');
            $('#qzViewList').removeClass('active');
            renderRows();
        });

        $(document).on('click', '.qz-crumb-item:not(.current)', function () {
            browse($(this).data('uri'));
        });

        $('#qzCheckAll').on('change', function () {
            var checked = $(this).prop('checked');
            visibleFiles().forEach(function (file) { toggleSelect(file.uri, checked); });
            renderRows();
        });

        $(document).on('change', '.qz-row-check', function (e) {
            e.stopPropagation();
            toggleSelect($(this).data('uri'), $(this).prop('checked'));
        });

        $(document).on('click', '.qz-name', function (e) {
            e.stopPropagation();
            var file = findFile($(this).data('uri'));
            if (file) { toggleSelect(file.uri, !S.selected[file.uri]); }
        });

        $(document).on('dblclick', '.qz-name', function (e) {
            e.stopPropagation();
            openFile(findFile($(this).data('uri')));
        });

        $(document).on('dblclick', '.qz-card', function () {
            openFile(findFile($(this).data('uri')));
        });

        $(document).on('click', '.qz-card', function () {
            var uri = $(this).data('uri');
            toggleSelect(uri, !S.selected[uri]);
        });

        $(document).on('click', '.qz-act', function (e) {
            e.stopPropagation();
            var action = $(this).data('action');
            var file = findFile($(this).data('uri'));
            if (!file) { return; }
            if (action === 'download') { downloadOne(file); }
            if (action === 'rename') { renameFile(file); }
            if (action === 'delete') { deleteFiles([file], false); }
            if (action === 'restore') { restoreFiles([file]); }
            if (action === 'purge') { deleteFiles([file], true); }
        });

        $(document).on('contextmenu', '#qzTableWrap tbody tr, .qz-card', function (e) {
            e.preventDefault();
            var file = findFile($(this).data('uri'));
            $('#qzMenu').data('uri', file ? file.uri : '');
            showMenu(e, file);
            return false;
        });

        $('#qzTableWrap').on('contextmenu', function (e) {
            if ($(e.target).closest('tbody tr').length) { return; }
            e.preventDefault();
            $('#qzMenu').data('uri', '');
            showMenu(e, null);
            return false;
        });

        $('#qzMenu').on('click', '.qz-menu-item', function (e) {
            e.stopPropagation();
            var action = $(this).data('action');
            hideMenu();
            dispatchMenu(action);
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest('#qzMenu').length) { hideMenu(); }
        });
        $(window).on('resize', hideMenu);

        /* 上传弹窗 */
        $('#qzDropArea').on('click', function () { $('#qzFileInput').val('').trigger('click'); });
        $('#qzFileInput').on('change', function () { addFiles(this.files); this.value = ''; });
        $('#qzUploadList').on('click', '.qz-upload-remove', function () {
            var index = $(this).closest('.qz-upload-item').data('index');
            S.uploadQueue.splice(index, 1);
            renderQueue();
        });

        ['#qzDropArea', '#qzTableWrap', '#qzGrid'].forEach(function (selector) {
            $(selector).on('dragover', function (e) {
                e.preventDefault();
                $(this).addClass('drag-over');
            }).on('dragleave', function (e) {
                e.preventDefault();
                $(this).removeClass('drag-over');
            }).on('drop', function (e) {
                e.preventDefault();
                $(this).removeClass('drag-over');
                var files = e.originalEvent && e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer.files : [];
                if (!files.length) { return; }
                openUpload(files);
            });
        });

        $('#qzShareCopy').on('click', copyShareUrl);

        /* 目录选择器 */
        $('#qzPickerUp').on('click', function () {
            var uri = S.picker.uri;
            var index = uri.lastIndexOf('/');
            if (index > 'cloudreve://my'.length - 1) {
                loadPicker(uri.substring(0, index));
            }
        });
        $('#qzPickerList').on('click', '.qz-picker-row', function () { loadPicker($(this).data('uri')); });
        $('#qzPickerCrumb').on('click', '.qz-picker-crumb-item', function () { loadPicker($(this).data('uri')); });

        /* 字段提示 */
        $(document).on('mouseenter', '.field-tips', function () {
            var tips = $(this).attr('data-tips');
            if (tips) { layer.tips(tips, this, { tips: [1, '#5f5f5f'], time: 8000, maxWidth: 320 }); }
        }).on('mouseleave', '.field-tips', function () { layer.closeAll('tips'); });

        if (S.view === 'grid') {
            $('#qzViewGrid').addClass('active');
            $('#qzViewList').removeClass('active');
        }
    }

    return { init: init };
})();

layui.use(['form', 'layer', 'jquery'], function () {
    window.QZFiles.init();
});
</script>
