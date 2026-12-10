<?php declare(strict_types=1);

namespace App\Services;

use App\IijmioUsage;
use App\Utils\Logger;

trait ConfigServiceTrait
{
    /**
     * 設定データ（配列）から IijmioUsage を生成する。形式が不正な場合は null
     *
     * @param array<string, mixed> $configData
     * @param array<string, mixed> $history
     */
    protected function createIijmioUsage(array $configData, ?Logger $logger, array $history): ?IijmioUsage
    {
        $configObj = json_decode((string)json_encode($configData));
        if (!is_object($configObj) || !isset($configObj->iijmio)) {
            return null;
        }
        return IijmioUsage::fromConfig($configObj, $logger, $history);
    }
    /**
     * リクエストパラメータから設定構造をパースして正規化する
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function parseConfigFromParams(array $params): array
    {
        $users = [];
        if (isset($params['iijmio']['users']) && is_array($params['iijmio']['users'])) {
            foreach ($params['iijmio']['users'] as $user) {
                if (is_array($user) && !empty($user['code']) && !empty($user['name'])) {
                    $rawVolume = $user['plan_data_volume'] ?? 0;
                    $volume = is_numeric($rawVolume) ? max(0.0, (float)$rawVolume) : 0.0;
                    $users[(string)$user['code']] = [
                        'name' => (string)$user['name'],
                        'plan_data_volume' => $volume,
                    ];
                }
            }
        }

        $iijmio = is_array($params['iijmio'] ?? null) ? $params['iijmio'] : [];
        $alert = is_array($params['alert'] ?? null) ? $params['alert'] : [];

        return [
            'iijmio' => [
                'mio_id' => is_scalar($iijmio['mio_id'] ?? null) ? (string)$iijmio['mio_id'] : '',
                'password' => is_scalar($iijmio['password'] ?? null) ? (string)$iijmio['password'] : '',
                'users' => $users,
            ],
            'alert' => [
                'bot' => is_scalar($alert['bot'] ?? null) ? (string)$alert['bot'] : '',
                'target' => is_scalar($alert['target'] ?? null) ? (string)$alert['target'] : '',
                'send_usage_each_n_days' => max(0, (int)($alert['send_usage_each_n_days'] ?? 0)),
                'web_url' => is_scalar($alert['web_url'] ?? null) ? (string)$alert['web_url'] : '',
            ],
        ];
    }

    /**
     * Raw履歴データから日別・月別の集計データを算出する
     *
     * @param array<string, mixed> $rawHistory
     * @param array<string, string> $userNames
     * @param IijmioUsage|null $iijmio
     * @return array<string, mixed>
     */
    protected function processHistory(array $rawHistory, array $userNames, ?IijmioUsage $iijmio = null): array
    {
        ksort($rawHistory);

        $dailyList = [];
        $monthlyLatest = [];
        $prevUsages = [];
        $prevMonth = null;

        foreach ($rawHistory as $dateStr => $usages) {
            $dateUsages = [];
            if (is_array($usages) || is_object($usages)) {
                foreach ((array)$usages as $userKey => $val) {
                    $uKey = (string)$userKey;
                    if ($uKey === 'coupon' || $uKey === 'totalRemainingDataVolume' || $uKey === 'updatedAt') {
                        continue;
                    }
                    $dateUsages[$uKey] = (float)$val;
                }
            }

            $currentMonth = substr($dateStr, 0, 7);

            $dailyCalculated = [];
            $totalDaily = 0.0;
            foreach ($dateUsages as $userKey => $cumVal) {
                if ($prevMonth === $currentMonth && isset($prevUsages[$userKey])) {
                    $diff = max(0.0, $cumVal - $prevUsages[$userKey]);
                } else {
                    $diff = $cumVal;
                }
                $dailyCalculated[$userKey] = round($diff, 3);
                $totalDaily += $diff;
            }

            $estimateUsage = null;
            if ($iijmio !== null) {
                $fullDateUsages = $dateUsages;
                foreach (array_keys($userNames) as $uCode) {
                    $uCodeStr = (string)$uCode;
                    if (!isset($fullDateUsages[$uCodeStr])) {
                        $fullDateUsages[$uCodeStr] = 0.0;
                    }
                }
                [$estVal, ] = $iijmio->estimateThisMonthUsage($fullDateUsages, (string)$dateStr);
                $estimateUsage = round($estVal, 2);
            }

            $cumTotal = array_sum($dateUsages);

            $dailyList[] = [
                'date' => $dateStr,
                'usages' => $dailyCalculated,
                'total' => round($totalDaily, 3),
                'cumulativeUsages' => $dateUsages,
                'cumulativeTotal' => round($cumTotal, 3),
                'estimateUsage' => $estimateUsage,
            ];

            $monthlyLatest[$currentMonth] = $dateUsages;
            $prevUsages = $dateUsages;
            $prevMonth = $currentMonth;
        }

        $monthlyList = [];
        foreach ($monthlyLatest as $monthStr => $usages) {
            $totalMonthly = array_sum($usages);
            $roundedUsages = [];
            foreach ($usages as $userKey => $val) {
                $roundedUsages[$userKey] = round((float)$val, 2);
            }
            $monthlyList[] = [
                'month' => $monthStr,
                'usages' => $roundedUsages,
                'total' => round($totalMonthly, 2),
            ];
        }

        return [
            'users' => $userNames,
            'daily' => $dailyList,
            'monthly' => $monthlyList,
        ];
    }
}
