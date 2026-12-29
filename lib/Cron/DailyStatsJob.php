<?php
declare(strict_types=1);

namespace OCA\UserVO\Cron;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCA\UserVO\Service\AuditLogService;
use OCA\UserVO\Service\ConfigService;
use OCA\UserVO\Service\UsageStatsService;

/**
 * Saves one usage snapshot per day (see UsageStatsService). Checks every 15
 * minutes, because the snapshot should be taken soon after midnight UTC.
 */
class DailyStatsJob extends TimedJob {
    private ConfigService $configService;
    private UsageStatsService $usageStatsService;
    private AuditLogService $auditLogService;

    public function __construct(
        ITimeFactory $time,
        ConfigService $configService,
        UsageStatsService $usageStatsService,
        AuditLogService $auditLogService
    ) {
        parent::__construct($time);
        $this->configService = $configService;
        $this->usageStatsService = $usageStatsService;
        $this->auditLogService = $auditLogService;

        $this->setInterval(15 * 60);
    }

    protected function run($argument): void {
        if ($this->configService->get('enable_daily_stats', 'true') !== 'true') {
            return;
        }

        try {
            $this->usageStatsService->recordDailyStats();
        } catch (\Throwable $e) {
            $this->auditLogService->log('daily_stats_failed', null, null, 'Saving the daily usage stats failed: ' . $e->getMessage());
            throw $e;
        }
    }
}
