# CmsPro 全栈云盘 · 扩展指南

> 应用 ID：`cmspro.qzyun`　版本：1.1.10　更新：2026-12-11　适用：CMSPRO v5 及以上、PHP 8.3+
>
> 官方说明：https://www.cmspro.cn/help/2
>
> 面向二次开发：如何在应用内复用客户端、新增接口、扩展多站点能力。

## 一、分层与职责

```
Controller（参数校验 + 异常转 JSON）
  └─ ConnectionService（取哪条连接、模拟登录、构造客户端）
       └─ QzyunClient（HTTP 细节、令牌、错误码翻译）
            └─ Cloudreve v4 /api/v4
UploadService（分片会话与临时文件，独立于业务控制器）
SettingService（KV 设置，白名单键）
```

约定：

- 所有云盘调用都走 `QzyunClient::api()`，它负责 `ensureToken()`、Bearer 头、JSON 解析、`40020` 刷新重试与错误码翻译；
- 返回 `data` 不是数组的接口（如 `PUT /share` 直接返回分享链接字符串）走 `QzyunClient::apiRaw()`，它返回原始 data，不做数组包装；
- 控制器只调 Service，不直接 `Http::`；文件分发时上传类动作放 `UploadController`，浏览与文件操作放 `FileController`，展示字段统一由 `Concerns\PresentsQzyunFiles` 提供；
- 业务异常统一抛 `QzyunException`，由 `Controller::respond()` 转成 `{code, message}`；内部异常统一 `50001`；
- 应用设置一律通过 `SettingService`（读 DB）或 `SettingService::defaults()`（读 `Config/qzyun.php`），不再使用 `config('apps.cmspro.qzyun.*')`。

## 二、拿到某个账号的客户端

```php
use App\Apps\CmsproQzyun\Services\ConnectionService;

$connections = app(ConnectionService::class);

// 指定连接（后台传 connection_id）
$client = $connections->client(12);

// 不指定则用「排序最前的启用连接」
$client = $connections->client();

$files = $client->listFiles('cloudreve://my', 100);
$capacity = $client->capacity();
```

`client()` 在连接没有访问令牌时，会用已保存的密码静默登录一次；登录失败抛 `QzyunException`，不会静默返回空数据。

## 三、新增一个接口（以「重命名并移动」为例）

1. 在 `Services/QzyunClient.php` 增加方法，只拼参数、不写业务判断：

```php
public function renameAndMove(string $uri, string $newName, string $dstUri): array
{
    $this->rename($uri, $newName);

    return $this->move([$uri], $dstUri, false);
}
```

2. 在 `Controllers/Admin/FileController.php` 增加动作，用 `respond()` 包住并做参数校验：

```php
public function renameMove(Request $request)
{
    $data = $request->validate([
        'uri' => 'required|string|max:2000',
        'new_name' => 'required|string|max:255',
        'dst' => 'required|string|max:2000',
    ]);

    return $this->respond(function () use ($request, $data) {
        $client = $this->client($request);           // 内部按 connection_id 解析

        return $client->renameAndMove($data['uri'], $data['new_name'], $data['dst']);
    }, '已重命名并移动');
}
```

3. 在 `Routes/admin-api.php` 的 `cmspro.qzyun.manage` 组内加路由，路径必须带 `/files` 前缀以复用同一权限：

```php
Route::post('/files/rename-move', [FileController::class, 'renameMove']);
```

4. 在 `Tests/Feature/FileApiTest.php` 用 `Http::fake()` 断言请求体，避免真实打到云盘。

## 四、新增一个站点 / 账号维度的能力

连接表已经是一行一条「站点 + 账号」，新增维度能力时注意：

| 场景 | 做法 |
|------|------|
| 需要知道当前是哪个站点 | `$connection->base_url` |
| 同一站点多账号统计 | `ConnectionService::sites()`（`GROUP BY base_url`） |
| 按站点筛选列表 | `paginateForAdmin($keyword, $perPage, $baseUrl)`，内部会规范化地址 |
| 新增连接字段（如备注、代理） | 加迁移 → `Connection::$fillable` / `toSafeArray()` → 表单字段（标签 ≤5 汉字，说明用 `field-tips`） |
| 站点地址写法容错 | 一律用 `ConnectionService::normalizeBaseUrl()`，不要各自 `rtrim()` |

## 五、令牌与凭据

- 令牌写入由 `QzyunClient::forConnection()` 的 `onTokenUpdated` 回调完成，字段为 `access_token` / `refresh_token` / `token_expires_at`；
- 刷新条件：过期前 60 秒，或接口返回 `40020` / HTTP 401（仅重试一次，避免死循环）；
- 密码与刷新令牌用 `Crypt` 加密，读取访问器解不开时返回空串，`client()` 会抛「请重新填写密码」而不是 500；
- 不要把 `access_token` / `password` 加进 `toSafeArray()`，文件页等低权限接口只用安全输出。

## 六、分片上传链路（改上传逻辑前必读）

```
POST /files/upload/init      → 云盘 PUT /file/upload 建会话（拿到 session_id、upload_urls、completeURL、callback_secret）
POST /files/upload/chunk ×N  → 服务端按云盘 chunk_size 聚合后 PUT 到预签名地址，记录 ETag
POST /files/upload/complete  → POST completeURL 合并 → GET /callback/s3/{session_id}/{callback_secret} → GET /file/info 校验
POST /files/upload/abort     → DELETE /file/upload {id, uri} 取消，否则文件保持锁定
```

注意：

- 回调路径顺序是 `callback/s3/{session_id}/{secret}`，写反会 404；
- 合并 XML 根节点为 `CompleteMultipartUpload`，`PartNumber` 从 1 开始；
- 上传会话未结束时删除文件会报 `40073`，必须先在应用内 `abort`；
- 临时文件在 `storage/app/qzyun-uploads/{token}`，会话状态在 Cache 前缀 `cmspro.qzyun.upload.`（TTL 24h）。

## 七、前端约定

- 文件页逻辑都在 `Views/Admin/files/script.blade.php` 的 `window.QZFiles` 里，新增接口按 `api(method, path, data)` 调用；
- 所有请求都带 `connection_id: S.connectionId`，新增接口也要带，否则会落到「默认连接」；
- 账号切换时同时更新 `S.rootUri`（取连接的 `root_uri`）并写 `localStorage`；
- 弹窗统一 `layer.open` + `shade: [0.5, '#000']` + `shadeClose: 0` + `closeBtn: 1`，按钮用 `btn` 数组固定底部；
- 字段说明只用 `<i class="layui-icon layui-icon-tips field-tips" data-tips="...">`，禁止在控件下铺灰字。

## 八、扩展时的禁区

- 不改 `code/` 下框架文件，全部改动留在 `app/Apps/CmsproQzyun/`；
- 不执行 `composer` 写操作；
- 迁移必须幂等（`Schema::hasTable` / `hasColumn` 先判），表注释等 MySQL 专有语句要包 `DB::connection()->getDriverName() === 'mysql'` 判断，测试基类按文件名顺序真实执行迁移，不手工建表；
- 设置表键名是 `item_key`（避开 MySQL 保留字 `key`），不要写回 `key`；
- 账号列表只出掩码密码，需要明文时走单条详情（`GET /connections/{id}`，`cmspro.qzyun.connection` 权限）；
- 新增写接口必须同时补 `Tests/` 用例，并跑 `php artisan test app/Apps/CmsproQzyun/Tests`。
