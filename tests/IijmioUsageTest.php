<?php declare(strict_types=1);

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use App\Utils\Test;
use App\Consts;
use App\IijmioUsage;

final class IijmioUsageTest extends TestCase
{
    private object $config;

    public function setUp(): void
    {
        parent::setUp();
        $configPath = __DIR__ . "/config.json.test";
        $content = file_get_contents($configPath);
        if ($content === false) {
            throw new \RuntimeException("Test config not found: {$configPath}");
        }
        $this->config = (object)json_decode($content, false);
    }

    public function testParseMonthlyUsagePage(): void
    {
        $content = file_get_contents(__DIR__ . "/data/monthly_usage.html");
        $this->assertNotFalse($content);
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        $result = Test::invokePrivateMethod($iijmio, "parseMonthlyUsagePage", $content);

        $this->assertNotEmpty($result);
        $this->assertArrayHasKey("hdo12345678", $result);
        $this->assertSame(5.3, $result["hdo12345678"]);
        $this->assertSame(1.64, $result["hdo22345678"]);
    }

    public function testParseDailyUsagePage(): void
    {
        $content = file_get_contents(__DIR__ . "/data/daily_usage.html");
        $this->assertNotFalse($content);
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        $result = Test::invokePrivateMethod($iijmio, "parseDailyUsagePage", $content);

        $this->assertNotEmpty($result);
        $this->assertArrayHasKey("hdo12345678", $result);
        $this->assertSame(0.189, $result["hdo12345678"]);
        $this->assertSame(0.008, $result["hdo22345678"]);
        $this->assertSame([
            'hdo12345678' => 5.0,
            'hdo22345678' => 5.0,
        ], $iijmio->getPlanDataVolumeUpdates());
        $this->assertSame(5.0, Test::invokePrivateMethod($iijmio, 'getUserPlanDataVolume', 'hdo12345678'));
        $this->assertSame(5.0, Test::invokePrivateMethod($iijmio, 'getUserPlanDataVolume', 'hdo22345678'));
    }

    public function testJudgeResult(): void
    {
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio, sendEachNDays: 5, webUrl: $this->config->alert->web_url ?? null);

        // アラートなし（メール送信なし）
        Carbon::setTestNow(new Carbon('2024-11-11 12:00:00', timezone: Consts::TIMEZONE));
        [$isSendAlert, $message] = Test::invokePrivateMethod(
            $iijmio,
            "judgeResult",
            ["202411" => 0.5, "202412" => 6.0],
            ["hdo12345678" => 0.9, "hdo22345678" => 1.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2],
        );

        $this->assertFalse($isSendAlert);
        $expectedMessage = <<<EOT
[INFO] Mobile usage report

Usage:
  user1: 0.9GB  (+0.1)
  user2: 1.0GB  (+0.2)
  TOTAL: 1.9GB  (+0.3, 32%)

EoM: 5.2GB  (87%)
Plan: 6.0GB
Left: 6.5GB
残り消費予定: 3.3GB
過不足予定: 3.2GB

[予測根拠] (残り19日)
  user1: 0.1/日 0.6/週 → 2.5GB
  user2: 0.1/日 0.6/週 → 2.7GB
  TOTAL: 0.2/日 1.2/週 → 5.2GB

Web: https://example.com
EOT;
        $this->assertEquals($expectedMessage, $message);

        // アラートなし（定期メール送信あり）
        Carbon::setTestNow(new Carbon('2024-11-20 12:00:00', timezone: Consts::TIMEZONE));
        [$isSendAlert, $message] = Test::invokePrivateMethod(
            $iijmio,
            "judgeResult",
            ["202411" => 1.5, "202412" => 5.0],
            ["hdo12345678" => 0.9, "hdo22345678" => 1.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2],
        );
        $this->assertTrue($isSendAlert);
        $this->assertStringContainsString("残り消費予定: 1.0GB\n過不足予定: 5.5GB", $message);
        $this->assertStringContainsString("[予測根拠] (残り10日)\n  user1: 0.0/日 0.3/週 → 1.4GB\n  user2: 0.1/日 0.4/週 → 1.5GB\n  TOTAL: 0.1/日 0.7/週 → 2.9GB\n\nWeb: https://example.com", $message);

        // 予測使用量が残容量の90%を超えていても、過不足予定が十分なら警告しない
        Carbon::setTestNow(new Carbon('2024-11-09 12:00:00', timezone: Consts::TIMEZONE));
        [$isSendAlert, $message] = Test::invokePrivateMethod(
            $iijmio,
            "judgeResult",
            ["202411" => 0.5, "202412" => 6.0],
            ["hdo12345678" => 0.9, "hdo22345678" => 1.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2],
        );

        $this->assertFalse($isSendAlert);
        $expectedMessage = <<<EOT
[INFO] Mobile usage report

Usage:
  user1: 0.9GB  (+0.1)
  user2: 1.0GB  (+0.2)
  TOTAL: 1.9GB  (+0.3, 32%)

EoM: 6.3GB  (105%)
Plan: 6.0GB
Left: 6.5GB
残り消費予定: 4.4GB
過不足予定: 2.1GB

[予測根拠] (残り21日)
  user1: 0.1/日 0.7/週 → 3.0GB
  user2: 0.1/日 0.8/週 → 3.3GB
  TOTAL: 0.2/日 1.5/週 → 6.3GB

Web: https://example.com
EOT;
        $this->assertEquals($expectedMessage, $message);

        // アラートあり（過不足予定がプラン容量の10%未満）
        Carbon::setTestNow(new Carbon('2024-11-11 12:00:00', timezone: Consts::TIMEZONE));
        [$isSendAlert, $message] = Test::invokePrivateMethod(
            $iijmio,
            "judgeResult",
            ["202411" => 0.5, "202412" => 3.3],
            ["hdo12345678" => 0.9, "hdo22345678" => 1.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2],
        );

        $this->assertTrue($isSendAlert);
        $expectedMessage = <<<EOT
[WARN] Mobile usage is not good

Usage:
  user1: 0.9GB  (+0.1)
  user2: 1.0GB  (+0.2)
  TOTAL: 1.9GB  (+0.3, 32%)

EoM: 5.2GB  (87%)
Plan: 6.0GB
Left: 3.8GB
残り消費予定: 3.3GB
過不足予定: 0.5GB

[予測根拠] (残り19日)
  user1: 0.1/日 0.6/週 → 2.5GB
  user2: 0.1/日 0.6/週 → 2.7GB
  TOTAL: 0.2/日 1.2/週 → 5.2GB

Web: https://example.com
EOT;
        $this->assertEquals($expectedMessage, $message);
    }

    public function testWarningThresholdUsesPlanVolumeAndIncludesCarryover(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-15 12:00:00', timezone: Consts::TIMEZONE));
        $this->config->iijmio->users->hdo12345678->plan_data_volume = 20.0;
        $this->config->iijmio->users->hdo22345678->plan_data_volume = 5.0;
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio, sendEachNDays: 5);

        foreach ([
            [2.4, true],
            [2.5, false],
            [5.3, false],
            [-0.5, true],
        ] as [$surplus, $isWarning]) {
            $summary = $iijmio->buildSummary(
                ["2024-11" => $surplus + 5.0, "2024-12" => 5.0],
                ["hdo12345678" => 5.0, "hdo22345678" => 5.0],
                ["hdo12345678" => 0.1, "hdo22345678" => 0.2],
            );

            $this->assertSame(25.0, $summary['planDataVolume']);
            $this->assertSame($surplus, $summary['shortageOrSurplus']);
            $this->assertSame(20.0, $summary['estimateUsage']);
            $this->assertTrue($summary['isSend']);
            $this->assertStringStartsWith($isWarning ? '[WARN]' : '[INFO]', $summary['message']);
        }
    }

    public function testWarningThresholdHandlesFractionalBoundary(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-30 12:00:00', timezone: Consts::TIMEZONE));
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio, sendEachNDays: 0);

        foreach ([[0.5999, true], [0.6, false], [0.6001, false]] as [$remaining, $isWarning]) {
            $summary = $iijmio->buildSummary(
                ["2024-11" => $remaining],
                ["hdo12345678" => 1.0, "hdo22345678" => 1.0],
                ["hdo12345678" => 0.0, "hdo22345678" => 0.0],
            );

            $this->assertSame($isWarning, $summary['isSend']);
            $this->assertStringStartsWith($isWarning ? '[WARN]' : '[INFO]', $summary['message']);
        }
    }

    public function testEstimateThisMonthUsage(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-10 12:00:00', timezone: Consts::TIMEZONE));

        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        [$result, $details] = Test::invokePrivateMethod(
            $iijmio,
            "estimateThisMonthUsage",
            ["hdo12345678" => 1.1, "hdo22345678" => 2.2]
        );

        $this->assertSame(9.9, $result);
        $this->assertCount(2, $details);
        $this->assertSame('blended', $details['hdo12345678']['type']);
        $this->assertSame(10, $details['hdo12345678']['currentDay']);
        $this->assertSame(1.1, $details['hdo12345678']['currentUsage']);
        $this->assertSame(0.11, $details['hdo12345678']['avgConsumptionPerDay']);
        $this->assertSame(20, $details['hdo12345678']['remainingDays']);
    }

    public function testEstimateThisMonthUsageWithHistory(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-10 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-06" => [
                "hdo12345678" => 0.7,
                "hdo22345678" => 1.8
            ],
            "2024-10-31" => [
                "hdo12345678" => 0.5,
                "hdo22345678" => 1.5
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        [$result, $details] = Test::invokePrivateMethod(
            $iijmio,
            "estimateThisMonthUsage",
            ["hdo12345678" => 1.1, "hdo22345678" => 2.2]
        );

        $this->assertSame(8.6, $result);
        $this->assertSame('blended', $details['hdo12345678']['type']);
        $this->assertSame('11/06', $details['hdo12345678']['pastDate']);
        $this->assertSame(4, $details['hdo12345678']['dayDiff']);
        $this->assertSame(0.105, $details['hdo12345678']['avgConsumptionPerDay']);
        $this->assertSame(20, $details['hdo12345678']['remainingDays']);
    }

    public function testEstimateThisMonthUsageWithNegativeConsumptionHistory(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-10 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-06" => [
                "hdo12345678" => 1.5,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        [$result, $details] = Test::invokePrivateMethod(
            $iijmio,
            "estimateThisMonthUsage",
            ["hdo12345678" => 1.1, "hdo22345678" => 2.2]
        );

        $this->assertSame(8.8, $result);
        $this->assertSame('blended', $details['hdo12345678']['type']);
        $this->assertSame(0.055, $details['hdo12345678']['avgConsumptionPerDay']);
    }

    public function testEstimateThisMonthUsageWithMultipleHistory(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-15 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-14" => [ // 1 day ago
                "hdo12345678" => 1.4,
            ],
            "2024-11-10" => [ // 5 days ago
                "hdo12345678" => 1.0,
            ],
            "2024-11-08" => [ // 7 days ago (target)
                "hdo12345678" => 0.8,
            ],
            "2024-11-06" => [ // 9 days ago
                "hdo12345678" => 0.6,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        [$result, $details] = Test::invokePrivateMethod(
            $iijmio,
            "estimateThisMonthUsage",
            ["hdo12345678" => 1.5, "hdo22345678" => 2.0]
        );

        $this->assertSame('blended', $details['hdo12345678']['type']);
        $this->assertSame('11/08', $details['hdo12345678']['pastDate']);
        $this->assertSame(7, $details['hdo12345678']['dayDiff']);
    }

    public function testEstimateThisMonthUsageWithHistoryTieBreaking(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-15 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-09" => [ // 6 days ago
                "hdo12345678" => 0.9,
            ],
            "2024-11-07" => [ // 8 days ago (larger dayDiff tie-breaker)
                "hdo12345678" => 0.7,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        [$result, $details] = Test::invokePrivateMethod(
            $iijmio,
            "estimateThisMonthUsage",
            ["hdo12345678" => 1.5, "hdo22345678" => 2.0]
        );

        $this->assertSame('blended', $details['hdo12345678']['type']);
        $this->assertSame('11/07', $details['hdo12345678']['pastDate']);
        $this->assertSame(8, $details['hdo12345678']['dayDiff']);
    }

    public function testEstimateThisMonthUsageWithBaselineAndPreviousMonth(): void
    {
        // 11月4日 (経過日数 T = 4)
        Carbon::setTestNow(new Carbon('2024-11-04 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-10-31" => [ // 前月の最終履歴レコード (31日)
                "hdo12345678" => 3.1,
                "hdo22345678" => 6.2
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        [$result, $details] = Test::invokePrivateMethod(
            $iijmio,
            "estimateThisMonthUsage",
            ["hdo12345678" => 0.8, "hdo22345678" => 1.6]
        );

        $this->assertSame(13.5, $result);
        $this->assertSame(0.1429, $details['hdo12345678']['avgConsumptionPerDay']);
        $this->assertSame(0.2857, $details['hdo22345678']['avgConsumptionPerDay']);
        $this->assertSame('previous_month', $details['hdo12345678']['baselineSource']);
    }

    public function testBuildSummaryReturnsTotalRemainingDataVolume(): void
    {
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        $summary = Test::invokePrivateMethod(
            $iijmio,
            "buildSummary",
            ["202411" => 2.5, "202412" => 5.0],
            ["hdo12345678" => 1.0, "hdo22345678" => 2.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2]
        );

        $this->assertIsArray($summary);
        $this->assertArrayHasKey('totalRemainingDataVolume', $summary);
        $this->assertSame(7.5, $summary['totalRemainingDataVolume']);
    }

    public function testGetDetailedStatsFromHistoryWithSavedCouponData(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-15 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-14" => [
                "hdo12345678" => 1.0,
                "hdo22345678" => 2.0,
                "coupon" => 9.0,
            ],
            "2024-11-15" => [
                "hdo12345678" => 1.2,
                "hdo22345678" => 2.5,
                "coupon" => 8.4,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        $summary = $iijmio->getDetailedStatsFromHistory();

        $this->assertSame(3.7, $summary['thisMonthTotalUsage']);
        $this->assertSame(0.7, $summary['dailyTotalUsage']);
        $this->assertSame(8.4, $summary['totalRemainingDataVolume']);
        $this->assertCount(2, $summary['users']);
    }

    public function testGetDetailedStatsFromHistoryWhenTodayExists(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-15 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-14" => [
                "hdo12345678" => 1.0,
                "hdo22345678" => 2.0,
            ],
            "2024-11-15" => [
                "hdo12345678" => 1.2,
                "hdo22345678" => 2.5,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        $summary = $iijmio->getDetailedStatsFromHistory();

        $this->assertSame(3.7, $summary['thisMonthTotalUsage']);
        $this->assertSame(0.7, $summary['dailyTotalUsage']);
        $this->assertCount(2, $summary['users']);
    }

    public function testGetDetailedStatsFromHistoryWhenTodayMissingAndYesterdayExists(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-16 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-14" => [
                "hdo12345678" => 1.0,
                "hdo22345678" => 2.0,
            ],
            "2024-11-15" => [
                "hdo12345678" => 1.2,
                "hdo22345678" => 2.5,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        $summary = $iijmio->getDetailedStatsFromHistory();

        // Should display yesterday's (2024-11-15) stats as current stats
        $this->assertSame(3.7, $summary['thisMonthTotalUsage']);
        // Difference from 2024-11-14 to 2024-11-15 is (1.2-1.0) + (2.5-2.0) = 0.7
        $this->assertSame(0.7, $summary['dailyTotalUsage']);
        $this->assertCount(2, $summary['users']);
        $this->assertSame(1.2, $summary['users'][0]['currentUsage']);
        $this->assertSame(0.2, $summary['users'][0]['dailyUsage']);
        $this->assertArrayHasKey('avgDailyUsage', $summary['users'][0]);
        $this->assertSame(2.5, $summary['users'][1]['currentUsage']);
        $this->assertSame(0.5, $summary['users'][1]['dailyUsage']);
        $this->assertArrayHasKey('avgDailyUsage', $summary['users'][1]);
    }

    public function testBuildSummaryIncludesAvgDailyUsage(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-10 12:00:00', timezone: Consts::TIMEZONE));
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        $summary = Test::invokePrivateMethod(
            $iijmio,
            "buildSummary",
            ["202411" => 2.5, "202412" => 5.0],
            ["hdo12345678" => 1.0, "hdo22345678" => 2.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2]
        );

        $this->assertArrayHasKey('users', $summary);
        $this->assertCount(2, $summary['users']);
        $this->assertArrayHasKey('avgDailyUsage', $summary['users'][0]);
        $this->assertIsFloat($summary['users'][0]['avgDailyUsage']);
        $this->assertArrayHasKey('avgDailyUsage', $summary['users'][1]);
        $this->assertIsFloat($summary['users'][1]['avgDailyUsage']);
    }

    public function testGetDetailedStatsFromHistoryWhenTodayAndYesterdayMissing(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-17 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2024-11-14" => [
                "hdo12345678" => 1.0,
                "hdo22345678" => 2.0,
            ],
            "2024-11-15" => [
                "hdo12345678" => 1.2,
                "hdo22345678" => 2.5,
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        $summary = $iijmio->getDetailedStatsFromHistory();

        // Neither today (17th) nor yesterday (16th) exists in history -> fall back to empty/zero
        $this->assertSame(0.0, $summary['thisMonthTotalUsage']);
        $this->assertSame(0.0, $summary['dailyTotalUsage']);
        $this->assertCount(2, $summary['users']);
        $this->assertSame(0.0, $summary['users'][0]['currentUsage']);
        $this->assertSame(0.0, $summary['users'][0]['dailyUsage']);
    }

    public function testEstimateThisMonthUsageWithTargetDateStr(): void
    {
        Carbon::setTestNow(new Carbon('2025-02-15 12:00:00', timezone: Consts::TIMEZONE));

        $history = [
            "2025-02-05" => [
                "hdo12345678" => 0.5,
                "hdo22222222" => 1.0
            ]
        ];

        $iijmio = new IijmioUsage(
            iijmioConfig: $this->config->iijmio,
            history: $history
        );

        [$result, $details] = $iijmio->estimateThisMonthUsage(
            ["hdo12345678" => 1.0, "hdo22222222" => 2.0],
            "2025-02-10"
        );

        $this->assertIsFloat($result);
        $this->assertCount(2, $details);
        $this->assertSame(10, $details['hdo12345678']['currentDay']);
        $this->assertSame(18, $details['hdo12345678']['remainingDays']);
    }

    public function testSendEachNDaysZeroDoesNotThrowException(): void
    {
        Carbon::setTestNow(new Carbon('2024-11-11 12:00:00', timezone: Consts::TIMEZONE));
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio, sendEachNDays: 0);

        [$isSendAlert, $message] = Test::invokePrivateMethod(
            $iijmio,
            "judgeResult",
            ["202411" => 0.5, "202412" => 6.0],
            ["hdo12345678" => 0.9, "hdo22345678" => 1.0],
            ["hdo12345678" => 0.1, "hdo22345678" => 0.2]
        );

        $this->assertFalse($isSendAlert);
        $this->assertStringContainsString("[INFO] Mobile usage report", $message);
    }

    public function testUserConfigAsArray(): void
    {
        $arrayConfig = (object)[
            'mio_id' => 'MA123',
            'password' => 'pass',
            'users' => [
                'hdo111' => ['name' => 'ArrayUser1', 'plan_data_volume' => 5.0],
                'hdo222' => ['name' => 'ArrayUser2', 'plan_data_volume' => 10.0],
            ]
        ];

        $iijmio = new IijmioUsage(iijmioConfig: $arrayConfig);
        $userName = Test::invokePrivateMethod($iijmio, 'getUserName', 'hdo111');
        $userVol = Test::invokePrivateMethod($iijmio, 'getUserPlanDataVolume', 'hdo111');

        $this->assertSame('ArrayUser1', $userName);
        $this->assertSame(5.0, $userVol);
    }

    public function testCalculateBaselineRateWithZeroRecordDayFallback(): void
    {
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        $prevHistory = [];
        [$rBaseline, $source] = Test::invokePrivateMethod(
            $iijmio,
            'calculateBaselineRate',
            $prevHistory,
            10.0,
            30,
            'hdo12345678'
        );

        $this->assertEquals(10.0 / 30, $rBaseline);
        $this->assertSame('plan', $source);
    }

    public function testCalculateRecentRateReturnsNullWhenNoValidHistory(): void
    {
        $iijmio = new IijmioUsage(iijmioConfig: $this->config->iijmio);
        [$rRecent, $hasRecent, $bestDayDiff, $bestDateStr] = Test::invokePrivateMethod(
            $iijmio,
            'calculateRecentRate',
            [],
            'hdo12345678',
            1.5,
            10
        );

        $this->assertNull($rRecent);
        $this->assertFalse($hasRecent);
        $this->assertNull($bestDayDiff);
        $this->assertNull($bestDateStr);
    }
}
