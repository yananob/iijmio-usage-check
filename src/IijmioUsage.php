<?php declare(strict_types=1);

namespace App;

use App\Utils\Logger;

final class IijmioUsage
{
    private IijmioUsageCrawler $crawler;
    private IijmioUsageCalculator $calculator;

    public function __construct(
        object $iijmioConfig,
        int $sendEachNDays = 10,
        private ?Logger $logger = null,
        array $history = [],
        ?string $webUrl = null,
        ?IijmioUsageCrawler $crawler = null
    ) {
        $this->crawler = $crawler ?? new IijmioUsageCrawler($iijmioConfig, $logger);
        $this->calculator = new IijmioUsageCalculator(
            $iijmioConfig, $sendEachNDays, $logger, $history, $webUrl,
            new IijmioUsageMessageFormatter()
        );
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
        [$remainingDataVolume, $monthlyUsages, $dailyUsages] = $this->crawler->crawl();
        $this->logger?->info("Successfully crawled data.");
        $summary = $this->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
        $isSend = $summary['isSend'];
        $message = $summary['message'];
        $totalRemainingDataVolume = array_sum($remainingDataVolume);
        return [$isSend, $message, $monthlyUsages, round($totalRemainingDataVolume, 2)];
    }

    /** @return array<string, float> */
    public function getPlanDataVolumeUpdates(): array
    {
        return $this->crawler->getPlanDataVolumeUpdates();
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetailedStats(): array
    {
        $this->logger?->info("Starting to crawl IIJmio usage data...");
        [$remainingDataVolume, $monthlyUsages, $dailyUsages] = $this->crawler->crawl();
        $this->logger?->info("Successfully crawled data.");
        return $this->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
    }

    /** @return array<string, mixed> */
    public function getDetailedStatsFromHistory(): array
    {
        $this->calculator->setPlanDataVolumeUpdates($this->crawler->getPlanDataVolumeUpdates());
        return $this->calculator->getDetailedStatsFromHistory();
    }

    /**
     * @param array<int|string, float> $remainingDataVolume
     * @param array<string, float> $monthlyUsages
     * @param array<string, float> $dailyUsages
     * @return array<string, mixed>
     */
    public function buildSummary(array $remainingDataVolume, array $monthlyUsages, array $dailyUsages): array
    {
        $this->calculator->setPlanDataVolumeUpdates($this->crawler->getPlanDataVolumeUpdates());
        return $this->calculator->buildSummary($remainingDataVolume, $monthlyUsages, $dailyUsages);
    }

    /**
     * @param array<string, float> $monthlyUsage
     * @return array{0: float, 1: array<string, mixed>}
     */
    public function estimateThisMonthUsage(array $monthlyUsage, ?string $targetDateStr = null): array
    {
        $this->calculator->setPlanDataVolumeUpdates($this->crawler->getPlanDataVolumeUpdates());
        return $this->calculator->estimateThisMonthUsage($monthlyUsage, $targetDateStr);
    }
}
