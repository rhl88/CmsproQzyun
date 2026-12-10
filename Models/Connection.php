<?php

namespace App\Apps\CmsproQzyun\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Crypt;

/**
 * 云盘账号连接。
 *
 * 凭据口径：登录密码与刷新令牌使用 Laravel Crypt（AES-256-CBC + APP_KEY）加密存储；
 * APP_KEY 变更后密文无法解密，读取访问器原样返回并由调用方提示「请重新填写密码」，
 * 不会让整个列表报错（与开发文档第八章「敏感数据加密存储规范」一致）。
 */
class Connection extends BaseModel
{
    protected $table = 'app_cmspro_qzyun_connections';

    public const CREATED_AT = 'create_time';

    public const UPDATED_AT = 'update_time';

    protected $fillable = [
        'name',
        'base_url',
        'email',
        'password',
        'root_uri',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'last_login_at',
        'last_error',
        'status',
        'sort',
        'remark',
    ];

    protected $hidden = [
        'password',
        'access_token',
        'refresh_token',
    ];

    protected $casts = [
        'status' => 'integer',
        'sort' => 'integer',
        'token_expires_at' => 'datetime:Y-m-d H:i:s',
        'last_login_at' => 'datetime:Y-m-d H:i:s',
        'create_time' => 'datetime:Y-m-d H:i:s',
        'update_time' => 'datetime:Y-m-d H:i:s',
    ];

    public function setPasswordAttribute(?string $value): void
    {
        $this->attributes['password'] = filled($value) ? Crypt::encryptString($value) : null;
    }

    /**
     * 解不开时返回空串，由控制器提示重新填写密码，避免列表 500。
     */
    public function getPasswordAttribute(?string $value): string
    {
        if (! filled($value)) {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return '';
        }
    }

    public function setRefreshTokenAttribute(?string $value): void
    {
        $this->attributes['refresh_token'] = filled($value) ? Crypt::encryptString($value) : null;
    }

    public function getRefreshTokenAttribute(?string $value): string
    {
        if (! filled($value)) {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return '';
        }
    }

    public function scopeEnabled($query)
    {
        return $query->where('status', 1);
    }

    /**
     * 安全输出：不含密码与令牌。
     */
    public function toSafeArray(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'base_url' => $this->base_url,
            'email' => $this->email,
            'root_uri' => $this->root_uri,
            'status' => (int) $this->status,
            'sort' => (int) $this->sort,
            'remark' => $this->remark,
            'has_password' => filled($this->attributes['password'] ?? null),
            'has_token' => filled($this->attributes['access_token'] ?? null),
            'last_login_at' => $this->last_login_at?->format('Y-m-d H:i:s'),
            'last_error' => $this->last_error,
            'create_time' => $this->create_time?->format('Y-m-d H:i:s'),
            'update_time' => $this->update_time?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * 编辑表单输出：含解密后的密码，供后台弹窗回填。
     * 仅限已完成 auth:admin + cmspro.qzyun.connection 校验的单条详情接口调用。
     */
    public function toEditArray(): array
    {
        return $this->toSafeArray() + [
            'password' => $this->password,
        ];
    }

    /**
     * 列表输出：密码做掩码，避免整表账号口令一次性下发；编辑时再按单条详情取明文。
     */
    public function toListArray(): array
    {
        return $this->toSafeArray() + [
            'password' => filled($this->attributes['password'] ?? null) ? '••••••' : '',
        ];
    }
}
