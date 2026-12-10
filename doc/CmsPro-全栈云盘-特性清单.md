# CmsPro 全栈云盘 · 特性清单

> 应用 ID：`cmspro.qzyun`　版本：1.0.1　更新：2026-12-11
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
| 当前目录内筛选 | 文件管理搜索框 | 前端过滤（云盘未开启搜索接口） |
| 新建文件夹 / 新建空文件 | 文件管理工具栏 | `POST /files/folder`、`POST /files/file` |
| 重命名 | 右键菜单 / 属性 | `POST /files/rename` |
| 移动、复制 | 目录选择器 | `POST /files/move` |
| 删除（软删除进回收站） | 工具栏 / 右键 | `DELETE /files` |
| 回收站列表、还原、彻底删除、清空 | 文件管理回收站视图 | `GET /files/trash`、`POST /files/restore`、`DELETE /files`、`DELETE /files/trash` |
| 下载（单文件直链 / 多选打包） | 右键 / 工具栏 | `GET /files/url`、`GET /files/download` |
| 预览（图片 / 视频 / 音频 / PDF / 文本） | 双击文件 | `GET /files/preview` |
| 缩略图（服务端中转，带令牌） | 列表 / 网格 | `GET /files/thumb` |
| 分片上传 | 上传按钮 / 拖拽 | `POST /files/upload/init|chunk|complete|abort` |
| 容量统计 | 文件管理底部 | `GET /capacity` |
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
| POST | `/files/file` | 新建空文件 |
| POST | `/files/rename` | 重命名（`uri` + `new_name`） |
| POST | `/files/move` | 移动 / 复制（`uris` + `dst` + `copy`） |
| DELETE | `/files` | 删除（`uris`，可选 `hard`） |
| POST | `/files/restore` | 从回收站还原 |
| DELETE | `/files/trash` | 清空回收站 |
| GET | `/files/url` | 直链 / 打包链接 |
| GET | `/files/download` | 服务端中转下载 |
| GET | `/files/preview` | 预览地址 |
| GET | `/files/thumb` | 缩略图二进制 |
| GET | `/capacity` | 容量 |
| POST | `/files/upload/init` | 建上传会话 |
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
