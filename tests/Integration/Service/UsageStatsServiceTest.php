<?php
namespace OCA\UserVO\Tests\Integration\Service;

use OCA\UserVO\Controller\UsageStatsController;
use OCA\UserVO\Cron\DailyStatsJob;
use OCA\UserVO\Service\AuditLogService;
use OCA\UserVO\Service\ClientClassifier;
use OCA\UserVO\Service\ConfigService;
use OCA\UserVO\Service\UsageStatsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Usage statistics: counting, the daily snapshot, CSV and the endpoints.
 *
 * Runs in a far-away year, so neither the dev instance's real tokens nor its
 * real snapshots matter; only the account total needs a baseline.
 *
 * @group DB
 */
class UsageStatsServiceTest extends TestCase {
	private const NOW = 2114467200; // 2037-01-02 00:00 UTC (PostgreSQL: 32 bit)
	private const DAY = 86400;
	private const DESKTOP = 'Mozilla/5.0 (Windows) mirall/3.16.0 (Nextcloud, windows-10 ClientArchitecture: x86_64)';
	private const ANDROID = 'Mozilla/5.0 (Android) Nextcloud-android/3.30.0';
	private const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0';

	private IDBConnection $connection;
	private IConfig $config;
	private UsageStatsService $service;
	private ?AuditLogService $auditLog = null;
	private int $now = self::NOW;
	private string $originalSetting;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = \OC::$server->get(IDBConnection::class);
		$this->config = \OC::$server->get(IConfig::class);
		$this->originalSetting = $this->config->getAppValue('user_vo', 'enable_daily_stats', '');
		$this->config->deleteAppValue('user_vo', 'enable_daily_stats');
		$this->service = new UsageStatsService($this->connection, $this->config, $this->time(), new ClientClassifier());
		$this->cleanup();
	}

	protected function tearDown(): void {
		$this->cleanup();
		if ($this->originalSetting === '') {
			$this->config->deleteAppValue('user_vo', 'enable_daily_stats');
		} else {
			$this->config->setAppValue('user_vo', 'enable_daily_stats', $this->originalSetting);
		}
		parent::tearDown();
	}

	private function time(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->now);
		return $time;
	}

	private function cleanup(): void {
		foreach (['user_vo' => 'uid', 'authtoken' => 'uid', 'preferences' => 'userid'] as $table => $column) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->iLike($column, $qb->createNamedParameter('teststats%')))
				->executeStatement();
		}
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('user_vo_daily_stats')
			->where($qb->expr()->like('stat_day', $qb->createNamedParameter('2037-%')))
			->executeStatement();
	}

	private function member(string $uid): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('user_vo')->values([
			'uid' => $qb->createNamedParameter($uid),
			'backend' => $qb->createNamedParameter('user_vo'),
		])->executeStatement();
	}

	private function token(string $uid, string $name, int $lastActivity, ?int $type = null): void {
		$type ??= $name === self::FIREFOX ? 0 : 1; // browser session or app password
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('authtoken')->values([
			'uid' => $qb->createNamedParameter($uid),
			'login_name' => $qb->createNamedParameter($uid),
			'name' => $qb->createNamedParameter($name),
			'token' => $qb->createNamedParameter(bin2hex(random_bytes(16))),
			'last_activity' => $qb->createNamedParameter($lastActivity, \PDO::PARAM_INT),
			'type' => $qb->createNamedParameter($type, \PDO::PARAM_INT),
			'version' => $qb->createNamedParameter(2, \PDO::PARAM_INT),
		])->executeStatement();
	}

	/** @return array<string, int> the metrics that aren't 0, without the account total */
	private function nonZero(): array {
		$stats = $this->service->getCurrentStats();
		$this->assertSame(UsageStatsService::metricNames(), array_keys($stats));
		unset($stats['accounts']);
		return array_filter($stats);
	}

	public function testMembersCountOncePerCategoryAndPeriod(): void {
		$this->member('teststats1');
		$this->token('teststats1', self::DESKTOP, self::NOW - 100);
		$this->token('teststats1', self::DESKTOP, self::NOW - 200);
		$this->token('teststats1', self::FIREFOX, self::NOW - 3 * self::DAY);
		$this->member('teststats2');
		$this->token('teststats2', self::ANDROID, self::NOW - 20 * self::DAY);
		$this->token('teststats2', self::DESKTOP, self::NOW - 40 * self::DAY);

		$this->assertEquals([
			'active_1d' => 1, 'active_7d' => 1, 'active_30d' => 2,
			'app_desktop_1d' => 1, 'app_desktop_7d' => 1, 'app_desktop_30d' => 1,
			'app_browser_7d' => 1, 'app_browser_30d' => 1,
			'app_android_30d' => 1,
			'system_windows_1d' => 1, 'system_windows_7d' => 1, 'system_windows_30d' => 1,
			'system_android_30d' => 1,
			'browser_firefox_7d' => 1, 'browser_firefox_30d' => 1,
		], $this->nonZero());
	}

	public function testAppPasswordNamedLikeABrowserIsAnApp(): void {
		$this->member('teststats1');
		$this->token('teststats1', self::FIREFOX, self::NOW, 1);
		$stats = $this->nonZero();
		$this->assertSame(1, $stats['app_other_1d']);
		$this->assertArrayNotHasKey('app_browser_1d', $stats);
		$this->assertArrayNotHasKey('browser_firefox_1d', $stats);
	}

	public function testOnlyVoAccountsCount(): void {
		$this->token('teststats_local', self::DESKTOP, self::NOW);
		$this->assertSame([], $this->nonZero());
	}

	public function testOneTimeLoginTokensDoNotCount(): void {
		$this->member('teststats1');
		$this->token('teststats1', 'One time login', self::NOW, 3);
		$this->assertSame([], $this->nonZero());
	}

	public function testClientNamesAreGroupedAndAnonymous(): void {
		$this->member('teststats1');
		$this->token('teststats1', 'Max-PC (Desktop Client - Windows)', self::NOW);
		$this->token('teststats1', 'Eva-PC (Desktop Client - Windows)', self::NOW);
		$this->token('teststats1', 'Handy von Max', self::NOW);
		$this->token('teststats1', self::ANDROID, self::NOW - 31 * self::DAY);
		$this->token('teststats_local', self::ANDROID, self::NOW);

		$this->assertSame([
			['name' => '… (Desktop Client - Windows)', 'app' => 'desktop', 'system' => 'windows', 'browser' => null, 'logins' => 2],
			['name' => null, 'app' => 'other', 'system' => 'unknown', 'browser' => null, 'logins' => 1],
		], $this->service->getClientNames());
		$this->assertCount(2, $this->controller()->clients()->getData()['clients']);
	}

	public function testLastLoginCountsWhenTheSessionIsGone(): void {
		$this->member('teststats1');
		$this->config->setUserValue('teststats1', 'login', 'lastLogin', (string)(self::NOW - 5 * self::DAY));
		$this->assertEquals([
			'active_7d' => 1, 'active_30d' => 1,
			'app_unknown_7d' => 1, 'app_unknown_30d' => 1,
			'system_unknown_7d' => 1, 'system_unknown_30d' => 1,
		], $this->nonZero());

		// An app used within the period makes the member known there.
		$this->token('teststats1', self::ANDROID, self::NOW - 20 * self::DAY);
		$stats = $this->nonZero();
		$this->assertSame(1, $stats['app_unknown_7d']);
		$this->assertSame(1, $stats['system_unknown_7d']);
		$this->assertArrayNotHasKey('app_unknown_30d', $stats);
		$this->assertArrayNotHasKey('system_unknown_30d', $stats);
	}

	public function testAccountsDifferingInCaseAreOneMember(): void {
		$before = $this->service->getCurrentStats()['accounts'];
		$this->member('teststats1');
		$this->member('TestStats1!duplicate');
		$this->token('teststats1', self::ANDROID, self::NOW);
		$this->token('TestStats1', self::ANDROID, self::NOW);

		$stats = $this->service->getCurrentStats();
		$this->assertSame($before + 1, $stats['accounts']);
		$this->assertSame(1, $stats['active_1d']);
		$this->assertSame(1, $stats['app_android_1d']);
	}

	public function testNumericUids(): void {
		// PHP turns numeric array keys into ints.
		$qb = $this->connection->getQueryBuilder();
		$delete = $qb->delete('user_vo')->where($qb->expr()->eq('uid', $qb->createNamedParameter('987654321')));
		$delete->executeStatement();
		$this->member('987654321');
		$this->token('987654321', self::ANDROID, self::NOW);
		$this->config->setUserValue('987654321', 'login', 'lastLogin', (string)self::NOW);
		try {
			$this->assertSame(1, $this->service->getCurrentStats()['active_1d']);
		} finally {
			$this->config->deleteUserValue('987654321', 'login', 'lastLogin');
			$delete->executeStatement();
			$qb = $this->connection->getQueryBuilder();
			$qb->delete('authtoken')->where($qb->expr()->eq('uid', $qb->createNamedParameter('987654321')))->executeStatement();
		}
	}

	public function testOneSnapshotPerDay(): void {
		$days = $this->service->getRecordingStatus()['days'];
		$this->member('teststats1');
		$this->token('teststats1', self::ANDROID, self::NOW - 1);

		$this->assertTrue($this->service->recordDailyStats());
		$this->now += 3600;
		$this->assertFalse($this->service->recordDailyStats());
		$this->now += self::DAY;
		$this->assertTrue($this->service->recordDailyStats());
		$status = $this->service->getRecordingStatus();
		$this->assertSame([$days + 2, '2037-01-02'], [$status['days'], $status['last_day']]);

		$lines = explode("\n", trim($this->service->getDailyStatsAsCsv()));
		$header = explode(',', $lines[0]);
		$this->assertSame(['date', ...UsageStatsService::metricNames()], $header);
		[$first, $second] = array_map(
			static fn (string $line) => array_combine($header, explode(',', $line)),
			array_slice($lines, -2)
		);
		$this->assertSame(['2037-01-01', '1', '1'], [$first['date'], $first['app_android_1d'], $first['app_android_7d']]);
		$this->assertSame(['2037-01-02', '0', '1'], [$second['date'], $second['app_android_1d'], $second['app_android_7d']]);
	}

	public function testSnapshotCoversTheWholeDayThatJustEnded(): void {
		$this->member('teststats1');
		$this->token('teststats1', self::ANDROID, self::NOW - self::DAY); // first second of that day
		$this->member('teststats2');
		$this->token('teststats2', self::DESKTOP, self::NOW - self::DAY - 1);

		$this->now += 2 * 3600;
		$this->assertTrue($this->service->recordDailyStats());

		$lines = explode("\n", trim($this->service->getDailyStatsAsCsv()));
		$row = array_combine(explode(',', $lines[0]), explode(',', end($lines)));
		$this->assertSame(['2037-01-01', '1', '2'], [$row['date'], $row['active_1d'], $row['active_7d']]);
	}

	public function testNoSnapshotLongAfterMidnight(): void {
		$this->now += 2 * 3600 + 1;
		$this->assertFalse($this->service->recordDailyStats());
		$this->assertStringNotContainsString("\n2037-", $this->service->getDailyStatsAsCsv());
	}

	public function testMetricMissingOnADayIsEmptyInTheCsv(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('user_vo_daily_stats')->values([
			'stat_day' => $qb->createNamedParameter('2037-05-05'),
			'metric' => $qb->createNamedParameter('accounts'),
			'metric_value' => $qb->createNamedParameter(3, \PDO::PARAM_INT),
		])->executeStatement();

		$lines = explode("\n", trim($this->service->getDailyStatsAsCsv()));
		$this->assertStringStartsWith('2037-05-05,3,,', end($lines));
	}

	/** Another cron process saves the same day between the check and the insert. */
	public function testLosingTheRaceLeavesTheOtherSnapshotAlone(): void {
		$time = $this->time();
		$other = $this->service;
		$classifier = new class($other) extends ClientClassifier {
			private ?UsageStatsService $other;
			public function __construct(UsageStatsService $other) {
				$this->other = $other;
			}
			public function classify(string $name, bool $session): array {
				$other = $this->other;
				$this->other = null;
				$other?->recordDailyStats();
				return parent::classify($name, $session);
			}
		};
		$this->member('teststats1');
		$this->token('teststats1', self::ANDROID, self::NOW);

		$service = new UsageStatsService($this->connection, $this->config, $time, $classifier);
		$this->assertFalse($service->recordDailyStats());
		$this->assertFalse($this->connection->inTransaction());
		$this->assertStringContainsString("\n2037-01-01,", $this->service->getDailyStatsAsCsv());
	}

	public function testJobAndSettings(): void {
		$configService = new ConfigService($this->config);
		$job = new DailyStatsJob($this->time(), $configService, $this->service, $this->createMock(AuditLogService::class));
		$run = fn () => $job->start($this->createMock(IJobList::class));
		$days = fn () => $this->service->getRecordingStatus()['days'];
		$before = $days();

		$this->controller(['enabled' => false])->saveSettings();
		$run();
		$this->assertSame($before, $days());

		$this->controller(['enabled' => true])->saveSettings();
		$this->now += 3600;
		$run();
		$this->assertSame($before + 1, $days());
	}

	public function testChangingTheSettingIsAudited(): void {
		$this->auditLog = $this->createMock(AuditLogService::class);
		$this->auditLog->expects($this->once())->method('log')
			->with('config_changed', null, null, $this->stringContains('turned off'));
		$this->controller(['enabled' => true])->saveSettings(); // on already: no entry
		$this->controller(['enabled' => false])->saveSettings();
	}

	public function testFailedSnapshotIsAudited(): void {
		$service = $this->createMock(UsageStatsService::class);
		$service->method('recordDailyStats')->willThrowException(new \RuntimeException('database gone'));
		$auditLog = $this->createMock(AuditLogService::class);
		$auditLog->expects($this->once())->method('log')
			->with('daily_stats_failed', null, null, $this->stringContains('database gone'));

		$job = new DailyStatsJob($this->time(), new ConfigService($this->config), $service, $auditLog);
		$job->start($this->createMock(IJobList::class));
	}

	public function testInvalidSettingChangesNothing(): void {
		foreach ([[], ['enabled' => ''], ['enabled' => 'maybe']] as $params) {
			$this->assertSame(400, $this->controller($params)->saveSettings()->getStatus());
		}
		$this->assertTrue($this->controller()->current()->getData()['recording_enabled']);

		$this->assertSame(200, $this->controller(['enabled' => 'false'])->saveSettings()->getStatus());
		$this->assertFalse($this->controller()->current()->getData()['recording_enabled']);
	}

	public function testRecordingIsOnByDefault(): void {
		$before = $this->service->getRecordingStatus()['days'];
		$job = new DailyStatsJob($this->time(), new ConfigService($this->config), $this->service, $this->createMock(AuditLogService::class));
		$job->start($this->createMock(IJobList::class));
		$this->assertSame($before + 1, $this->service->getRecordingStatus()['days']);
	}

	/** /apps/user_vo/admin renders the settings page's template and needs its values. */
	public function testAdminPageShowsTheSavedSettings(): void {
		(new ConfigService($this->config))->set('enable_daily_stats', 'false');
		$params = \OC::$server->get(\OCA\UserVO\Controller\AdminController::class)->index()->getParams();
		$this->assertFalse($params['daily_stats_enabled']);
		$this->assertArrayHasKey('nightly_sync', $params);
	}

	public function testEndpoints(): void {
		$data = $this->controller()->current()->getData();
		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('active_30d', $data['stats']);
		$this->assertArrayHasKey('days', $data['recorded']);

		$this->service->recordDailyStats();
		$download = $this->controller()->download();
		$this->assertStringContainsString('2037-01-01,', $download->render());
		$this->assertStringContainsString('.csv', $download->getHeaders()['Content-Disposition']);
	}

	private function controller(array $params = []): UsageStatsController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $params[$key] ?? $default);
		return new UsageStatsController(
			'user_vo',
			$request,
			$this->service,
			new ConfigService($this->config),
			$this->auditLog ?? $this->createMock(AuditLogService::class),
			$this->createMock(LoggerInterface::class)
		);
	}
}
