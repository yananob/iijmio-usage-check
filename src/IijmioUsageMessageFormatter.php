<?php declare(strict_types=1);

namespace App;

final class IijmioUsageMessageFormatter
{
    /**
     * @param array<string, float> $monthlyUsages
     * @param array<string, float> $dailyUsages
     * @param array<string, mixed> $estimateDetails
     * @param array<string, string> $userNames
     */
    public function format(
        string $subject, array $monthlyUsages, array $dailyUsages, array $estimateDetails,
        array $userNames, float $thisMonthTotalUsageVal, float $dailyTotalUsageVal,
        float $estimateUsage, float $planDataVolume, float $totalRemainingDataVolume,
        float $remainingConsumption, float $shortageOrSurplus, int $remainingDays, ?string $webUrl
    ): string {
        $thisMonthUsageList = [];
        foreach ($monthlyUsages as $user => $monthlyUsage) {
            $userKey = (string)$user;
            $monthlyUsageStr = sprintf("%.1f", $monthlyUsage);
            $dailyUsageStr = sprintf("%.1f", $dailyUsages[$userKey] ?? 0.0);
            $userName = $userNames[$userKey] ?? $userKey;
            $thisMonthUsageList[] = "  {$userName}: {$monthlyUsageStr}GB  (+{$dailyUsageStr})";
        }
        $thisMonthUsageListStr = implode("\n", $thisMonthUsageList);
        $thisMonthTotalUsage = sprintf("%.1f", $thisMonthTotalUsageVal);
        $dailyTotalUsage = sprintf("%.1f", $dailyTotalUsageVal);
        $thisMonthTotalUsageRate = $planDataVolume > 0 ? (int)round($thisMonthTotalUsageVal / $planDataVolume * 100, 0) : 0;
        $estimateUsageRate = $planDataVolume > 0 ? (int)round($estimateUsage / $planDataVolume * 100, 0) : 0;
        $planDataVolumeStr = sprintf("%.1f", $planDataVolume);
        $totalRemainingDataVolumeStr = sprintf("%.1f", $totalRemainingDataVolume);
        $remainingConsumptionStr = sprintf("%.1f", $remainingConsumption);
        $shortageOrSurplusStr = sprintf("%.1f", $shortageOrSurplus);
        $detailStr = $this->formatEstimateDetails($estimateDetails, $estimateUsage, $userNames);
        $webStr = !empty($webUrl) ? "\n\nWeb: " . trim($webUrl) : "";

        return <<<EOT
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
    }

    /**
     * 予測根拠（ユーザー別の日次・週次ペースと月末予測）の表示文字列を組み立てる
     *
     * @param array<string, mixed> $estimateDetails
     */
    private function formatEstimateDetails(array $estimateDetails, float $estimateUsage, array $userNames): string
    {
        $detailList = [];
        $totalDailyRateVal = 0.0;
        foreach ($estimateDetails as $user => $detail) {
            $userName = $userNames[(string)$user] ?? (string)$user;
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
}
