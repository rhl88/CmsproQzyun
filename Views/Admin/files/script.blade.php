<script>
/* 全栈云盘后台文件管理交互层：列表/网格视图、右键菜单、分片上传、预览、分享、回收站。 */
window.QZFiles = (function () {
    var form = layui.form, layer = layui.layer, $ = layui.jquery;
    var API = '/api/admin/cmspro/qzyun';
    var CFG = {
        chunkSize: {{ (int) $settings['client_chunk_mb'] }} * 1024 * 1024,
        maxMb: {{ (int) $settings['max_upload_mb'] }},
        view: '{{ $settings['default_view'] }}',
        thumb: {{ $settings['show_thumbnail'] ? 'true' : 'false' }},
        csrf: '{{ csrf_token() }}'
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
        category: '',
        picker: { mode: 'move', uri: 'cloudreve://my' },
        conns: []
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

    // 统一异步封装：默认带全局 loading（关掉重复点击），opts.silent 可跳过；opts.quiet 不弹错误提示（队列自行展示）
    function api(method, path, data, opts) {
        opts = opts || {};
        var loading = opts.silent ? null : layer.load(1, { shade: [0.1, '#000'] });

        return new Promise(function (resolve, reject) {
            $.ajax({ url: API + path, type: method, data: data || {}, dataType: 'json' })
                .done(function (res) {
                    if (!res || res.code !== 0) {
                        if (!opts.quiet) { layer.msg((res && res.message) || '操作失败', { icon: 2, time: 3000 }); }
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
                    if (!opts.quiet) { layer.msg(errorText(xhr), { icon: 2, time: 3000 }); }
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
                category: S.category,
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
        $('#qzUpload, #qzNewFolder, #qzNewFile, #qzUploadDir').toggle(!isTrash);
        $('#qzCategory').prop('disabled', isTrash).val(isTrash ? '' : S.category);
        if (isTrash) { S.category = ''; }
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
        var html = '<div style="padding:15px;">'
            + '<div class="layui-form-item"><label class="layui-form-label">文件名</label><div class="layui-input-block">'
            + '<input type="text" class="layui-input" id="qzNewFileName" placeholder="例如 说明.md" autocomplete="off"></div></div>'
            + '<div class="layui-form-item"><label class="layui-form-label">模板</label><div class="layui-input-block">'
            + '<select class="layui-input" id="qzNewFileTpl">'
            + '<option value="">空文件</option>'
            + '<option value="markdown">Markdown 文档</option>'
            + '<option value="text">文本文件</option>'
            + '</select></div></div>'
            + '<div style="padding-left:110px;color:#999;font-size:12px;">Markdown 会写入一级标题，文本模板为空内容。</div>'
            + '</div>';

        layer.open({
            type: 1,
            title: '新建文件',
            area: ['520px', '300px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html,
            btn: ['创建', '取消'],
            yes: function (index) {
                var name = $.trim($('#qzNewFileName').val() || '');
                if (!name) { layer.msg('请填写文件名', { icon: 2 }); return false; }
                var tpl = $('#qzNewFileTpl').val();
                var content = '';
                if (tpl === 'markdown') {
                    content = '# ' + name.replace(/\.md$/i, '') + '\n\n';
                }
                api('POST', '/files/file', {
                    connection_id: S.connectionId,
                    uri: S.uri,
                    name: name,
                    content: content
                }).then(function () {
                    layer.close(index);
                    layer.msg('文件已创建', { icon: 1 });
                    browse(S.uri);
                }).catch(function () {});
                return false;
            }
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

    /* ---------------- 直链 / 标签 / 图标 / 版本 / 活动 ---------------- */

    function copyText(text) {
        if (!text) { return; }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { layer.msg('已复制', { icon: 1 }); });
            return;
        }
        var input = document.createElement('textarea');
        input.value = text;
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        document.body.removeChild(input);
        layer.msg('已复制', { icon: 1 });
    }

    // 网页端口径：/f/{id}/{name}；强制下载为 /f/d/{id}/{name}，显示文件名为关闭时去掉末尾名称
    function directUrl(raw, showName, forceDownload) {
        var idx = String(raw || '').indexOf('/f/');
        if (idx < 0) { return raw || ''; }
        var prefix = raw.substring(0, idx) + '/f/';
        var rest = raw.substring(idx + 3);
        var parts = rest.split('/');
        var id = parts.shift() || '';
        var name = parts.join('/');
        var url = prefix + (forceDownload ? 'd/' : '') + id;
        if (showName && name) { url += '/' + name; }
        return url;
    }

    function openDirect(file) {
        if (!file || file.is_dir) { return; }
        if (!hasPerm('cmspro.qzyun.share')) { layer.msg('无直链权限', { icon: 2 }); return; }
        api('POST', '/files/direct-links', { connection_id: S.connectionId, uri: file.uri }).then(function (data) {
            var links = data.links || [];
            if (!links.length) { layer.msg('云盘未返回直链', { icon: 2 }); return; }
            renderDirectBox(links[0].url, file.name);
            layer.open({
                type: 1,
                title: '获取直链',
                area: ['600px', '300px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: $('#qzDirectBox'),
                btn: ['复制链接', '关闭'],
                yes: function () {
                    copyText($('#qzDirectUrl').val());
                    return false;
                },
                success: function () { $('#qzDirectBox').show(); },
                end: function () { $('#qzDirectBox').hide(); }
            });
        }).catch(function () {});
    }

    function renderDirectBox(raw, name) {
        $('#qzDirectBox').html('<div class="qz-direct-row">'
            + '<input type="text" id="qzDirectUrl" readonly>'
            + '<button type="button" class="layui-btn layui-btn-sm" id="qzDirectCopy">复制</button>'
            + '</div>'
            + '<div class="qz-direct-opts">'
            + '<label><input type="checkbox" id="qzDirectName" checked> 显示文件名</label>'
            + '<label><input type="checkbox" id="qzDirectDownload"> 强制下载</label>'
            + '</div>'
            + '<p style="margin-top:14px;color:#999;font-size:12px;">链接为永久直链，删除文件后立即失效；可在「管理直链」中查看访问次数。</p>');
        var base = raw;
        function sync() {
            $('#qzDirectUrl').val(directUrl(base, $('#qzDirectName').prop('checked'), $('#qzDirectDownload').prop('checked')));
        }
        $('#qzDirectName, #qzDirectDownload').on('change', sync);
        $('#qzDirectCopy').on('click', function () { copyText($('#qzDirectUrl').val()); });
        sync();
        $('#qzDirectUrl').attr('title', name || '');
    }

    function openDirectManage(file) {
        if (!file || file.is_dir) { return; }
        if (!hasPerm('cmspro.qzyun.share')) { layer.msg('无直链权限', { icon: 2 }); return; }
        loadDirectLinks(file);
        layer.open({
            type: 1,
            title: '管理直链',
            area: ['720px', '460px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: $('#qzLinkBox'),
            btn: ['关闭'],
            success: function () { $('#qzLinkBox').show(); },
            end: function () { $('#qzLinkBox').hide(); }
        });
    }

    function loadDirectLinks(file) {
        api('GET', '/files/direct-links', { connection_id: S.connectionId, uri: file.uri }).then(function (data) {
            var links = data.links || [];
            var html = '<div class="qz-direct-row" style="margin-bottom:10px;">'
                + '<button type="button" class="layui-btn layui-btn-sm" id="qzLinkCreate">生成直链</button>'
                + '<span style="color:#999;font-size:12px;">共 ' + links.length + ' 条</span>'
                + '</div>';

            if (!links.length) {
                html += '<div style="padding:30px 0;text-align:center;color:#999;font-size:12px;">还没有直链，点击「生成直链」创建</div>';
            } else {
                html += '<table class="qz-link-table"><thead><tr><th>链接</th><th style="width:80px;">访问</th><th style="width:150px;">创建时间</th><th style="width:90px;">操作</th></tr></thead><tbody>';
                links.forEach(function (link) {
                    html += '<tr data-id="' + esc(link.id) + '"><td>' + esc(link.url) + '</td><td>' + (link.downloaded || 0) + '</td><td>' + esc(link.created_at) + '</td>'
                        + '<td><a class="qz-mini" data-link-action="copy">复制</a><a class="qz-mini danger" data-link-action="delete">删除</a></td></tr>';
                });
                html += '</tbody></table>';
            }

            $('#qzLinkBox').html(html).data('file', file);
            $('#qzLinkCreate').on('click', function () {
                api('POST', '/files/direct-links', { connection_id: S.connectionId, uri: file.uri }).then(function () { loadDirectLinks(file); layer.msg('直链已生成', { icon: 1 }); }).catch(function () {});
            });
            $('#qzLinkBox').off('click', '[data-link-action]').on('click', '[data-link-action]', function () {
                var row = $(this).closest('tr');
                var id = row.data('id');
                var action = $(this).data('link-action');
                if (action === 'copy') { copyText(row.find('td').first().text()); return; }
                layer.confirm('确定删除该直链吗？删除后原链接立即失效。', { icon: 3, title: '删除直链' }, function (index) {
                    api('DELETE', '/files/direct-links/' + encodeURIComponent(id), { connection_id: S.connectionId }).then(function () {
                        layer.close(index);
                        loadDirectLinks(file);
                    }).catch(function () {});
                });
            });
        }).catch(function () {});
    }

    function tagsOf(file) {
        var tags = [];
        var metadata = file.metadata || {};
        Object.keys(metadata).forEach(function (key) {
            if (key.indexOf('tag:') === 0) { tags.push({ name: key.slice(4), color: metadata[key] }); }
        });
        return tags;
    }

    function openTags(file) {
        if (!file) { return; }
        var tags = tagsOf(file);
        var names = tags.map(function (tag) { return tag.name; }).join(',');
        var color = tags.length ? tags[0].color : '#3b82f6';
        var html = '<div style="padding:15px;">'
            + '<div class="layui-form-item"><label class="layui-form-label">标签</label><div class="layui-input-block">'
            + '<input type="text" class="layui-input" id="qzTagInput" placeholder="多个标签用英文逗号分隔，留空清除全部" value="' + esc(names) + '"></div></div>'
            + '<div class="layui-form-item"><label class="layui-form-label">颜色</label><div class="layui-input-block">'
            + '<input type="color" id="qzTagColor" value="' + esc(color) + '" style="width:60px;height:36px;padding:2px;border:1px solid #e6e6e6;border-radius:4px;">'
            + '</div></div>'
            + '<div class="qz-tag-list" id="qzTagPreview"></div>'
            + '</div>';

        layer.open({
            type: 1, title: '管理标签', area: ['520px', '320px'], shade: [0.5, '#000'], shadeClose: 0, closeBtn: 1,
            content: html,
            btn: ['保存', '取消'],
            yes: function (index) {
                api('POST', '/files/metadata', {
                    connection_id: S.connectionId,
                    uri: file.uri,
                    tags: $('#qzTagInput').val() || '',
                    color: $('#qzTagColor').val() || ''
                }).then(function () {
                    layer.close(index);
                    layer.msg('标签已保存', { icon: 1 });
                    browse(S.uri);
                }).catch(function () {});
                return false;
            },
            success: function () {
                var render = function () {
                    var c = $('#qzTagColor').val() || '#3b82f6';
                    var list = String($('#qzTagInput').val() || '').split(',').map(function (t) { return $.trim(t); }).filter(Boolean);
                    $('#qzTagPreview').html(list.map(function (t) {
                        return '<span class="qz-tag" style="background:' + esc(c) + '">' + esc(t) + '</span>';
                    }).join(''));
                };
                $('#qzTagInput, #qzTagColor').on('input change', render);
                render();
            }
        });
    }

    function openIcon(file) {
        if (!file) { return; }
        var metadata = file.metadata || {};
        var html = '<div style="padding:15px;">'
            + '<div class="layui-form-item"><label class="layui-form-label">图标</label><div class="layui-input-block">'
            + '<input type="text" class="layui-input" id="qzIconEmoji" maxlength="16" placeholder="填入一个 emoji，例如 🚀；留空恢复默认" value="' + esc(metadata['customize:emoji'] || '') + '"></div></div>'
            + '<div class="layui-form-item"><label class="layui-form-label">颜色</label><div class="layui-input-block">'
            + '<input type="color" id="qzIconColor" value="' + esc((metadata['customize:icon_color'] || '#3b82f6')) + '" style="width:60px;height:36px;padding:2px;border:1px solid #e6e6e6;border-radius:4px;">'
            + '</div></div>'
            + '</div>';

        layer.open({
            type: 1, title: '自定义图标', area: ['520px', '280px'], shade: [0.5, '#000'], shadeClose: 0, closeBtn: 1,
            content: html,
            btn: ['保存', '取消'],
            yes: function (index) {
                api('POST', '/files/metadata', {
                    connection_id: S.connectionId,
                    uri: file.uri,
                    emoji: $('#qzIconEmoji').val() || '',
                    color: $('#qzIconColor').val() || ''
                }).then(function () {
                    layer.close(index);
                    layer.msg('图标已更新', { icon: 1 });
                    browse(S.uri);
                }).catch(function () {});
                return false;
            }
        });
    }

    function resetThumb(file) {
        if (!file) { return; }
        layer.confirm('确定重置该文件的缩略图吗？云盘会在下次访问时重新生成。', { icon: 3, title: '重置缩略图' }, function (index) {
            api('POST', '/files/metadata', { connection_id: S.connectionId, uri: file.uri, reset_thumb: 1 }).then(function () {
                layer.close(index);
                layer.msg('已重置，稍后重新生成', { icon: 1 });
            }).catch(function () {});
        });
    }

    function openVersions(file) {
        if (!file) { return; }
        loadVersions(file);
        layer.open({
            type: 1, title: '版本管理', area: ['760px', '480px'], shade: [0.5, '#000'], shadeClose: 0, closeBtn: 1,
            content: $('#qzVersionBox'),
            btn: ['关闭'],
            success: function () { $('#qzVersionBox').show(); },
            end: function () { $('#qzVersionBox').hide(); }
        });
    }

    function loadVersions(file) {
        api('GET', '/files/versions', { connection_id: S.connectionId, uri: file.uri }).then(function (data) {
            var list = data.versions || [];
            var html = '<table class="qz-link-table"><thead><tr><th>版本时间</th><th style="width:90px;">大小</th><th style="width:120px;">创建者</th><th style="width:80px;">状态</th><th style="width:130px;">操作</th></tr></thead><tbody>';
            list.forEach(function (v) {
                html += '<tr><td>' + esc(v.created_at) + '</td><td>' + sizeText(v.size) + '</td><td>' + esc(v.creator || '-') + '</td>'
                    + '<td>' + (v.current ? '<span style="color:#16b777;">当前</span>' : '-') + '</td>'
                    + '<td>' + (v.current ? '' : '<a class="qz-mini" data-version-action="current" data-id="' + esc(v.id) + '">设为当前</a>')
                    + (list.length > 1 ? '<a class="qz-mini danger" data-version-action="delete" data-id="' + esc(v.id) + '">删除</a>' : '') + '</td></tr>';
            });
            if (!list.length) { html += '<tr><td colspan="5" style="text-align:center;color:#999;padding:20px;">暂无版本记录</td></tr>'; }
            html += '</tbody></table>';
            $('#qzVersionBox').html(html).data('file', file);

            $('#qzVersionBox').off('click', '[data-version-action]').on('click', '[data-version-action]', function () {
                var id = $(this).data('id');
                var action = $(this).data('version-action');
                if (action === 'current') {
                    layer.confirm('切换版本会用该版本覆盖当前内容，原内容会保留为历史版本。确定继续吗？', { icon: 3, title: '切换版本' }, function (index) {
                        api('POST', '/files/versions/current', { connection_id: S.connectionId, uri: file.uri, version: id }).then(function () {
                            layer.close(index);
                            layer.msg('已切换到该版本', { icon: 1 });
                            loadVersions(file);
                            browse(S.uri);
                        }).catch(function () {});
                    });
                    return;
                }
                layer.confirm('确定删除该历史版本吗？删除后不可恢复。', { icon: 3, title: '删除版本' }, function (index) {
                    api('DELETE', '/files/versions', { connection_id: S.connectionId, uri: file.uri, version: id }).then(function () {
                        layer.close(index);
                        layer.msg('版本已删除', { icon: 1 });
                        loadVersions(file);
                    }).catch(function () {});
                });
            });
        }).catch(function () {});
    }

    function openActivities(file) {
        if (!file) { return; }
        loadActivities(file, '');
        layer.open({
            type: 1, title: '活动记录', area: ['640px', '520px'], shade: [0.5, '#000'], shadeClose: 0, closeBtn: 1,
            content: $('#qzActivityBox'),
            btn: ['关闭'],
            success: function () { $('#qzActivityBox').show(); },
            end: function () { $('#qzActivityBox').hide(); }
        });
    }

    function loadActivities(file, token) {
        var params = { connection_id: S.connectionId, uri: file.uri, page_size: 20 };
        if (token) { params.next_page_token = token; }
        api('GET', '/files/activities', params, { silent: !!token }).then(function (data) {
            var list = data.activities || [];
            var html = token ? $('#qzActivityList').html() : '<div class="qz-act-list" id="qzActivityList"></div>';
            var box = token ? $('#qzActivityList') : $(html);
            list.forEach(function (item) {
                box.append('<div class="qz-act-item">' + esc(item.action) + ' · ' + esc(item.user || '匿名访问者')
                    + '<span class="qz-act-time">' + esc(item.at) + '</span>'
                    + '<span class="qz-act-ip">' + esc(item.ip || '') + '</span></div>');
            });
            if (!token) {
                if (!list.length) { box.append('<div style="padding:30px 0;text-align:center;color:#999;font-size:12px;">暂无活动记录</div>'); }
                $('#qzActivityBox').html('').append(box);
            }
            $('#qzActivityMore').remove();
            if (data.next_page_token) {
                $('#qzActivityBox').append('<div style="text-align:center;margin-top:10px;"><button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzActivityMore">加载更多</button></div>');
                $('#qzActivityMore').on('click', function () { loadActivities(file, data.next_page_token); });
            }
        }).catch(function () {});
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

    /* ---------------- 上传（右下角队列，支持拖拽） ---------------- */

    var U = { items: [], seq: 0, running: 0, concurrent: 2, overwrite: false, hideDone: false, visible: false, refreshTimer: null };

    function displayName(file) {
        return file._qzPath || file.webkitRelativePath || file.name;
    }

    function currentFolderName() {
        return S.crumbs.length ? S.crumbs[S.crumbs.length - 1].name : '我的文件';
    }

    function upOpen() {
        U.visible = true;
        $('#qzUploadPanel').show();
        $('#qzUpList').removeClass('collapsed');
    }

    function upClose() {
        U.visible = false;
        $('#qzUploadPanel').hide();
        $('#qzUpMenu').hide();
    }

    function upHead() {
        var active = 0, failed = 0;
        U.items.forEach(function (item) {
            if (item.status === 'pending' || item.status === 'running' || item.status === 'merging') { active++; }
            if (item.status === 'error') { failed++; }
        });
        $('#qzUpCount').text(active ? active + ' 个进行中' : (failed ? failed + ' 个失败' : ''));
    }

    function upStateText(item) {
        if (item.status === 'pending') { return '等待中'; }
        if (item.status === 'running') {
            var text = '准备中…';
            if (item.phase === 'direct' || item.phase === 'relay') {
                text = Math.floor(item.progress) + '%';
                if (item.speed > 0) { text += ' · ' + sizeText(item.speed) + '/s'; }
            }
            return text;
        }
        if (item.status === 'merging') { return '合并分片…'; }
        if (item.status === 'done') { return '已上传'; }
        if (item.status === 'canceled') { return '已取消'; }
        return item.error || '上传失败';
    }

    function upRowHtml(item) {
        var cls = item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : '');
        var stateCls = item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : '');
        return '<div class="qz-up-item' + cls + '" data-id="' + item.id + '">'
            + '<div class="qz-up-line"><span class="qz-up-name" title="' + esc(item.name) + '">' + esc(item.name) + '</span>'
            + '<span class="qz-up-state' + stateCls + '">' + esc(upStateText(item)) + '</span>'
            + '<button type="button" class="qz-up-x" title="' + (item.status === 'running' || item.status === 'merging' || item.status === 'pending' ? '取消' : '移除') + '" aria-label="移除">&#10005;</button></div>'
            + '<div class="qz-up-bar"><i style="width:' + (item.status === 'done' ? 100 : item.progress) + '%;"></i></div>'
            + '</div>';
    }

    function upRenderAll() {
        var list = $('#qzUpList').empty();
        var shown = U.items.filter(function (item) {
            if (U.hideDone && ['done', 'error', 'canceled'].indexOf(item.status) >= 0) { return false; }
            return true;
        });
        if (!shown.length) {
            list.append('<div style="padding:22px 16px;text-align:center;color:#999;font-size:12px;">暂无上传任务，拖拽文件到列表即可上传</div>');
        }
        shown.forEach(function (item) { list.append(upRowHtml(item)); });
        upHead();
    }

    function upRow(item) { return $('#qzUpList .qz-up-item[data-id="' + item.id + '"]'); }

    function upUpdateRow(item) {
        var row = upRow(item);
        if (!row.length) { return; }
        var cls = 'qz-up-item' + (item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : ''));
        row.attr('class', cls);
        row.find('.qz-up-bar i').css('width', (item.status === 'done' ? 100 : item.progress) + '%');
        var state = row.find('.qz-up-state');
        state.attr('class', 'qz-up-state' + (item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : '')))
            .text(upStateText(item)).attr('title', upStateText(item));
        upHead();
    }

    function upEnqueue(files) {
        if (!assertPerm()) { return; }
        if (S.trash) { layer.msg('回收站不支持上传', { icon: 0 }); return; }
        if (!S.connectionId) { layer.msg('请先在账号管理中添加存储账号，并在顶部选择站点', { icon: 0 }); return; }
        var list = Array.prototype.slice.call(files || []);
        if (!list.length) { return; }
        list.forEach(function (file) {
            U.items.push({
                id: ++U.seq, file: file, name: displayName(file), size: file.size,
                status: 'pending', phase: '', progress: 0, loaded: 0, speed: 0,
                error: '', token: '', xhr: null, canceled: false, startedAt: 0
            });
        });
        upOpen();
        upRenderAll();
        upPump();
    }

    function upSettled() {
        return !U.items.some(function (item) { return item.status === 'pending' || item.status === 'running' || item.status === 'merging'; });
    }

    function upPump() {
        if (!S.connectionId || S.trash) { return; }
        while (U.running < U.concurrent) {
            var next = null;
            U.items.forEach(function (item) { if (!next && item.status === 'pending') { next = item; } });
            if (!next) { break; }
            U.running++;
            upStart(next);
        }
        if (upSettled() && U.refreshTimer === null) {
            U.refreshTimer = setTimeout(function () {
                U.refreshTimer = null;
                if (upSettled()) { browse(S.uri); }
            }, 500);
        }
    }

    // 目录上传：按相对路径逐级补齐目录，返回目标目录 URI
    function resolveTarget(file, done, fail) {
        var rel = String(file._qzPath || file.webkitRelativePath || '');
        var parts = rel.split('/');
        parts.pop();
        if (!parts.length) { done(S.uri); return; }
        api('POST', '/files/folder/ensure', {
            connection_id: S.connectionId,
            uri: S.uri,
            names: parts
        }, { quiet: true }).then(function (data) {
            done(data.uri || S.uri);
        }).catch(function () { fail(); });
    }

    function upFail(item, message) {
        if (item.status === 'error' || item.status === 'canceled' || item.status === 'done') { return; }
        item.status = 'error';
        item.error = message || '上传失败';
        item.xhr = null;
        U.running = Math.max(0, U.running - 1);
        upUpdateRow(item);
        upPump();
    }

    function upFinish(item) {
        if (item.status === 'canceled') { return; }
        item.status = 'done';
        item.progress = 100;
        item.loaded = item.size;
        item.xhr = null;
        U.running = Math.max(0, U.running - 1);
        upUpdateRow(item);
        upPump();
    }

    function upStart(item) {
        item.status = 'running';
        item.progress = 0;
        item.loaded = 0;
        item.phase = '';
        item.error = '';
        item.startedAt = Date.now();
        item.speed = 0;
        upUpdateRow(item);

        if (item.size > CFG.maxMb * 1024 * 1024) {
            upFail(item, '超过单文件上限 ' + CFG.maxMb + ' MB');
            return;
        }

        resolveTarget(item.file, function (targetUri) {
            if (item.canceled) { return; }
            api('POST', '/files/upload/init', {
                connection_id: S.connectionId,
                uri: targetUri,
                name: item.file.name,
                size: item.size,
                mime: item.file.type || 'application/octet-stream',
                last_modified: item.file.lastModified || Date.now(),
                overwrite: U.overwrite ? 1 : 0
            }, { silent: true, quiet: true }).then(function (data) {
                if (item.canceled) { return; }
                if (data.instant) { upFinish(item); return; }
                item.token = data.token;
                item.uri = data.uri;
                if (data.upload_mode === 'direct') {
                    item.phase = 'direct';
                    upDirect(item, data);
                } else {
                    item.phase = 'relay';
                    upRelay(item, data);
                }
            }).catch(function (res) {
                upFail(item, (res && res.message) || '无法创建上传会话');
            });
        }, function () {
            upFail(item, '创建目标目录失败');
        });
    }

    function upTick(item, loaded) {
        item.loaded = loaded;
        item.progress = Math.min(99.5, Math.round(loaded / Math.max(1, item.size) * 1000) / 10);
        var elapsed = (Date.now() - item.startedAt) / 1000;
        item.speed = elapsed > 0 ? Math.round(loaded / elapsed) : 0;
        if (Date.now() - (item.lastPaint || 0) > 120 || item.progress >= 99.5) {
            item.lastPaint = Date.now();
            upUpdateRow(item);
        }
    }

    function upComplete(item, parts) {
        item.status = 'merging';
        item.progress = 100;
        upUpdateRow(item);
        var payload = { token: item.token };
        if (parts) { payload.parts = parts; }
        api('POST', '/files/upload/complete', payload, { silent: true, quiet: true })
            .then(function () { upFinish(item); })
            .catch(function (res) { upFail(item, (res && res.message) || '合并失败'); });
    }

    // 浏览器直传：分片直接 PUT 到对象存储预签名地址，ETag 交给后台合并
    function upDirect(item, data) {
        var urls = data.part_urls || [];
        var chunk = data.client_chunk_size;
        var parts = [];
        var index = 0;

        if (!urls.length) { upFail(item, '云盘未返回直传地址'); return; }

        function send() {
            if (item.canceled) { return; }
            if (index >= urls.length) { upComplete(item, parts); return; }

            var start = index * chunk;
            var blob = item.file.slice(start, Math.min(start + chunk, item.file.size));
            var xhr = new XMLHttpRequest();
            item.xhr = xhr;
            xhr.open('PUT', urls[index], true);
            xhr.setRequestHeader('Content-Type', 'application/octet-stream');
            xhr.upload.onprogress = function (e) {
                if (e.lengthComputable && !item.canceled) { upTick(item, start + e.loaded); }
            };
            xhr.onload = function () {
                item.xhr = null;
                if (item.canceled) { return; }
                if (xhr.status < 200 || xhr.status >= 300) { upFail(item, '直传失败 HTTP ' + xhr.status); return; }
                var etag = xhr.getResponseHeader('ETag') || xhr.getResponseHeader('etag') || '';
                if (!etag) { upFail(item, '对象存储未返回 ETag'); return; }
                parts.push({ index: index, etag: etag });
                index++;
                item.progress = Math.min(99, Math.round(index / urls.length * 100));
                upUpdateRow(item);
                send();
            };
            xhr.onerror = function () { if (!item.canceled) { upFail(item, '网络错误（直传）'); } };
            xhr.onabort = function () {};
            xhr.send(blob);
        }

        send();
    }

    // 回退中继：分片经后台转发
    function upRelay(item, data) {
        var chunk = data.client_chunk_size;
        var total = data.total_chunks;
        var index = 0;

        function send() {
            if (item.canceled) { return; }
            if (index >= total) { upComplete(item); return; }

            var start = index * chunk;
            var blob = item.file.slice(start, Math.min(start + chunk, item.file.size));
            var xhr = new XMLHttpRequest();
            item.xhr = xhr;
            xhr.open('POST', API + '/files/upload/chunk?token=' + encodeURIComponent(item.token) + '&index=' + index, true);
            xhr.setRequestHeader('Content-Type', 'application/octet-stream');
            xhr.setRequestHeader('X-CSRF-TOKEN', CFG.csrf);
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.upload.onprogress = function (e) {
                if (e.lengthComputable && !item.canceled) { upTick(item, start + e.loaded); }
            };
            xhr.onload = function () {
                item.xhr = null;
                if (item.canceled) { return; }
                var res = null;
                try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
                if (xhr.status === 200 && res && res.code === 0) {
                    index++;
                    item.progress = Math.min(99, Math.round(index / total * 100));
                    upUpdateRow(item);
                    send();
                } else {
                    upFail(item, (res && res.message) || ('分片失败 HTTP ' + xhr.status));
                }
            };
            xhr.onerror = function () { if (!item.canceled) { upFail(item, '网络错误'); } };
            xhr.send(blob);
        }

        send();
    }

    function upCancel(item) {
        if (item.status === 'running' || item.status === 'merging') {
            item.canceled = true;
            if (item.xhr) { try { item.xhr.abort(); } catch (e) {} item.xhr = null; }
            if (item.token) {
                api('POST', '/files/upload/abort', { token: item.token }, { silent: true, quiet: true }).catch(function () {});
            }
            item.status = 'canceled';
            item.progress = 0;
            U.running = Math.max(0, U.running - 1);
            upUpdateRow(item);
            upPump();
            return;
        }
        U.items = U.items.filter(function (x) { return x.id !== item.id; });
        upRenderAll();
    }

    function upRetryFailed() {
        U.items.forEach(function (item) {
            if (item.status === 'error' || item.status === 'canceled') {
                item.status = 'pending';
                item.progress = 0;
                item.error = '';
                item.canceled = false;
                item.token = '';
            }
        });
        upRenderAll();
        upPump();
    }

    function upMenuState() {
        $('#qzUpOverwrite').text((U.overwrite ? '✓ ' : '') + '覆盖已有文件');
        $('#qzUpHideDone').text((U.hideDone ? '✓ ' : '') + '隐藏已完成任务');
        $('#qzUpMenu .qz-up-radio').each(function () {
            $(this).toggleClass('active', parseInt($(this).data('n'), 10) === U.concurrent);
        });
    }

    function upCollectEntries(entries, out, done) {
        if (!entries.length) { done(); return; }
        var pending = entries.length;
        entries.forEach(function (entry) {
            upWalkEntry(entry, '', out, function () { pending--; if (!pending) { done(); } });
        });
    }

    function upWalkEntry(entry, path, out, done) {
        var full = path + entry.name;
        if (entry.isFile) {
            entry.file(function (file) {
                try { file._qzPath = full; } catch (e) {}
                out.push(file);
                done();
            }, function () { done(); });
            return;
        }
        if (!entry.isDirectory) { done(); return; }

        var reader = entry.createReader();
        var kids = [];
        var read = function () {
            reader.readEntries(function (batch) {
                if (!batch.length) {
                    if (!kids.length) { done(); return; }
                    var left = kids.length;
                    var tick = function () { left--; if (!left) { done(); } };
                    kids.forEach(function (kid) { upWalkEntry(kid, full + '/', out, tick); });
                    return;
                }
                kids = kids.concat(Array.prototype.slice.call(batch));
                read();
            }, function () { done(); });
        };
        read();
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
            if (isTrash && ['upload', 'mkdir', 'rename', 'move', 'copy', 'delete', 'share', 'direct', 'direct-manage', 'tags', 'icon', 'versions', 'reset-thumb'].indexOf(action) >= 0) { show = false; }
            if (isTrash && ['restore', 'purge'].indexOf(action) >= 0 && !file) { show = false; }
            if (!isTrash && ['restore', 'purge'].indexOf(action) >= 0) { show = false; }
            if (action === 'download' && (!file || file.is_dir)) { show = false; }
            if (['direct', 'versions', 'reset-thumb'].indexOf(action) >= 0 && (!file || file.is_dir)) { show = false; }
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
            case 'direct': openDirect(file); break;
            case 'direct-manage': openDirectManage(file); break;
            case 'tags': openTags(file); break;
            case 'icon': openIcon(file); break;
            case 'versions': openVersions(file); break;
            case 'activities': openActivities(file); break;
            case 'reset-thumb': resetThumb(file); break;
            case 'rename': renameFile(file); break;
            case 'move': openPicker('move', files); break;
            case 'copy': openPicker('copy', files); break;
            case 'delete': deleteFiles(files, false); break;
            case 'restore': restoreFiles(files); break;
            case 'purge': deleteFiles(files, true); break;
            case 'info': showInfo(file); break;
            case 'refresh': browse(S.uri); break;
            case 'upload': $('#qzFileInput').val('').trigger('click'); break;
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

        $('#qzCategory').on('change', function () {
            S.category = $(this).val() || '';
            browse(S.uri);
        });

        $('#qzDirInput').on('change', function () {
            var files = Array.prototype.slice.call(this.files || []);
            this.value = '';
            if (files.length) { upEnqueue(files, true); }
        });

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
            S.category = '';
            $('#qzCategory').val('');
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

        /* 上传队列面板 */
        $('#qzUpload').on('click', function () { $('#qzFileInput').val('').trigger('click'); });
        $('#qzUploadDir').on('click', function () { $('#qzDirInput').val('').trigger('click'); });
        $('#qzUpAdd').on('click', function () { $('#qzFileInput').val('').trigger('click'); });
        $('#qzUpClose').on('click', upClose);
        $('#qzUpToggle').on('click', function () { $('#qzUpList').toggleClass('collapsed'); });
        $('#qzUpMore').on('click', function (e) {
            e.stopPropagation();
            upMenuState();
            $('#qzUpMenu').toggle();
        });
        $('#qzUpMenu').on('click', 'button[data-up]', function () {
            var act = $(this).data('up');
            if (act === 'overwrite') { U.overwrite = !U.overwrite; }
            if (act === 'hide-done') { U.hideDone = !U.hideDone; upRenderAll(); }
            if (act === 'clear-done') {
                U.items = U.items.filter(function (item) { return ['done', 'error', 'canceled'].indexOf(item.status) < 0; });
                upRenderAll();
            }
            if (act === 'retry-failed') { upRetryFailed(); }
            if (act === 'conc') {
                U.concurrent = parseInt($(this).data('n'), 10) || 2;
                upPump();
            }
            upMenuState();
            $('#qzUpMenu').hide();
        });
        $('#qzUpList').on('click', '.qz-up-x', function (e) {
            e.stopPropagation();
            var id = parseInt($(this).closest('.qz-up-item').data('id'), 10);
            var item = null;
            U.items.forEach(function (x) { if (x.id === id) { item = x; } });
            if (item) { upCancel(item); }
        });
        $('#qzFileInput').on('change', function () {
            upEnqueue(this.files, false);
            this.value = '';
        });
        $(document).on('click', function (e) {
            if (!$(e.target).closest('#qzUpMenu, #qzUpMore').length) { $('#qzUpMenu').hide(); }
        });

        /* 拖拽上传：拖到页面任意位置即可，右下角队列显示进度 */
        var dragDepth = 0;
        $(document).on('dragenter dragover', function (e) {
            if (S.trash || !S.connectionId) { return; }
            var dt = e.originalEvent && e.originalEvent.dataTransfer;
            if (!dt || Array.prototype.indexOf.call(dt.types || [], 'Files') < 0) { return; }
            e.preventDefault();
            if (dt.dropEffect) { dt.dropEffect = 'copy'; }
            if (e.type === 'dragenter') { dragDepth++; }
            $('#qzDropTarget').text(currentFolderName());
            $('#qzDropOverlay').addClass('show');
        }).on('dragleave', function (e) {
            if (dragDepth > 0) { dragDepth--; }
            if (dragDepth <= 0) { dragDepth = 0; $('#qzDropOverlay').removeClass('show'); }
        }).on('drop', function (e) {
            var dt = e.originalEvent && e.originalEvent.dataTransfer;
            if (!dt || S.trash || !S.connectionId) { return; }
            e.preventDefault();
            dragDepth = 0;
            $('#qzDropOverlay').removeClass('show');

            var entries = [];
            if (dt.items && dt.items.length) {
                Array.prototype.forEach.call(dt.items, function (it) {
                    if (it.kind !== 'file') { return; }
                    var entry = it.webkitGetAsEntry ? it.webkitGetAsEntry() : null;
                    if (entry) { entries.push(entry); }
                });
            }
            if (entries.length) {
                var files = [];
                upCollectEntries(entries, files, function () {
                    if (files.length) { upEnqueue(files, true); }
                });
            } else if (dt.files && dt.files.length) {
                upEnqueue(dt.files, false);
            }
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
