<?php declare(strict_types=1);

namespace App\Handlers;

use App\AppConfig;
use App\Firestore;
use App\IijmioUsage;
use App\Services\UsageResultPersister;
use App\Utils\Line;
use App\Utils\Logger;
use CloudEvents\V1\CloudEventInterface;
use Google\Cloud\Firestore\FirestoreClient;

final class EventHandler
{
    public function handle(CloudEventInterface $event): void
    {
        $logger = new Logger("main_event");

        $appEnv = getenv('APP_ENV');
        $logger->log("Running as " . ($appEnv ?: "unknown") . " mode");

        $collectionName = AppConfig::getCollectionName();
        $firestore = Firestore::getClient();

        $config = $this->loadConfig($firestore, $collectionName);
        $history = $this->loadHistory($firestore, $collectionName);

        $iijmio = IijmioUsage::fromConfig($config, $logger, $history);
        [$isSendAlert, $message, $monthlyUsages, $totalRemainingDataVolume] = $iijmio->getStats();

        $persister = new UsageResultPersister($firestore, $collectionName);
        $persister->savePlanDataVolumeUpdates($iijmio, $logger);
        $persister->saveDailyHistory($monthlyUsages, $totalRemainingDataVolume, $logger);

        if ($isSendAlert) {
            $this->sendLineAlert($config, $message);
        }

        $logger->log($message);
        $logger->log("Succeeded." . PHP_EOL);
    }

    /**
     * 設定ドキュメントを読み込み、オブジェクトとして返す
     */
    private function loadConfig(FirestoreClient $firestore, string $collectionName): object
    {
        $doc = $firestore->collection($collectionName)->document('config')->snapshot();

        if (!$doc->exists()) {
            throw new \RuntimeException("Config not found in Firestore: {$collectionName}/config");
        }

        $decoded = json_decode((string)json_encode($doc->data()));
        if (!is_object($decoded)) {
            throw new \RuntimeException("Failed to parse config data as object.");
        }
        return $decoded;
    }

    /**
     * 履歴ドキュメントを読み込む
     *
     * @return array<string, mixed>
     */
    private function loadHistory(FirestoreClient $firestore, string $collectionName): array
    {
        $historyDoc = $firestore->collection($collectionName)->document('history')->snapshot();
        return $historyDoc->exists() ? (array)$historyDoc->data() : [];
    }

    /**
     * LINEアラートを送信する（送信先設定の検証を含む）
     */
    private function sendLineAlert(object $config, string $message): void
    {
        $rawLineEnv = getenv('LINE_TOKENS_N_TARGETS');
        if (!is_string($rawLineEnv) || $rawLineEnv === '') {
            throw new \RuntimeException('LINE_TOKENS_N_TARGETS environment variable is not set.');
        }
        $lineTokensAndTargets = json_decode($rawLineEnv, false);
        if (!is_object($lineTokensAndTargets) || !isset($lineTokensAndTargets->tokens) || !isset($lineTokensAndTargets->target_ids)) {
            throw new \RuntimeException('LINE_TOKENS_N_TARGETS environment variable format is invalid.');
        }

        $botName = $config->alert->bot ?? null;
        if (!is_string($botName) || $botName === '') {
            throw new \RuntimeException('Unable to get config->alert->bot value.');
        }
        if (!isset($lineTokensAndTargets->tokens->{$botName})) {
            throw new \RuntimeException("Access token not found for bot key: {$botName}");
        }
        $accessToken = (string)$lineTokensAndTargets->tokens->{$botName};
        $line = new Line($accessToken);

        $targetName = $config->alert->target ?? null;
        if (!is_string($targetName) || $targetName === '') {
            throw new \RuntimeException('Unable to get config->alert->target value.');
        }
        if (!isset($lineTokensAndTargets->target_ids->{$targetName})) {
            throw new \RuntimeException("Target ID not found for target key: {$targetName}");
        }
        $target = (string)$lineTokensAndTargets->target_ids->{$targetName};

        $line->sendPush(target: $target, message: $message);
    }
}
