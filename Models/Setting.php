<?php

namespace App\Apps\CmsproQzyun\Models;

use App\Models\BaseModel;

/**
 * 应用设置键值表。
 */
class Setting extends BaseModel
{
    protected $table = 'app_cmspro_qzyun_settings';

    public const CREATED_AT = 'create_time';

    public const UPDATED_AT = 'update_time';

    protected $fillable = [
        'key',
        'value',
    ];
}
