<?php

namespace App\Apps\CmsproQzyun\Services;

use App\Apps\CmsproQzyun\Models\Connection;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * 账号连接的业务层：凭据保存、模拟登录、令牌维护与客户端构造。
 */
class ConnectionService
{
    /**
     * 后台列表分页。
     */
    public function paginateForAdmin(string $keyword = '', int $perPage = 15, string $baseUrl = ''): LengthAwarePaginator
    {
        return Connection::query()
            ->when($keyword !== '', function ($query) use ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->where('name', 'like', '%'.$keyword.'%')
                        ->orWhere('base_url', 'like', '%'.$keyword.'%')
                        ->orWhere('email', 'like', '%'.$keyword.'%');
                });
            })
            ->when($baseUrl !== '', fn ($query) => $query->where('base_url', self::normalizeBaseUrl($baseUrl)))
            ->orderBy('sort')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @throws QzyunException
     */
    public function findOrFailForAdmin(int $id): Connection
    {
        $connection = Connection::query()->find($id);

        if (! $connection) {
            throw new QzyunException('连接不存在或已被删除');
        }

        return $connection;
    }

    /**
     * 规范化站点地址：补协议、去尾部斜杠，兼容用户只填域名或填 http:// 的写法。
     */
    public static function normalizeBaseUrl(string $baseUrl): string
    {
        $baseUrl = trim($baseUrl);

        if ($baseUrl === '') {
            return '';
        }

        if (! preg_match('#^https?://#i', $baseUrl)) {
            $baseUrl = 'https://'.$baseUrl;
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * 已配置的站点清单：用于账号管理页按站点筛选。
     *
     * @return array<int, array{base_url: string, total: int}>
     */
    public function sites(): array
    {
        return Connection::query()
            ->selectRaw('base_url, COUNT(*) as total')
            ->groupBy('base_url')
            ->orderBy('base_url')
            ->get()
            ->map(fn ($row) => [
                'base_url' => (string) $row->base_url,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    /**
     * 新建连接并立即尝试模拟登录；登录失败不阻断保存，返回失败原因。
     *
     * @return array{0: Connection, 1: string|null}
     */
    public function create(array $data): array
    {
        $connection = Connection::query()->create([
            'name' => $data['name'],
            'base_url' => self::normalizeBaseUrl((string) $data['base_url']),
            'email' => $data['email'],
            'password' => $data['password'] ?? '',
            'root_uri' => ($data['root_uri'] ?? '') ?: 'cloudreve://my',
            'status' => (int) ($data['status'] ?? 1),
            'sort' => (int) ($data['sort'] ?? 0),
            'remark' => $data['remark'] ?? null,
        ]);

        return [$connection, $this->loginQuietly($connection)];
    }

    /**
     * 更新连接；凭据或站点变化时清空旧令牌并重新登录。
     *
     * @return array{0: Connection, 1: string|null}
     */
    public function update(int $id, array $data): array
    {
        $connection = $this->findOrFailForAdmin($id);

        $normalizedBaseUrl = self::normalizeBaseUrl((string) $data['base_url']);

        $credentialsChanged = $connection->email !== $data['email']
            || $connection->base_url !== $normalizedBaseUrl
            || (filled($data['password'] ?? null) && $data['password'] !== $connection->password);

        $payload = [
            'name' => $data['name'],
            'base_url' => $normalizedBaseUrl,
            'email' => $data['email'],
            'root_uri' => ($data['root_uri'] ?? '') ?: 'cloudreve://my',
            'status' => (int) ($data['status'] ?? 1),
            'sort' => (int) ($data['sort'] ?? 0),
            'remark' => $data['remark'] ?? null,
        ];

        // 密码留空表示保持原密码不变
        if (filled($data['password'] ?? null)) {
            $payload['password'] = $data['password'];
        }

        if ($credentialsChanged) {
            $payload['access_token'] = null;
            $payload['refresh_token'] = null;
            $payload['token_expires_at'] = null;
            $payload['last_error'] = null;
        }

        $connection->fill($payload)->save();

        if ($credentialsChanged || ! $connection->access_token) {
            return [$connection, $this->loginQuietly($connection)];
        }

        return [$connection, null];
    }

    public function delete(int $id): void
    {
        $connection = $this->findOrFailForAdmin($id);
        $connection->delete();
    }

    /**
     * 用表单参数直接测试登录，不落库。
     *
     * @return array 云盘用户信息
     *
     * @throws QzyunException
     */
    public function test(array $data): array
    {
        $client = new QzyunClient(
            baseUrl: self::normalizeBaseUrl((string) $data['base_url']),
            timeout: (int) (SettingService::defaults()['timeout'] ?? 20),
            transferTimeout: (int) (SettingService::defaults()['transfer_timeout'] ?? 600),
        );

        $result = $client->login($data['email'], (string) ($data['password'] ?? ''));

        return [
            'user' => $result['user'],
            'title' => $this->siteTitle($client),
        ];
    }

    /**
     * 保存后静默登录：写回令牌与登录时间，失败写 last_error 并返回原因。
     */
    protected function loginQuietly(Connection $connection): ?string
    {
        if (! $connection->password) {
            return '未填写登录密码，已保存但不会自动登录';
        }

        try {
            $client = QzyunClient::forConnection($connection);
            $result = $client->login($connection->email, $connection->password);

            $connection->forceFill([
                'last_login_at' => Carbon::now(),
                'last_error' => null,
                'access_token' => $client->accessToken(),
            ])->save();

            $nickname = $result['user']['nickname'] ?? '';
            if ($nickname && ! $connection->remark) {
                // 首次登录补一条来源备注，方便多账号区分
                $connection->forceFill(['remark' => '云盘用户：'.$nickname])->save();
            }

            return null;
        } catch (QzyunException $e) {
            $connection->forceFill(['last_error' => $e->getMessage()])->save();

            return $e->getMessage();
        }
    }

    /**
     * 已保存连接重新登录（后台「测试」按钮）。
     *
     * @throws QzyunException
     */
    public function testSaved(int $id): array
    {
        $connection = $this->findOrFailForAdmin($id);

        if (! $connection->password) {
            throw new QzyunException('该连接未保存密码，请编辑后重新填写');
        }

        $client = QzyunClient::forConnection($connection);
        $result = $client->login($connection->email, $connection->password);

        $connection->forceFill([
            'last_login_at' => Carbon::now(),
            'last_error' => null,
        ])->save();

        return [
            'user' => $result['user'],
            'title' => $this->siteTitle($client),
        ];
    }

    /**
     * 取得可用客户端：无令牌时用已存凭据补一次登录。
     *
     * @throws QzyunException
     */
    public function client(?int $connectionId = null): QzyunClient
    {
        $connection = $this->resolve($connectionId);

        if (! $connection->access_token) {
            if (! $connection->password) {
                throw new QzyunException('该连接没有可用的登录凭据，请先在账号管理中重新填写密码');
            }

            $error = $this->loginQuietly($connection);
            if ($error) {
                throw new QzyunException($error);
            }

            $connection->refresh();
        }

        return QzyunClient::forConnection($connection);
    }

    /**
     * 解析连接：指定 ID 优先，否则取排序最前的启用连接。
     *
     * @throws QzyunException
     */
    public function resolve(?int $connectionId = null): Connection
    {
        if ($connectionId) {
            return $this->findOrFailForAdmin($connectionId);
        }

        $connection = Connection::query()->enabled()->orderBy('sort')->orderBy('id')->first();

        if (! $connection) {
            throw new QzyunException('尚未配置云盘账号，请先在「账号管理」中添加');
        }

        return $connection;
    }

    protected function siteTitle(QzyunClient $client): string
    {
        try {
            return (string) ($client->siteBasic()['title'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }
}
