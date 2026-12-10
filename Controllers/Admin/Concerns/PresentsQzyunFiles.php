<?php

namespace App\Apps\CmsproQzyun\Controllers\Admin\Concerns;

use App\Apps\CmsproQzyun\Services\QzyunClient;

/**
 * 云盘文件展示口径：把 Cloudreve v4 的文件对象转成后台统一结构。
 *
 * 文件管理页与上传接口共用，避免两处各写一份字段映射导致展示不一致。
 */
trait PresentsQzyunFiles
{
    protected const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'ico', 'avif'];

    protected const VIDEO_EXT = ['mp4', 'webm', 'mkv', 'mov', 'm4v', 'avi', 'flv', 'ts'];

    protected const AUDIO_EXT = ['mp3', 'wav', 'flac', 'aac', 'ogg', 'm4a', 'wma'];

    protected const TEXT_EXT = ['txt', 'md', 'json', 'xml', 'csv', 'log', 'ini', 'yml', 'yaml', 'php', 'js', 'css', 'html', 'htm', 'sql', 'conf'];

    protected function normalizeFile(?array $file): ?array
    {
        if (! $file) {
            return null;
        }

        $metadata = is_array($file['metadata'] ?? null) ? $file['metadata'] : [];
        $name = (string) ($file['name'] ?? '');

        return [
            'id' => (string) ($file['id'] ?? ''),
            'name' => $name,
            'uri' => (string) ($file['path'] ?? ''),
            'is_dir' => ((int) ($file['type'] ?? 0)) === 1,
            'size' => (int) ($file['size'] ?? 0),
            'created_at' => $this->timeText(isset($file['created_at']) ? (string) $file['created_at'] : null),
            'updated_at' => $this->timeText(isset($file['updated_at']) ? (string) $file['updated_at'] : null),
            'metadata' => $metadata,
            'uploading' => isset($metadata['sys:upload_session_id']),
            'owned' => (bool) ($file['owned'] ?? true),
            'capability' => (string) ($file['capability'] ?? ''),
            'primary_entity' => (string) ($file['primary_entity'] ?? ''),
            'thumb' => ! array_key_exists('thumb:disabled', $metadata),
            'preview_kind' => $this->previewKind($name),
            'restore_uri' => (string) ($metadata['sys:restore_uri'] ?? ''),
        ];
    }

    protected function previewKind(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            in_array($ext, self::IMAGE_EXT, true) => 'image',
            in_array($ext, self::VIDEO_EXT, true) => 'video',
            in_array($ext, self::AUDIO_EXT, true) => 'audio',
            $ext === 'pdf' => 'pdf',
            in_array($ext, self::TEXT_EXT, true) => 'text',
            default => null,
        };
    }

    protected function capacityOf(QzyunClient $client): array
    {
        try {
            $capacity = $client->capacity();
        } catch (\Throwable) {
            return ['total' => 0, 'used' => 0, 'storage_pack_total' => 0, 'percent' => 0];
        }

        $total = (int) ($capacity['total'] ?? 0);
        $used = (int) ($capacity['used'] ?? 0);

        return [
            'total' => $total,
            'used' => $used,
            'storage_pack_total' => (int) ($capacity['storage_pack_total'] ?? 0),
            'percent' => $total > 0 ? round($used / $total * 100, 2) : 0,
        ];
    }
}
