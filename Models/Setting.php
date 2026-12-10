<?php

namespace App\Apps\CmsproQzyun\Models;

use App\Models\BaseModel;

/**
 * 应用设置键值表。
 *
 * 字段名使用 item_key，避免与 MySQL 保留字 key 冲突。
 */
class Setting extends BaseModel
{
    protected $table = 'app_cmspro_qzyun_settings';

    public const CREATED_AT = 'create_time';

    public const UPDATED_AT = 'update_time';

    protected $fillable = [
        'item_key',
        'value',
        'status',
    ];

    protected $casts = [
        'status' => 'integer',
        'create_time' => 'datetime:Y-m-d H:i:s',
        'update_time' => 'datetime:Y-m-d H:i:s',
    ];
}
