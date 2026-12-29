<?php
declare(strict_types=1);

namespace OCA\UserVO\Controller;

use OCA\UserVO\Service\AuditLogService;
use OCA\UserVO\Service\ConfigService;
use OCA\UserVO\Service\UsageStatsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Controller for usage statistics. Admin-only, like every controller here
 * (no NoAdminRequired annotation).
 */
class UsageStatsController extends Controller {
	private UsageStatsService $usageStatsService;
	private ConfigService $configService;
	private AuditLogService $auditLogService;
	private LoggerInterface $logger;

	public function __construct(
		string $appName,
		IRequest $request,
		UsageStatsService $usageStatsService,
		ConfigService $configService,
		AuditLogService $auditLogService,
		LoggerInterface $logger
	) {
		parent::__construct($appName, $request);
		$this->usageStatsService = $usageStatsService;
		$this->configService = $configService;
		$this->auditLogService = $auditLogService;
		$this->logger = $logger;
	}

	/**
	 * Current usage numbers, and how many daily snapshots there are
	 *
	 * @NoCSRFRequired
	 * @return JSONResponse
	 */
	public function current(): JSONResponse {
		try {
			return new JSONResponse([
				'success' => true,
				'stats' => $this->usageStatsService->getCurrentStats(),
				'recorded' => $this->usageStatsService->getRecordingStatus(),
				'recording_enabled' => $this->configService->get('enable_daily_stats', 'true') === 'true',
			]);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to load usage statistics', ['app' => 'user_vo', 'exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => 'Failed to load usage statistics'], 500);
		}
	}

	/**
	 * Anonymized client names of the last 30 days and how each is counted
	 *
	 * @NoCSRFRequired
	 * @return JSONResponse
	 */
	public function clients(): JSONResponse {
		try {
			return new JSONResponse(['success' => true, 'clients' => $this->usageStatsService->getClientNames()]);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to load client names', ['app' => 'user_vo', 'exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => 'Failed to load client names'], 500);
		}
	}

	/**
	 * Download all daily snapshots as CSV
	 *
	 * @NoCSRFRequired
	 * @return DataDownloadResponse
	 */
	public function download(): DataDownloadResponse {
		$filename = 'user_vo_daily_stats_' . date('Y-m-d') . '.csv';

		return new DataDownloadResponse($this->usageStatsService->getDailyStatsAsCsv(), $filename, 'text/csv');
	}

	/**
	 * Turn daily recording on or off
	 *
	 * @return JSONResponse
	 */
	public function saveSettings(): JSONResponse {
		// See ConfigController::saveNightlySyncSetting() for FILTER_VALIDATE_BOOLEAN.
		$enabled = filter_var($this->request->getParam('enabled', ''), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($enabled === null || $this->request->getParam('enabled', '') === '') {
			return new JSONResponse(['success' => false, 'error' => 'Missing or invalid value for "enabled"'], 400);
		}
		$changed = $enabled !== ($this->configService->get('enable_daily_stats', 'true') === 'true');
		$this->configService->set('enable_daily_stats', $enabled ? 'true' : 'false');
		if ($changed) {
			$this->auditLogService->log('config_changed', null, null, 'Daily usage stats turned ' . ($enabled ? 'on' : 'off') . ' via admin interface');
		}

		return new JSONResponse(['success' => true]);
	}
}
