<?php
declare(strict_types=1);

namespace OCA\UserVO\Cron;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCA\UserVO\Service\ConfigService;
use OCA\UserVO\Service\UsageStatsService;

/**
 * Saves one usage snapshot per day (see UsageStatsService). Checks every 15
 * minutes, because the snapshot should be taken soon after midnight UTC.
 */
class DailyStatsJob extends TimedJob {
    private ConfigService $configService;
    private UsageStatsService $usageStatsService;

    public function __construct(
        ITimeFactory $time,
        ConfigService $configService,
        UsageStatsService $usageStatsService
    ) {
        parent::__construct($time);
        $this->configService = $configService;
        $this->usageStatsService = $usageStatsService;

        $this->setInterval(15 * 60);
    }

    protected function run($argument): void {
        if ($this->configService->get('enable_daily_stats', 'true') !== 'true') {
            return;
        }

        $this->usageStatsService->recordDailyStats();
    }
}
