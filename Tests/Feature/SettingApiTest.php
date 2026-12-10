<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Models\Setting;
use App\Apps\CmsproQzyun\Tests\QzyunTestCase;

/**
 * 应用设置：保存、读取与参数校验。
 */
class SettingApiTest extends QzyunTestCase
{
    public function test_保存设置后可读回(): void
    {
        $this->actingAdmin();

        $save = $this->putJson('/api/admin/cmspro/qzyun/settings', [
            'client_chunk_mb' => 8,
            'max_upload_mb' => 2048,
            'default_view' => 'grid',
            'page_size' => 200,
            'show_thumbnail' => 0,
        ]);

        $save->assertOk()->assertJsonPath('code', 0);
        $this->assertSame('grid', Setting::query()->where('item_key', 'default_view')->value('value'));
        $this->assertSame('0', Setting::query()->where('item_key', 'show_thumbnail')->value('value'));

        $read = $this->getJson('/api/admin/cmspro/qzyun/settings');
        $read->assertOk()->assertJsonPath('code', 0);
        $this->assertSame(8, $read->json('data.client_chunk_mb'));
        $this->assertSame(2048, $read->json('data.max_upload_mb'));
        $this->assertSame(200, $read->json('data.page_size'));
        $this->assertFalse($read->json('data.show_thumbnail'));
    }

    public function test_超出范围的每页条数被拒绝(): void
    {
        $this->actingAdmin();

        $response = $this->putJson('/api/admin/cmspro/qzyun/settings', [
            'client_chunk_mb' => 4,
            'max_upload_mb' => 10240,
            'default_view' => 'list',
            'page_size' => 5,
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, Setting::query()->count());
    }

    public function test_其他方法访问设置接口返回json错误而不是500页面(): void
    {
        $this->actingAdmin();

        foreach (['post', 'patch'] as $method) {
            $response = $this->json($method, '/api/admin/cmspro/qzyun/settings', [
                'client_chunk_mb' => 4,
            ]);

            $response->assertOk();
            $this->assertSame(40001, $response->json('code'), $method.' 应返回 40001');
            $this->assertNotEmpty($response->json('message'));
            $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        }

        $this->assertSame(0, Setting::query()->count());
    }

    public function test_未登录访问设置接口返回401(): void
    {
        $this->getJson('/api/admin/cmspro/qzyun/settings')->assertStatus(401);
    }
}
