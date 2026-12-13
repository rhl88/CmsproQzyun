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
        treeVisible: true,
        cols: { size: true, time: true, actions: true },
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

    // 顶部细进度条：不遮挡页面，只表示“正在通信”
    var INFLIGHT = 0;
    function progressStart() {
        INFLIGHT++;
        if (INFLIGHT > 1) { return; }
        var bar = $('#qzProgress');
        bar.addClass('on').find('i').css('width', '8%');
        setTimeout(function () { if (bar.hasClass('on')) { bar.find('i').css('width', '72%'); } }, 60);
    }
    function progressEnd() {
        INFLIGHT = Math.max(0, INFLIGHT - 1);
        if (INFLIGHT > 0) { return; }
        var bar = $('#qzProgress');
        bar.find('i').css('width', '100%');
        setTimeout(function () { bar.removeClass('on'); bar.find('i').css('width', '0'); }, 220);
    }

    // 统一异步封装：无全屏遮罩；opts.silent 不显示顶部进度（后台静默刷新）；opts.quiet 不弹错误提示
    function api(method, path, data, opts) {
        opts = opts || {};
        if (!opts.silent) { progressStart(); }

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
                .always(function () { if (!opts.silent) { progressEnd(); } });
        });
    }

    // 轻提示：可带一个动作（如“撤销”）
    var TOAST_TIMER = null;
    function qzToast(text, actionText, action, ms) {
        var el = $('#qzToast');
        el.find('.qz-toast-text').text(text);
        var btn = el.find('.qz-toast-act').off('click').toggle(!!actionText).text(actionText || '');
        if (actionText && action) {
            btn.on('click', function () { el.removeClass('show'); action(); });
        }
        el.addClass('show');
        clearTimeout(TOAST_TIMER);
        TOAST_TIMER = setTimeout(function () { el.removeClass('show'); }, ms || 4000);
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

        loadPrefs();
        hidePermButtons();
        bindEvents();
        loadConnections();
    }

    // 记住视图与排序偏好，刷新后保持手感一致
    function loadPrefs() {
        try {
            var view = window.localStorage.getItem('cmspro.qzyun.view');
            if (view === 'grid' || view === 'list' || view === 'gallery') { S.view = view; }
            var sort = window.localStorage.getItem('cmspro.qzyun.sort');
            if (sort) { S.sort = sort; }
            var dir = window.localStorage.getItem('cmspro.qzyun.sortDir');
            if (dir === 'asc' || dir === 'desc') { S.sortDir = dir; }
            if (window.localStorage.getItem('cmspro.qzyun.tree') === '0') { S.treeVisible = false; }
            var cols = window.localStorage.getItem('cmspro.qzyun.cols');
            if (cols) {
                cols = JSON.parse(cols);
                ['size', 'time', 'actions'].forEach(function (key) {
                    if (typeof cols[key] === 'boolean') { S.cols[key] = cols[key]; }
                });
            }
        } catch (e) {}
        applyTreeVisible();
        applyCols();
        var icons = { name: '#qzSortName', size: '#qzSortSize', updated_at: '#qzSortTime' };
        var target = $(icons[S.sort] || '');
        if (target.length) { target.attr('class', 'fa ' + (S.sortDir === 'asc' ? 'fa-sort-asc' : 'fa-sort-desc')); }
    }

    function savePrefs() {
        try {
            window.localStorage.setItem('cmspro.qzyun.view', S.view);
            window.localStorage.setItem('cmspro.qzyun.sort', S.sort);
            window.localStorage.setItem('cmspro.qzyun.sortDir', S.sortDir);
            window.localStorage.setItem('cmspro.qzyun.tree', S.treeVisible ? '1' : '0');
            window.localStorage.setItem('cmspro.qzyun.cols', JSON.stringify(S.cols));
        } catch (e) {}
    }

    // 列表列显示设置：隐藏列后表宽自适应，偏好刷新后保持
    function applyCols() {
        var table = $('#qzTable');
        table.toggleClass('hide-size', !S.cols.size);
        table.toggleClass('hide-time', !S.cols.time);
        table.toggleClass('hide-actions', !S.cols.actions);
        $('#qzColMenu input[data-col]').each(function () {
            $(this).prop('checked', !!S.cols[$(this).attr('data-col')]);
        });
    }

    // 左树显示 / 隐藏：把屏幕空间让给列表，偏好刷新后保持
    function applyTreeVisible() {
        $('#qzTree').toggle(S.treeVisible !== false);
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
                $('#qzCapBar').css('width', '0');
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
            var deep = hashUri();
            browse(deep && deep.indexOf('cloudreve://') === 0 ? deep : S.rootUri);
        }).catch(function () {});
    }

    // 地址栏保留当前路径，刷新 / 前进后退都回到同一目录
    function hashUri() {
        if (!window.location.hash || window.location.hash.length < 2) { return ''; }
        try { return decodeURIComponent(window.location.hash.slice(1)); } catch (e) { return ''; }
    }

    var HASH_SILENT = false;

    function syncHash(uri) {
        if (!uri) { return; }
        var value = '#' + encodeURIComponent(uri);
        var silent = HASH_SILENT || !window.location.hash;
        HASH_SILENT = false;
        if (window.location.hash === value) { return; }
        try {
            if (silent) { window.history.replaceState(null, '', value); }
            else { window.history.pushState(null, '', value); }
        } catch (e) { window.location.hash = value; }
    }

    var LIST_CACHE = {};
    var BROWSE_SEQ = 0;

    function listSignature(data) {
        return String(data.uri || '') + '|' + (data.files || []).map(function (f) {
            return [f.uri, f.name, f.size, f.updated_at, f.thumb ? 1 : 0].join('~');
        }).join(',');
    }

    function invalidateLists() { LIST_CACHE = {}; treeRefresh(S.uri); }

    function showSkeleton() {
        var html = '';
        for (var i = 0; i < 6; i++) {
            html += '<tr class="qz-sk-row"><td><span class="qz-sk" style="display:block;width:16px;"></span></td>'
                + '<td><span class="qz-sk" style="display:block;width:' + (42 + (i % 3) * 14) + '%;"></span></td>'
                + '<td><span class="qz-sk" style="display:block;width:56px;"></span></td>'
                + '<td><span class="qz-sk" style="display:block;width:118px;"></span></td>'
                + '<td><span class="qz-sk" style="display:block;width:86px;"></span></td></tr>';
        }
        $('#qzTableBody').html(html);
        $('#qzEmpty').hide();
        $('#qzGrid').hide();
        $('#qzTableWrap').show();
    }

    function setListLoading(on) {
        $('#qzTableWrap, #qzGrid').toggleClass('qz-loading', !!on);
    }

    function applyList(uri, data) {
        S.trash = String(uri).indexOf('cloudreve://trash') === 0;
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
        setListLoading(false);
        var wrap = $('#qzTableWrap');
        wrap.addClass('qz-fade');
        setTimeout(function () { wrap.removeClass('qz-fade'); }, 200);
        if (!S.trash) { syncHash(S.uri); } else { syncHash(S.uri || 'cloudreve://trash'); }
        treeSync();
    }

    function browse(uri, opts) {
        opts = opts || {};
        uri = uri || S.uri;
        var trash = String(uri).indexOf('cloudreve://trash') === 0;
        var key = [S.connectionId, uri, S.category, S.sort, S.sortDir, trash ? 't' : 'f'].join('|');
        var cached = opts.force ? null : LIST_CACHE[key];
        var fresh = cached && (Date.now() - cached.at < 120000);
        var seq = ++BROWSE_SEQ;

        // 点击后立刻更新地址栏与面包屑 / 左树高亮，接口慢也不影响「到哪了」的反馈
        if (uri !== S.uri || !window.location.hash) {
            syncHash(uri);
            if (!trash) {
                var optimistic = treeCrumbs(uri);
                if (optimistic && optimistic.length) {
                    renderCrumbs(optimistic);
                    treeHighlight(uri);
                }
            }
        }

        if (!S.files.length) { treeSync(); }

        if (fresh) {
            applyList(uri, cached.data);
        } else if (!S.files.length) {
            showSkeleton();
        } else {
            setListLoading(true);
        }

        var params = trash
            ? { connection_id: S.connectionId }
            : {
                connection_id: S.connectionId,
                uri: uri,
                category: S.category,
                order_by: S.sort,
                order_direction: S.sortDir
            };

        api('GET', trash ? '/files/trash' : '/files', params, { silent: opts.silent !== undefined ? opts.silent : !!cached }).then(function (data) {
            if (seq !== BROWSE_SEQ) { return; }
            var sig = listSignature(data);
            LIST_CACHE[key] = { at: Date.now(), sig: sig, data: data };
            if (cached && cached.sig === sig) { setListLoading(false); return; }
            applyList(uri, data);
        }).catch(function () {
            if (seq !== BROWSE_SEQ) { return; }
            setListLoading(false);
            renderCrumbs();
            treeSyncActive();
            HASH_SILENT = true;
            syncHash(S.uri);
            if (!S.files.length) { $('#qzTableBody').empty(); $('#qzEmpty').show(); }
        });
    }

    /* ---------------- 文件夹树（左侧，懒加载） ---------------- */

    var TREE = { connId: 0, rootUri: '', built: false };

    function treeRowHtml(uri, name, isRoot) {
        return '<div class="qz-tree-node" data-uri="' + esc(uri) + '">'
            + '<div class="qz-tree-row" data-uri="' + esc(uri) + '">'
            + '<button type="button" class="qz-tree-caret" data-uri="' + esc(uri) + '" aria-label="展开或折叠"><i class="fa fa-caret-right" aria-hidden="true"></i></button>'
            + '<button type="button" class="qz-tree-label" data-uri="' + esc(uri) + '"><i class="fa ' + (isRoot ? 'fa-hdd-o' : 'fa-folder-o') + '" aria-hidden="true"></i><span>' + esc(name) + '</span></button>'
            + '</div><div class="qz-tree-children" data-children="' + esc(uri) + '"></div></div>';
    }

    function treeFill(box, files) {
        box.data('loading', false).data('loaded', true).empty();
        var dirs = (files || []).filter(function (f) { return f.is_dir; });
        if (!dirs.length) {
            box.closest('.qz-tree-node').children('.qz-tree-row').find('.qz-tree-caret').addClass('empty');
        } else {
            dirs.forEach(function (dir) { box.append(treeRowHtml(dir.uri, dir.name, false)); });
        }
        treeApplyFilter();
    }

    // 树内筛选：只对已加载的节点做前端过滤，命中项自动展开祖先
    function treeApplyFilter() {
        var keyword = $.trim($('#qzTreeFilter').val() || '').toLowerCase();
        var nodes = $('#qzTree .qz-tree-node');
        if (!keyword) {
            nodes.show();
            $('#qzTree .qz-tree-row').removeClass('hit');
            return;
        }
        nodes.hide();
        nodes.each(function () {
            var node = $(this);
            var label = node.children('.qz-tree-row').find('.qz-tree-label span').first();
            if (String(label.text()).toLowerCase().indexOf(keyword) < 0) { return; }
            node.show();
            node.children('.qz-tree-row').addClass('hit');
            node.parents('.qz-tree-node').show();
            node.children('.qz-tree-children').addClass('open');
            node.children('.qz-tree-row').find('.qz-tree-caret').removeClass('empty').addClass('open');
            node.parents('.qz-tree-node').children('.qz-tree-row').find('.qz-tree-caret').removeClass('empty').addClass('open');
        });
        // 没有任何命中时保留根节点，避免整棵树空白
        if (!$('#qzTree .qz-tree-node:visible').length) { $('#qzTreeBody > .qz-tree-node').show(); }
    }

    // 当前目录的子目录直接复用列表数据，避免左侧树再等待一次请求
    function treeSeed(uri) {
        return (!S.category && uri === S.uri && S.files && S.files.length) ? S.files : null;
    }

    function treeLoad(uri, box, cb, force, attempt) {
        if (box.data('loaded')) { if (cb) { cb(); } return; }
        if (box.data('loading')) { return; }
        var seed = force ? null : treeSeed(uri);
        if (seed) {
            treeFill(box, seed);
            if (cb) { cb(); }
            return;
        }
        var connId = TREE.connId;
        attempt = attempt || 0;
        box.data('loading', true).html('<div class="qz-tree-loading">加载中…</div>');

        function load(n) {
            api('GET', '/files', { connection_id: connId, uri: uri, order_by: 'name', order_direction: 'asc' }, { silent: true, quiet: true }).then(function (data) {
                if (TREE.connId !== connId) { return; }
                treeFill(box, data.files);
                if (cb) { cb(); }
            }).catch(function () {
                if (TREE.connId !== connId) { return; }
                if (n < 2) {
                    // 首载偶发失败：静默退避重试，避免把「加载失败」直接甩给用户
                    setTimeout(function () { load(n + 1); }, 350 * (n + 1));
                    return;
                }
                box.data('loading', false).html('<button type="button" class="qz-tree-retry">加载失败，点击重试</button>');
                box.find('.qz-tree-retry').on('click', function () {
                    box.removeData('loaded');
                    treeLoad(uri, box, cb, true, 0);
                });
            });
        }

        load(attempt);
    }

    function treeBuild() {
        if (!S.rootUri) { return; }
        if (TREE.connId === S.connectionId && TREE.rootUri === S.rootUri && TREE.built) {
            treeRevealCurrent();
            return;
        }
        TREE = { connId: S.connectionId, rootUri: S.rootUri, built: true };
        $('#qzTreeBody').html(treeRowHtml(S.rootUri, '我的文件', true));
        treeApplyFilter();
        var node = $('#qzTreeBody > .qz-tree-node').first();
        node.children('.qz-tree-row').find('.qz-tree-caret').addClass('open');
        var box = node.children('.qz-tree-children').addClass('open');
        treeLoad(S.rootUri, box, function () { treeRevealCurrent(); });
    }

    function treeSync() {
        var show = !S.trash && S.treeVisible !== false;
        $('#qzTree').toggle(show);
        if (!show) { return; }
        treeBuild();
        var box = $('#qzTreeBody > .qz-tree-node').first().children('.qz-tree-children').first();
        if (box.length && !box.data('loaded')) {
            var files = treeSeed(S.rootUri);
            if (files) { treeFill(box, files); treeRevealCurrent(); }
        }
    }

    function treeRefresh(uri) {
        if (!uri || S.trash) { return; }
        var box = $('#qzTree .qz-tree-children').filter(function () { return $(this).attr('data-children') === uri; }).first();
        if (!box.length) { return; }
        if (!box.hasClass('open') && uri !== S.rootUri) { box.data('loaded', false); return; }
        box.data('loaded', false).data('loading', false);
        treeLoad(uri, box, null, true);
    }

    function treeRevealCurrent() {
        var crumbs = S.crumbs || [];
        if (crumbs.length < 2) { treeSyncActive(); return; }
        var rootBox = $('#qzTreeBody > .qz-tree-node').first().children('.qz-tree-children').first();
        if (!rootBox.length) { return; }
        var index = 1;
        var box = rootBox;
        var walk = function () {
            if (index >= crumbs.length) { treeSyncActive(); treeExpandUri(crumbs[crumbs.length - 1].uri); return; }
            var parentUri = crumbs[index - 1].uri;
            var targetUri = crumbs[index].uri;
            treeLoad(parentUri, box, function () {
                box.addClass('open');
                box.closest('.qz-tree-node').children('.qz-tree-row').find('.qz-tree-caret').removeClass('empty').addClass('open');
                var row = box.children('.qz-tree-node').children('.qz-tree-row').filter(function () { return $(this).attr('data-uri') === targetUri; }).first();
                if (!row.length) { treeSyncActive(); return; }
                row.find('.qz-tree-caret').addClass('open');
                box = row.closest('.qz-tree-node').children('.qz-tree-children').first();
                index++;
                walk();
            });
        };
        walk();
    }

    function treeExpandUri(uri) {
        var row = $('#qzTree .qz-tree-row').filter(function () { return $(this).attr('data-uri') === uri; }).first();
        if (!row.length) { return; }
        var node = row.closest('.qz-tree-node');
        var box = node.children('.qz-tree-children').first();
        row.find('.qz-tree-caret').addClass('open');
        box.addClass('open');
        treeLoad(uri, box);
    }

    // 从已渲染的树里反推当前路径（用于点击后立刻更新面包屑，不必等接口）
    function treeCrumbs(uri) {
        var row = $('#qzTree .qz-tree-row').filter(function () { return $(this).attr('data-uri') === uri; }).first();
        if (!row.length) { return null; }
        var rows = [row[0]];
        row.closest('.qz-tree-node').parents('.qz-tree-node').each(function () {
            var r = $(this).children('.qz-tree-row').first();
            if (r.length) { rows.unshift(r[0]); }
        });
        return rows.map(function (el) {
            return { uri: $(el).attr('data-uri'), name: $.trim($(el).find('.qz-tree-label span').text()) };
        });
    }

    function treeHighlight(uri) {
        var row = $('#qzTree .qz-tree-row').filter(function () { return $(this).attr('data-uri') === uri; }).first();
        if (!row.length) { return; }
        $('#qzTree .qz-tree-row.active').removeClass('active');
        row.addClass('active');
        try { row[0].scrollIntoView({ block: 'nearest' }); } catch (e) {}
    }

    function treeSyncActive() {        var uri = S.uri;
        var rows = $('#qzTree .qz-tree-row').removeClass('active');
        var target = rows.filter(function () { return $(this).attr('data-uri') === uri; }).first();
        if (!target.length) { return; }
        target.addClass('active');
        target.parents('.qz-tree-children').addClass('open');
        target.parents('.qz-tree-node').children('.qz-tree-row').find('.qz-tree-caret').addClass('open');
        var selfBox = target.closest('.qz-tree-node').children('.qz-tree-children').first();
        if (selfBox.length && selfBox.children().length) {
            selfBox.addClass('open');
            target.find('.qz-tree-caret').addClass('open');
        }
        try { target[0].scrollIntoView({ block: 'nearest' }); } catch (e) {}
    }

    function syncTrashMode() {        var isTrash = S.trash;
        $('#qzUpload, #qzNewFolder, #qzNewFile, #qzUploadDir').toggle(!isTrash);
        $('#qzCategory').prop('disabled', isTrash).val(isTrash ? '' : S.category);
        if (isTrash) { S.category = ''; }
        $('#qzTrashBtn').html(isTrash
            ? '<i class="fa fa-home" aria-hidden="true"></i> 返回文件'
            : '<i class="fa fa-trash-o" aria-hidden="true"></i> 回收站');
        $('#qzRestoreBtn, #qzPurgeBtn, #qzEmptyTrash').toggle(isTrash);
        hidePermButtons();
    }

    // 面包屑：层级过深时折叠中间段，只留首层 + 末两层，点「…」展开
    function crumbHtml(crumb, current) {
        return '<button type="button" class="qz-crumb-item' + (current ? ' current' : '') + '" data-uri="' + esc(crumb.uri) + '">' + esc(crumb.name) + '</button>';
    }

    function renderCrumbs(list) {
        var crumbs = list || S.crumbs;
        var html = '';
        var hidden = [];
        if (crumbs.length > 5) {
            html += crumbHtml(crumbs[0], false);
            hidden = crumbs.slice(1, crumbs.length - 2);
            html += '<span class="qz-crumb-sep">/</span><button type="button" class="qz-crumb-more" id="qzCrumbMore" aria-label="展开隐藏路径">…</button><span class="qz-crumb-sep">/</span>';
            crumbs.slice(-2).forEach(function (crumb, index, arr) {
                html += crumbHtml(crumb, index === arr.length - 1);
                if (index < arr.length - 1) { html += '<span class="qz-crumb-sep">/</span>'; }
            });
        } else {
            crumbs.forEach(function (crumb, index) {
                html += (index > 0 ? '<span class="qz-crumb-sep">/</span>' : '') + crumbHtml(crumb, index === crumbs.length - 1);
            });
        }
        html += '<div class="qz-crumb-menu" id="qzCrumbMenu">'
            + hidden.map(function (crumb) {
                return '<button type="button" class="qz-crumb-menu-item" data-uri="' + esc(crumb.uri) + '">' + esc(crumb.name) + '</button>';
            }).join('')
            + '</div>';
        $('#qzCrumb').html(html);
    }

    function renderCapacity(capacity) {
        var total = Number(capacity.total) || 0;
        var used = Number(capacity.used) || 0;
        var bar = $('#qzCapBar').removeClass('warn');
        if (!total) { $('#qzCapacity').text('容量：未获取'); bar.css('width', '0'); return; }
        $('#qzCapacity').html('已用 <b>' + sizeText(used) + '</b> / ' + sizeText(total) + '（' + (capacity.percent || 0) + '%）');
        bar.css('width', Math.min(100, Number(capacity.percent) || 0) + '%');
        if ((Number(capacity.percent) || 0) >= 90) { bar.addClass('warn'); }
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

    function relTime(value) {
        var raw = String(value || '');
        if (!raw || raw === '-') { return { text: '-', title: '' }; }
        var date = new Date(raw.replace(/-/g, '/'));
        if (isNaN(date.getTime())) { return { text: raw, title: raw }; }
        var diff = (Date.now() - date.getTime()) / 1000;
        var text;
        if (diff < 0) { text = raw; }
        else if (diff < 60) { text = '刚刚'; }
        else if (diff < 3600) { text = Math.floor(diff / 60) + ' 分钟前'; }
        else if (diff < 86400) { text = Math.floor(diff / 3600) + ' 小时前'; }
        else if (diff < 7 * 86400) { text = Math.floor(diff / 86400) + ' 天前'; }
        else { text = raw.slice(0, 10); }
        return { text: text, title: raw };
    }

    var RENDER_SEQ = 0;
    var RENDER_CHUNK = 200;

    function rowHtml(file) {
        var checked = S.selected[file.uri] ? ' checked' : '';
        var icon = file.is_dir
            ? '<i class="fa ' + fileIcon(file) + '" aria-hidden="true"></i>'
            : (CFG.thumb && file.thumb && file.preview_kind === 'image'
                ? '<img class="qz-thumb" loading="lazy" src="' + thumbUrl(file) + '" alt="" onerror="this.style.display=\'none\'">'
                : '<i class="fa ' + fileIcon(file) + '" aria-hidden="true"></i>');

        var actions = S.trash
            ? '<a class="qz-act" data-action="restore" data-uri="' + esc(file.uri) + '">还原</a>'
                + '<a class="qz-act danger" data-action="purge" data-uri="' + esc(file.uri) + '">彻底删除</a>'
            : (file.is_dir ? '' : '<a class="qz-act" data-action="download" data-uri="' + esc(file.uri) + '">下载</a>')
                + '<a class="qz-act" data-action="rename" data-uri="' + esc(file.uri) + '">重命名</a>'
                + '<a class="qz-act danger" data-action="delete" data-uri="' + esc(file.uri) + '">删除</a>';

        var badge = file.uploading
            ? '<span class="qz-file-badge lock" title="文件正在上传或被占用，删除时可解除占用">上传中</span>'
            : '';

        return '<tr data-uri="' + esc(file.uri) + '" class="' + (S.selected[file.uri] ? 'selected' : '') + '">'
            + '<td><input type="checkbox" class="qz-check qz-row-check" data-uri="' + esc(file.uri) + '"' + checked + ' aria-label="选择文件"></td>'
            + '<td><div class="qz-name ' + (file.is_dir ? 'dir' : '') + '" data-uri="' + esc(file.uri) + '">' + icon
            + '<span class="qz-name-text" title="' + esc(file.name) + '">' + esc(file.name) + '</span>' + badge + '</div></td>'
            + '<td class="qz-col-size">' + (file.is_dir ? '-' : sizeText(file.size)) + '</td>'
            + '<td class="qz-col-time"><span title="' + esc(file.updated_at || '') + '">' + esc(relTime(file.updated_at).text) + '</span></td>'
            + '<td class="qz-col-actions">' + actions + '</td>'
            + '</tr>';
    }

    function cardHtml(file) {
        var thumb = (CFG.thumb && file.thumb && file.preview_kind === 'image')
            ? '<img loading="lazy" src="' + thumbUrl(file) + '" alt="" onerror="this.style.visibility=\'hidden\'">'
            : '<i class="fa ' + fileIcon(file) + '" aria-hidden="true"></i>';
        var badge = file.uploading
            ? '<span class="qz-file-badge lock" title="文件正在上传或被占用，删除时可解除占用">上传中</span>'
            : '';
        return '<div class="qz-card ' + (file.is_dir ? 'dir' : '') + (S.selected[file.uri] ? ' selected' : '') + '" data-uri="' + esc(file.uri) + '">'
            + '<div class="qz-card-thumb">' + thumb + '</div>'
            + '<div class="qz-card-name" title="' + esc(file.name) + '">' + esc(file.name) + badge + '</div>'
            + '</div>';
    }

    // 千级目录：先画首屏 200 条，其余按空闲分批追加，避免一次性阻塞主线程
    function renderRows() {
        var list = visibleFiles();
        var seq = ++RENDER_SEQ;
        var isList = S.view === 'list';
        var tbody = $('#qzTableBody').empty();
        var grid = $('#qzGrid').empty();

        $('#qzTableWrap').toggle(isList);
        $('#qzGrid').toggle(!isList).toggleClass('gallery', S.view === 'gallery');
        $('#qzEmpty').toggle(list.length === 0);

        var paint = function (from) {
            if (seq !== RENDER_SEQ) { return; }
            var end = Math.min(list.length, from + RENDER_CHUNK);
            var html = '';
            for (var i = from; i < end; i++) { html += isList ? rowHtml(list[i]) : cardHtml(list[i]); }
            if (isList) { tbody.append(html); } else { grid.append(html); }
            if (end < list.length) { setTimeout(function () { paint(end); }, 16); }
        };
        paint(0);
        updateStats(list);
    }

    function setView(view) {
        S.view = view;
        savePrefs();
        $('#qzViewList, #qzViewGrid, #qzViewGallery').removeClass('active');
        $('#qzView' + (view === 'list' ? 'List' : (view === 'grid' ? 'Grid' : 'Gallery'))).addClass('active');
        renderRows();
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

    var PV = { list: [], index: 0, layerIndex: null, seq: 0 };

    function previewables() {
        return visibleFiles().filter(function (file) {
            return !file.is_dir && ['image', 'video', 'audio', 'pdf', 'text'].indexOf(file.preview_kind) >= 0;
        });
    }

    function preview(file) {
        var list = previewables();
        var index = -1;
        list.forEach(function (item, i) { if (item.uri === file.uri) { index = i; } });
        if (index < 0) { list = [file]; index = 0; }
        PV.list = list;
        PV.index = index;
        if (PV.layerIndex !== null) { previewLoad(); return; }

        var nav = '<button type="button" class="qz-pv-btn prev" data-pv="-1" aria-label="上一个">&#8249;</button>'
            + '<button type="button" class="qz-pv-btn next" data-pv="1" aria-label="下一个">&#8250;</button>'
            + '<span class="qz-pv-count" id="qzPvCount"></span>';
        layer.open({
            type: 1,
            title: '',
            area: ['80%', '80%'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: '<div class="qz-preview" id="qzPreviewBody"><div class="qz-pv-stage" id="qzPvStage"></div>' + nav + '</div>',
            success: function (layero, index) {
                PV.layerIndex = index;
                previewLoad();
            },
            end: function () { PV.layerIndex = null; PV.list = []; PV.seq++; }
        });
    }

    function previewLoad() {
        var file = PV.list[PV.index];
        if (!file) { return; }
        var seq = ++PV.seq;
        $('#qzPvCount').text((PV.index + 1) + ' / ' + PV.list.length);
        $('#qzPvStage').html('<div style="color:#fff;font-size:13px;">加载中…</div>');
        if (PV.layerIndex !== null) { layer.title(esc(file.name), PV.layerIndex); }
        $('.qz-pv-btn').toggle(PV.list.length > 1);

        api('GET', '/files/preview', { connection_id: S.connectionId, uri: file.uri }).then(function (data) {
            if (seq !== PV.seq) { return; }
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
                $('#qzPvStage').html('<div style="color:#fff;font-size:13px;">该类型暂不支持在线预览，请下载后查看</div>');
                return;
            }
            $('#qzPvStage').html(html);
        }).catch(function () {});
    }

    function previewStep(delta) {
        if (!PV.list.length) { return; }
        PV.index = (PV.index + delta + PV.list.length) % PV.list.length;
        previewLoad();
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
                invalidateLists();
                qzToast('文件夹「' + name + '」已创建');
                browse(S.uri, { force: true, silent: true });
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
                    invalidateLists();
                    qzToast('文件「' + name + '」已创建');
                    browse(S.uri, { force: true, silent: true });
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
            layer.close(index);
            var oldName = file.name;
            file.name = name;
            renderRows();
            api('POST', '/files/rename', { connection_id: S.connectionId, uri: file.uri, new_name: name }, { quiet: true }).then(function () {
                invalidateLists();
                qzToast('已重命名为「' + name + '」');
                browse(S.uri, { force: true, silent: true });
            }).catch(function (res) {
                file.name = oldName;
                renderRows();
                qzToast('重命名失败：' + ((res && res.message) || '网络错误'));
            });
        });
    }

    // 锁定冲突（40073）：从云盘返回的 details 里取 token，解除占用后重试删除
    function lockConflictTokens(res) {
        if (!res || Number(res.code) !== 40073) { return []; }
        var data = res.data;
        var list = Array.isArray(data) ? data : (data && Array.isArray(data.conflicts) ? data.conflicts : []);
        if (data && Array.isArray(data.tokens) && data.tokens.length) { return data.tokens.filter(Boolean); }
        return list.map(function (item) { return item && item.token; }).filter(Boolean);
    }

    function handleLockConflict(res, files, hard, retried) {
        var tokens = lockConflictTokens(res);
        if (!tokens.length) { return false; }
        if (retried) {
            qzToast('解除占用后仍无法删除，请稍后重试');
            return true;
        }
        var tip = '选中的 ' + files.length + ' 个文件正在上传或被占用。解除占用并重试删除吗？';
        layer.confirm(tip, { icon: 3, title: '解除占用', shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
            layer.close(index);
            api('DELETE', '/files/lock', { connection_id: S.connectionId, tokens: tokens }, { quiet: true }).then(function () {
                qzToast('已解除占用，正在重试删除');
                deleteFiles(files, hard, true);
            }).catch(function (e) {
                qzToast('解除占用失败：' + ((e && e.message) || '网络错误'));
            });
        });
        return true;
    }

    function deleteFiles(files, hard, retried) {
        if (!files.length || !assertPerm()) { return; }
        var uris = files.map(function (f) { return f.uri; });
        var connectionId = S.connectionId;

        if (hard) {
            var doHardDelete = function () {
                api('DELETE', '/files', { connection_id: connectionId, uris: uris, hard: 1 }, { quiet: true }).then(function () {
                    invalidateLists();
                    qzToast('已彻底删除');
                    browse(S.uri, { force: true, silent: true });
                }).catch(function (res) {
                    if (handleLockConflict(res, files, hard, retried)) { return; }
                    qzToast('删除失败：' + ((res && res.message) || '网络错误'));
                });
            };
            if (retried) { doHardDelete(); return; }
            layer.confirm('确定彻底删除选中的 ' + files.length + ' 项吗？该操作不可恢复。', { icon: 3, title: '删除确认', shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
                layer.close(index);
                doHardDelete();
            });
            return;
        }

        // 软删除：先移除再请求，失败回滚；成功给 6 秒“撤销”
        // 标记为「上传中」的文件可能被锁，先不乐观移除，等删除成功再移除，避免行闪烁
        var mayLock = files.some(function (f) { return !!f.uploading; });
        var snapshotFiles = S.files.slice();
        var snapshotSelected = $.extend({}, S.selected);
        if (!mayLock) {
            S.files = S.files.filter(function (f) { return uris.indexOf(f.uri) < 0; });
            S.selected = {};
            renderRows();
        }
        invalidateLists();

        api('DELETE', '/files', { connection_id: connectionId, uris: uris, hard: 0 }, { silent: true, quiet: true }).then(function () {
            if (mayLock) {
                S.files = S.files.filter(function (f) { return uris.indexOf(f.uri) < 0; });
                S.selected = {};
                renderRows();
            }
            qzToast('已删除 ' + uris.length + ' 项', '撤销', function () {
                api('POST', '/files/restore', { connection_id: connectionId, uris: uris }, { quiet: true }).then(function () {
                    invalidateLists();
                    qzToast('已恢复');
                    if (S.connectionId === connectionId) { browse(S.uri, { force: true, silent: true }); }
                }).catch(function (res) {
                    qzToast('恢复失败：' + ((res && res.message) || '网络错误'));
                });
            }, 6000);
            setTimeout(function () {
                if (S.connectionId === connectionId) { browse(S.uri, { force: true, silent: true }); }
            }, 1200);
        }).catch(function (res) {
            if (!mayLock) {
                S.files = snapshotFiles;
                S.selected = snapshotSelected;
                renderRows();
            }
            invalidateLists();
            if (handleLockConflict(res, files, hard, retried)) { return; }
            qzToast('删除失败：' + ((res && res.message) || '网络错误'));
        });
    }

    function restoreFiles(files) {
        if (!files.length || !assertPerm()) { return; }
        api('POST', '/files/restore', {
            connection_id: S.connectionId,
            uris: files.map(function (f) { return f.uri; })
        }, { quiet: true }).then(function () {
            invalidateLists();
            qzToast('已还原');
            browse(S.uri, { force: true, silent: true });
        }).catch(function (res) {
            qzToast('还原失败：' + ((res && res.message) || '网络错误'));
        });
    }

    function emptyTrash() {
        if (!assertPerm()) { return; }
        layer.confirm('确定清空回收站吗？所有文件将被永久删除。', { icon: 3, title: '清空确认', shade: [0.5, '#000'], shadeClose: 0 }, function (index) {
            layer.close(index);
            api('DELETE', '/files/trash', { connection_id: S.connectionId }).then(function () {
                invalidateLists();
                qzToast('回收站已清空');
                browse('cloudreve://trash', { force: true });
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
                    invalidateLists();
                    qzToast('标签已保存');
                    browse(S.uri, { force: true, silent: true });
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
                    invalidateLists();
                    qzToast('图标已更新');
                    browse(S.uri, { force: true, silent: true });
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
                            invalidateLists();
                            browse(S.uri, { force: true, silent: true });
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
                    invalidateLists();
                    qzToast(S.picker.mode === 'copy' ? '复制完成' : '移动完成');
                    browse(S.uri, { force: true, silent: true });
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
        upHead();
    }

    function upClose() {
        U.visible = false;
        $('#qzUploadPanel').hide();
        $('#qzUpMenu').hide();
        upHead();
    }

    function upHead() {
        var active = 0, failed = 0, total = 0, loaded = 0, conflict = 0;
        U.items.forEach(function (item) {
            if (item.status === 'pending' || item.status === 'running' || item.status === 'merging') { active++; }
            if (item.status === 'error') { failed++; }
            if (item.status === 'conflict') { conflict++; }
            if (item.status !== 'error' && item.status !== 'canceled' && item.status !== 'conflict') {
                total += item.size;
                loaded += item.loaded;
            }
        });
        $('#qzUpCount').text(active ? active + ' 个进行中' : (conflict ? conflict + ' 项待处理' : (failed ? failed + ' 个失败' : '')));
        $('#qzUpBulk').toggle(conflict > 0);
        $('#qzUpBulkCount').text(conflict);

        var badge = $('#qzUpBadge');
        if (active) { badge.text(active > 99 ? '99+' : active).show(); } else { badge.hide(); }

        var pill = $('#qzUpPill');
        if ((active || conflict) && !U.visible) {
            if (active) {
                var pct = total > 0 ? Math.floor(loaded / total * 100) : 0;
                $('#qzUpPillText').text('上传中 ' + active + ' 项');
                $('#qzUpPillPct').text(pct ? '· ' + pct + '%' : '');
            } else {
                $('#qzUpPillText').text(conflict + ' 项待处理');
                $('#qzUpPillPct').text('');
            }
            pill.addClass('show');
        } else {
            pill.removeClass('show');
        }
    }

    function upStateText(item) {
        if (item.status === 'pending') { return '等待中'; }
        if (item.status === 'running') {
            var text = '准备中…';
            if (item.phase === 'direct' || item.phase === 'relay') {
                text = Math.floor(item.progress) + '%';
                if (item.speed > 0) { text += ' · ' + sizeText(item.speed) + '/s'; }
                var eta = upEtaText(item);
                if (eta) { text += ' · ' + eta; }
            }
            return text;
        }
        if (item.status === 'merging') { return item.mergeNote || '合并分片…'; }
        if (item.status === 'done') { return '已上传'; }
        if (item.status === 'canceled') { return '已取消'; }
        if (item.status === 'conflict') { return ''; }
        return item.error || '上传失败';
    }

    // 剩余时间：按当前平均速度估算，避免显示无意义的小数
    function upEtaText(item) {
        if (!item.speed || item.loaded >= item.size) { return ''; }
        var left = (item.size - item.loaded) / item.speed;
        if (!isFinite(left) || left <= 0) { return ''; }
        if (left < 60) { return '剩 ' + Math.max(1, Math.round(left)) + ' 秒'; }
        if (left < 3600) { return '剩 ' + Math.round(left / 60) + ' 分钟'; }
        return '剩 ' + (left / 3600).toFixed(1) + ' 小时';
    }

    function upDetailHtml(item) {
        var mode = item.phase === 'direct' ? '浏览器直传' : (item.phase === 'relay' ? '服务端中继' : '待建会话');
        var done = (item.parts && item.parts.length) || item.nextIndex || 0;
        return '<span>大小 ' + esc(sizeText(item.size)) + '</span>'
            + (item.chunkSize ? '<span>分片 ' + esc(sizeText(item.chunkSize)) + ' × ' + (item.totalChunks || 0) + '</span>' : '')
            + (done && item.totalChunks ? '<span>已传分片 ' + done + ' / ' + item.totalChunks + '</span>' : '')
            + '<span>目标 ' + esc(item.targetFolder || '我的文件') + '</span>'
            + '<span>' + esc(mode) + '</span>';
    }

    function upRowHtml(item) {
        var conflict = item.status === 'conflict';
        var cls = item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : (conflict ? ' conflict' : ''));
        var stateCls = item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : '');
        var actions = conflict
            ? '<span class="qz-up-fix">'
                + '<button type="button" class="qz-up-fix-btn" data-fix="rename" title="重命名" aria-label="重命名"><i class="fa fa-pencil" aria-hidden="true"></i></button>'
                + '<button type="button" class="qz-up-fix-btn" data-fix="overwrite" title="覆盖" aria-label="覆盖"><i class="fa fa-refresh" aria-hidden="true"></i></button>'
                + '<button type="button" class="qz-up-fix-btn danger" data-fix="remove" title="删除" aria-label="删除"><i class="fa fa-trash" aria-hidden="true"></i></button>'
                + '</span>'
            : '<button type="button" class="qz-up-x" title="' + (item.status === 'running' || item.status === 'merging' || item.status === 'pending' ? '取消' : '移除') + '" aria-label="移除">&#10005;</button>';
        return '<div class="qz-up-item' + cls + '" data-id="' + item.id + '">'
            + '<div class="qz-up-line"><span class="qz-up-name" title="' + esc(item.name) + (item.targetFolder ? ' → ' + esc(item.targetFolder) : '') + '">' + esc(item.name) + '</span>'
            + '<span class="qz-up-state' + stateCls + '">' + esc(upStateText(item)) + '</span>'
            + actions + '</div>'
            + (conflict ? '<div class="qz-up-sub">有相同文件名的文件</div>' : '')
            + '<div class="qz-up-detail">' + upDetailHtml(item) + '</div>'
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
        // 冲突态与其他状态切换时整行重绘，保证小字提示与操作图标同步出现 / 消失
        if (item.status === 'conflict' || row.hasClass('conflict')) {
            row.replaceWith(upRowHtml(item));
            upHead();
            return;
        }
        var cls = 'qz-up-item' + (item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : ''));
        row.attr('class', cls);
        row.find('.qz-up-bar i').css('width', (item.status === 'done' ? 100 : item.progress) + '%');
        var state = row.find('.qz-up-state');
        state.attr('class', 'qz-up-state' + (item.status === 'done' ? ' ok' : (item.status === 'error' ? ' err' : '')))
            .text(upStateText(item)).attr('title', upStateText(item));
        row.find('.qz-up-detail').html(upDetailHtml(item));
        upHead();
    }

    function upEnqueue(files, target) {
        if (!assertPerm()) { return; }
        if (S.trash) { layer.msg('回收站不支持上传', { icon: 0 }); return; }
        if (!S.connectionId) { layer.msg('请先在账号管理中添加存储账号，并在顶部选择站点', { icon: 0 }); return; }
        var list = Array.prototype.slice.call(files || []);
        if (!list.length) { return; }
        // 入队即锁定“账号 + 目录”，之后切目录 / 切账号不会把排队任务带走
        var batch = target
            ? { connectionId: S.connectionId, uri: target.uri, folder: target.folder }
            : { connectionId: S.connectionId, uri: S.uri, folder: currentFolderName() };
        U.lastTarget = batch;
        list.forEach(function (file) {
            U.items.push({
                id: ++U.seq, file: file, name: displayName(file), size: file.size,
                status: 'pending', phase: '', progress: 0, loaded: 0, speed: 0,
                error: '', token: '', xhr: null, canceled: false, startedAt: 0,
                parts: [], nextIndex: 0, sessionData: null, mergeNote: '',
                reuploaded: false, pendingReupload: false, resume: false,
                targetConnectionId: batch.connectionId, targetUri: batch.uri, targetFolder: batch.folder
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
        while (U.running < U.concurrent) {
            var next = null;
            U.items.forEach(function (item) { if (!next && item.status === 'pending') { next = item; } });
            if (!next) { break; }
            U.running++;
            upStart(next);
        }
        if (upSettled() && U.refreshTimer === null && U.lastTarget) {
            var target = U.lastTarget;
            U.refreshTimer = setTimeout(function () {
                U.refreshTimer = null;
                if (!upSettled()) { return; }
                invalidateLists();
                if (S.connectionId === target.connectionId && S.uri === target.uri && !S.trash) {
                    browse(S.uri, { force: true, silent: true });
                }
            }, 400);
        }
    }

    // 目录上传：按相对路径逐级补齐目录，返回目标目录 URI（使用入队时锁定的账号与目录）
    function resolveTarget(item, done, fail) {
        var file = item.file;
        var rel = String(file._qzPath || file.webkitRelativePath || '');
        var parts = rel.split('/');
        parts.pop();
        if (!parts.length) { done(item.targetUri); return; }
        api('POST', '/files/folder/ensure', {
            connection_id: item.targetConnectionId,
            uri: item.targetUri,
            names: parts
        }, { quiet: true }).then(function (data) {
            done(data.uri || item.targetUri);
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

    // 同名冲突：不弹错、不中断，行内给「重命名 / 覆盖 / 删除」三个操作
    function upConflict(item) {
        item.status = 'conflict';
        item.error = '有相同文件名的文件';
        item.progress = 0;
        item.loaded = 0;
        item.xhr = null;
        U.running = Math.max(0, U.running - 1);
        var row = upRow(item);
        if (row.length) { row.replaceWith(upRowHtml(item)); } else { upRenderAll(); }
        upHead();
        upPump();
    }

    // 批量同名冲突：全部重命名（自动加序号）/ 全部覆盖 / 全部删除
    function upUniqueName(name, used) {
        var dot = name.lastIndexOf('.');
        var base = dot > 0 ? name.slice(0, dot) : name;
        var ext = dot > 0 ? name.slice(dot) : '';
        var candidate = name;
        var n = 1;
        while (used[candidate.toLowerCase()]) {
            candidate = base + ' (' + n + ')' + ext;
            n++;
        }
        used[candidate.toLowerCase()] = true;
        return candidate;
    }

    function upBulkConflicts(mode) {
        var conflicts = U.items.filter(function (item) { return item.status === 'conflict'; });
        if (!conflicts.length) { return; }
        if (mode === 'remove') {
            conflicts.forEach(function (item) { upCancel(item); });
            return;
        }
        var used = {};
        (S.files || []).forEach(function (file) { used[String(file.name).toLowerCase()] = true; });
        conflicts.forEach(function (item) {
            item.status = 'pending';
            item.error = '';
            item.mergeNote = '';
            item.resume = false;
            item.reuploaded = false;
            item.pendingReupload = false;
            item.token = '';
            item.sessionData = null;
            item.parts = [];
            item.nextIndex = 0;
            if (mode === 'overwrite') { item.forceOverwrite = true; }
            else if (mode === 'rename') {
                var name = upUniqueName(item.uploadName || item.file.name, used);
                item.uploadName = name;
                item.name = name;
            }
        });
        upRenderAll();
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
        // 合并失败自动重传时保留 reuploaded 标记，避免无限重传；手动重试则重置
        if (item.pendingReupload) { item.reuploaded = true; item.pendingReupload = false; }
        else if (!item.resume) { item.reuploaded = false; }

        var resume = !!item.resume;
        item.resume = false;
        item.status = 'running';
        item.error = '';
        item.mergeNote = '';
        item.canceled = false;
        item.startedAt = Date.now();
        item.speedBase = item.loaded || 0;
        if (!resume) {
            item.progress = 0;
            item.loaded = 0;
            item.speed = 0;
            item.token = '';
            item.sessionData = null;
            item.parts = [];
            item.nextIndex = 0;
            item.phase = '';
        }
        upUpdateRow(item);

        if (item.size > CFG.maxMb * 1024 * 1024) {
            upFail(item, '超过单文件上限 ' + CFG.maxMb + ' MB');
            return;
        }

        // 断点续传：会话仍有效时跳过已传分片，只补剩余部分再合并
        if (resume && item.token && item.sessionData) {
            item.phase = item.sessionData.upload_mode === 'direct' ? 'direct' : 'relay';
            upUpdateRow(item);
            if (item.phase === 'direct') {
                upDirect(item, item.sessionData, item.parts || [], (item.parts || []).length);
            } else {
                upRelay(item, item.sessionData, item.nextIndex || 0);
            }
            return;
        }

        resolveTarget(item, function (targetUri) {
            if (item.canceled) { return; }
            api('POST', '/files/upload/init', {
                connection_id: item.targetConnectionId,
                uri: targetUri,
                name: item.uploadName || item.file.name,
                size: item.size,
                mime: item.file.type || 'application/octet-stream',
                last_modified: item.file.lastModified || Date.now(),
                overwrite: (U.overwrite || item.forceOverwrite) ? 1 : 0
            }, { silent: true, quiet: true }).then(function (data) {
                if (item.canceled) { return; }
                if (data.instant) { upFinish(item); return; }
                item.token = data.token;
                item.uri = data.uri;
                item.sessionData = data;
                item.chunkSize = Number(data.client_chunk_size) || 0;
                item.totalChunks = Number(data.total_chunks) || (item.chunkSize ? Math.ceil(item.size / item.chunkSize) : 0);
                if (data.upload_mode === 'direct') {
                    item.phase = 'direct';
                    upDirect(item, data, [], 0);
                } else {
                    item.phase = 'relay';
                    upRelay(item, data, 0);
                }
                upUpdateRow(item);
            }).catch(function (res) {
                if (res && (Number(res.code) === 40901 || /同名文件已存在/.test(String(res.message || '')))) {
                    upConflict(item);
                    return;
                }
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
        var moved = Math.max(0, loaded - (item.speedBase || 0));
        item.speed = elapsed > 0 ? Math.round(moved / elapsed) : 0;
        if (Date.now() - (item.lastPaint || 0) > 120 || item.progress >= 99.5) {
            item.lastPaint = Date.now();
            upUpdateRow(item);
        }
    }

    // 合并失败先重试合并，仍失败则整单重传一次，最后才报错
    var MERGE_RETRIES = 2;

    function upComplete(item, parts, attempt) {
        attempt = attempt || 1;
        item.status = 'merging';
        item.progress = 100;
        if (attempt > 1) { item.mergeNote = '合并重试 ' + (attempt - 1) + '/' + MERGE_RETRIES + '…'; }
        upUpdateRow(item);
        var payload = { token: item.token };
        if (parts) { payload.parts = parts; }
        api('POST', '/files/upload/complete', payload, { silent: true, quiet: true })
            .then(function () { upFinish(item); })
            .catch(function (res) {
                if (item.canceled || item.status !== 'merging') { return; }
                var message = (res && res.message) || '合并失败';
                if (attempt <= MERGE_RETRIES) {
                    item.mergeNote = '合并失败，正在重试 ' + attempt + '/' + MERGE_RETRIES + '…';
                    upUpdateRow(item);
                    setTimeout(function () {
                        if (item.status === 'merging' && !item.canceled) { upComplete(item, parts, attempt + 1); }
                    }, 900 * attempt);
                    return;
                }
                item.mergeNote = '';
                if (!item.reuploaded) { upReupload(item); return; }
                upFail(item, message);
            });
    }

    function upReupload(item) {
        item.reuploaded = true;
        item.pendingReupload = true;
        item.mergeNote = '';
        if (item.token) {
            api('POST', '/files/upload/abort', { token: item.token }, { silent: true, quiet: true }).catch(function () {});
        }
        item.token = '';
        item.sessionData = null;
        item.parts = [];
        item.nextIndex = 0;
        item.status = 'pending';
        item.progress = 0;
        item.loaded = 0;
        item.speed = 0;
        item.error = '';
        U.running = Math.max(0, U.running - 1);
        upUpdateRow(item);
        qzToast('合并失败，已自动重新上传一次', '', null, 5000);
        upPump();
    }

    // 浏览器直传：分片直接 PUT 到对象存储预签名地址，ETag 交给后台合并
    function upDirect(item, data, parts, startIndex) {
        var urls = data.part_urls || [];
        var chunk = data.client_chunk_size;
        parts = parts || [];
        item.parts = parts;
        var index = typeof startIndex === 'number' ? startIndex : parts.length;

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
                item.nextIndex = index;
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
    function upRelay(item, data, startIndex) {
        var chunk = data.client_chunk_size;
        var total = data.total_chunks;
        var index = typeof startIndex === 'number' ? startIndex : 0;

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
                    item.nextIndex = index;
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
            if (item.status !== 'error' && item.status !== 'canceled') { return; }
            var canResume = item.status === 'error' && !!item.token && !!item.sessionData && (item.phase === 'direct' || item.phase === 'relay');
            item.resume = canResume;
            item.status = 'pending';
            item.error = '';
            item.mergeNote = '';
            item.canceled = false;
            item.reuploaded = false;
            item.pendingReupload = false;
            if (!canResume) {
                item.progress = 0;
                item.loaded = 0;
                item.token = '';
                item.sessionData = null;
                item.parts = [];
                item.nextIndex = 0;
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
            case 'refresh': browse(S.uri, { force: true }); break;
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
            browse(S.rootUri, { force: true });
        });

        $('#qzRefresh').on('click', function () { browse(S.uri, { force: true }); });
        $('#qzTreeToggle').on('click', function () {
            S.treeVisible = !S.treeVisible;
            savePrefs();
            applyTreeVisible();
            if (S.treeVisible) { treeSync(); }
        });
        $('#qzTree').on('click', '.qz-tree-caret', function (e) {
            e.stopPropagation();
            var caret = $(this);
            var node = caret.closest('.qz-tree-node');
            var box = node.children('.qz-tree-children').first();
            if (box.hasClass('open')) {
                box.removeClass('open');
                caret.removeClass('open');
                return;
            }
            box.addClass('open');
            caret.addClass('open');
            treeLoad(caret.attr('data-uri'), box);
        });
        $('#qzTree').on('click', '.qz-tree-label', function () {
            browse($(this).attr('data-uri'));
        });
        $(window).on('popstate', function () {
            var uri = hashUri();
            if (uri && uri.indexOf('cloudreve://') === 0 && uri !== S.uri) {
                HASH_SILENT = true;
                browse(uri);
            }
        });
        $('#qzTrashBtn').on('click', function () {
            browse(S.trash ? S.rootUri : 'cloudreve://trash', { force: true });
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

        var filterTimer = null;
        $('#qzFilter').on('input', function () {
            clearTimeout(filterTimer);
            filterTimer = setTimeout(renderRows, 120);
        });

        $('#qzCategory').on('change', function () {
            S.category = $(this).val() || '';
            browse(S.uri, { force: true });
        });

        $('#qzDirInput').on('change', function () {
            var files = Array.prototype.slice.call(this.files || []);
            this.value = '';
            if (files.length) { upEnqueue(files); }
        });

        $('.qz-table th.sortable').on('click', function () {
            var field = $(this).data('sort');
            if (S.sort === field) { S.sortDir = S.sortDir === 'asc' ? 'desc' : 'asc'; }
            else { S.sort = field; S.sortDir = 'asc'; }
            $('.qz-table th.sortable .fa').attr('class', 'fa');
            var icon = S.sortDir === 'asc' ? 'fa-sort-asc' : 'fa-sort-desc';
            $(this).find('.fa').attr('class', 'fa ' + icon);
            savePrefs();
            browse(S.uri, { force: true });
        });

        $('#qzViewList').on('click', function () { setView('list'); });
        $('#qzViewGrid').on('click', function () { setView('grid'); });
        $('#qzViewGallery').on('click', function () { setView('gallery'); });

        $('#qzColBtn').on('click', function (e) {
            e.stopPropagation();
            $('#qzColMenu').toggleClass('show');
        });
        $('#qzColMenu').on('click', function (e) { e.stopPropagation(); });
        $('#qzColMenu input[data-col]').on('change', function () {
            S.cols[$(this).attr('data-col')] = $(this).prop('checked');
            savePrefs();
            applyCols();
        });
        $(document).on('click', function (e) {
            if (!$(e.target).closest('#qzColMenu, #qzColBtn').length) { $('#qzColMenu').removeClass('show'); }
        });

        var treeFilterTimer = null;
        $('#qzTreeFilter').on('input', function () {
            clearTimeout(treeFilterTimer);
            treeFilterTimer = setTimeout(treeApplyFilter, 150);
        });

        $(document).on('click', '.qz-crumb-item:not(.current)', function () {
            S.category = '';
            $('#qzCategory').val('');
            browse($(this).data('uri'));
        });
        $(document).on('click', '#qzCrumbMore', function (e) {
            e.stopPropagation();
            $('#qzCrumbMenu').toggleClass('show');
        });
        $(document).on('click', '.qz-crumb-menu-item', function () {
            S.category = '';
            $('#qzCategory').val('');
            var uri = $(this).attr('data-uri');
            $('#qzCrumbMenu').removeClass('show');
            browse(uri);
        });
        $(document).on('click', function (e) {
            if (!$(e.target).closest('#qzCrumbMenu, #qzCrumbMore').length) { $('#qzCrumbMenu').removeClass('show'); }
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

        $(document).on('click', '.qz-pv-btn', function (e) {
            e.stopPropagation();
            previewStep(parseInt($(this).attr('data-pv'), 10) || 1);
        });

        /* 键盘快捷键（不在输入框内时生效） */
        $(document).on('keydown', function (e) {
            if (PV.layerIndex !== null) {
                if (e.key === 'ArrowLeft') { e.preventDefault(); previewStep(-1); return; }
                if (e.key === 'ArrowRight') { e.preventDefault(); previewStep(1); return; }
                if (e.key === 'Escape') { layer.close(PV.layerIndex); return; }
            }
            if ($(e.target).is('input, textarea, select, [contenteditable="true"]')) { return; }
            if (e.key === 'Escape') {
                hideMenu();
                $('#qzUpMenu').hide();
                if (selectedList().length) { S.selected = {}; renderRows(); }
                return;
            }
            if ((e.ctrlKey || e.metaKey) && (e.key === 'a' || e.key === 'A')) {
                e.preventDefault();
                visibleFiles().forEach(function (file) { S.selected[file.uri] = true; });
                renderRows();
                return;
            }
            if (e.key === 'Delete' && !S.trash) {
                var selected = selectedList();
                if (selected.length) { e.preventDefault(); deleteFiles(selected, false); }
                return;
            }
            if (e.key === 'F2') {
                var one = selectedList();
                if (one.length === 1) { e.preventDefault(); renameFile(one[0]); }
            }
        });

        /* 粘贴上传：截图 / 文件直接进队列 */
        $(document).on('paste', function (e) {
            if (S.trash) { return; }
            var dt = e.originalEvent && e.originalEvent.clipboardData;
            if (!dt) { return; }
            var files = [];
            Array.prototype.forEach.call(dt.items || [], function (it) {
                if (it.kind !== 'file') { return; }
                var f = it.getAsFile();
                if (f) { files.push(f); }
            });
            if (!files.length && dt.files) { files = Array.prototype.slice.call(dt.files); }
            if (!files.length) { return; }
            e.preventDefault();
            var now = new Date();
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            var stamp = '' + now.getFullYear() + pad(now.getMonth() + 1) + pad(now.getDate()) + '-' + pad(now.getHours()) + pad(now.getMinutes()) + pad(now.getSeconds());
            files = files.map(function (f) {
                if (!f.name || /^image\.(png|jpe?g)$/i.test(f.name)) {
                    try { return new File([f], '截图-' + stamp + '.png', { type: f.type || 'image/png', lastModified: Date.now() }); } catch (err) { return f; }
                }
                return f;
            });
            upEnqueue(files);
        });

        /* 上传队列面板 */
        $('#qzUpPill').on('click', upOpen);
        $('#qzUpBadge').on('click', function (e) { e.stopPropagation(); upOpen(); });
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
        // 同名冲突行：重命名 / 覆盖 / 删除
        $('#qzUpList').on('click', '.qz-up-line', function (e) {
            if ($(e.target).closest('button').length) { return; }
            $(this).closest('.qz-up-item').toggleClass('open');
        });
        $('#qzUpList').on('click', '.qz-up-fix-btn', function (e) {
            e.stopPropagation();
            var id = parseInt($(this).closest('.qz-up-item').data('id'), 10);
            var item = null;
            U.items.forEach(function (x) { if (x.id === id) { item = x; } });
            if (!item) { return; }
            var act = $(this).attr('data-fix');
            if (act === 'remove') { upCancel(item); return; }
            if (act === 'overwrite') {
                item.forceOverwrite = true;
                item.status = 'pending';
                item.error = '';
                upUpdateRow(item);
                upPump();
                return;
            }
            if (act === 'rename') {
                layer.prompt({ title: '输入新的文件名', value: item.uploadName || item.file.name, formType: 0 }, function (value, index) {
                    var name = String(value || '').trim();
                    if (!name) { return; }
                    item.uploadName = name;
                    item.name = name;
                    item.status = 'pending';
                    item.error = '';
                    upUpdateRow(item);
                    upPump();
                    layer.close(index);
                });
            }
        });
        $('#qzUpBulk').on('click', 'button[data-bulk]', function () {
            upBulkConflicts($(this).attr('data-bulk'));
        });
        $('#qzFileInput').on('change', function () {
            upEnqueue(this.files);
            this.value = '';
        });
        $(document).on('click', function (e) {
            if (!$(e.target).closest('#qzUpMenu, #qzUpMore').length) { $('#qzUpMenu').hide(); }
        });

        /* 拖拽上传：拖到页面任意位置即可；拖到文件夹行上则上传进该文件夹 */
        var dragDepth = 0;
        var dropEl = null;
        function dropFolderAt(e) {
            var cell = $(e.target).closest('tr[data-uri], .qz-card[data-uri]');
            if (!cell.length) { return null; }
            var file = findFile(cell.data('uri'));
            return file && file.is_dir ? { file: file, cell: cell } : null;
        }
        function clearDropFolder() {
            if (dropEl) { dropEl.removeClass('qz-drop-target'); dropEl = null; }
        }

        $(document).on('dragenter dragover', function (e) {
            if (S.trash || !S.connectionId) { return; }
            var dt = e.originalEvent && e.originalEvent.dataTransfer;
            if (!dt || Array.prototype.indexOf.call(dt.types || [], 'Files') < 0) { return; }
            e.preventDefault();
            if (dt.dropEffect) { dt.dropEffect = 'copy'; }
            if (e.type === 'dragenter') { dragDepth++; }

            var hit = dropFolderAt(e);
            if (hit) {
                if (dropEl !== hit.cell) { clearDropFolder(); dropEl = hit.cell.addClass('qz-drop-target'); }
                U.dropUri = hit.file.uri;
                U.dropFolder = hit.file.name;
            } else {
                clearDropFolder();
                U.dropUri = '';
                U.dropFolder = currentFolderName();
            }
            $('#qzDropTarget').text(U.dropFolder);
            $('#qzDropOverlay').addClass('show');
        }).on('dragleave', function (e) {
            if (dragDepth > 0) { dragDepth--; }
            if (dragDepth <= 0) {
                dragDepth = 0;
                $('#qzDropOverlay').removeClass('show');
                clearDropFolder();
                U.dropUri = '';
            }
        }).on('drop', function (e) {
            var dt = e.originalEvent && e.originalEvent.dataTransfer;
            if (!dt || S.trash || !S.connectionId) { return; }
            e.preventDefault();
            dragDepth = 0;
            $('#qzDropOverlay').removeClass('show');
            clearDropFolder();

            var target = U.dropUri ? { uri: U.dropUri, folder: U.dropFolder } : null;
            U.dropUri = '';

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
                    if (files.length) { upEnqueue(files, target); }
                });
            } else if (dt.files && dt.files.length) {
                upEnqueue(dt.files, target);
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

        $('#qzViewList, #qzViewGrid, #qzViewGallery').removeClass('active');
        $('#qzView' + (S.view === 'list' ? 'List' : (S.view === 'grid' ? 'Grid' : 'Gallery'))).addClass('active');
    }

    return { init: init };
})();

layui.use(['form', 'layer', 'jquery'], function () {
    window.QZFiles.init();
});
</script>
