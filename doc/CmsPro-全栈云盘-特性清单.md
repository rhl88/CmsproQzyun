# CmsPro 全栈云盘 · 特性清单

> 应用 ID：`cmspro.qzyun`　版本：1.1.10　更新：2026-12-11
> 对接目标：Cloudreve v4（`pan.qzyun.net`、`pan.cdn.ad` 已实测同一套 API）
> 官方说明：https://www.cmspro.cn/help/2

## 一、后台功能

| 功能 | 页面 / 入口 | 后端实现 |
|------|-------------|----------|
| 多站点多账号管理 | 账号管理 | `ConnectionController`、`ConnectionService` |
| 站点筛选（同一站点聚合账号数） | 账号管理顶部下拉 | `GET /connections/sites` |
| 新增 / 编辑 / 删除账号 | 账号管理弹窗 | `POST/PUT/DELETE /connections` |
| 模拟登录（保存即登录、失败原因回显） | 账号管理保存 | `ConnectionService::loginQuietly()` |
| 用已存凭据重新登录 | 账号管理「测试」 | `POST /connections/{id}/test` |
| 用表单参数试登录（不落库） | 账号管理弹窗「测试登录」 | `POST /connections/test` |
| 目录浏览与路径栏 | 文件管理 | `GET /files` |
| 列表 / 网格 / 画廊视图、列显示设置（大小 / 时间 / 操作） | 文件管理右上 | 前端渲染，`localStorage` 记忆 |
| 千级目录分批渲染（首屏 200 条，其余空闲追加，避免卡顿） | 文件管理 | 前端 `renderRows()` |
| 左侧文件夹树（懒加载、随路径自动展开、点击直达、与列表联动高亮、树内筛选） | 文件管理左侧 | 逐层 `GET /files?uri=`，当前目录直接复用列表数据 |
| 文件夹树显隐开关（偏好记忆，隐藏后不再请求树数据） | 文件管理工具栏「显示或隐藏文件夹树」 | 前端 `localStorage['cmspro.qzyun.tree']` |
| 地址栏路径记忆（刷新 / 前进 / 后退还原当前目录） | 浏览器地址栏 `#<目录 URI>` | 前端 `history.pushState` + `popstate`，无需后端 |
| 面包屑折叠（层级过深时中间段收进「…」下拉） | 文件管理路径栏 | 前端 `renderCrumbs()` |
| 当前目录内筛选 | 文件管理搜索框 | 前端过滤（云盘未开启搜索接口） |
| 分类视图（图片 / 视频 / 音乐 / 文档） | 文件管理顶部「全部分类」下拉 | `GET /files?category=image`（拼 `?category=` 到根 URI） |
| 新建文件夹 / 新建文件（空、Markdown、文本模板） | 文件管理工具栏 | `POST /files/folder`、`POST /files/file`（content 走 `PUT /file/content`） |
| 重命名 | 右键菜单 / 属性 | `POST /files/rename` |
| 移动、复制 | 目录选择器 | `POST /files/move` |
| 删除（软删除进回收站） | 工具栏 / 右键 | `DELETE /files`；被上传会话占用时返回 40073 + 冲突 token |
| 解除占用并重试删除 | 删除锁定文件时自动询问 | `DELETE /files/lock`（`tokens`）释放上传会话锁，再重试原删除；列表用「上传中」标记占用文件 |
| 服务端镜像上传（供资源分发使用） | 托管服务「资源分发」发布时调用 | `Services/MirrorUploadService`：不依赖 `auth('admin')`，按根目录逐级建目录、S3 预签名分片直传、同名文件用 `entity_type=version` 覆盖并保留文件 ID/直链；合并失败整单重传一次；返回 `/f/d/{分享短ID}/{name}` 强制下载直链 |
| 回收站列表、还原、彻底删除、清空 | 文件管理回收站视图 | `GET /files/trash`、`POST /files/restore`、`DELETE /files`、`DELETE /files/trash` |
| 下载（单文件直链 / 多选打包） | 右键 / 工具栏 | `GET /files/url`、`GET /files/download` |
| 预览（图片 / 视频 / 音频 / PDF / 文本） | 双击文件 | `GET /files/preview` |
| 预览左右切换（按钮与 ← → 键，目录内可预览项循环） | 预览层 | 前端复用 `GET /files/preview`，不重复建层 |
| 缩略图（服务端中转，带令牌） | 列表 / 网格 | `GET /files/thumb` |
| 分片上传（浏览器直传对象存储；合并失败自动重试合并 2 次，仍失败整单重传 1 次） | 上传按钮 / 拖拽到页面任意位置 | `POST /files/upload/init|complete|abort`（直传分片由浏览器 PUT，后台只收 ETag 合并；地址数不匹配时回退 `chunk` 中继） |
| 上传队列（右下角面板：进度 / 速度 / 剩余时间 / 并行 / 取消 / 重试 / 同页断点续传） | 上传后自动浮出 | 纯前端队列，调用上述上传接口 |
| 上传任务详情（大小 / 分片大小与数量 / 已传分片 / 目标目录 / 直传或中继 / 覆盖状态） | 点击上传队列任务行展开 | 前端记录 `client_chunk_size`、`total_chunks` 与目标目录 |
| 目录上传（按相对路径自动建目录） | 「上传目录」按钮 / 拖入文件夹 | `POST /files/folder/ensure` + 分片上传 |
| 覆盖上传（同名文件写为新版本，ID/直链不变） | 上传队列 ⋯「覆盖已有文件」 | `POST /files/upload/init` 的 `overwrite`，内部建会话时带 `entity_type=version`；零字节覆盖走 `PUT /file/content`；旧内容是否保留取决于站点版本策略；未勾选时行内给「重命名 / 覆盖 / 删除」三操作（错误码 40901） |
| 批量同名冲突（全部重命名自动加序号 / 全部覆盖 / 全部删除） | 上传队列顶部黄色条 | 前端 `upBulkConflicts()`，逐条复用单条冲突流程 |
| 获取直链（显示文件名 / 强制下载 / 复制） | 右键「获取直链」 | `POST /files/direct-links`（`PUT /file/source`） |
| 管理直链（列表、访问次数、复制、删除） | 右键「管理直链」 | `GET /files/direct-links`、`DELETE /files/direct-links/{id}` |
| 标签（多标签、颜色、清除） | 右键「标签」 | `POST /files/metadata`（`tag:<名称>` 元数据） |
| 自定义图标（emoji + 颜色） | 右键「自定义图标」 | `POST /files/metadata`（`customize:emoji`、`customize:icon_color`） |
| 版本管理（历史版本、设为当前、删除） | 右键「版本管理」 | `GET /files/versions`、`POST /files/versions/current`、`DELETE /files/versions` |
| 活动记录（访问 / 直链 / 内容更新，游标加载更多） | 右键「活动记录」 | `GET /files/activities` |
| 重置缩略图 | 右键「重置缩略图」 | `POST /files/metadata`（移除 `thumb:disabled`） |
| 容量统计（已用 / 总量 / 百分比进度条，≥90% 标红提示） | 文件管理底部 | `GET /capacity` |
| 空目录提示（含「把文件 / 文件夹拖到这里即可上传」引导） | 文件管理空目录 | 前端 `#qzEmpty` |
| 创建分享（密码、有效期、下载次数） | 右键「分享」 | `POST /shares` |
| 分享列表、复制链接、打开、取消 | 分享管理 | `GET /shares`、`DELETE /shares/{id}` |
| 应用设置 | 应用设置 | `GET/PUT /settings` |

## 二、多站点 / 多账号模型

| 需求 | 落地方式 |
|------|----------|
| 不同站点各配账号（`pan1.xx.com`、`pan.bb.com`） | 连接表一行一个 `base_url`，无唯一约束 |
| 同一站点多个账号（账号 1 / 账号 2） | 同一 `base_url` 允许多行，按 `排序` + `id` 排列 |
| 站点地址写法容错 | `ConnectionService::normalizeBaseUrl()`：无协议补 `https://`，去尾部 `/`，保留显式 `http://` |
| 文件页切换账号 | 顶部下拉，`connection_id` 随每个接口提交 |
| 切换后不丢上下文 | `localStorage['cmspro.qzyun.connection']` 记录上次账号 |
| 账号间令牌隔离 | 令牌按连接行存储（`access_token` / `refresh_token` / `token_expires_at`），互不覆盖 |

## 三、接口清单

后台接口统一前缀 `/api/admin/cmspro/qzyun`，需 `auth:admin`，并按下方权限码校验。

### 文件（权限 `cmspro.qzyun.manage`）

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/files` | 列目录，参数 `connection_id`、`uri`、`order_by`、`order_direction` |
| GET | `/files/connections` | 文件页下拉（id / 名称 / 邮箱 / 根目录） |
| GET | `/files/info` | 单条目详情 |
| GET | `/files/trash` | 回收站 |
| POST | `/files/folder` | 新建目录（`uri` + `name`） |
| POST | `/files/folder/ensure` | 逐级补齐目录（上传目录用，`uri` + `names[]`） |
| POST | `/files/file` | 新建文件（可选 `content` 写入模板内容） |
| POST | `/files/rename` | 重命名（`uri` + `new_name`） |
| POST | `/files/move` | 移动 / 复制（`uris` + `dst` + `copy`） |
| DELETE | `/files` | 删除（`uris`，可选 `hard`） |
| DELETE | `/files/lock` | 解除占用（`tokens`，来自删除 40073 响应的 `data[].token`） |
| POST | `/files/restore` | 从回收站还原 |
| DELETE | `/files/trash` | 清空回收站 |
| GET | `/files/url` | 直链 / 打包链接 |
| GET | `/files/download` | 服务端中转下载 |
| GET | `/files/preview` | 预览地址 |
| GET | `/files/thumb` | 缩略图二进制 |
| GET | `/capacity` | 容量 |
| GET | `/files/direct-links` | 直链列表（含访问次数、创建时间） |
| POST | `/files/direct-links` | 生成 / 取回直链（`PUT /file/source`） |
| DELETE | `/files/direct-links/{id}` | 删除直链 |
| POST | `/files/metadata` | 标签 / 自定义图标 / 重置缩略图（`tags`、`color`、`emoji`、`reset_thumb`） |
| GET | `/files/versions` | 版本列表（当前版本 + 历史实体） |
| POST | `/files/versions/current` | 设为当前版本（`uri` + `version`） |
| DELETE | `/files/versions` | 删除历史版本（`uri` + `version`） |
| GET | `/files/activities` | 活动记录（游标 `next_page_token`） |
| POST | `/files/upload/init` | 建上传会话（`overwrite=1` 时带 `entity_type=version`，保留文件 ID / 直链） |
| POST | `/files/upload/chunk` | 上传一个浏览器分片 |
| POST | `/files/upload/complete` | 合并分片 + 回调落库 |
| POST | `/files/upload/abort` | 取消会话 |

### 账号（权限 `cmspro.qzyun.connection`）

`GET /connections`、`GET /connections/sites`、`POST /connections`、`GET|PUT|DELETE /connections/{id}`、`POST /connections/{id}/test`、`POST /connections/test`

### 分享（权限 `cmspro.qzyun.share`）

`GET /shares`（`page` + `per_page`，返回 `total/current_page/per_page`）、`GET /shares/connections`、`POST /shares`、`DELETE /shares/{id}`（id 允许字母、数字、`_`、`-`）

### 设置（权限 `cmspro.qzyun.setting`）

`GET /settings`、`PUT /settings`

## 四、数据表

| 表 | 说明 | 关键字段 |
|----|------|----------|
| `app_cmspro_qzyun_connections` | 站点账号连接 | `base_url`（`idx_base_url`）、`email`、`password`（密文）、`access_token`、`refresh_token`、`token_expires_at`、`last_login_at`、`last_error`、`status`、`sort` |
| `app_cmspro_qzyun_settings` | 应用设置 KV | `item_key`（唯一，避开 MySQL 保留字）、`value`、`status` |

> 1.0.1 起 `settings.key` 更名为 `item_key` 并补 `status`，由迁移 `2026_12_11_000003_upgrade_settings_and_connections_index.php` 幂等升级；旧库升级后索引名沿用 `uniq_key`（数据无影响）。

## 五、错误码映射

| 云盘码 | 含义 | 应用提示 |
|--------|------|----------|
| 0 | 成功 | — |
| 40020 | 凭据无效 | 登录状态已失效，请重新测试连接（客户端会先自动刷新重试一次） |
| 40069 | 密码错误 | 账号或密码错误 |
| 40080 | 邮箱或密码错误（v4 部分版本） | 账号或密码错误 |
| 40073 | 锁定冲突 | 文件正在上传或锁定中，请稍后重试 |
| 40019 | 功能未开启 | 该功能未在云盘站点开启 |
| 403 | 无权限 | 当前账号无此操作权限 |
| 404 | 不存在 | 文件或目录不存在 |
| 41000 | 应用内未分类错误 | 原样返回可读消息 |
| 50001 | 应用内部异常 | 「操作失败：…」，堆栈只进日志 |
| 40001 | 请求参数不合法 | 如设置接口用 POST 提交时提示「仅支持 GET / PUT」 |

## 六、交互与体感（1.1.3）

面向个人使用，不加二次确认摩擦，重点做成「像目标站一样连贯」：

| 优化 | 说明 |
|------|------|
| 去掉整页加载遮罩 | 改为顶部 2px 细进度条；列表首次进入用骨架屏，切目录保留旧列表并静默刷新，不再闪白 |
| 目录切换缓存 | 2 分钟内重复进入同一目录直接用内存缓存渲染，后台再校验一次 |
| 左侧文件夹树 | 懒加载子目录；进入深层目录自动展开并高亮；根目录子项直接复用列表数据，首屏不额外等待 |
| 路径深链 | 地址栏 `#cloudreve://my/...` 随目录变化；刷新、浏览器前进 / 后退都能还原目录与左侧树选中态 |
| 行内操作降噪 | 重命名 / 删除 / 下载等操作 hover 行才显示 |
| 相对时间 | 今天内显示「x 分钟前 / x 小时前」，更早显示日期；悬停可看完整时间 |
| 乐观交互 | 重命名立即生效、失败回滚；删除先移除行并提供 6 秒「撤销」 |
| 拖拽增强 | 拖到文件夹行即上传进该文件夹；拖拽时显示落点提示 |
| 上传目标锁定 | 入队时锁定账号与目录，切换目录 / 账号不会把排队任务带走 |
| 上传状态常驻 | 队列收起后右下角显示「上传中 N 项 · x%」胶囊，上传按钮带数量徽标 |
| 快捷键 | `Ctrl+A` 全选、`Delete` 删除、`F2` 重命名、`Esc` 取消选择 / 关闭菜单 |
| 粘贴上传 | 直接 `Ctrl+V` 粘贴截图或文件即入队（截图自动命名「截图-时间戳.png」） |
| 偏好记忆 | 列表 / 网格视图、排序字段与方向写入 `localStorage` |
| 同名冲突行内处理 | 文件名下方红字「有相同文件名的文件」，右侧「重命名 / 覆盖 / 删除」图标；重命名或覆盖后原地继续上传，不打断队列 |
| 占用状态与解除 | 有 `sys:upload_session_id` 的文件名称旁显示「上传中」；删除时自动询问「解除占用并重试删除」，用一个 token 或全部 token 释放后继续原删除 |
| 账号 / 分享筛选下拉 | 账号管理的站点筛选、分享管理的账号筛选均用 Layui select 渲染；动态 options 写入后 `form.render('select')`，切换走 `form.on('select(...)')`，重置同步回显 |
