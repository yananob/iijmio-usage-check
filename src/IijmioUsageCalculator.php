<?php declare(strict_types=1);

namespace App;

use App\Utils\Logger;
use Carbon\Carbon;

final class IijmioUsageCalculator
{
    /** 月末の過不足がプラン容量のこの割合未満なら警告する */
    private const WARNING_SHORTAGE_RATIO = 0.1;

    /** @var array<string, float> */
    private array $planDataVolumeUpdates = [];

    public function __construct(
        private object $iijmioConfig,
        private int $sendEachNDays,
        private ?Logger $logger,
        private array $history,
        private ?string $webUrl,
        private IijmioUsageMessageFormatter $formatter
    ) {
    }

    /** @param array<string, float> $updates */
    public function setPlanDataVolumeUpdates(array $updates): void
    {
        $this->planDataVolumeUpdates = $updates;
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
                if ($uKey === 'coupon' || $uKey === 'totalRemainingDataVolume' || $uKey === 'updatedAt') {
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

        $summary = $this->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
        $summary['updatedAt'] = $targetDate !== null
            ? ($targetUsages['updatedAt'] ?? $targetDate)
            : null;
        return $summary;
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
        if (isset($this->planDataVolumeUpdates[$user])) {
            return $this->planDataVolumeUpdates[$user];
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

    /**
     * @param array<int|string, float> $remainingDataVolume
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
        if (round($shortageOrSurplus - $planDataVolume * self::WARNING_SHORTAGE_RATIO, 10) < 0) {
            $isSend = true;
            $subject = "[WARN] Mobile usage is not good";
        } else {
            $subject = "[INFO] Mobile usage report";
        }
        $now = new Carbon(timezone: Consts::TIMEZONE);
        if ($this->sendEachNDays > 0 && $now->day % $this->sendEachNDays === 0) {
            $isSend = true;
        }

        $usersList = [];
        $userNames = [];
        foreach ($monthlyUsages as $user => $monthlyUsage) {
            $userKey = (string)$user;
            $usersList[] = [
                'code' => $userKey,
                'name' => $this->getUserName($userKey),
                'currentUsage' => round($monthlyUsage, 2),
                'dailyUsage' => round($dailyUsages[$userKey] ?? 0.0, 2),
                'avgDailyUsage' => round((float)($estimateDetails[$userKey]['avgConsumptionPerDay'] ?? 0.0), 2),
                'estimatedUserUsage' => round($estimateDetails[$userKey]['estimatedUserUsage'] ?? 0.0, 2),
                'planDataVolume' => round($this->getUserPlanDataVolume($userKey), 2),
            ];
            $userNames[$userKey] = $this->getUserName($userKey);
        }
        $dailyTotalUsageVal = array_sum($dailyUsages);
        $message = $this->formatter->format(
            $subject, $monthlyUsages, $dailyUsages, $estimateDetails, $userNames,
            $thisMonthTotalUsageVal, $dailyTotalUsageVal, $estimateUsage, $planDataVolume,
            $totalRemainingDataVolume, $remainingConsumption, $shortageOrSurplus,
            $now->daysInMonth() - $now->day, $this->webUrl
        );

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
