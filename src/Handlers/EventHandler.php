<?php declare(strict_types=1);

namespace App\Handlers;

use App\AppConfig;
use App\Consts;
use App\Firestore;
use App\IijmioUsage;
use App\Utils\Line;
use App\Utils\Logger;
use Carbon\Carbon;
use CloudEvents\V1\CloudEventInterface;

final class EventHandler
{
    public function handle(CloudEventInterface $event): void
    {
        $logger = new Logger("main_event");

        $appEnv = getenv('APP_ENV');
        $logger->log("Running as " . ($appEnv ?: "unknown") . " mode");

        $collectionName = AppConfig::getCollectionName();

        $firestore = Firestore::getClient();
        $doc = $firestore->collection($collectionName)->document('config')->snapshot();

        if (!$doc->exists()) {
            throw new \RuntimeException("Config not found in Firestore: {$collectionName}/config");
        }

        $decoded = json_decode((string)json_encode($doc->data()));
        if (!is_object($decoded)) {
            throw new \RuntimeException("Failed to parse config data as object.");
        }
        $config = $decoded;

        $historyDoc = $firestore->collection($collectionName)->document('history')->snapshot();
        $history = $historyDoc->exists() ? (array)$historyDoc->data() : [];

        $iijmio = new IijmioUsage(
            $config->iijmio,
            $config->alert->send_usage_each_n_days,
            $logger,
            $history,
            $config->alert->web_url ?? null
        );
        [$isSendAlert, $message, $monthlyUsages, $totalRemainingDataVolume] = $iijmio->getStats();

        $configUpdates = [];
        foreach ($iijmio->getPlanDataVolumeUpdates() as $userCode => $planDataVolume) {
            $configUpdates[] = [
                'path' => "iijmio.users.{$userCode}.plan_data_volume",
                'value' => $planDataVolume,
            ];
        }
        if ($configUpdates !== []) {
            $firestore->collection($collectionName)->document('config')->update($configUpdates);
            $logger->log("Updated plan data volumes for " . count($configUpdates) . " user(s).");
        }

        if (!empty($monthlyUsages)) {
            $today = (new Carbon(timezone: Consts::TIMEZONE))->format('Y-m-d');
            $historyData = $monthlyUsages;
            if ($totalRemainingDataVolume !== null) {
                $historyData['coupon'] = $totalRemainingDataVolume;
            }
            $firestore->collection($collectionName)->document('history')->set([
                $today => $historyData
            ], ['merge' => true]);
            $logger->log("Saved daily usage history for {$today}.");
        }

        if ($isSendAlert) {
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

        $logger->log($message);
        $logger->log("Succeeded." . PHP_EOL);
    }
}
