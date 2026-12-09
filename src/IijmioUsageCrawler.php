<?php declare(strict_types=1);

namespace App;

use App\Utils\Logger;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

final class IijmioUsageCrawler
{
    /** クロールの最大リトライ回数 */
    private const MAX_CRAWL_ATTEMPTS = 5;

    /** クロール失敗時のリトライ間隔（秒） */
    private const CRAWL_RETRY_DELAY_SECONDS = 10;

    /** HTTPリクエストのタイムアウト（秒） */
    private const HTTP_TIMEOUT_SECONDS = 30.0;

    /** @var array<string, float> */
    private array $scrapedPlanDataVolumes = [];

    public function __construct(
        private object $iijmioConfig,
        private ?Logger $logger = null,
        private ?Client $client = null
    ) {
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

    public function crawl(): array
    {
        for ($i = 0; $i < self::MAX_CRAWL_ATTEMPTS; $i++) {
            try {
                $this->logger?->info("Attempting crawl (Attempt " . ($i + 1) . "/" . self::MAX_CRAWL_ATTEMPTS . ")...");
                $client = $this->client ?? new Client([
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
}
