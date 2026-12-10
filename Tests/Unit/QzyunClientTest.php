<?php

namespace App\Apps\CmsproQzyun\Tests\Unit;

use App\Apps\CmsproQzyun\Services\QzyunClient;
use App\Apps\CmsproQzyun\Services\QzyunException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 云盘接口客户端：登录、令牌刷新、错误码翻译与目录分页。
 */
class QzyunClientTest extends TestCase
{
    protected function makeClient(?string $accessToken = null, ?string $refreshToken = null, $expiresAt = null): QzyunClient
    {
        return new QzyunClient(
            baseUrl: 'https://pan.qzyun.net',
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: $expiresAt,
            timeout: 5,
            transferTimeout: 10,
        );
    }

    public function test_登录成功保存访问令牌与刷新令牌(): void
    {
        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token' => Http::response([
                'code' => 0,
                'msg' => '',
                'data' => [
                    'user' => ['id' => 'M1VcV', 'nickname' => '全栈用户'],
                    'token' => [
                        'access_token' => 'at-123',
                        'refresh_token' => 'rt-456',
                        'access_expires' => now()->addHours(2)->format('Y-m-d H:i:s'),
                    ],
                ],
            ]),
        ]);

        $client = $this->makeClient();
        $result = $client->login('tester@example.com', 'secret');

        $this->assertSame('at-123', $client->accessToken());
        $this->assertSame('M1VcV', $result['user']['id']);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://pan.qzyun.net/api/v4/session/token'
                && $request['email'] === 'tester@example.com'
                && $request['password'] === 'secret';
        });
    }

    public function test_密码错误抛出业务码并翻译为中文提示(): void
    {
        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token' => Http::response([
                'code' => 40069,
                'msg' => 'Incorrect password',
            ], 200),
        ]);

        $client = $this->makeClient();

        try {
            $client->login('tester@example.com', 'wrong');
            $this->fail('密码错误应抛出异常');
        } catch (QzyunException $e) {
            $this->assertSame(40069, $e->bizCode());
            $this->assertSame('账号或密码错误', $e->getMessage());
            $this->assertTrue($e->isCredentialInvalid() || $e->bizCode() === 40069);
        }
    }

    public function test_邮箱或密码错误码40080同样翻译为中文提示(): void
    {
        Http::fake([
            'https://pan.cdn.ad/api/v4/session/token' => Http::response([
                'code' => 40080,
                'msg' => 'Incorrect password or email address',
            ], 200),
        ]);

        $client = new QzyunClient(baseUrl: 'https://pan.cdn.ad', timeout: 5, transferTimeout: 10);

        try {
            $client->login('nobody@example.com', '123456');
            $this->fail('凭据错误应抛出异常');
        } catch (QzyunException $e) {
            $this->assertSame(40080, $e->bizCode());
            $this->assertSame('账号或密码错误', $e->getMessage());
        }
    }

    public function test_令牌临期时先刷新再请求(): void
    {
        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token/refresh' => Http::response([
                'code' => 0,
                'data' => [
                    'access_token' => 'fresh-token',
                    'refresh_token' => 'fresh-refresh',
                    'access_expires' => now()->addHours(2)->format('Y-m-d H:i:s'),
                ],
            ]),
            'https://pan.qzyun.net/api/v4/user/capacity*' => Http::response([
                'code' => 0,
                'data' => ['total' => 1099511627776, 'used' => 13421772800],
            ]),
        ]);

        $client = $this->makeClient('expiring-token', 'refresh-1', now()->subMinute());
        $data = $client->capacity();

        $this->assertSame(1099511627776, $data['total']);
        $this->assertSame('fresh-token', $client->accessToken());
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/user/capacity')
                && $request->hasHeader('Authorization', 'Bearer fresh-token');
        });
    }

    public function test_接口返回凭据无效时刷新令牌并重试一次(): void
    {
        Http::fake([
            'https://pan.qzyun.net/api/v4/session/token/refresh' => Http::response([
                'code' => 0,
                'data' => [
                    'access_token' => 'retry-token',
                    'refresh_token' => 'retry-refresh',
                    'access_expires' => now()->addHours(2)->format('Y-m-d H:i:s'),
                ],
            ]),
            'https://pan.qzyun.net/api/v4/file*' => Http::sequence()
                ->push(['code' => 40020, 'msg' => 'Credential invalid'], 200)
                ->push(['code' => 0, 'data' => ['files' => [['name' => '报告.pdf', 'type' => 0]], 'parent' => null]], 200),
        ]);

        $client = $this->makeClient('stale-token', 'refresh-2');
        $listing = $client->listFiles('cloudreve://my');

        $this->assertCount(1, $listing['files']);
        $this->assertSame('报告.pdf', $listing['files'][0]['name']);
        Http::assertSentCount(3);
    }

    public function test_目录分页自动跟随游标合并结果(): void
    {
        Http::fake([
            'https://pan.qzyun.net/api/v4/file*' => Http::sequence()
                ->push([
                    'code' => 0,
                    'data' => [
                        'files' => [['name' => 'a.txt', 'type' => 0]],
                        'props' => ['max_page_size' => 2000],
                        'storage_policy' => ['id' => 'QJcj'],
                        'pagination' => ['next_page_token' => 'cursor-2'],
                    ],
                ], 200)
                ->push([
                    'code' => 0,
                    'data' => [
                        'files' => [['name' => 'b.txt', 'type' => 0]],
                        'pagination' => ['next_page_token' => null],
                    ],
                ], 200),
        ]);

        $listing = $this->makeClient('token')->listFiles('cloudreve://my', 100);

        $this->assertSame(['a.txt', 'b.txt'], array_column($listing['files'], 'name'));
        $this->assertSame('QJcj', $listing['storage_policy']['id']);
        Http::assertSentCount(2);
    }

    public function test_子节点路径对中文与空格做编码(): void
    {
        $this->assertSame(
            'cloudreve://my/%E6%8A%A5%E5%91%8A%20v2.pdf',
            QzyunClient::childUri('cloudreve://my', '报告 v2.pdf')
        );
        $this->assertSame(
            'cloudreve://my/docs/%E5%AD%90%E7%9B%AE%E5%BD%95',
            QzyunClient::childUri('cloudreve://my/docs', '子目录')
        );
    }
}
