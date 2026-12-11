# 全栈云盘 应用文档

| 项目 | 内容 |
|------|------|
| 应用 ID | `cmspro.qzyun` |
| 应用名称 | 全栈云盘 |
| 应用版本 | 1.1.10 |
| 文档版本 | 1.1.10 |
| 更新日期 | 2026-12-11 |
| 依赖 | PHP >= 8.3、CmsPro >= 5.0.0 |
| 对接系统 | Cloudreve v4（已在 `pan.qzyun.net`、`pan.cdn.ad` 实测） |
| 官方说明 | https://www.cmspro.cn/help/2 |
| 官方主页 | https://www.cmspro.cn/apps/cmspro.qzyun |

## 应用概述

「全栈云盘」把 Cloudreve v4 站点接进 CMSPRO 后台：在**账号管理**里填写站点地址、登录邮箱与登录密码，保存时自动模拟登录并把访问令牌 / 刷新令牌落库；令牌临期自动续期，续期失败退回密码重新登录。

登录打通后，后台「文件管理」提供与云盘网页端一致的操作：目录浏览、上传、下载、预览、新建、重命名、移动 / 复制、删除、回收站还原与清空、批量打包下载、分享创建与取消、容量统计。

**支持多站点、多账号**：连接是一行一条记录，`站点地址` 允许重复，因此「同一站点的多个账号」与「多个站点的各自账号」可以并存，文件页顶部下拉切换即可，切换后所有操作（含上传分片、下载、缩略图、分享）都按所选账号的站点与令牌执行。文件页会记住上次选择的账号（`localStorage`），刷新不丢上下文。

**服务端镜像上传**：`Services/MirrorUploadService` 供托管服务「资源分发」调用，不依赖后台登录态，按连接 ID 与目录 URI 直接把发布包同名覆盖到 Qzyun；合并分片失败会先重试再整单重传一次，返回 `/f/d/{分享短ID}/{name}` 强制下载直链。

凭据口径：登录密码与刷新令牌使用 `Crypt`（AES-256-CBC + `APP_KEY`）加密入库，`APP_KEY` 变更后无法解密，连接不会因此报错，编辑时提示重填密码。账号**列表接口**不再下发明文，只返回掩码 `••••••` 与 `has_password` 标记；编辑弹窗按 `GET /connections/{id}` 取解密后的明文回填，仅 `cmspro.qzyun.connection` 权限可访问，避免整表口令下发到浏览器内存。

## 核心能力

| 能力 | 实现位置 |
|------|----------|
| 多站点 / 多账号连接（同站点多账号、跨站点多账号） | `Models/Connection.php`、`Services/ConnectionService.php` |
| 站点地址规范化（补 `https://`、去尾斜杠，兼容 `http://`） | `ConnectionService::normalizeBaseUrl()` |
| 站点聚合与按站点筛选 | `ConnectionService::sites()`、`ConnectionController::sites()` |
| 模拟登录、令牌刷新、40020 自动重试 | `Services/QzyunClient.php` |
| 目录浏览（游标分页自动合并） | `QzyunClient::listFiles()` |
| 新建目录 / 空文件、重命名、移动复制、软删除与彻底删除 | `QzyunClient` 对应方法 |
| 上传占用标记与解除（列表「上传中」、删除时自动解锁重试） | `PresentsQzyunFiles`、`FileController::unlock`、`deleteFiles()` |
| 回收站列表、还原、清空 | `QzyunClient::trash/restore/emptyTrash()` |
| 直链、打包下载、缩略图中转 | `QzyunClient::urls/thumbResponse()` + `FileController` |
| S3 分片上传（建会话 → 浏览器直传预签名分片 → 合并 → 回调落库；地址数不匹配时回退服务端中继） | `Services/UploadService.php`、`QzyunClient` |
| 上传建会话重试（cURL 52 空响应自动重试 + 浏览器 UA / Origin / Referer） | `QzyunClient::createUploadSession()`、`browserHeaders()` |
| 拖拽上传与右下角上传队列（进度、速度、剩余时间、并行 1–3、取消、重试、覆盖开关、隐藏/清除已完成） | `Views/Admin/files/script.blade.php` 上传段 |
| 上传合并失败自愈（合并重试 2 次 → 整单重传 1 次 → 报错） | `upComplete()`、`upReupload()` |
| 服务端镜像上传（资源分发调用；逐级建目录、同名版本覆盖、合并失败重试后整单重传） | `Services/MirrorUploadService.php` |
| 断点续传（同页面内会话有效时只补传剩余分片） | `upStart()` 的 `resume` 分支、`upDirect()/upRelay()` 起始分片 |
| 同名冲突行内处理（红字说明 + 重命名 / 覆盖 / 删除三图标，不打断队列） | `upConflict()`、`upRowHtml()` |
| 批量同名冲突（全部重命名 / 全部覆盖 / 全部删除） | `upBulkConflicts()` |
| 列表 / 网格 / 画廊视图与列显示设置（大小 / 时间 / 操作，偏好记忆） | `setView()`、`applyCols()` |
| 预览上一个 / 下一个（左右按钮与 ← → 键） | `previewLoad()`、`previewStep()` |
| 左侧文件夹树（懒加载、随路径展开、点击直达、树内筛选） | `Views/Admin/files/script.blade.php` 树段 |
| 树显隐开关（右侧内容随宽收起，偏好记忆） | `#qzTreeToggle`、`applyTreeVisible()` |
| 地址栏路径记忆（刷新 / 前进 / 后退还原目录） | `syncHash()` + `popstate` 监听 |
| 面包屑折叠（层级过深时中间段收进「…」） | `renderCrumbs()` |
| 千级目录分批渲染（首屏 200 条，其余空闲追加） | `renderRows()` |
| 无遮罩加载（顶部进度条 + 骨架屏 + 列表缓存 + 乐观更新） | `browse()`、`api()`、`applyList()` |
| 分享创建（含密码、有效期）与列表、取消 | `ShareController`、`QzyunClient::createShare/deleteShare` |
| 容量统计（已用 / 总量 / 百分比 + 进度条，≥90% 标红） | `FileController::capacityOf()`、`renderCapacity()` |
| 上传任务详情（大小 / 分片大小与数量 / 目标目录 / 直传或中继） | 上传队列内点击任务行展开 |
| 空目录拖拽提示 | `#qzEmpty` 内 `.qz-empty-tip` |
| 应用设置（切片大小、单文件上限、每页条数、默认视图、缩略图开关） | `SettingController`、`SettingService` |

## 目录结构

```
CmsproQzyun/
├── manifest.json                     # 菜单、权限、类型声明
├── icon.svg                          # 120×120 渐变图标（云 + 上传 + 存储条）
├── ServiceProvider.php               # 后台页面路由 + 后台接口路由 + 视图命名空间
├── Install.php                       # 迁移安装 / 卸载 / 升级
├── README.md
├── Assets/                           # 应用自有静态资源目录（当前视图样式内联，见目录内说明）
├── .exportignore / .gitignore
├── Config/qzyun.php                  # 默认站点、超时、切片与上传上限默认值
├── Routes/admin.php                  # 四个后台页面
├── Routes/admin-api.php              # 文件 / 账号 / 分享 / 设置四组接口
├── Migrations/                       # 连接表、设置表、1.0.1 升级补丁（3 个）
├── Models/Connection.php             # 加密凭据 + 令牌缓存 + 安全输出
├── Models/Setting.php
├── Services/
│   ├── QzyunClient.php               # 云盘接口客户端（登录、文件、分享、上传）
│   ├── QzyunException.php            # 业务码异常
│   ├── ConnectionService.php         # 连接 CRUD、模拟登录、客户端构造
│   ├── UploadService.php             # 上传会话、浏览器直传协调与合并回调
│   ├── MirrorUploadService.php       # 服务端镜像上传（资源分发调用）
│   └── SettingService.php
├── Controllers/Admin/                # File / Upload / Connection / Share / Setting
│   └── Concerns/PresentsQzyunFiles.php  # 文件展示口径（浏览与上传共用）
├── Http/Middleware/                  # 权限校验、强制 JSON
├── Views/Admin/files/                # 文件管理器（index / browser / script）
├── Views/Admin/connections/          # 账号列表 + 表单片段
├── Views/Admin/shares/               # 分享列表（分页）
├── Views/Admin/settings/             # 设置页（固定底部保存栏）
├── Tests/                            # 68 项：Unit 7 + Feature 61
└── doc/                              # 特性清单 / 使用指南 / 扩展指南 / 验收报告
```

## 应用文档

- [特性清单](doc/CmsPro-全栈云盘-特性清单.md)：能力与代码位置对照、接口清单
- [使用指南](doc/CmsPro-全栈云盘-使用指南.md)：安装、添加站点与账号、文件操作、常见问题
- [扩展指南](doc/CmsPro-全栈云盘-扩展指南.md)：Service 层复用、新增接口、注意事项
- [网页端功能对照](doc/CmsPro-全栈云盘-网页端与后台功能对照-20261211.md)：1:1 对照结论、已补齐项与二期范围

## 测试

在 `code/` 目录执行：

```bash
php artisan test app/Apps/CmsproQzyun/Tests
```

当前结果：**83 项通过 / 442 断言**（Unit 7 项覆盖登录、40069/40080 错误码翻译、令牌刷新与重试、分页合并、路径编码；Feature 76 项覆盖连接 CRUD 与登录回写、站点聚合与筛选、多账号隔离、文件浏览与全部文件操作接口、分片上传全流程、分享游标分页与创建取消、设置读写与方法兜底、校验契约、锁定 token 与解除占用、四个页面渲染）。

## 已知限制

- **站点搜索未开启**：`pan.qzyun.net` 的 `/api/v4/file/search` 返回 40019（站点未启用），文件页只做当前目录内前端筛选，不做远端全文检索。
- **上传默认浏览器直传**：后台只建会话与合并，分片由浏览器直接 PUT 到对象存储预签名地址（CORS 需暴露 `ETag`，本站已开启）；若存储策略返回的分片地址与分片数不匹配，自动回退「浏览器→CMSPRO→S3」中继，受 `post_max_size` / `max_execution_time` 约束。
- **分享列表分页**：云盘要求 `page_size >= 10`，分享页按 `per_page` 分页（默认 20，可选 20/50/100），服务端返回 `total` 驱动 Layui 分页器。
- **登录验证码**：若目标站点开启 Turnstile 等人机校验，接口登录会被拒绝，需要站点侧关闭或改用令牌。
- **多站点凭据隔离**：令牌按连接行存储，同一浏览器切换账号只影响当前请求，不会串用令牌；但「应用设置」是全局的，不区分站点。
