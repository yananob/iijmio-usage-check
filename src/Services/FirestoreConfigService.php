<?php declare(strict_types=1);

namespace App\Services;

use App\Firestore;
use App\Utils\Logger;

final class FirestoreConfigService implements ConfigServiceInterface
{
    use ConfigServiceTrait;

    public function __construct(
        private string $collectionName
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        $firestore = Firestore::getClient();
        $doc = $firestore->collection($this->collectionName)->document('config')->snapshot();
        return $doc->exists() ? (array)$doc->data() : [];
    }

    /**
     * @param array<string, mixed> $configData
     * @return string
     */
    public function saveConfig(array $configData): string
    {
        $firestore = Firestore::getClient();
        $docRef = $firestore->collection($this->collectionName)->document('config');
        $docRef->set($configData);
        return "Config updated successfully.";
    }

    /**
     * @param array<string, mixed> $configData
     * @return string
     */
    public function generatePreview(array $configData): string
    {
        $logger = new Logger("preview");
        $iijmio = $this->createIijmioUsage($configData, $logger, $this->fetchHistory());
        if ($iijmio === null) {
            return "Error: Invalid configuration format.";
        }

        try {
            [, $previewMessage] = $iijmio->getStats();
            return $previewMessage;
        } catch (\Throwable $e) {
            return "Error: " . $e->getMessage();
        }
    }

    /**
     * @param bool $refresh
     * @return array<string, mixed>
     */
    public function getUsageSummary(bool $refresh = false): array
    {
        $configData = $this->getConfig();
        if (empty($configData)) {
            return [];
        }

        $logger = new Logger("usage_summary");
        $iijmio = $this->createIijmioUsage($configData, $logger, $this->fetchHistory());
        if ($iijmio === null) {
            return [];
        }

        try {
            if ($refresh) {
                $summary = $iijmio->getDetailedStats();
                $persister = new UsageResultPersister(Firestore::getClient(), $this->collectionName);
                $persister->savePlanDataVolumeUpdates($iijmio, $logger);
                $summary['updatedAt'] = $persister->saveDailyHistory(
                    $summary['monthlyUsages'],
                    (float)$summary['totalRemainingDataVolume'],
                    $logger
                );
                return $summary;
            }
            return $iijmio->getDetailedStatsFromHistory();
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getHistoryData(): array
    {
        $configData = $this->getConfig();
        $userNames = [];
        $planDataVolume = 0.0;
        if (isset($configData['iijmio']['users']) && is_array($configData['iijmio']['users'])) {
            foreach ($configData['iijmio']['users'] as $code => $user) {
                $name = is_array($user) ? ($user['name'] ?? $code) : (is_object($user) ? ($user->name ?? $code) : $user);
                $vol = is_array($user) ? ($user['plan_data_volume'] ?? 0.0) : (is_object($user) ? ($user->plan_data_volume ?? 0.0) : 0.0);
                $userNames[(string)$code] = (string)$name;
                $planDataVolume += (float)$vol;
            }
        }

        $rawHistory = $this->fetchHistory();
        $iijmio = !empty($configData)
            ? $this->createIijmioUsage($configData, null, $rawHistory)
            : null;

        $historyData = $this->processHistory($rawHistory, $userNames, $iijmio);
        $historyData['planDataVolume'] = round($planDataVolume, 2);
        return $historyData;
    }

    /**
     * 履歴ドキュメントを取得する
     *
     * @return array<string, mixed>
     */
    private function fetchHistory(): array
    {
        $firestore = Firestore::getClient();
        $historyDoc = $firestore->collection($this->collectionName)->document('history')->snapshot();
        return $historyDoc->exists() ? (array)$historyDoc->data() : [];
    }
}
