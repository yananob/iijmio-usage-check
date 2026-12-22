<?php declare(strict_types=1);

namespace Tests;

use App\Controllers\ConfigController;
use App\Services\MockConfigService;
use App\Services\ConfigServiceTrait;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ConfigControllerTest extends TestCase
{
    public function testHandleGetRequestMainMock(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1']);
        $controller = new ConfigController();
        $html = $controller->handle($request);

        $this->assertStringContainsString('<title>IIJmio Usage Checker - メイン</title>', $html);
        $this->assertStringContainsString('全体使用量 ＆ 月末着地点予測', $html);
        $this->assertStringContainsString('LINE通知レポートの内容', $html);
        $this->assertStringContainsString('id="updated-at"', $html);
        $this->assertStringContainsString('実績 / 月末予測', $html);
        $this->assertStringContainsString('id="card-estimate-usage"', $html);
        $this->assertStringContainsString('<th scope="row" class="px-3.5 py-2.5 text-left">合計</th>', $html);
        foreach (['current-usage', 'daily-usage', 'avg-daily-usage', 'estimated-usage', 'plan-data'] as $column) {
            $this->assertStringContainsString('id="total-' . $column . '"', $html);
        }
    }

    public function testHandleGetRequestConfigMock(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1', 'page' => 'config']);
        $controller = new ConfigController();
        $html = $controller->handle($request);

        $this->assertStringContainsString('<title>IIJmio Usage Checker Config</title>', $html);
        $this->assertStringContainsString('MA1234567', $html);
        $this->assertStringContainsString('Alice', $html);
        // Verify plan options include 2, 5, 10, 15, 25, 35, 45, 55 GB
        foreach ([2, 5, 10, 15, 25, 35, 45, 55] as $capacity) {
            $this->assertStringContainsString('<option value="' . $capacity . '"', $html);
            $this->assertStringContainsString($capacity . ' GB', $html);
        }
    }

    public function testHandleGetRequestDailyMock(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1', 'page' => 'daily']);
        $controller = new ConfigController();
        $html = $controller->handle($request);

        $this->assertStringContainsString('<title>IIJmio Usage Checker - 日別グラフ</title>', $html);
        $this->assertStringContainsString('月別画面へ', $html);
    }

    public function testHandleGetRequestMonthlyMock(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1', 'page' => 'monthly']);
        $controller = new ConfigController();
        $html = $controller->handle($request);

        $this->assertStringContainsString('<title>IIJmio Usage Checker - 月別グラフ</title>', $html);
        $this->assertStringContainsString('日別画面へ', $html);
    }

    public function testHandleApiUsageMock(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1', 'action' => 'api_usage']);
        $controller = new ConfigController();
        $json = $controller->handle($request);

        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertEquals(15.0, $data['planDataVolume']);
        $this->assertEquals(6.6, $data['thisMonthTotalUsage']);
        $this->assertSame('2025-02-15 12:00:00', $data['updatedAt']);
        $this->assertStringContainsString('[INFO] Mobile usage report', $data['message']);
    }

    public function testHandleApiUsageMockWithRefresh(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1', 'action' => 'api_usage', 'refresh' => '1']);
        $controller = new ConfigController();
        $json = $controller->handle($request);

        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertEquals(15.0, $data['planDataVolume']);
        $this->assertEquals(6.6, $data['thisMonthTotalUsage']);
        $this->assertSame('2025-02-15 12:00:00', $data['updatedAt']);
    }

    public function testHistoryTotalsExcludeUpdatedAt(): void
    {
        $service = new class {
            use ConfigServiceTrait {
                processHistory as public;
            }
        };
        $history = [
            '2025-02-14' => ['user' => 1.0, 'coupon' => 8.0, 'updatedAt' => '2025-02-14 09:00:00'],
            '2025-02-15' => ['user' => 1.5, 'coupon' => 7.5, 'updatedAt' => '2025-02-15 09:00:00'],
        ];

        $result = $service->processHistory($history, ['user' => '利用者']);

        $this->assertSame(0.5, $result['daily'][1]['total']);
        $this->assertSame(1.5, $result['daily'][1]['cumulativeTotal']);
        $this->assertSame(['user' => 1.5], $result['monthly'][0]['usages']);
        $this->assertSame(1.5, $result['monthly'][0]['total']);
    }

    public function testHandleApiHistoryMock(): void
    {
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1', 'action' => 'api_history']);
        $controller = new ConfigController();
        $json = $controller->handle($request);

        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('users', $data);
        $this->assertArrayHasKey('daily', $data);
        $this->assertArrayHasKey('monthly', $data);
        $this->assertArrayHasKey('planDataVolume', $data);
        $this->assertEquals(15.0, $data['planDataVolume']);
        $this->assertSame('Alice', $data['users']['hdo11111111']);

        $firstDaily = $data['daily'][0];
        $this->assertArrayHasKey('cumulativeUsages', $firstDaily);
        $this->assertArrayHasKey('cumulativeTotal', $firstDaily);
        $this->assertArrayHasKey('estimateUsage', $firstDaily);
    }

    public function testHandlePostSaveMock(): void
    {
        $request = (new ServerRequest('POST', '/'))
            ->withQueryParams(['mock' => '1', 'page' => 'config'])
            ->withParsedBody([
                'action' => 'save',
                'iijmio' => [
                    'mio_id' => 'MA9999999',
                    'password' => 'newpassword',
                    'users' => [
                        ['code' => 'hdo123', 'name' => 'Charlie', 'plan_data_volume' => '10']
                    ]
                ],
                'alert' => [
                    'bot' => 'TestBot',
                    'target' => 'TestTarget',
                    'send_usage_each_n_days' => '2'
                ]
            ]);

        $controller = new ConfigController();
        $html = $controller->handle($request);

        $this->assertStringContainsString('Config updated successfully. (Mock Save)', $html);
        $this->assertStringContainsString('MA9999999', $html);
        $this->assertStringContainsString('Charlie', $html);
    }

    public function testHandlePostPreviewMock(): void
    {
        $request = (new ServerRequest('POST', '/'))
            ->withQueryParams(['mock' => '1', 'page' => 'config'])
            ->withParsedBody([
                'action' => 'preview',
                'iijmio' => [
                    'mio_id' => 'MA1234567',
                    'password' => 'secret',
                    'users' => [
                        ['code' => 'hdo11111111', 'name' => 'Alice', 'plan_data_volume' => '5']
                    ]
                ],
                'alert' => [
                    'bot' => 'MyLineBot',
                    'target' => 'MyGroup',
                    'send_usage_each_n_days' => '3'
                ]
            ]);

        $controller = new ConfigController();
        $html = $controller->handle($request);

        $this->assertStringContainsString('[IIJmioデータ利用状況]', $html);
    }

    public function testMockConfigServiceParseConfigFromParams(): void
    {
        $service = new MockConfigService();
        $parsed = $service->parseConfigFromParams([
            'iijmio' => [
                'mio_id' => 'MA5555555',
                'password' => 'pass123',
                'users' => [
                    ['code' => 'hdo111', 'name' => 'User1', 'plan_data_volume' => '2'],
                    ['code' => '', 'name' => 'InvalidUser'], // should be skipped
                ]
            ],
            'alert' => [
                'bot' => 'Bot1',
                'target' => 'Target1',
                'send_usage_each_n_days' => '5'
            ]
        ]);

        $expected = [
            'iijmio' => [
                'mio_id' => 'MA5555555',
                'password' => 'pass123',
                'users' => [
                    'hdo111' => [
                        'name' => 'User1',
                        'plan_data_volume' => 2.0
                    ]
                ]
            ],
            'alert' => [
                'bot' => 'Bot1',
                'target' => 'Target1',
                'send_usage_each_n_days' => 5,
                'web_url' => ''
            ]
        ];

        $this->assertSame($expected, $parsed);
    }

    public function testMockConfigServiceParseConfigFromParamsWithNegativeAndInvalidVolume(): void
    {
        $service = new MockConfigService();
        $parsed = $service->parseConfigFromParams([
            'iijmio' => [
                'mio_id' => 'MA5555555',
                'password' => 'pass123',
                'users' => [
                    ['code' => 'hdo111', 'name' => 'User1', 'plan_data_volume' => '-5'],
                    ['code' => 'hdo222', 'name' => 'User2', 'plan_data_volume' => 'invalid'],
                ]
            ],
            'alert' => []
        ]);

        $this->assertSame(0.0, $parsed['iijmio']['users']['hdo111']['plan_data_volume']);
        $this->assertSame(0.0, $parsed['iijmio']['users']['hdo222']['plan_data_volume']);
    }

    public function testFirestoreConfigServiceProcessHistoryIgnoresCouponKey(): void
    {
        $service = new \App\Services\FirestoreConfigService('test_collection');
        $rawHistory = [
            '2025-02-15' => [
                'hdo11111111' => 2.1,
                'hdo22222222' => 4.5,
                'coupon' => 8.4,
            ]
        ];
        $userNames = [
            'hdo11111111' => 'Alice',
            'hdo22222222' => 'Bob',
        ];

        $result = \App\Utils\Test::invokePrivateMethod($service, 'processHistory', $rawHistory, $userNames);

        $this->assertCount(1, $result['daily']);
        $dailyEntry = $result['daily'][0];
        $this->assertArrayHasKey('hdo11111111', $dailyEntry['usages']);
        $this->assertArrayHasKey('hdo22222222', $dailyEntry['usages']);
        $this->assertArrayNotHasKey('coupon', $dailyEntry['usages']);
        $this->assertSame(6.6, $dailyEntry['total']);
    }

    public function testConfigControllerWithInjectedService(): void
    {
        $mockService = new MockConfigService();
        $controller = new ConfigController($mockService);
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['page' => 'config']);
        $html = $controller->handle($request);

        $this->assertStringContainsString('<title>IIJmio Usage Checker Config</title>', $html);
        $this->assertStringContainsString('MA1234567', $html);
    }

    public function testPwaAssetRoutes(): void
    {
        $controller = new ConfigController();

        // Manifest
        $request = new ServerRequest('GET', '/manifest.json');
        $content = $controller->handle($request);
        $manifest = json_decode($content, true);
        $this->assertIsArray($manifest);
        $this->assertSame('IIJmio Usage Checker', $manifest['name']);
        $this->assertSame('standalone', $manifest['display']);

        // Service Worker
        $request = new ServerRequest('GET', '/sw.js');
        $swContent = $controller->handle($request);
        $this->assertStringContainsString('CACHE_NAME', $swContent);

        // Icon SVG
        $request = new ServerRequest('GET', '/icon.svg');
        $svgContent = $controller->handle($request);
        $this->assertStringContainsString('<svg', $svgContent);

        // Icon PNG (192 and 512)
        $request = new ServerRequest('GET', '/icon-192.png');
        $pngContent192 = $controller->handle($request);
        $this->assertNotEmpty($pngContent192);

        $request = new ServerRequest('GET', '/icon-512.png');
        $pngContent512 = $controller->handle($request);
        $this->assertNotEmpty($pngContent512);
    }

    public function testViewsIncludePwaHead(): void
    {
        $controller = new ConfigController();
        $request = (new ServerRequest('GET', '/'))->withQueryParams(['mock' => '1']);
        $html = $controller->handle($request);

        $this->assertStringContainsString('<link rel="manifest" href="manifest.json">', $html);
        $this->assertStringContainsString('serviceWorker', $html);
    }
}
