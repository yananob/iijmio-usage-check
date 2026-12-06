<?php declare(strict_types=1);

namespace App;

use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use App\Utils\Logger;

final class IijmioUsage
{
    /** クロールの最大リトライ回数 */
    private const MAX_CRAWL_ATTEMPTS = 5;

    /** クロール失敗時のリトライ間隔（秒） */
    private const CRAWL_RETRY_DELAY_SECONDS = 10;

    /** HTTPリクエストのタイムアウト（秒） */
    private const HTTP_TIMEOUT_SECONDS = 30.0;

    /** 月末予測が残量のこの割合を超えたら警告する */
    private const WARNING_USAGE_RATIO = 0.9;

    /** 月末の過不足がこの値（GB）未満なら警告する */
    private const WARNING_SHORTAGE_THRESHOLD_GB = 1.0;

    /**
     * @var array<string, float>
     */
    private array $scrapedPlanDataVolumes = [];

    public function __construct(
        private object $iijmioConfig,
        private int $sendEachNDays = 10,
        private ?Logger $logger = null,
        private array $history = [],
        private ?string $webUrl = null
    ) {
    }

    /**
     * 設定オブジェクト（Firestoreのconfigドキュメント等）からインスタンスを生成する
     */
    public static function fromConfig(object $config, ?Logger $logger = null, array $history = []): self
    {
        return new self(
            $config->iijmio,
            (int)($config->alert->send_usage_each_n_days ?? 10),
            $logger,
            $history,
            $config->alert->web_url ?? null
        );
    }

    public function getStats(): array
    {
        $this->logger?->info("Starting to crawl IIJmio usage data...");
        [$remainingDataVolume, $monthlyUsages, $dailyUsages] = $this->crawl();
        $this->logger?->info("Successfully crawled data.");
        [$isSend, $message] = $this->judgeResult($remainingDataVolume, $monthlyUsages, $dailyUsages);
        $totalRemainingDataVolume = array_sum($remainingDataVolume);
        return [$isSend, $message, $monthlyUsages, round($totalRemainingDataVolume, 2)];
    }

    /**
     * @return array<string, float>
     */
    public function getPlanDataVolumeUpdates(): array
    {
        $users = $this->iijmioConfig->users ?? null;
        $updates = [];
        foreach ($this->scrapedPlanDataVolumes as $userCode => $planDataVolume) {
            if ((is_object($users) && isset($users->$userCode)) || (is_array($users) && isset($users[$userCode]))) {
                $updates[$userCode] = $planDataVolume;
            }
        }

        return $updates;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetailedStats(): array
    {
        $this->logger?->info("Starting to crawl IIJmio usage data...");
        [$remainingDataVolume, $monthlyUsages, $dailyUsages] = $this->crawl();
        $this->logger?->info("Successfully crawled data.");
        return $this->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetailedStatsFromHistory(): array
    {
        $targetDate = $this->findHistoryTargetDate();

        $monthlyUsages = [];
        $dailyUsages = [];
        $savedTotalRemainingDataVolume = null;

        if ($targetDate !== null) {
            $targetUsages = (array)$this->history[$targetDate];

            if (isset($targetUsages['coupon'])) {
                $savedTotalRemainingDataVolume = (float)$targetUsages['coupon'];
            } elseif (isset($targetUsages['totalRemainingDataVolume'])) {
                $savedTotalRemainingDataVolume = (float)$targetUsages['totalRemainingDataVolume'];
            }

            foreach ($targetUsages as $userKey => $val) {
                $uKey = (string)$userKey;
                if ($uKey === 'coupon' || $uKey === 'totalRemainingDataVolume') {
                    continue;
                }
                $monthlyUsages[$uKey] = (float)$val;
            }

            $prevDate = $this->findPreviousHistoryDate($targetDate);
            $dailyUsages = $this->calculateDailyUsagesFromHistory($monthlyUsages, $targetDate, $prevDate);
        }

        [$monthlyUsages, $dailyUsages] = $this->fillMissingUsers($monthlyUsages, $dailyUsages);

        $remainingDataVolume = $savedTotalRemainingDataVolume !== null
            ? ['coupon' => $savedTotalRemainingDataVolume]
            : $this->estimateRemainingDataVolume($monthlyUsages);

        return $this->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
    }

    /**
     * 履歴から参照対象日（今日、なければ昨日）を決める
     */
    private function findHistoryTargetDate(): ?string
    {
        $now = new Carbon(timezone: Consts::TIMEZONE);
        $todayStr = $now->format('Y-m-d');
        $yesterdayStr = $now->copy()->subDay()->format('Y-m-d');

        if (isset($this->history[$todayStr])) {
            return $todayStr;
        }
        if (isset($this->history[$yesterdayStr])) {
            return $yesterdayStr;
        }
        return null;
    }

    /**
     * 対象日より前の直近の履歴日を探す
     */
    private function findPreviousHistoryDate(string $targetDate): ?string
    {
        $prevDate = null;
        $historyKeys = array_keys($this->history);
        sort($historyKeys);
        foreach ($historyKeys as $dateStr) {
            $dateStr = (string)$dateStr;
            if ($dateStr < $targetDate) {
                $prevDate = $dateStr;
            } else {
                break;
            }
        }
        return $prevDate;
    }

    /**
     * 月間累計の履歴から日別利用量を差分計算する
     *
     * @param array<string, float> $monthlyUsages
     * @return array<string, float>
     */
    private function calculateDailyUsagesFromHistory(array $monthlyUsages, string $targetDate, ?string $prevDate): array
    {
        $dailyUsages = [];
        $prevUsages = $prevDate !== null ? (array)$this->history[$prevDate] : [];
        $isSameMonth = $prevDate !== null && substr($targetDate, 0, 7) === substr($prevDate, 0, 7);

        foreach ($monthlyUsages as $userKey => $cumVal) {
            if ($isSameMonth && isset($prevUsages[$userKey])) {
                $dailyUsages[$userKey] = max(0.0, $cumVal - (float)$prevUsages[$userKey]);
            } else {
                $dailyUsages[$userKey] = $cumVal;
            }
        }
        return $dailyUsages;
    }

    /**
     * 設定済みユーザーが集計に含まれていない場合は 0.0 で補完する
     *
     * @param array<string, float> $monthlyUsages
     * @param array<string, float> $dailyUsages
     * @return array{0: array<string, float>, 1: array<string, float>}
     */
    private function fillMissingUsers(array $monthlyUsages, array $dailyUsages): array
    {
        if (isset($this->iijmioConfig->users)) {
            foreach ($this->iijmioConfig->users as $userKey => $userVal) {
                $uKey = (string)$userKey;
                if (!isset($monthlyUsages[$uKey])) {
                    $monthlyUsages[$uKey] = 0.0;
                }
                if (!isset($dailyUsages[$uKey])) {
                    $dailyUsages[$uKey] = 0.0;
                }
            }
        }
        return [$monthlyUsages, $dailyUsages];
    }

    /**
     * 保存済みクーポン残量がない場合に、プラン容量と今月の利用量から残量を推定する
     *
     * @param array<string, float> $monthlyUsages
     * @return array<string, float>
     */
    private function estimateRemainingDataVolume(array $monthlyUsages): array
    {
        $planDataVolume = 0.0;
        if (isset($this->iijmioConfig->users)) {
            foreach ($this->iijmioConfig->users as $user => $userInfo) {
                $planDataVolume += $this->getUserPlanDataVolume((string)$user);
            }
        }
        $thisMonthTotalUsageVal = array_sum($monthlyUsages);
        return ['current' => max(0.0, $planDataVolume - $thisMonthTotalUsageVal)];
    }

    private function crawl(): array
    {
        for ($i = 0; $i < self::MAX_CRAWL_ATTEMPTS; $i++) {
            try {
                $this->logger?->info("Attempting crawl (Attempt " . ($i + 1) . "/" . self::MAX_CRAWL_ATTEMPTS . ")...");
                $client = new Client([
                    'base_uri' => 'https://www.iijmio.jp/',
                    'timeout'  => self::HTTP_TIMEOUT_SECONDS,
                ]);
                $cookieJar = new CookieJar();

                $this->logger?->info("Fetching member page...");
                $response = $client->get(
                    "/member/",
                    [
                        "headers" => $this->getHttpHeaders(null),
                        "cookies" => $cookieJar,
                    ]
                );
                $this->checkResponse($response);

                $this->logger?->info("Logging in...");
                $response = $client->post(
                    "/api/member/login",
                    [
                        "headers" => $this->getHttpHeaders("application/json"),
                        "cookies" => $cookieJar,
                        "json" => [
                            "mioId" => $this->iijmioConfig->mio_id,
                            "password"  => $this->iijmioConfig->password,
                        ],
                    ]
                );
                $this->checkResponse($response);
                $loginBody = json_decode((string)$response->getBody(), true);
                if (!is_array($loginBody)) {
                    throw new \Exception("Invalid login response format.");
                }
                if (!empty($loginBody['error'])) {
                    throw new \Exception("Login failed with error: " . $loginBody['error']);
                }

                $this->logger?->info("Fetching top page data (coupon data)...");
                $response = $client->post(
                    "/api/member/top",
                    [
                        "headers" => $this->getHttpHeaders("application/json"),
                        "cookies" => $cookieJar,
                        "json" => [
                            "billingFlag" => true,
                            "serviceCode"  => "",
                        ],
                    ]
                );
                $this->checkResponse($response);
                $body = json_decode((string)$response->getBody(), true);
                if (!is_array($body)) {
                    throw new \Exception("Invalid top page response format.");
                }
                if (!empty($body['error'])) {
                    throw new \Exception("Could not get couponData due to error: " . $body['error']);
                }
                if (empty($body["serviceInfoList"][0]["couponData"])) {
                    throw new \Exception("Could not get couponData: " . var_export($body, true));
                }
                $remainingDataVolume = [];
                foreach ($body["serviceInfoList"][0]["couponData"] as $couponData) {
                    $remainingDataVolume[$couponData["month"]] = $couponData["couponValue"];
                }

                $this->logger?->info("Fetching monthly usage page...");
                $response = $client->get(
                    "/service/setup/hdc/viewmonthlydata/",
                    [
                        "headers" => $this->getHttpHeaders(null),
                        "cookies" => $cookieJar,
                    ]
                );
                $this->checkResponse($response);
                $monthlyUsage = $this->parseMonthlyUsagePage((string)$response->getBody());

                $this->logger?->info("Fetching daily usage page...");
                $response = $client->get(
                    "/service/setup/hdc/viewdailydata/",
                    [
                        "headers" => $this->getHttpHeaders(null),
                        "cookies" => $cookieJar,
                    ]
                );
                $this->checkResponse($response);
                $dailyUsage = $this->parseDailyUsagePage((string)$response->getBody());

                return [$remainingDataVolume, $monthlyUsage, $dailyUsage];
            } catch (\Exception $e) {
                $this->logger?->warning("Crawl attempt " . ($i + 1) . " failed: " . $e->getMessage());
                if ($i >= self::MAX_CRAWL_ATTEMPTS - 1) {
                    throw $e;
                }
                sleep(self::CRAWL_RETRY_DELAY_SECONDS);
            }
        }

        throw new \Exception("Retry limit exceeded.");
    }

    private function getHttpHeaders(?string $contentType): array
    {
        $result = [
            // これを与えないと、HTMLが結構変わったり、検索時の書籍名がより短い（モバイル向け？）ものになる
            "User-Agent" => "Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/133.0.0.0 Mobile Safari/537.36",
        ];

        if (!empty($contentType)) {
            $result["Content-Type"] = $contentType;
        }

        return $result;
    }

    private function checkResponse($response): void
    {
        if (!in_array($response->getStatusCode(), [200])) {
            throw new \Exception("Request error. [" . $response->getStatusCode() . "] " . $response->getReasonPhrase());
        }
    }

    private function parseMonthlyUsagePage(string $content): array
    {
        $result = [];
        foreach ($this->splitUserSections($content, '/<h1>データ利用量照会（月別）<\/h1>/m') as $contentUser) {
            $hdoCode = $this->matchRequired(
                '/<input id="hdoCode" name="hdoCode" value="(hdo[0-9]+?)" type="hidden/',
                $contentUser,
                "Could not get hdoCode usage: "
            );
            $usage = $this->matchRequired(
                '/<td class="viewdata-detail-cell2">[\s]*?([0-9\.]+)GB[\s]*<\/td>/m',
                $contentUser,
                "Could not get monthly usage: "
            );

            $result[$hdoCode] = (float)$usage;
        }

        return $result;
    }

    /**
     * 利用量ページをユーザーごとのセクションに分割する（先頭の共通部分は除く）
     *
     * @return string[]
     */
    private function splitUserSections(string $content, string $headingPattern): array
    {
        // 不要部分カット
        $content = preg_replace($headingPattern, "", $content) ?? $content;

        // ユーザーごとに分割
        $sections = explode('<div class="viewdata">', $content);
        array_shift($sections);
        return $sections;
    }

    /**
     * 正規表現で必須のキャプチャを取得する。マッチしなければ例外を投げる
     */
    private function matchRequired(string $pattern, string $subject, string $errorPrefix): string
    {
        if (preg_match($pattern, $subject, $matches) !== 1 || count($matches) < 2) {
            throw new \Exception($errorPrefix . $subject);
        }
        return $matches[1];
    }

    private function parseDailyUsagePage(string $content): array
    {
        $result = [];
        $this->scrapedPlanDataVolumes = [];
        foreach ($this->splitUserSections($content, '/<h1>データ利用量照会<\/h1>/m') as $contentUser) {
            $hdoCode = $this->matchRequired(
                '/<input id="hdoCode" name="hdoCode" value="(hdo[0-9]+?)" type="hidden" value=""\/>/',
                $contentUser,
                "Could not get hdoCode usage: "
            );

            if (preg_match('/hdc[0-9]+\s*[（(]\s*([1-9][0-9]*)ギガプラン[）)]/u', $contentUser, $planMatches) === 1) {
                $this->scrapedPlanDataVolumes[$hdoCode] = (float)$planMatches[1];
            }

            $usageMb = $this->matchRequired(
                '/<td class="viewdata-detail-cell2">[\s]*?([0-9\.]+)MB[\s]*<\/td>/m',
                $contentUser,
                "Could not get daily usage: "
            );

            $result[$hdoCode] = ((float)$usageMb / 1000);  // MB -> GB
        }

        return $result;
    }

    /**
     * 安全にiijmioConfig->usersからユーザープロパティを取得するヘルパー
     */
    private function getUserProperty(string $userKey, string $prop, mixed $default = null): mixed
    {
        $users = $this->iijmioConfig->users ?? null;
        if ($users === null) {
            return $default;
        }

        $userInfo = null;
        if (is_object($users) && isset($users->$userKey)) {
            $userInfo = $users->$userKey;
        } elseif (is_array($users) && isset($users[$userKey])) {
            $userInfo = $users[$userKey];
        }

        if ($userInfo === null) {
            return $default;
        }

        if (is_object($userInfo) && isset($userInfo->$prop)) {
            return $userInfo->$prop;
        }

        if (is_array($userInfo) && isset($userInfo[$prop])) {
            return $userInfo[$prop];
        }

        if ($prop === 'name' && is_string($userInfo)) {
            return $userInfo;
        }

        return $default;
    }

    private function getUserName(string $user): string
    {
        $name = $this->getUserProperty($user, 'name');
        return is_string($name) && $name !== '' ? $name : $user;
    }

    private function getUserPlanDataVolume(string $user): float
    {
        $updates = $this->getPlanDataVolumeUpdates();
        if (isset($updates[$user])) {
            return $updates[$user];
        }

        $vol = $this->getUserProperty($user, 'plan_data_volume');
        return is_numeric($vol) ? (float)$vol : 0.0;
    }

    /**
     * 履歴レコードのデータ構造（Object/Array）からユーザーの利用量を抽出するヘルパー
     */
    private function extractUsageValue(object|array $usages, string $userKey): ?float
    {
        if (is_object($usages) && isset($usages->$userKey)) {
            return (float)$usages->$userKey;
        }
        if (is_array($usages) && isset($usages[$userKey])) {
            return (float)$usages[$userKey];
        }
        return null;
    }

    private function judgeResult(array $remainingDataVolume, array $monthlyUsages, array $dailyUsages): array
    {
        $summary = $this->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
        return [$summary['isSend'], $summary['message']];
    }

    /**
     * ユーザー別の表示用リスト（メッセージ行と構造化データ）を組み立てる
     *
     * @param array<string, float> $monthlyUsages
     * @param array<string, float> $dailyUsages
     * @param array<string, mixed> $estimateDetails
     * @return array{0: string[], 1: array<int, array<string, mixed>>}
     */
    private function buildUsersList(array $monthlyUsages, array $dailyUsages, array $estimateDetails): array
    {
        $thisMonthUsageList = [];
        $usersList = [];
        foreach ($monthlyUsages as $user => $monthlyUsage) {
            $userKey = (string)$user;
            $monthlyUsageStr = sprintf("%.1f", $monthlyUsage);
            $dailyUsageVal = $dailyUsages[$userKey] ?? 0.0;
            $dailyUsageStr = sprintf("%.1f", $dailyUsageVal);
            $userName = $this->getUserName($userKey);
            $userPlanVol = $this->getUserPlanDataVolume($userKey);
            $estimatedUserUsageVal = $estimateDetails[$userKey]['estimatedUserUsage'] ?? 0.0;

            $thisMonthUsageList[] = "  {$userName}: {$monthlyUsageStr}GB  (+{$dailyUsageStr})";

            $dailyRateVal = (float)($estimateDetails[$userKey]['avgConsumptionPerDay'] ?? 0.0);

            $usersList[] = [
                'code' => $userKey,
                'name' => $userName,
                'currentUsage' => round($monthlyUsage, 2),
                'dailyUsage' => round($dailyUsageVal, 2),
                'avgDailyUsage' => round($dailyRateVal, 2),
                'estimatedUserUsage' => round($estimatedUserUsageVal, 2),
                'planDataVolume' => round($userPlanVol, 2),
            ];
        }
        return [$thisMonthUsageList, $usersList];
    }

    /**
     * 予測根拠（ユーザー別の日次・週次ペースと月末予測）の表示文字列を組み立てる
     *
     * @param array<string, mixed> $estimateDetails
     */
    private function formatEstimateDetails(array $estimateDetails, float $estimateUsage): string
    {
        $detailList = [];
        $totalDailyRateVal = 0.0;
        foreach ($estimateDetails as $user => $detail) {
            $userName = $this->getUserName((string)$user);
            $dailyRateVal = (float)($detail['avgConsumptionPerDay'] ?? 0.0);
            $totalDailyRateVal += $dailyRateVal;

            $dailyRateStr = sprintf("%.1f", $dailyRateVal);
            $weeklyRateStr = sprintf("%.1f", $dailyRateVal * 7);
            $estimatedUserUsageStr = sprintf("%.1f", $detail['estimatedUserUsage']);

            $detailList[] = "  {$userName}: {$dailyRateStr}/日 {$weeklyRateStr}/週 → {$estimatedUserUsageStr}GB";
        }

        $totalDailyRateStr = sprintf("%.1f", $totalDailyRateVal);
        $totalWeeklyRateStr = sprintf("%.1f", $totalDailyRateVal * 7);
        $estimateUsageStr = sprintf("%.1f", $estimateUsage);

        $detailList[] = "  TOTAL: {$totalDailyRateStr}/日 {$totalWeeklyRateStr}/週 → {$estimateUsageStr}GB";

        return implode("\n", $detailList);
    }

    /**
     * @param array<string, float> $remainingDataVolume
     * @param array<string, float> $monthlyUsages
     * @param array<string, float> $dailyUsages
     * @return array<string, mixed>
     */
    public function buildSummary(array $remainingDataVolume, array $monthlyUsages, array $dailyUsages): array
    {
        $totalRemainingDataVolume = array_sum($remainingDataVolume);
        [$estimateUsage, $estimateDetails] = $this->estimateThisMonthUsage($monthlyUsages);

        $planDataVolume = 0.0;
        if (isset($this->iijmioConfig->users)) {
            foreach ($this->iijmioConfig->users as $user => $userInfo) {
                $planDataVolume += $this->getUserPlanDataVolume((string)$user);
            }
        }

        $thisMonthTotalUsageVal = array_sum($monthlyUsages);
        $remainingConsumption = $estimateUsage - $thisMonthTotalUsageVal;
        $shortageOrSurplus = $totalRemainingDataVolume - $remainingConsumption;

        $isSend = false;
        if ($estimateUsage > $totalRemainingDataVolume * self::WARNING_USAGE_RATIO || $shortageOrSurplus < self::WARNING_SHORTAGE_THRESHOLD_GB) {
            $isSend = true;
            $subject = "[WARN] Mobile usage is not good";
        } else {
            $subject = "[INFO] Mobile usage report";
        }
        $now = new Carbon(timezone: Consts::TIMEZONE);
        if ($this->sendEachNDays > 0 && $now->day % $this->sendEachNDays === 0) {
            $isSend = true;
        }

        [$thisMonthUsageList, $usersList] = $this->buildUsersList($monthlyUsages, $dailyUsages, $estimateDetails);

        $thisMonthUsageListStr = implode("\n", $thisMonthUsageList);
        $thisMonthTotalUsage = sprintf("%.1f", $thisMonthTotalUsageVal);
        $dailyTotalUsageVal = array_sum($dailyUsages);
        $dailyTotalUsage = sprintf("%.1f", $dailyTotalUsageVal);
        $thisMonthTotalUsageRate = $planDataVolume > 0 ? (int)round($thisMonthTotalUsageVal / $planDataVolume * 100, 0) : 0;
        $estimateUsageRate = $planDataVolume > 0 ? (int)round($estimateUsage / $planDataVolume * 100, 0) : 0;
        $planDataVolumeStr = sprintf("%.1f", $planDataVolume);
        $totalRemainingDataVolumeStr = sprintf("%.1f", $totalRemainingDataVolume);

        $remainingConsumptionStr = sprintf("%.1f", $remainingConsumption);
        $shortageOrSurplusStr = sprintf("%.1f", $shortageOrSurplus);

        $remainingDays = $now->daysInMonth() - $now->day;

        $detailStr = $this->formatEstimateDetails($estimateDetails, $estimateUsage);

        $webStr = !empty($this->webUrl) ? "\n\nWeb: " . trim($this->webUrl) : "";

        $message = <<<EOT
{$subject}

Usage:
{$thisMonthUsageListStr}
  TOTAL: {$thisMonthTotalUsage}GB  (+{$dailyTotalUsage}, {$thisMonthTotalUsageRate}%)

EoM: {$estimateUsage}GB  ({$estimateUsageRate}%)
Plan: {$planDataVolumeStr}GB
Left: {$totalRemainingDataVolumeStr}GB
残り消費予定: {$remainingConsumptionStr}GB
過不足予定: {$shortageOrSurplusStr}GB

[予測根拠] (残り{$remainingDays}日)
{$detailStr}{$webStr}
EOT;

        return [
            'isSend' => $isSend,
            'message' => $message,
            'monthlyUsages' => $monthlyUsages,
            'dailyUsages' => $dailyUsages,
            'planDataVolume' => round($planDataVolume, 2),
            'thisMonthTotalUsage' => round($thisMonthTotalUsageVal, 2),
            'dailyTotalUsage' => round($dailyTotalUsageVal, 2),
            'totalRemainingDataVolume' => round($totalRemainingDataVolume, 2),
            'estimateUsage' => round($estimateUsage, 2),
            'remainingConsumption' => round($remainingConsumption, 2),
            'shortageOrSurplus' => round($shortageOrSurplus, 2),
            'users' => $usersList,
        ];
    }

    /**
     * @param array<string, float> $monthlyUsage
     * @param string|null $targetDateStr
     * @return array{0: float, 1: array<string, mixed>}
     */
    public function estimateThisMonthUsage(array $monthlyUsage, ?string $targetDateStr = null): array
    {
        $targetCarbon = $targetDateStr !== null
            ? new Carbon($targetDateStr, timezone: Consts::TIMEZONE)
            : new Carbon(timezone: Consts::TIMEZONE);
        $todayStr = $targetCarbon->format('Y-m-d');
        $currentYearMonth = $targetCarbon->format('Y-m');
        $prevYearMonth = $targetCarbon->copy()->subMonth()->format('Y-m');
        $daysInMonth = $targetCarbon->daysInMonth();
        $currentDay = $targetCarbon->day;

        $monthlyHistory = [];
        $prevHistory = [];
        foreach ($this->history as $dateStr => $usages) {
            if (str_starts_with($dateStr, $currentYearMonth) && $dateStr < $todayStr) {
                $monthlyHistory[$dateStr] = $usages;
            } elseif (str_starts_with($dateStr, $prevYearMonth)) {
                $prevHistory[$dateStr] = $usages;
            }
        }
        krsort($monthlyHistory);
        krsort($prevHistory);

        $totalEstimated = 0.0;
        $details = [];
        foreach ($monthlyUsage as $user => $currentUsage) {
            $userKey = (string)$user;
            $userPlanVolume = $this->getUserPlanDataVolume($userKey);

            [$rBaseline, $baselineSource] = $this->calculateBaselineRate($prevHistory, $userPlanVolume, $daysInMonth, $userKey);
            $rCumulative = $currentDay > 0 ? ($currentUsage / $currentDay) : 0.0;
            [$rRecent, $hasRecent, $bestDayDiff, $bestDateStr] = $this->calculateRecentRate($monthlyHistory, $userKey, $currentUsage, $currentDay);

            // Blend Recent and Cumulative for Current Month Rate (R_current_blended)
            $rCurrentBlended = ($hasRecent && $rRecent !== null)
                ? (0.5 * $rRecent + 0.5 * $rCumulative)
                : $rCumulative;

            // Current Month Weight (W_current)
            $wCurrent = min(1.0, ($currentDay - 1) / 7.0);

            // Projected Rate (R_projected)
            $rProjected = $wCurrent * $rCurrentBlended + (1.0 - $wCurrent) * $rBaseline;

            // Estimated Usage
            $remainingDays = $daysInMonth - $currentDay;
            $estimatedUserUsage = $currentUsage + ($rProjected * $remainingDays);

            $this->logger?->info("User {$userKey}: cumulative rate = {$rCumulative}GB/day, recent rate = " . ($rRecent !== null ? "{$rRecent}" : "N/A") . "GB/day, baseline rate = {$rBaseline}GB/day ({$baselineSource}), current weight = {$wCurrent}, projected rate = {$rProjected}GB/day. Estimated = {$estimatedUserUsage}GB");

            $details[$userKey] = [
                'type' => 'blended',
                'currentDay' => $currentDay,
                'currentUsage' => $currentUsage,
                'avgConsumptionPerDay' => round($rProjected, 4),
                'remainingDays' => $remainingDays,
                'estimatedUserUsage' => $estimatedUserUsage,
                'rCumulative' => $rCumulative,
                'rRecent' => $rRecent,
                'rBaseline' => $rBaseline,
                'wCurrent' => $wCurrent,
                'hasRecent' => $hasRecent,
                'dayDiff' => $bestDayDiff,
                'pastDate' => $bestDateStr ? (new Carbon($bestDateStr, timezone: Consts::TIMEZONE))->format('m/d') : null,
                'baselineSource' => $baselineSource,
            ];

            $totalEstimated += $estimatedUserUsage;
        }

        return [round($totalEstimated, 1), $details];
    }

    /**
     * 前月実績またはプラン容量からベースライン利用率を計算する
     *
     * @return array{0: float, 1: string}
     */
    private function calculateBaselineRate(array $prevHistory, float $userPlanVolume, int $daysInMonth, string $userKey): array
    {
        if (!empty($prevHistory)) {
            $prevDateStr = (string)array_key_first($prevHistory);
            $prevUsages = $prevHistory[$prevDateStr];
            $prevUserUsage = $this->extractUsageValue($prevUsages, $userKey);

            if ($prevUserUsage !== null) {
                $prevRecordDay = (new Carbon($prevDateStr, timezone: Consts::TIMEZONE))->day;
                if ($prevRecordDay > 0) {
                    return [$prevUserUsage / $prevRecordDay, 'previous_month'];
                }
            }
        }

        $rBaseline = ($userPlanVolume > 0.0) ? ($userPlanVolume / $daysInMonth) : 0.0;
        return [$rBaseline, 'plan'];
    }

    /**
     * 当月内の直近（目標7日前）の履歴から直近利用率を計算する
     *
     * @return array{0: ?float, 1: bool, 2: ?int, 3: ?string}
     */
    private function calculateRecentRate(array $monthlyHistory, string $userKey, float $currentUsage, int $currentDay): array
    {
        $bestDateStr = null;
        $bestUserPastUsage = null;
        $bestDayDiff = null;
        $minDistance = null;

        foreach ($monthlyHistory as $dateStr => $usages) {
            $userPastUsage = $this->extractUsageValue($usages, $userKey);

            if ($userPastUsage !== null) {
                $pastCarbon = new Carbon($dateStr, timezone: Consts::TIMEZONE);
                $dayDiff = $currentDay - $pastCarbon->day;
                if ($dayDiff >= 1) {
                    $distance = abs($dayDiff - 7);
                    if ($minDistance === null || $distance < $minDistance || ($distance === $minDistance && $dayDiff > $bestDayDiff)) {
                        $minDistance = $distance;
                        $bestDayDiff = $dayDiff;
                        $bestDateStr = $dateStr;
                        $bestUserPastUsage = $userPastUsage;
                    }
                }
            }
        }

        if ($bestDateStr !== null && $bestUserPastUsage !== null && $bestDayDiff !== null) {
            $consumption = $currentUsage - $bestUserPastUsage;
            $rRecent = max(0.0, $consumption / $bestDayDiff);
            return [$rRecent, true, $bestDayDiff, $bestDateStr];
        }

        return [null, false, null, null];
    }
}
