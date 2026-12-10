<?php

namespace App\Apps\CmsproQzyun\Services;

use App\Apps\CmsproQzyun\Models\Setting;

/**
 * 应用设置读写：数据库优先，未保存时回落到 Config/qzyun.php 默认值。
 *
 * 默认值直接 require 配置数组，不经过 config()：应用配置项不参与框架配置缓存，
 * 避免配置缓存未刷新时读到旧值（性能维度 P10 / 常见问题第 11 章）。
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
     * 配置文件里的兜底默认值（含接口超时等基础设施参数）。
     */
    public static function defaults(): array
    {
        static $defaults = null;

        return $defaults ??= require dirname(__DIR__).'/Config/qzyun.php';
    }

    /**
     * 全部设置（含默认值）。
     */
    public function all(): array
    {
        $stored = Setting::query()->pluck('value', 'item_key')->all();
        $defaults = [];

        foreach (self::KEYS as $key => $type) {
            $defaults[$key] = self::cast($type, self::defaults()[$key] ?? null);
        }

        foreach (self::KEYS as $key => $type) {
            if (! array_key_exists($key, $stored)) {
                continue;
            }

            $defaults[$key] = self::cast($type, $stored[$key]);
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

            $normalized = match ($type) {
                'int' => (string) max(0, (int) $input[$key]),
                'bool' => ((bool) $input[$key]) ? '1' : '0',
                default => (string) $input[$key],
            };

            Setting::query()->updateOrCreate(
                ['item_key' => $key],
                ['value' => $normalized, 'status' => 1]
            );
        }

        return $this->all();
    }

    protected static function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'bool' => (bool) ((int) $value),
            default => (string) $value,
        };
    }
}
