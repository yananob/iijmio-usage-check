<?php declare(strict_types=1);

use App\Consts;
use App\IijmioUsage;
use App\IijmioUsageCrawler;
use App\Utils\Test;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class IijmioUsageCrawlerTest extends TestCase
{
    private object $config;

    protected function setUp(): void
    {
        parent::setUp();
        $content = file_get_contents(__DIR__ . '/config.json.test');
        self::assertNotFalse($content);
        $this->config = json_decode($content)->iijmio;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testParseMonthlyUsagePage(): void
    {
        $content = file_get_contents(__DIR__ . '/data/monthly_usage.html');
        self::assertNotFalse($content);
        $crawler = new IijmioUsageCrawler($this->config);
        $result = Test::invokePrivateMethod($crawler, 'parseMonthlyUsagePage', $content);

        self::assertSame(['hdo12345678' => 5.3, 'hdo22345678' => 1.64], $result);
    }

    public function testParseDailyUsagePage(): void
    {
        $content = file_get_contents(__DIR__ . '/data/daily_usage.html');
        self::assertNotFalse($content);
        $crawler = new IijmioUsageCrawler($this->config);
        $result = Test::invokePrivateMethod($crawler, 'parseDailyUsagePage', $content);

        self::assertSame(['hdo12345678' => 0.189, 'hdo22345678' => 0.008], $result);
        self::assertSame(['hdo12345678' => 5.0, 'hdo22345678' => 5.0], $crawler->getPlanDataVolumeUpdates());

        unset($this->config->users->hdo22345678);
        self::assertSame(['hdo12345678' => 5.0], $crawler->getPlanDataVolumeUpdates());
    }

    public function testCrawlFeedsPlanUpdatesPredictionAndFormattedResults(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-01 12:00:00', timezone: Consts::TIMEZONE));
        $monthly = file_get_contents(__DIR__ . '/data/monthly_usage.html');
        $daily = file_get_contents(__DIR__ . '/data/daily_usage.html');
        self::assertNotFalse($monthly);
        self::assertNotFalse($daily);
        $responses = [];
        for ($i = 0; $i < 2; $i++) {
            $responses[] = new Response(200, [], 'member');
            $responses[] = new Response(200, [], '{}');
            $responses[] = new Response(200, [], '{"serviceInfoList":[{"couponData":[{"month":"202410","couponValue":3.0},{"month":"202411","couponValue":5.0}]}]}');
            $responses[] = new Response(200, [], $monthly);
            $responses[] = new Response(200, [], $daily);
        }
        $requests = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($requests));
        $client = new Client(['base_uri' => 'https://www.iijmio.jp/', 'handler' => $stack]);
        $crawler = new IijmioUsageCrawler($this->config, client: $client);
        $usage = new IijmioUsage(
            $this->config,
            sendEachNDays: 0,
            history: ['2024-11-01' => ['hdo12345678' => 5.3, 'hdo22345678' => 1.64]],
            crawler: $crawler
        );

        [$isSend, $message, $monthlyUsages, $remaining] = $usage->getStats();
        self::assertTrue($isSend);
        self::assertSame(['hdo12345678' => 5.3, 'hdo22345678' => 1.64], $monthlyUsages);
        self::assertSame(8.0, $remaining);
        self::assertSame(['hdo12345678' => 5.0, 'hdo22345678' => 5.0], $usage->getPlanDataVolumeUpdates());
        self::assertStringContainsString("Plan: 10.0GB\nLeft: 8.0GB", $message);
        self::assertStringContainsString('EoM: 16.6GB', $message);
        self::assertStringContainsString('user1: 5.3GB  (+0.2)', $message);

        $summary = $usage->getDetailedStats();
        self::assertSame($message, $summary['message']);
        self::assertSame($isSend, $summary['isSend']);
        self::assertSame(10.0, $summary['planDataVolume']);
        self::assertSame(5.0, $summary['users'][0]['planDataVolume']);
        self::assertSame(16.6, $summary['estimateUsage']);
        [$estimate] = $usage->estimateThisMonthUsage($monthlyUsages, '2024-11-01');
        self::assertSame(16.6, $estimate);
        $historySummary = $usage->getDetailedStatsFromHistory();
        self::assertSame(10.0, $historySummary['planDataVolume']);
        self::assertSame(3.06, $historySummary['totalRemainingDataVolume']);
        self::assertSame(10, count($requests));
        self::assertSame(
            ['/member/', '/api/member/login', '/api/member/top', '/service/setup/hdc/viewmonthlydata/', '/service/setup/hdc/viewdailydata/'],
            array_map(static fn ($entry) => $entry['request']->getUri()->getPath(), array_slice($requests, 0, 5))
        );
    }
}
