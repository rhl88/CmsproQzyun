{{-- 文件管理主体：路径导航 + 工具栏 + 列表/网格视图 + 右键菜单 + 弹窗容器 --}}
<style>
    .qz-bar { display: flex; align-items: center; gap: 10px; padding-bottom: 10px; }

    /* 左右分栏：文件夹树 + 文件区 */
    .qz-layout { display: flex; gap: 12px; align-items: flex-start; }
    .qz-main { flex: 1; min-width: 0; }
    .qz-tree { width: 224px; flex: none; position: sticky; top: 12px; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); background: #fff; padding: 8px 6px; min-height: 120px; max-height: calc(100vh - 120px); overflow: auto; }
    .qz-tree-head { padding: 4px 8px 8px; font-size: 12px; color: #999; }
    .qz-tree-filter { width: 100%; height: 28px; margin-top: 6px; padding: 0 8px; border: 1px solid #e6e6e6; border-radius: 4px; font-size: 12px; color: #5f5f5f; outline: none; }
    .qz-tree-filter:focus { border-color: var(--global-primary-color); }
    .qz-tree-row .qz-tree-hit-text { background: #fff3cd; border-radius: 2px; }
    .qz-tree-node { position: relative; }
    .qz-tree-row { display: flex; align-items: center; height: 32px; padding-right: 6px; border-radius: 4px; color: #5f5f5f; font-size: 13px; cursor: default; }
    .qz-tree-row:hover { background: whitesmoke; }
    .qz-tree-row.active { background: #eef4ff; color: var(--global-primary-color); font-weight: 600; }
    .qz-tree-row.hit .qz-tree-label { color: var(--global-primary-color); }
    .qz-tree-caret { display: flex; align-items: center; justify-content: center; flex: none; width: 20px; height: 20px; padding: 0; border: 0; border-radius: 4px; background: transparent; color: #999; font-size: 14px; line-height: 20px; cursor: pointer; }
    .qz-tree-caret:hover { background: rgba(0, 0, 0, .05); color: var(--global-primary-color); }
    .qz-tree-caret .fa { transition: transform .15s ease; }
    .qz-tree-caret.open .fa { transform: rotate(90deg); }
    .qz-tree-caret.empty { visibility: hidden; }
    .qz-tree-label { flex: 1; min-width: 0; display: flex; align-items: center; gap: 6px; height: 100%; padding: 0; border: 0; background: transparent; font: inherit; color: inherit; text-align: left; cursor: pointer; }
    .qz-tree-label span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .qz-tree-label .fa { flex: none; width: 14px; text-align: center; color: #f7b500; }
    .qz-tree-row.active .fa { color: var(--global-primary-color); }
    .qz-tree-children { display: none; margin-left: 14px; }
    .qz-tree-children.open { display: block; }
    .qz-tree-loading { padding: 4px 0 4px 20px; font-size: 12px; color: #999; }
    .qz-tree-retry { margin: 2px 0 2px 20px; padding: 0; border: 0; background: none; color: var(--global-primary-color); font-size: 12px; cursor: pointer; }
    .qz-tree-retry:hover { text-decoration: underline; }
    @media (max-width: 992px) { .qz-tree { display: none; } }
    .qz-select { height: 30px; padding: 0 10px; background: #fff; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); font-size: 14px; color: #5f5f5f; }
    .qz-crumb { position: relative; flex: 1; min-width: 0; display: flex; align-items: center; height: 30px; padding: 0 10px; background: #fff; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); overflow: visible; white-space: nowrap; }
    .qz-crumb-item { max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding: 0; border: 0; background: transparent; font-family: inherit; font-size: 13px; color: #5f5f5f; cursor: pointer; }
    .qz-crumb-item:hover { color: var(--global-primary-color); }
    .qz-crumb-item.current { color: var(--global-primary-color); font-weight: 600; cursor: default; }
    .qz-crumb-sep { color: #5f5f5f; opacity: .6; padding: 0 5px; }
    .qz-crumb-more { min-width: 26px; height: 22px; padding: 0 6px; border: 0; border-radius: 4px; background: transparent; color: #999; font-size: 13px; line-height: 22px; cursor: pointer; }
    .qz-crumb-more:hover { background: whitesmoke; color: var(--global-primary-color); }
    .qz-crumb-menu { display: none; position: absolute; top: 30px; left: 0; z-index: 30; min-width: 180px; max-height: 280px; overflow-y: auto; padding: 5px 0; background: #fff; border: 1px solid #e6e6e6; border-radius: 6px; box-shadow: 0 8px 24px rgba(0,0,0,.14); }
    .qz-crumb-menu.show { display: block; }
    .qz-crumb-menu button { display: block; width: 100%; height: 30px; padding: 0 14px; border: 0; background: transparent; text-align: left; font-family: inherit; font-size: 13px; color: #5f5f5f; cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .qz-crumb-menu button:hover { background: whitesmoke; color: var(--global-primary-color); }

    .qz-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding-bottom: 10px; }
    .qz-toolbar .layui-btn-container { margin-bottom: 0; }
    .qz-toolbar .layui-btn { margin-right: 5px; }
    .qz-toolbar-right { display: flex; align-items: center; gap: 10px; }
    .qz-capacity { font-size: 12px; color: #5f5f5f; white-space: nowrap; }
    .qz-capacity b { color: var(--global-primary-color); font-weight: 600; }
    .qz-view-switch { display: inline-flex; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); overflow: hidden; }
    .qz-view-btn { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 30px; padding: 0; border: 0; background: #fff; color: #5f5f5f; cursor: pointer; }
    .qz-view-btn.active { background: var(--global-primary-color); color: #fff; }
    .qz-col-wrap { position: relative; }
    .qz-col-menu { display: none; position: absolute; right: 0; top: 34px; z-index: 40; min-width: 150px; padding: 6px 0; background: #fff; border: 1px solid #e6e6e6; border-radius: 6px; box-shadow: 0 8px 24px rgba(0,0,0,.14); }
    .qz-col-menu.show { display: block; }
    .qz-col-menu label { display: flex; align-items: center; gap: 8px; height: 30px; padding: 0 14px; font-size: 13px; color: #5f5f5f; cursor: pointer; }
    .qz-col-menu label:hover { background: whitesmoke; }

    .qz-table-wrap { border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); overflow: hidden; }
    .qz-table { width: 100%; border-collapse: collapse; font-size: 14px; }
    .qz-table th { background: whitesmoke; color: #5f5f5f; font-weight: 400; text-align: left; padding: 10px; border-bottom: 1px solid #e6e6e6; white-space: nowrap; }
    .qz-table th.sortable { cursor: pointer; }
    .qz-table th.sortable:hover { color: var(--global-primary-color); }
    .qz-table td { padding: 8px 10px; border-bottom: 1px solid #f2f2f2; color: #5f5f5f; vertical-align: middle; }
    .qz-table tr:hover td { background: #fafafa; }
    .qz-table tr.selected td { background: #f0f7ff; }
    .qz-table tr.qz-drop-target td { background: #e8f1ff !important; box-shadow: inset 0 0 0 1px var(--global-primary-color); }
    .qz-card.qz-drop-target { border-color: var(--global-primary-color); box-shadow: 0 0 0 2px rgba(64,115,255,.25); }
    .qz-check { width: 16px; height: 16px; vertical-align: middle; cursor: pointer; }
    .qz-name { display: flex; align-items: center; gap: 10px; cursor: pointer; color: #5f5f5f; }
    .qz-name.dir { color: var(--global-primary-color); font-weight: 600; }
    .qz-name .fa { width: 16px; text-align: center; }
    .qz-name-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 520px; }
    .qz-file-badge { flex: none; display: inline-flex; align-items: center; height: 18px; padding: 0 7px; border-radius: 9px; background: #fff3e0; color: #e65100; font-size: 11px; line-height: 18px; }
    .qz-file-badge.lock { background: #ffebee; color: #c62828; }
    .qz-thumb { width: 28px; height: 28px; object-fit: cover; border-radius: 4px; border: 1px solid #eee; background: #fff; }
    .qz-act { margin-right: 8px; color: var(--global-primary-color); cursor: pointer; opacity: 0; transition: opacity .15s; }
    .qz-act.danger { color: #ff5722; }
    .qz-table tr:hover .qz-act, .qz-table tr.selected .qz-act, .qz-table tr:focus-within .qz-act { opacity: 1; }
    @media (hover: none) { .qz-act { opacity: 1; } }
    .qz-table.hide-size .qz-col-size, .qz-table.hide-time .qz-col-time, .qz-table.hide-actions .qz-col-actions { display: none; }

    /* 顶部细进度条：替代全屏 loading 遮罩 */
    .qz-progress { position: fixed; left: 0; right: 0; top: 0; height: 2px; z-index: 10060; opacity: 0; transition: opacity .25s; pointer-events: none; }
    .qz-progress.on { opacity: 1; }
    .qz-progress i { display: block; height: 100%; width: 0; background: var(--global-primary-color); box-shadow: 0 0 6px rgba(64,115,255,.55); transition: width .2s ease; }

    /* 列表加载态与骨架屏 */
    .qz-table-wrap.qz-loading, .qz-grid.qz-loading { opacity: .55; transition: opacity .15s; }
    .qz-table-wrap.qz-fade { animation: qzFadeIn .16s ease; }
    @keyframes qzFadeIn { from { opacity: .55; } to { opacity: 1; } }
    .qz-table tbody td { transition: background .12s; }
    .qz-sk { height: 12px; border-radius: 6px; background: linear-gradient(90deg, #f2f2f2 25%, #e8e8e8 37%, #f2f2f2 63%); background-size: 400% 100%; animation: qzShimmer 1.1s linear infinite; }
    @keyframes qzShimmer { 0% { background-position: 100% 0; } 100% { background-position: 0 0; } }

    /* 轻提示（可带撤销） */
    .qz-toast { position: fixed; left: 50%; bottom: 30px; transform: translate(-50%, 10px); z-index: 10070; display: flex; align-items: center; gap: 14px; padding: 10px 16px; background: rgba(40,40,40,.92); color: #fff; font-size: 13px; border-radius: 6px; opacity: 0; pointer-events: none; transition: opacity .18s, transform .18s; }
    .qz-toast.show { opacity: 1; transform: translate(-50%, 0); pointer-events: auto; }
    .qz-toast-act { padding: 0; border: 0; background: transparent; color: #8fb4ff; font-family: inherit; font-size: 13px; cursor: pointer; }

    /* 上传进行中徽标 / 收起后的胶囊 */
    .qz-up-badge { display: none; min-width: 16px; height: 16px; padding: 0 4px; margin-left: 4px; background: #ff5722; color: #fff; font-size: 11px; line-height: 16px; border-radius: 8px; text-align: center; }
    .qz-up-pill { position: fixed; right: 24px; bottom: 24px; z-index: 10045; display: none; align-items: center; gap: 8px; padding: 8px 14px; background: #fff; border: 1px solid #e6e6e6; border-radius: 20px; box-shadow: 0 8px 24px rgba(0,0,0,.14); font-size: 13px; color: #5f5f5f; cursor: pointer; }
    .qz-up-pill.show { display: inline-flex; }
    .qz-up-pill b { color: var(--global-primary-color); }

    .qz-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 15px; padding: 15px; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); }
    .qz-card { border: 1px solid #eee; border-radius: var(--global-border-radius); overflow: hidden; cursor: pointer; background: #fff; transition: border-color .15s, box-shadow .15s, transform .15s; }
    .qz-card:hover { border-color: var(--global-primary-color); box-shadow: 0 5px 15px rgba(0,0,0,.08); transform: translateY(-1px); }
    .qz-card.selected { border-color: var(--global-primary-color); background: #f0f7ff; }
    .qz-card-thumb { height: 100px; display: flex; align-items: center; justify-content: center; background: #fafafa; }
    .qz-card-thumb img { width: 100%; height: 100%; object-fit: cover; }
    .qz-card-thumb .fa { font-size: 32px; color: #999; }
    .qz-card-name { padding: 8px 10px; font-size: 13px; color: #5f5f5f; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .qz-card.dir .qz-card-name { color: var(--global-primary-color); font-weight: 600; }
    .qz-grid.gallery { grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); }
    .qz-grid.gallery .qz-card-thumb { height: 168px; }
    .qz-grid.gallery .qz-card-thumb .fa { font-size: 48px; }
    .qz-grid.gallery .qz-card-name { padding: 9px 10px; }
    .qz-card { contain: content; }

    .qz-empty { text-align: center; padding: 50px 0; color: #5f5f5f; font-size: 12px; }
    .qz-empty .fa { font-size: 48px; color: #999; display: block; margin-bottom: 10px; }
    .qz-empty-tip { margin-top: 8px; color: #bbb; }
    .qz-cap { width: 210px; }
    .qz-cap-bar { height: 3px; margin-top: 4px; background: #f2f2f2; border-radius: 2px; overflow: hidden; }
    .qz-cap-bar i { display: block; height: 100%; width: 0; background: var(--global-primary-color); border-radius: 2px; transition: width .25s; }
    .qz-cap-bar i.warn { background: #ff5722; }

    .qz-footer { display: flex; align-items: center; justify-content: space-between; min-height: 36px; padding: 10px; border: 1px solid #e6e6e6; border-top: none; border-radius: 0 0 var(--global-border-radius) var(--global-border-radius); font-size: 13px; color: #5f5f5f; }
    .qz-footer .qz-selected { color: var(--global-primary-color); margin-left: 10px; }

    .qz-menu { display: none; position: fixed; min-width: 150px; padding: 5px 0; background: #fff; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); box-shadow: 0 10px 30px rgba(0,0,0,.15); z-index: 9999; animation: qzMenuIn .12s ease; }
    @keyframes qzMenuIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: none; } }
    .qz-menu-item { display: block; width: 100%; height: 32px; line-height: 32px; padding: 0 15px; border: 0; background: transparent; text-align: left; font-family: inherit; font-size: 14px; color: #5f5f5f; cursor: pointer; white-space: nowrap; }
    .qz-menu-item:hover { background: whitesmoke; color: var(--global-primary-color); }
    .qz-menu-item.danger { color: #ff5722; }
    .qz-menu-sep { height: 1px; margin: 5px 0; background: #e6e6e6; }

    .qz-drop-area { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 130px; border: 1px dashed #e6e6e6; border-radius: var(--global-border-radius); color: #5f5f5f; cursor: pointer; }
    .qz-drop-area:hover, .qz-drop-area.drag-over { border-color: var(--global-primary-color); color: var(--global-primary-color); background: whitesmoke; }

    /* 右下角上传队列（对齐云盘网页端体验） */
    .qz-up-panel { position: fixed; right: 24px; bottom: 24px; z-index: 10050; width: 380px; max-width: calc(100vw - 32px); background: #fff; border: 1px solid #e6e6e6; border-radius: 8px; box-shadow: 0 12px 40px rgba(0,0,0,.18); animation: qzUpIn .18s ease; }
    @keyframes qzUpIn { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
    .qz-up-head { display: flex; align-items: center; justify-content: space-between; height: 46px; padding: 0 8px 0 16px; border-bottom: 1px solid #f2f2f2; }
    .qz-up-title { font-size: 14px; font-weight: 600; color: #333; }
    .qz-up-title span { margin-left: 6px; font-weight: 400; color: #999; font-size: 12px; }
    .qz-up-actions { display: flex; align-items: center; gap: 2px; }
    .qz-up-actions button { width: 30px; height: 30px; padding: 0; border: 0; background: transparent; color: #5f5f5f; font-size: 16px; line-height: 30px; cursor: pointer; border-radius: 4px; }
    .qz-up-actions button:hover { background: whitesmoke; color: var(--global-primary-color); }
    .qz-up-body { max-height: 320px; overflow-y: auto; }
    .qz-up-body.collapsed { display: none; }
    .qz-up-item { padding: 10px 16px; border-bottom: 1px solid #f7f7f7; }
    .qz-up-line { display: flex; align-items: center; gap: 10px; }
    .qz-up-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; color: #333; }
    .qz-up-state { flex: none; font-size: 12px; color: #999; max-width: 225px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .qz-up-state.err { max-width: 230px; color: #ff5722; white-space: normal; text-align: right; line-height: 1.35; }
    .qz-up-state.ok { color: #16b777; }
    .qz-up-x { flex: none; width: 20px; height: 20px; padding: 0; border: 0; background: transparent; color: #bbb; font-size: 16px; line-height: 20px; cursor: pointer; }
    .qz-up-x:hover { color: #ff5722; }
    /* 同名冲突：文件名下小字说明 + 右侧三个操作图标 */
    .qz-up-item.conflict .qz-up-bar i { background: #f7b500; }
    .qz-up-sub { margin-top: 4px; font-size: 12px; line-height: 16px; color: #f56c6c; }
    .qz-up-detail { display: none; flex-wrap: wrap; gap: 4px 14px; margin-top: 6px; font-size: 12px; line-height: 16px; color: #999; }
    .qz-up-item.open .qz-up-detail { display: flex; }
    .qz-up-line { cursor: pointer; }
    .qz-up-fix { flex: none; display: inline-flex; align-items: center; gap: 2px; }
    .qz-up-fix-btn { width: 24px; height: 24px; padding: 0; border: 0; background: transparent; color: #8a8a8a; font-size: 13px; line-height: 24px; border-radius: 4px; cursor: pointer; }
    .qz-up-fix-btn:hover { background: whitesmoke; color: var(--global-primary-color); }
    .qz-up-fix-btn.danger:hover { color: #ff5722; }
    .qz-up-bar { height: 3px; margin-top: 8px; background: #f2f2f2; border-radius: 2px; overflow: hidden; }
    .qz-up-bar i { display: block; height: 100%; width: 0; background: var(--global-primary-color); transition: width .2s linear; }
    .qz-up-item.ok .qz-up-bar i { background: #16b777; }
    .qz-up-item.err .qz-up-bar i { background: #ff5722; }
    .qz-up-menu { position: absolute; right: 12px; bottom: 46px; z-index: 2; min-width: 210px; padding: 6px 0; background: #fff; border: 1px solid #e6e6e6; border-radius: 6px; box-shadow: 0 8px 24px rgba(0,0,0,.14); }
    .qz-up-menu button { display: block; width: 100%; height: 32px; padding: 0 14px; border: 0; background: transparent; text-align: left; font-family: inherit; font-size: 13px; color: #5f5f5f; cursor: pointer; }
    .qz-up-menu button:hover { background: whitesmoke; color: var(--global-primary-color); }
    .qz-up-menu .qz-up-sep { height: 1px; margin: 5px 0; background: #f2f2f2; }
    .qz-up-menu .qz-up-radio { display: inline-block; width: auto; height: 26px; line-height: 24px; padding: 0 10px; margin: 0 4px 4px; border: 1px solid #e6e6e6; border-radius: 4px; text-align: center; }
    .qz-up-menu .qz-up-radio.active { border-color: var(--global-primary-color); color: var(--global-primary-color); }
    .qz-up-hint { padding: 6px 14px 10px; font-size: 12px; color: #999; }
    .qz-up-bulk { display: flex; align-items: center; gap: 6px; padding: 8px 12px; background: #fffaf0; border-bottom: 1px solid #f7e6c4; font-size: 12px; color: #8a6d3b; }
    .qz-up-bulk b { color: #f56c6c; }
    .qz-up-bulk button { height: 24px; margin-left: auto; padding: 0 8px; border: 1px solid #e6d3a6; border-radius: 4px; background: #fff; color: #8a6d3b; font-family: inherit; font-size: 12px; cursor: pointer; }
    .qz-up-bulk button + button { margin-left: 0; }
    .qz-up-bulk button:hover { border-color: var(--global-primary-color); color: var(--global-primary-color); }
    .qz-up-bulk button.danger:hover { border-color: #ff5722; color: #ff5722; }

    .qz-drop-overlay { position: fixed; inset: 0; z-index: 10040; display: none; align-items: center; justify-content: center; background: rgba(64,115,255,.08); border: 2px dashed var(--global-primary-color); pointer-events: none; }
    .qz-drop-overlay.show { display: flex; }
    .qz-drop-overlay div { padding: 18px 28px; background: #fff; border-radius: 8px; box-shadow: 0 10px 30px rgba(0,0,0,.15); font-size: 15px; color: var(--global-primary-color); }

    .qz-info-table { width: 100%; font-size: 13px; color: #5f5f5f; }
    .qz-info-table td { padding: 8px; border-bottom: 1px solid #f2f2f2; word-break: break-all; }
    .qz-info-table td:first-child { width: 90px; color: #999; }

    .qz-preview { position: relative; display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; background: #000; }
    .qz-preview img, .qz-preview video { max-width: 100%; max-height: 100%; }
    .qz-preview audio { width: 80%; }
    .qz-preview iframe { width: 100%; height: 100%; border: 0; background: #fff; }
    .qz-pv-stage { display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; }
    .qz-pv-btn { position: absolute; top: 50%; z-index: 3; width: 42px; height: 72px; margin-top: -36px; border: 0; border-radius: 6px; background: rgba(0,0,0,.38); color: #fff; font-size: 30px; line-height: 72px; cursor: pointer; opacity: .35; transition: opacity .15s, background .15s; }
    .qz-preview:hover .qz-pv-btn, .qz-pv-btn:focus { opacity: 1; }
    .qz-pv-btn:hover { background: rgba(0,0,0,.62); }
    .qz-pv-btn.prev { left: 12px; }
    .qz-pv-btn.next { right: 12px; }
    .qz-pv-count { position: absolute; left: 50%; bottom: 10px; transform: translateX(-50%); padding: 2px 10px; border-radius: 10px; background: rgba(0,0,0,.45); color: #fff; font-size: 12px; }

    .qz-picker-bar { display: flex; align-items: center; gap: 10px; padding: 0 0 10px 0; }
    .qz-picker-crumb { flex: 1; font-size: 12px; color: #5f5f5f; overflow: hidden; white-space: nowrap; }
    .qz-picker-crumb a:hover { color: var(--global-primary-color); }
    .qz-picker-list { height: 300px; overflow-y: auto; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); }
    .qz-picker-row { display: flex; align-items: center; gap: 10px; padding: 8px 10px; font-size: 12px; color: #5f5f5f; cursor: pointer; border-bottom: 1px solid #f2f2f2; }
    .qz-picker-row:hover { background: #f0f7ff; color: var(--global-primary-color); }

    .qz-share-url { display: flex; gap: 10px; margin-top: 10px; }
    .qz-share-url input { flex: 1; height: 34px; padding: 0 10px; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); font-size: 12px; }

    .qz-direct-row { display: flex; gap: 10px; align-items: center; }
    .qz-direct-row input { flex: 1; height: 34px; padding: 0 10px; border: 1px solid #e6e6e6; border-radius: var(--global-border-radius); font-size: 12px; }
    .qz-direct-opts { display: flex; gap: 18px; align-items: center; margin-top: 10px; font-size: 13px; color: #5f5f5f; }
    .qz-direct-opts label { display: inline-flex; align-items: center; gap: 5px; cursor: pointer; }
    .qz-link-table { width: 100%; border-collapse: collapse; font-size: 12px; color: #5f5f5f; }
    .qz-link-table th { text-align: left; font-weight: 400; color: #999; padding: 6px; border-bottom: 1px solid #e6e6e6; }
    .qz-link-table td { padding: 6px; border-bottom: 1px solid #f2f2f2; word-break: break-all; }
    .qz-mini { color: var(--global-primary-color); cursor: pointer; margin-right: 8px; }
    .qz-mini.danger { color: #ff5722; }
    .qz-tag-list { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .qz-tag { display: inline-flex; align-items: center; height: 22px; padding: 0 8px; border-radius: 11px; font-size: 12px; color: #fff; }
    .qz-act-list { max-height: 380px; overflow-y: auto; font-size: 13px; color: #5f5f5f; }
    .qz-act-item { padding: 8px 0; border-bottom: 1px solid #f2f2f2; }
    .qz-act-item .qz-act-time { color: #999; font-size: 12px; margin-left: 8px; }
    .qz-act-item .qz-act-ip { color: #999; font-size: 12px; display: block; margin-top: 2px; }
</style>

<div class="qz-progress" id="qzProgress" aria-hidden="true"><i></i></div>
<div class="qz-toast" id="qzToast" role="status" aria-live="polite"><span class="qz-toast-text"></span><button type="button" class="qz-toast-act"></button></div>
<div class="qz-up-pill" id="qzUpPill"><b id="qzUpPillText">上传中</b><span id="qzUpPillPct"></span></div>

<div class="qz-layout">
<aside class="qz-tree" id="qzTree" aria-label="文件夹树">
    <div class="qz-tree-head">文件夹<input type="text" id="qzTreeFilter" class="qz-tree-filter" placeholder="筛选文件夹" autocomplete="off" aria-label="筛选文件夹"></div>
    <div id="qzTreeBody"></div>
</aside>
<div class="qz-main">

<div class="qz-bar">
    <select id="qzConnection" class="qz-select" lay-ignore aria-label="云盘账号"></select>
    <div class="qz-crumb" id="qzCrumb"></div>
    <input type="text" id="qzFilter" class="qz-select" style="width:180px;" placeholder="在当前目录筛选" autocomplete="off" aria-label="在当前目录筛选">
    <select id="qzCategory" class="qz-select" style="width:110px;" aria-label="分类视图">
        <option value="">全部分类</option>
        <option value="image">图片</option>
        <option value="video">视频</option>
        <option value="audio">音乐</option>
        <option value="document">文档</option>
    </select>
    <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzRefresh" title="刷新"><i class="fa fa-refresh" aria-hidden="true"></i></button>
</div>

<div class="qz-toolbar">
    <div class="layui-btn-container">
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzTreeToggle" title="显示 / 隐藏文件夹树" aria-label="显示或隐藏文件夹树"><i class="fa fa-columns" aria-hidden="true"></i></button>
        <button type="button" class="layui-btn layui-btn-sm" id="qzUpload" data-permission="cmspro.qzyun.manage"><i class="fa fa-upload" aria-hidden="true"></i> 上传<span class="qz-up-badge" id="qzUpBadge"></span></button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzUploadDir" data-permission="cmspro.qzyun.manage"><i class="fa fa-folder-open-o" aria-hidden="true"></i> 上传目录</button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzNewFolder" data-permission="cmspro.qzyun.manage"><i class="fa fa-folder-o" aria-hidden="true"></i> 新建文件夹</button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzNewFile" data-permission="cmspro.qzyun.manage"><i class="fa fa-file-o" aria-hidden="true"></i> 新建文件</button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzTrashBtn"><i class="fa fa-trash-o" aria-hidden="true"></i> 回收站</button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzRestoreBtn" style="display:none;" data-permission="cmspro.qzyun.manage"><i class="fa fa-undo" aria-hidden="true"></i> 还原</button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-danger" id="qzPurgeBtn" style="display:none;" data-permission="cmspro.qzyun.manage"><i class="fa fa-times" aria-hidden="true"></i> 彻底删除</button>
        <button type="button" class="layui-btn layui-btn-sm layui-btn-danger" id="qzEmptyTrash" style="display:none;" data-permission="cmspro.qzyun.manage">清空回收站</button>
    </div>
    <div class="qz-toolbar-right">
        <div class="qz-cap">
            <span class="qz-capacity" id="qzCapacity"></span>
            <div class="qz-cap-bar" aria-hidden="true"><i id="qzCapBar"></i></div>
        </div>
        <div class="qz-col-wrap">
            <button type="button" class="qz-view-btn" id="qzColBtn" title="列设置" aria-label="列设置"><i class="fa fa-sliders" aria-hidden="true"></i></button>
            <div class="qz-col-menu" id="qzColMenu">
                <label><input type="checkbox" class="qz-check" data-col="size" checked> 大小</label>
                <label><input type="checkbox" class="qz-check" data-col="time" checked> 修改时间</label>
                <label><input type="checkbox" class="qz-check" data-col="actions" checked> 操作</label>
            </div>
        </div>
        <div class="qz-view-switch">
            <button type="button" class="qz-view-btn active" id="qzViewList" title="列表视图" aria-label="列表视图"><i class="fa fa-list" aria-hidden="true"></i></button>
            <button type="button" class="qz-view-btn" id="qzViewGrid" title="网格视图" aria-label="网格视图"><i class="fa fa-th-large" aria-hidden="true"></i></button>
            <button type="button" class="qz-view-btn" id="qzViewGallery" title="画廊视图" aria-label="画廊视图"><i class="fa fa-picture-o" aria-hidden="true"></i></button>
        </div>
    </div>
</div>

<div class="qz-table-wrap" id="qzTableWrap">
    <table class="qz-table" id="qzTable">
        <thead>
        <tr>
            <th style="width:40px;"><input type="checkbox" class="qz-check" id="qzCheckAll" aria-label="全选"></th>
            <th class="sortable" data-sort="name" style="min-width:240px;">名称 <i class="fa" id="qzSortName" aria-hidden="true"></i></th>
            <th class="sortable qz-col-size" data-sort="size" style="width:110px;">大小 <i class="fa" id="qzSortSize" aria-hidden="true"></i></th>
            <th class="sortable qz-col-time" data-sort="updated_at" style="width:170px;">修改时间 <i class="fa" id="qzSortTime" aria-hidden="true"></i></th>
            <th class="qz-col-actions" style="width:190px;">操作</th>
        </tr>
        </thead>
        <tbody id="qzTableBody"></tbody>
    </table>
</div>

<div class="qz-grid" id="qzGrid" style="display:none;"></div>

<div class="qz-empty" id="qzEmpty" style="display:none;">
    <i class="fa fa-folder-open-o" aria-hidden="true"></i>
    <div>该目录下暂无文件</div>
    <div class="qz-empty-tip">把文件 / 文件夹拖到这里即可上传</div>
</div>

<div class="qz-footer">
    <div>共 <b id="qzStatDirs">0</b> 个目录，<b id="qzStatFiles">0</b> 个文件，合计 <b id="qzStatSize">0 B</b><span class="qz-selected" id="qzStatSelected"></span></div>
    <div>
        <button type="button" class="layui-btn layui-btn-xs layui-btn-primary" id="qzBatchDownload" style="display:none;">批量下载</button>
        <button type="button" class="layui-btn layui-btn-xs layui-btn-primary" id="qzBatchMove" style="display:none;" data-permission="cmspro.qzyun.manage">移动到</button>
        <button type="button" class="layui-btn layui-btn-xs layui-btn-primary" id="qzBatchCopy" style="display:none;" data-permission="cmspro.qzyun.manage">复制到</button>
        <button type="button" class="layui-btn layui-btn-xs layui-btn-danger" id="qzBatchDelete" style="display:none;" data-permission="cmspro.qzyun.manage">删除</button>
    </div>
</div>

</div>
</div>

<div class="qz-menu" id="qzMenu">
    <button type="button" class="qz-menu-item" data-for="row" data-action="open">打开 / 预览</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="download">下载</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="share" data-permission="cmspro.qzyun.share">创建分享</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="direct" data-permission="cmspro.qzyun.share">获取直链</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="direct-manage" data-permission="cmspro.qzyun.share">管理直链</button>
    <div class="qz-menu-sep" data-for="row"></div>
    <button type="button" class="qz-menu-item" data-for="row" data-action="rename" data-permission="cmspro.qzyun.manage">重命名</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="move" data-permission="cmspro.qzyun.manage">移动到</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="copy" data-permission="cmspro.qzyun.manage">复制到</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="tags" data-permission="cmspro.qzyun.manage">标签</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="icon" data-permission="cmspro.qzyun.manage">自定义图标</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="versions" data-permission="cmspro.qzyun.manage">版本管理</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="activities">活动记录</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="reset-thumb" data-permission="cmspro.qzyun.manage">重置缩略图</button>
    <button type="button" class="qz-menu-item danger" data-for="row" data-action="delete" data-permission="cmspro.qzyun.manage">删除</button>
    <button type="button" class="qz-menu-item" data-for="row" data-action="restore" data-permission="cmspro.qzyun.manage">还原</button>
    <button type="button" class="qz-menu-item danger" data-for="row" data-action="purge" data-permission="cmspro.qzyun.manage">彻底删除</button>
    <div class="qz-menu-sep" data-for="row"></div>
    <button type="button" class="qz-menu-item" data-for="row" data-action="info">属性</button>
    <div class="qz-menu-sep" data-for="blank"></div>
    <button type="button" class="qz-menu-item" data-for="blank" data-action="refresh">刷新</button>
    <button type="button" class="qz-menu-item" data-for="blank" data-action="upload" data-permission="cmspro.qzyun.manage">上传文件</button>
    <button type="button" class="qz-menu-item" data-for="blank" data-action="mkdir" data-permission="cmspro.qzyun.manage">新建文件夹</button>
</div>

<div class="qz-drop-overlay" id="qzDropOverlay"><div>松开鼠标上传到「<span id="qzDropTarget"></span>」</div></div>

<div class="qz-up-panel" id="qzUploadPanel" style="display:none;">
    <div class="qz-up-head">
        <span class="qz-up-title">上传队列 <span id="qzUpCount"></span></span>
        <div class="qz-up-actions">
            <button type="button" id="qzUpMore" title="更多操作" aria-label="更多操作">&#8943;</button>
            <button type="button" id="qzUpAdd" title="添加新文件" aria-label="添加新文件">&#65291;</button>
            <button type="button" id="qzUpToggle" title="展开 / 折叠队列" aria-label="展开 / 折叠队列">&#8964;</button>
            <button type="button" id="qzUpClose" title="关闭" aria-label="关闭">&#10005;</button>
        </div>
    </div>
    <div class="qz-up-menu" id="qzUpMenu" style="display:none;">
        <button type="button" data-up="overwrite" id="qzUpOverwrite">覆盖已有文件</button>
        <button type="button" data-up="hide-done" id="qzUpHideDone">隐藏已完成任务</button>
        <div class="qz-up-sep"></div>
        <button type="button" data-up="clear-done">清除已完成任务</button>
        <button type="button" data-up="retry-failed">重试所有失败任务</button>
        <div class="qz-up-sep"></div>
        <div class="qz-up-hint">并行数量</div>
        <button type="button" class="qz-up-radio" data-up="conc" data-n="1">1</button><button type="button" class="qz-up-radio active" data-up="conc" data-n="2">2</button><button type="button" class="qz-up-radio" data-up="conc" data-n="3">3</button>
    </div>
    <div class="qz-up-bulk" id="qzUpBulk" style="display:none;">
        <span><b id="qzUpBulkCount">0</b> 项同名冲突</span>
        <button type="button" data-bulk="rename">全部重命名</button>
        <button type="button" data-bulk="overwrite">全部覆盖</button>
        <button type="button" class="danger" data-bulk="remove">全部删除</button>
    </div>
    <div class="qz-up-body" id="qzUpList"></div>
</div>

<input type="file" id="qzFileInput" multiple style="display:none;" aria-label="选择要上传的文件">
<input type="file" id="qzDirInput" webkitdirectory directory multiple style="display:none;" aria-label="选择要上传的目录">

<div id="qzDirectBox" style="display:none; padding:15px;"></div>
<div id="qzLinkBox" style="display:none; padding:15px;"></div>
<div id="qzTagBox" style="display:none; padding:15px;"></div>
<div id="qzIconBox" style="display:none; padding:15px;"></div>
<div id="qzVersionBox" style="display:none; padding:15px;"></div>
<div id="qzActivityBox" style="display:none; padding:15px;"></div>

<div id="qzPreviewBox" style="display:none; width:100%; height:100%;"></div>

<div id="qzInfoBox" style="display:none; padding:15px;">
    <table class="qz-info-table" id="qzInfoTable"></table>
</div>

<div id="qzShareBox" style="display:none; padding:15px;">
    <form class="layui-form" id="qzShareForm" lay-filter="qzShareForm" action="">
        <div class="layui-form-item">
            <label class="layui-form-label">分享文件</label>
            <div class="layui-input-block">
                <input type="text" class="layui-input" id="qzShareName" readonly>
            </div>
        </div>
        <div class="layui-form-item">
            <label class="layui-form-label">访问密码<i class="layui-icon layui-icon-tips field-tips" data-tips="留空表示无密码访问；填写后访问者需输入密码"></i></label>
            <div class="layui-input-block">
                <input type="text" class="layui-input" id="qzSharePassword" maxlength="32" placeholder="留空为公开访问" autocomplete="off">
            </div>
        </div>
        <div class="layui-form-item">
            <label class="layui-form-label">有效期<i class="layui-icon layui-icon-tips field-tips" data-tips="单位：天；填 0 表示长期有效"></i></label>
            <div class="layui-input-block">
                <input type="number" class="layui-input" id="qzShareExpire" min="0" max="3650" value="7">
            </div>
        </div>
        <div class="layui-form-item">
            <label class="layui-form-label">下载次数<i class="layui-icon layui-icon-tips field-tips" data-tips="限制通过该分享下载的次数；0 表示不限制"></i></label>
            <div class="layui-input-block">
                <input type="number" class="layui-input" id="qzShareDownloads" min="0" value="0">
            </div>
        </div>
        <div class="layui-form-item">
            <label class="layui-form-label">私密分享</label>
            <div class="layui-input-block">
                <input type="checkbox" id="qzSharePrivate" lay-skin="switch" lay-text="是|否">
            </div>
        </div>
        <div class="qz-share-url" id="qzShareResult" style="display:none;">
            <input type="text" id="qzShareUrl" readonly>
            <button type="button" class="layui-btn layui-btn-sm" id="qzShareCopy">复制</button>
        </div>
    </form>
</div>

<div id="qzPickerBox" style="display:none; padding:15px;">
    <div class="qz-picker-bar">
        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="qzPickerUp"><i class="fa fa-arrow-left" aria-hidden="true"></i></button>
        <div class="qz-picker-crumb" id="qzPickerCrumb"></div>
        <button type="button" class="layui-btn layui-btn-sm" id="qzPickerChoose">选择此文件夹</button>
    </div>
    <div class="qz-picker-list" id="qzPickerList"></div>
</div>
