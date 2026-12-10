<?php

namespace App\Apps\CmsproQzyun\Services;

use App\Apps\CmsproQzyun\Models\Setting;

/**
 * 应用设置读写：数据库优先，未保存时回落到 Config/qzyun.php 默认值。
 */
class SettingService
{
    /** 允许保存的键与类型转换 */
    public const KEYS = [
        'client_chunk_mb' => 'int',
        'max_upload_mb' => 'int',
        'default_view' => 'string',
        'page_size' => 'int',
        'show_thumbnail' => 'bool',
    ];

    /**
     * 全部设置（含默认值）。
     */
    public function all(): array
    {
        $stored = Setting::query()->pluck('value', 'key')->all();
        $defaults = [
            'client_chunk_mb' => (int) config('apps.cmspro.qzyun.client_chunk_mb', 4),
            'max_upload_mb' => (int) config('apps.cmspro.qzyun.max_upload_mb', 10240),
            'default_view' => (string) config('apps.cmspro.qzyun.default_view', 'list'),
            'page_size' => (int) config('apps.cmspro.qzyun.page_size', 100),
            'show_thumbnail' => (bool) config('apps.cmspro.qzyun.show_thumbnail', true),
        ];

        foreach (self::KEYS as $key => $type) {
            if (! array_key_exists($key, $stored)) {
                continue;
            }

            $defaults[$key] = match ($type) {
                'int' => (int) $stored[$key],
                'bool' => (bool) ((int) $stored[$key]),
                default => (string) $stored[$key],
            };
        }

        return $defaults;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    /**
     * 保存设置（只接受白名单键）。
     */
    public function save(array $input): array
    {
        foreach (self::KEYS as $key => $type) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            $value = $input[$key];

            $normalized = match ($type) {
                'int' => (string) max(0, (int) $value),
                'bool' => ((bool) $value) ? '1' : '0',
                default => (string) $value,
            };

            Setting::query()->updateOrCreate(['key' => $key], ['value' => $normalized]);
        }

        return $this->all();
    }
}
