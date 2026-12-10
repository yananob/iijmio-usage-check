<?php declare(strict_types=1);

namespace App\Services;

use App\Consts;
use App\IijmioUsage;
use App\Utils\Logger;
use Carbon\Carbon;
use Google\Cloud\Firestore\FirestoreClient;

/**
 * 利用状況の集計結果（プラン容量の更新と日次履歴）を Firestore へ保存する
 */
final class UsageResultPersister
{
    public function __construct(
        private FirestoreClient $firestore,
        private string $collectionName
    ) {
    }

    /**
     * スクレイピングで判明したプラン容量を設定ドキュメントへ反映する
     */
    public function savePlanDataVolumeUpdates(IijmioUsage $iijmio, ?Logger $logger = null): void
    {
        $configUpdates = [];
        foreach ($iijmio->getPlanDataVolumeUpdates() as $userCode => $planDataVolume) {
            $configUpdates[] = [
                'path' => "iijmio.users.{$userCode}.plan_data_volume",
                'value' => $planDataVolume,
            ];
        }
        if ($configUpdates === []) {
            return;
        }

        $this->firestore->collection($this->collectionName)->document('config')->update($configUpdates);
        $logger?->log("Updated plan data volumes for " . count($configUpdates) . " user(s).");
    }

    /**
     * 当日分の月間利用量と残量を履歴ドキュメントへ保存する
     *
     * @param array<string, float> $monthlyUsages
     */
    public function saveDailyHistory(array $monthlyUsages, float $totalRemainingDataVolume, ?Logger $logger = null): ?string
    {
        if ($monthlyUsages === []) {
            return null;
        }

        $now = new Carbon(timezone: Consts::TIMEZONE);
        $today = $now->format('Y-m-d');
        $updatedAt = $now->format('Y-m-d H:i:s');
        $historyData = $monthlyUsages;
        $historyData['coupon'] = $totalRemainingDataVolume;
        $historyData['updatedAt'] = $updatedAt;
        $this->firestore->collection($this->collectionName)->document('history')->set([
            $today => $historyData
        ], ['merge' => true]);
        $logger?->log("Saved daily usage history for {$today}.");
        return $updatedAt;
    }
}
