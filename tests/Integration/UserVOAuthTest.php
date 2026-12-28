<?php
namespace OCA\UserVO\Tests\Integration;

use OCA\UserVO\Service\ApiClient;
use OCA\UserVO\Service\Exception\VoApiUnavailableException;
use OCA\UserVO\Service\Exception\VoApiUnreachableException;
use OCA\UserVO\Service\Exception\VoLoginUnavailableException;
use OCA\UserVO\Service\LoginBackoffStore;
use OCA\UserVO\UserVOAuth;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use Test\TestCase;

/**
 * Integration tests for UserVOAuth's login flow (checkCanonicalPassword, via
 * the public checkPassword() it inherits from Base) - real database, mocked
 * VereinOnline API. Uses a distinctive uid prefix since UserVOAuth hardcodes
 * backend='user_vo', the same bucket real synced VO users live in when run
 * against a configured environment (e.g. stable33) - never touch unprefixed rows.
 *
 * @group DB
 */
class UserVOAuthTest extends TestCase {
	private const UID_PREFIX = 'zzz_test_uservoauth_';

	private const GROUP_PREFIX = 'test_uva_';

	private IDBConnection $connection;
	private IUserManager $userManager;
	private IGroupManager $groupManager;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = \OC::$server->get(IDBConnection::class);
		$this->userManager = \OC::$server->get(IUserManager::class);
		$this->groupManager = \OC::$server->get(IGroupManager::class);
		$this->cleanupTestData();
	}

	protected function tearDown(): void {
		$this->cleanupTestData();
		parent::tearDown();
	}

	private function cleanupTestData(): void {
		$this->connection->getQueryBuilder()->delete('user_vo_login_backoff')->executeStatement();

		$qb = $this->connection->getQueryBuilder();
		$qb->delete('user_vo')
			->where($qb->expr()->eq('backend', $qb->createNamedParameter('user_vo')))
			->andWhere($qb->expr()->like('uid', $qb->createNamedParameter(self::UID_PREFIX . '%')))
			->executeStatement();

		foreach ($this->userManager->search(self::UID_PREFIX) as $user) {
			$user->delete();
		}

		$qb = $this->connection->getQueryBuilder();
		$qb->delete('user_vo_audit_log')
			->where($qb->expr()->like('uid', $qb->createNamedParameter(self::UID_PREFIX . '%')))
			->executeStatement();

		$qb = $this->connection->getQueryBuilder();
		$qb->delete('user_vo_groups')
			->where($qb->expr()->like('vo_group_id', $qb->createNamedParameter(self::GROUP_PREFIX . '%')))
			->executeStatement();

		foreach ($this->groupManager->search('uservo_' . self::GROUP_PREFIX) as $group) {
			$group->delete();
		}
	}

	private function createManagedGroupWithRealNcGroup(string $voGroupId): string {
		$ncGroupId = 'uservo_' . $voGroupId;
		$this->groupManager->createGroup($ncGroupId);
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('user_vo_groups')
			->values([
				'vo_group_id' => $qb->createNamedParameter($voGroupId),
				'vo_group_name' => $qb->createNamedParameter('Test UserVOAuth Group'),
				'nc_group_id' => $qb->createNamedParameter($ncGroupId),
				'deleted_in_vo' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			])
			->executeStatement();
		return $ncGroupId;
	}

	/** @return array{0: int, 1: int} [dirty_seq, clean_seq] */
	private function readSeqs(string $voGroupId): array {
		$qb = $this->connection->getQueryBuilder();
		$row = $qb->select('dirty_seq', 'clean_seq')
			->from('user_vo_groups')
			->where($qb->expr()->eq('vo_group_id', $qb->createNamedParameter($voGroupId)))
			->executeQuery()->fetch();
		return [(int)$row['dirty_seq'], (int)$row['clean_seq']];
	}

	private function isUserInNcGroup(string $uid, string $gid): bool {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('uid')->from('group_user')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('gid', $qb->createNamedParameter($gid)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row !== false;
	}

	private function invokeSyncUserGroupsOnLogin(UserVOAuth $auth, string $uid, array $voUserData): void {
		$ref = new \ReflectionMethod(UserVOAuth::class, 'syncUserGroupsOnLogin');
		$ref->setAccessible(true);
		$ref->invoke($auth, $uid, $voUserData);
	}

	/** Shared by every backend a test builds, so the "VO down" flag carries over between them. */
	private ?LoginBackoffStore $loginCache = null;
	/** Remote address of the requests the next backend built sees. */
	private string $clientAddress = '192.0.2.1';
	/** VerifyLogin calls that reached the mocked ApiClient. */
	private int $verifyLoginCalls = 0;

	private function authWithMockedApiClient(callable $makeRequestCallback): UserVOAuth {
		$auth = new UserVOAuth('https://vo.test/org', 'apiuser', 'apipass');

		$apiClient = $this->getMockBuilder(ApiClient::class)
			->disableOriginalConstructor()
			->getMock();
		$apiClient->method('makeRequest')->willReturnCallback($makeRequestCallback);
		// Same callback; null stands for "VO unreachable". To simulate VO
		// answering unusably, the callback throws VoApiUnavailableException.
		$apiClient->method('makeRequestWithRetry')->willReturnCallback(
			function (...$args) use ($makeRequestCallback) {
				$this->verifyLoginCalls++;
				$result = $makeRequestCallback(...$args);
				if ($result === null) {
					throw new VoApiUnreachableException('API request failed: Connection refused');
				}
				return $result;
			}
		);

		$ref = new \ReflectionProperty(UserVOAuth::class, 'apiClient');
		$ref->setAccessible(true);
		$ref->setValue($auth, $apiClient);

		// In-memory cache: CI may run without any memcache configured.
		$this->loginCache ??= $this->backoffStore(true);
		$ref = new \ReflectionProperty(UserVOAuth::class, 'loginCache');
		$ref->setAccessible(true);
		$ref->setValue($auth, $this->loginCache);

		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn($this->clientAddress);
		$ref = new \ReflectionProperty(UserVOAuth::class, 'request');
		$ref->setAccessible(true);
		$ref->setValue($auth, $request);

		return $auth;
	}

	/** @param bool $memcache false: as on a server without any memcache configured */
	private function backoffStore(bool $memcache): LoginBackoffStore {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn($memcache);
		$factory->method('createDistributed')->willReturn(new \OC\Memcache\ArrayCache('user_vo-login-test'));
		return new LoginBackoffStore($factory, $this->connection, \OC::$server->get(\Psr\Log\LoggerInterface::class));
	}

	private function userExistsInDb(string $uid): bool {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('uid')->from('user_vo')
			->where($qb->expr()->eq('backend', $qb->createNamedParameter('user_vo')))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		return $qb->executeQuery()->fetch() !== false;
	}

	/** @return list<string> event types logged for $uid, oldest first */
	private function auditEventTypes(string $uid): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('event_type')->from('user_vo_audit_log')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->orderBy('id', 'ASC');
		return array_map(fn($row) => $row['event_type'], $qb->executeQuery()->fetchAll());
	}

	/** An existing user of this backend, the only kind that can hold app passwords. */
	private function knownUser(string $name): string {
		$uid = self::UID_PREFIX . $name;
		(new UserVOAuth('https://vo.test/org', 'apiuser', 'apipass'))->storeUser($uid);
		$this->assertTrue($this->userExistsInDb($uid));
		return $uid;
	}

	/**
	 * Runs checkPassword() and asserts it throws instead of returning a verdict.
	 * @param bool $audited false: another entry within 15 min suppressed this one
	 */
	private function assertLoginUndecided(UserVOAuth $auth, string $uid, bool $audited = true): void {
		try {
			$auth->checkPassword($uid, 'anypassword');
			$this->fail('checkPassword() must throw when VereinOnline gives no definitive answer');
		} catch (VoLoginUnavailableException $e) {
			// Shown to unauthenticated WebDAV clients: no VO details.
			$this->assertSame('VereinOnline is currently unavailable, please try again later', $e->getMessage());
			$this->assertNull($e->getPrevious());
		}
		if ($audited) {
			$this->assertContains('login_vo_unavailable', $this->auditEventTypes($uid));
		}
	}

	public function testSuccessfulLoginReturnsUidAndStoresUser(): void {
		$uid = self::UID_PREFIX . 'success';

		$auth = $this->authWithMockedApiClient(function ($url, $data) use ($uid) {
			if (str_contains($url, 'VerifyLogin')) {
				return ['999'];
			}
			// GetMember lookup during syncUserData/fetchUserDataFromVO
			return ['id' => '999', 'userlogin' => $uid, 'vorname' => 'Test', 'nachname' => 'User'];
		});

		$result = $auth->checkPassword($uid, 'anypassword');

		$this->assertEquals($uid, $result);
		$this->assertTrue($this->userExistsInDb($uid));
	}

	/**
	 * Returning false here would make NC core mark app-password tokens
	 * invalid for good during its periodic re-check; throwing keeps them.
	 */
	public function testVoUnreachableThrowsForAKnownUser(): void {
		$uid = $this->knownUser('noresponse');
		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => null), $uid);
	}

	/**
	 * A name this backend doesn't know has no app passwords to keep, and a
	 * wrong password for a local (e.g. Database) account also lands here:
	 * false lets NC's brute-force throttle count the attempt.
	 */
	public function testVoUnreachableReturnsFalseForAnUnknownName(): void {
		$uid = self::UID_PREFIX . 'unknown_noresponse';

		$this->assertFalse($this->authWithMockedApiClient(fn() => null)->checkPassword($uid, 'anypassword'));
		$this->assertFalse($this->userExistsInDb($uid));
		$this->assertSame(['login_vo_unavailable'], $this->auditEventTypes($uid));
	}

	public function testVoErrorResponseThrowsForAKnownUser(): void {
		// VO answers wrong credentials with [""], so {"error": ...} is a VO-side problem.
		$uid = $this->knownUser('apierror');
		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => ['error' => 'Access denied']), $uid);
	}

	public function testUnexpectedVerifyLoginResponsesThrowForAKnownUser(): void {
		// Loop, not a data provider: not portable across this app's PHPUnit matrix.
		$cases = [
			'emptylist' => [],
			'object' => ['unexpected' => 'shape'],
			'nullentry' => [null],
			'nested' => [['999']],
			'emptyplusmore' => ['', 'x'],
		];
		foreach ($cases as $name => $response) {
			$this->loginCache = null; // fresh audit dedupe per case
			$uid = $this->knownUser('unexpected_' . $name);
			$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => $response), $uid);
		}
	}

	public function testFailedRequestSkipsVoForAWhileAndAuditsOnce(): void {
		$known = $this->knownUser('flag_known');
		$unknown = self::UID_PREFIX . 'flag_unknown';

		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => null), $known);
		$this->assertSame(1, $this->verifyLoginCalls);

		// Later requests, even with VO back, don't ask VO until the flag expires.
		$auth = $this->authWithMockedApiClient(fn() => ['999']);
		try {
			$auth->checkPassword($known, 'anypassword');
			$this->fail('expected VoLoginUnavailableException');
		} catch (VoLoginUnavailableException $e) {
			// expected
		}
		$this->assertFalse($auth->checkPassword($unknown, 'anypassword'));
		$this->assertSame(1, $this->verifyLoginCalls);

		$this->assertSame(['account_created', 'login_vo_unavailable'], $this->auditEventTypes($known));
		$this->assertSame([], $this->auditEventTypes($unknown));
	}

	public function testBadAnswerBacksOffOnlyForThatUser(): void {
		// A bad answer may depend on the request, so it must not block everyone.
		$cases = [
			'http500' => fn() => throw new VoApiUnavailableException('API request returned HTTP 500'),
			'errorshape' => fn() => ['error' => 'Access denied'],
			// Sent, but no answer: VO may e.g. stall requests for a name under attack.
			'readtimeout' => fn() => throw new VoApiUnavailableException('API request failed: cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received'),
		];
		foreach ($cases as $name => $badAnswer) {
			$this->loginCache = null;
			$this->verifyLoginCalls = 0;
			$affected = $this->knownUser('backoff_affected_' . $name);
			$other = $this->knownUser('backoff_other_' . $name);

			$this->assertLoginUndecided($this->authWithMockedApiClient($badAnswer), $affected);
			$this->assertSame(1, $this->verifyLoginCalls, $name);

			// VO back to normal: the affected user waits out the backoff, others don't.
			$auth = $this->authWithMockedApiClient(fn($url) => str_contains($url, 'VerifyLogin') ? ['999'] : null);
			try {
				$auth->checkPassword($affected, 'anypassword');
				$this->fail("$name: expected VoLoginUnavailableException");
			} catch (VoLoginUnavailableException $e) {
				// expected
			}
			$this->assertSame(1, $this->verifyLoginCalls, $name);
			$this->assertSame($other, $auth->checkPassword($other, 'anypassword'), $name);
			$this->assertSame(2, $this->verifyLoginCalls, $name);
		}
	}

	public function testBadAnswerDoesNotBlockTheSameNameFromAnotherAddress(): void {
		// Someone else making VO fail for this name must not lock out the user's own clients.
		$uid = $this->knownUser('backoff_address');
		$this->clientAddress = '198.51.100.7';
		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => ['error' => 'Access denied']), $uid);

		$this->clientAddress = '192.0.2.1';
		$auth = $this->authWithMockedApiClient(fn($url) => str_contains($url, 'VerifyLogin') ? ['999'] : null);
		$this->assertSame($uid, $auth->checkPassword($uid, 'anypassword'));
		$this->assertSame(2, $this->verifyLoginCalls);
	}

	public function testOnlyOneRequestAtATimeAsksVoAfterAnOutage(): void {
		$uid = $this->knownUser('probe');
		$auth = $this->authWithMockedApiClient(fn($url) => str_contains($url, 'VerifyLogin') ? ['999'] : null);
		$suffix = '_' . md5('https://vo.test/org');
		// VO was unreachable a while ago, and another request is asking it right now.
		$this->loginCache->set('vo_recovery' . $suffix, '1', 900);
		$this->loginCache->set('vo_probe' . $suffix, 'other-request', 120);

		try {
			$auth->checkPassword($uid, 'anypassword');
			$this->fail('expected VoLoginUnavailableException');
		} catch (VoLoginUnavailableException $e) {
			// expected
		}
		$this->assertSame(0, $this->verifyLoginCalls);

		// That probe is done: the next request asks VO, and VO's answer ends the recovery phase.
		$this->loginCache->remove('vo_probe' . $suffix);
		$this->assertSame($uid, $auth->checkPassword($uid, 'anypassword'));
		$this->assertSame(1, $this->verifyLoginCalls);
		$this->assertNull($this->loginCache->get('vo_recovery' . $suffix));
		$this->assertNull($this->loginCache->get('vo_probe' . $suffix));
	}

	private function clientKey(string $name, string $uid): string {
		return $name . '_' . md5($uid . "\0" . $this->clientAddress) . '_' . md5('https://vo.test/org');
	}

	public function testOnlyOneRequestAtATimeAsksVoPerNameAndAddressAfterABadAnswer(): void {
		foreach ([true, false] as $memcache) {
			$this->loginCache = $this->backoffStore($memcache);
			$this->verifyLoginCalls = 0;
			$uid = $this->knownUser('clientprobe_' . (int)$memcache);
			$other = $this->knownUser('clientprobe_other_' . (int)$memcache);
			$recovery = $this->clientKey('vo_undecided_recovery', $uid);
			$probe = $this->clientKey('vo_undecided_probe', $uid);

			$bad = $this->authWithMockedApiClient(fn() => ['error' => 'Access denied']);
			$this->assertLoginUndecided($bad, $uid, false);
			$this->assertNotNull($this->loginCache->get($recovery));

			// The 60 s are over, and another request of this client is asking VO.
			$this->loginCache->remove($this->clientKey('vo_undecided', $uid));
			$this->loginCache->set($probe, 'other-request', 120);
			$auth = $this->authWithMockedApiClient(fn($url) => str_contains($url, 'VerifyLogin') ? ['999'] : null);
			$this->assertLoginUndecided($auth, $uid, false);
			$this->assertSame(1, $this->verifyLoginCalls);
			$this->assertSame('other-request', $this->loginCache->get($probe));
			$this->assertSame($other, $auth->checkPassword($other, 'anypassword'));

			// Its probe is done: still no verdict keeps the phase, a verdict ends it.
			$this->loginCache->remove($probe);
			$this->assertLoginUndecided($bad, $uid, false);
			$this->assertNotNull($this->loginCache->get($recovery));
			$this->assertNull($this->loginCache->get($probe));
			$this->loginCache->remove($this->clientKey('vo_undecided', $uid));
			$this->assertSame($uid, $auth->checkPassword($uid, 'anypassword'));
			$this->assertNull($this->loginCache->get($recovery));
			$this->assertNull($this->loginCache->get($probe));
			$this->assertSame(4, $this->verifyLoginCalls);
		}
	}

	public function testClientProbeIsReleasedWhenTheGlobalProbeIsTaken(): void {
		$uid = $this->knownUser('clientprobe_global');
		$auth = $this->authWithMockedApiClient(fn() => ['999']);
		$suffix = '_' . md5('https://vo.test/org');
		$this->loginCache->set($this->clientKey('vo_undecided_recovery', $uid), '1', 900);
		$this->loginCache->set('vo_recovery' . $suffix, '1', 900);
		$this->loginCache->set('vo_probe' . $suffix, 'other-request', 120);

		$this->assertLoginUndecided($auth, $uid);
		$this->assertSame(0, $this->verifyLoginCalls);
		$this->assertNull($this->loginCache->get($this->clientKey('vo_undecided_probe', $uid)));
		$this->assertSame('other-request', $this->loginCache->get('vo_probe' . $suffix));
	}

	public function testProbeReleasesOnlyItsOwnLock(): void {
		$uid = $this->knownUser('probe_owner');
		$suffix = '_' . md5('https://vo.test/org');
		$auth = $this->authWithMockedApiClient(function ($url) use ($suffix) {
			// This probe outlived its lock, and another request took it.
			$this->loginCache->set('vo_probe' . $suffix, 'other-request', 120);
			return str_contains($url, 'VerifyLogin') ? ['999'] : null;
		});
		$this->loginCache->set('vo_recovery' . $suffix, '1', 900);

		$this->assertSame($uid, $auth->checkPassword($uid, 'anypassword'));
		$this->assertSame('other-request', $this->loginCache->get('vo_probe' . $suffix));
	}

	public function testLimitsApplyWithoutAMemcache(): void {
		$this->loginCache = $this->backoffStore(false);
		$known = $this->knownUser('nomemcache_known');
		$other = $this->knownUser('nomemcache_other');

		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => null), $known);
		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => ['999']), $other, false);
		$this->assertSame(1, $this->verifyLoginCalls);
		// Stored in the database, so other requests (other PHP processes) see it too.
		$this->loginCache = $this->backoffStore(false);
		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => ['999']), $known, false);
		$this->assertSame(1, $this->verifyLoginCalls);
		$this->assertSame(['account_created', 'login_vo_unavailable'], $this->auditEventTypes($known));
		$this->assertSame(['account_created'], $this->auditEventTypes($other));
	}

	public function testUnreachableVoStartsTheRecoveryPhase(): void {
		$uid = $this->knownUser('recovery');
		$this->assertLoginUndecided($this->authWithMockedApiClient(fn() => null), $uid);
		$suffix = '_' . md5('https://vo.test/org');
		$this->assertNotNull($this->loginCache->get('vo_down' . $suffix));
		$this->assertNotNull($this->loginCache->get('vo_recovery' . $suffix));
		$this->assertNull($this->loginCache->get('vo_probe' . $suffix), 'probe lock must be released');
	}

	public function testInvalidUtf8IsRejectedWithoutAskingVo(): void {
		$auth = $this->authWithMockedApiClient(fn() => ['999']);
		$this->assertFalse($auth->checkPassword(self::UID_PREFIX . "bad\xff", 'anypassword'));
		$this->assertFalse($auth->checkPassword(self::UID_PREFIX . 'badpassword', "pass\xff"));
		$this->assertSame(0, $this->verifyLoginCalls);
	}

	public function testRejectedCredentialsReturnFalse(): void {
		// Verified against the live API: both an unknown user and a wrong
		// password for an existing one return [""].
		$uid = $this->knownUser('emptyid');

		$auth = $this->authWithMockedApiClient(fn() => ['']);

		$this->assertFalse($auth->checkPassword($uid, 'wrongpassword'));
		$this->assertSame(['account_created', 'login_failed'], $this->auditEventTypes($uid));
	}

	/** NC core asks a second time with the URL-decoded password. */
	public function testRejectedPasswordIsSentToVoOnlyOncePerRequest(): void {
		$uid = self::UID_PREFIX . 'rejectedonce';
		$auth = $this->authWithMockedApiClient(fn() => ['']);

		$this->assertFalse($auth->checkPassword($uid, 'wrong'));
		$this->assertFalse($auth->checkPassword($uid, 'wrong'));
		$this->assertSame(1, $this->verifyLoginCalls);
		$this->assertSame(['login_failed'], $this->auditEventTypes($uid));

		// A password that really changes when decoded, or another name, is asked.
		$this->assertFalse($auth->checkPassword($uid, 'wrong%20one'));
		$this->assertFalse($auth->checkPassword($uid, 'wrong one'));
		$this->assertFalse($auth->checkPassword($uid . '2', 'wrong one'));
		$this->assertSame(4, $this->verifyLoginCalls);
	}

	/** Like NC's own callers: the password is a plain argument. */
	private function checkPasswordLikeCore(UserVOAuth $auth, string $uid, string $password): bool|string {
		return $auth->checkPassword($uid, $password);
	}

	public function testPasswordNeverReachesTheLog(): void {
		$password = 'Secret-Pw-1'; // traces cut arguments after 15 characters
		$known = $this->knownUser('logleak');
		$entries = [];
		$dispatcher = \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class);
		$listener = function (\OCP\Log\BeforeMessageLoggedEvent $event) use (&$entries) {
			$entries[] = json_encode($event->getMessage(), JSON_PARTIAL_OUTPUT_ON_ERROR);
		};
		$dispatcher->addListener(\OCP\Log\BeforeMessageLoggedEvent::class, $listener);
		$before = ini_set('zend.exception_ignore_args', '0');
		try {
			// VO down: whoever catches the exception logs it, e.g. NC's WebDAV code.
			try {
				$this->checkPasswordLikeCore($this->authWithMockedApiClient(fn() => null), $known, $password);
				$this->fail('expected VoLoginUnavailableException');
			} catch (VoLoginUnavailableException $e) {
				\OCP\Log\logger('user_vo')->error('caught by NC', ['exception' => $e]);
			}
			$this->assertSame('0', ini_get('zend.exception_ignore_args'), 'must be restored');

			// The sync after a successful login fails (a numeric userlogin is a TypeError).
			$this->loginCache = null;
			$auth = $this->authWithMockedApiClient(fn($url) => str_contains($url, 'VerifyLogin') ? ['999'] : ['id' => '999', 'userlogin' => 123]);
			$this->assertSame($known, $this->checkPasswordLikeCore($auth, $known, $password));
		} finally {
			ini_set('zend.exception_ignore_args', (string)$before);
			$dispatcher->removeListener(\OCP\Log\BeforeMessageLoggedEvent::class, $listener);
		}

		$log = implode("\n", $entries);
		$this->assertStringContainsString('caught by NC', $log);
		$this->assertStringContainsString('Failed to sync user data', $log);
		$this->assertStringContainsString('checkPasswordLikeCore', $log, 'the traces must be in the entries');
		$this->assertStringNotContainsString($password, $log);
	}

	public function testNumericVoIdIsAccepted(): void {
		$uid = self::UID_PREFIX . 'intid';

		$auth = $this->authWithMockedApiClient(function ($url) use ($uid) {
			if (str_contains($url, 'VerifyLogin')) {
				return [999];
			}
			return ['id' => '999', 'userlogin' => $uid, 'vorname' => 'Test', 'nachname' => 'User'];
		});

		$this->assertEquals($uid, $auth->checkPassword($uid, 'anypassword'));
	}

	public function testExtraEntriesAfterTheVoIdAreIgnored(): void {
		// Only ["<id>"] has been observed; the first entry decides, as before this check existed.
		$uid = self::UID_PREFIX . 'extraentries';

		$auth = $this->authWithMockedApiClient(function ($url) use ($uid) {
			if (str_contains($url, 'VerifyLogin')) {
				return ['999', '1000'];
			}
			return ['id' => '999', 'userlogin' => $uid, 'vorname' => 'Test', 'nachname' => 'User'];
		});

		$this->assertEquals($uid, $auth->checkPassword($uid, 'anypassword'));
	}

	public function testLoginSucceedsEvenWhenPostLoginMemberFetchFails(): void {
		// Authentication itself succeeded via VerifyLogin; a subsequent failure
		// fetching extended profile data must not fail the login.
		$uid = self::UID_PREFIX . 'memberfetchfails';

		$auth = $this->authWithMockedApiClient(function ($url) {
			if (str_contains($url, 'VerifyLogin')) {
				return ['999'];
			}
			return null; // GetMember fails
		});

		$result = $auth->checkPassword($uid, 'anypassword');

		$this->assertEquals($uid, $result, 'A successful VerifyLogin must succeed even if the follow-up GetMember call fails');
		$this->assertTrue($this->userExistsInDb($uid));
	}

	// --- hasBackendConflict() ---

	public function testHasBackendConflictFalseWhenNoAccountExistsAtAll(): void {
		$auth = new UserVOAuth('https://vo.test/org', 'apiuser', 'apipass');
		$this->assertFalse($auth->hasBackendConflict(self::UID_PREFIX . 'nobody'));
	}

	public function testHasBackendConflictFalseForAnAlreadyProvisionedUserVoAccount(): void {
		$uid = self::UID_PREFIX . 'ownaccount';
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('user_vo')->values([
			'uid' => $qb->createNamedParameter($uid),
			'backend' => $qb->createNamedParameter('user_vo'),
		])->executeStatement();

		$auth = new UserVOAuth('https://vo.test/org', 'apiuser', 'apipass');
		$this->assertFalse($auth->hasBackendConflict($uid), 'A uid this app\'s own backend already owns is not a conflict');
	}

	public function testHasBackendConflictTrueForARealAccountUnderADifferentBackend(): void {
		$uid = self::UID_PREFIX . 'otherbackend';
		$this->userManager->createUser($uid, 'irrelevant-password-123!');

		$auth = new UserVOAuth('https://vo.test/org', 'apiuser', 'apipass');
		$this->assertTrue($auth->hasBackendConflict($uid));
	}

	// --- login-time conflict guard (checkCanonicalPassword) ---

	/**
	 * VerifyLogin succeeding must not be enough to proceed if $uid already
	 * belongs to a different backend's real account - see
	 * hasBackendConflict()'s doc-comment for why this is more than cosmetic
	 * (NC core tries every registered backend's checkPassword() regardless
	 * of which one already "owns" a uid).
	 */
	public function testLoginFailsWhenUidBelongsToADifferentBackend(): void {
		$uid = self::UID_PREFIX . 'loginconflict';
		$this->userManager->createUser($uid, 'irrelevant-password-123!');

		$auth = $this->authWithMockedApiClient(fn() => ['999']); // VerifyLogin succeeds

		$result = $auth->checkPassword($uid, 'anypassword');

		$this->assertFalse($result, 'Login must be refused despite valid VO credentials');
		$this->assertFalse($this->userExistsInDb($uid), 'Must not create a user_vo row for a uid this app does not own');
	}

	/** Wrong guesses of the local password must keep counting in NC's brute-force throttle. */
	public function testNoVerdictReturnsFalseWhenUidBelongsToADifferentBackend(): void {
		$this->userManager->createUser(self::UID_PREFIX . 'undecidedconflict', 'irrelevant-password-123!');
		$uid = $this->knownUser('undecidedconflict');

		$this->assertFalse($this->authWithMockedApiClient(fn() => null)->checkPassword($uid, 'anypassword'));
		$this->assertContains('login_vo_unavailable', $this->auditEventTypes($uid));
	}

	// --- syncUserData() / updateVOMetadata() failure propagation ---

	/**
	 * updateVOMetadata() catches its own DB failures and reports them via
	 * its bool return rather than throwing - syncUserData() must propagate
	 * that into its own 'success', not hardcode true just because nothing
	 * threw. See UserSyncService::processSyncLoop()'s use of 'success'.
	 */
	public function testSyncUserDataReportsFailureWhenMetadataWriteFails(): void {
		$uid = self::UID_PREFIX . 'metadatawritefails';
		$this->userManager->createUser($uid, 'irrelevant-password-123!');

		$auth = $this->getMockBuilder(UserVOAuth::class)
			->setConstructorArgs(['https://vo.test/org', 'apiuser', 'apipass'])
			->onlyMethods(['updateVOMetadata'])
			->getMock();
		$auth->method('updateVOMetadata')->willReturn(false);

		$result = $auth->syncUserData($uid, ['id' => '999', 'username' => $uid, 'firstname' => 'Test', 'lastname' => 'User']);

		$this->assertFalse($result['success'], 'success must reflect the metadata write outcome, not just "did syncUserData() throw"');
		$this->assertFalse($result['nc_user_missing'] ?? false, 'the NC account does exist here - this must not be misreported as the other failure mode');
	}

	public function testLoginStillSucceedsForANonConflictingUid(): void {
		// Negative control for the test above - a uid with no pre-existing
		// account at all must still be able to log in normally.
		$uid = self::UID_PREFIX . 'nonconflict';

		$auth = $this->authWithMockedApiClient(function ($url) {
			if (str_contains($url, 'VerifyLogin')) {
				return ['999'];
			}
			return null;
		});

		$result = $auth->checkPassword($uid, 'anypassword');

		$this->assertEquals($uid, $result);
		$this->assertTrue($this->userExistsInDb($uid));
	}

	// --- syncUserGroupsOnLogin(): diff-only, and the self-heal it enables ---

	/**
	 * $oldVoGroupIds is derived from the user's actual current NC group
	 * memberships, not a cached VO snapshot - when nothing has changed on
	 * either side, the symmetric diff against $newVoGroupIds is empty, and
	 * the whole group-sync batch (a live VO call per group) must be skipped
	 * entirely, not just produce a no-op result. Asserted via the mocked
	 * ApiClient never being called at all, rather than indirectly via the
	 * ledger - see UserVOAuthDirtyMarkingTest for that side's own coverage.
	 */
	public function testLoginGroupSyncSkipsAllWorkWhenMembershipUnchanged(): void {
		$voGroupId = self::GROUP_PREFIX . 'diffonly_nochange';
		$ncGroupId = $this->createManagedGroupWithRealNcGroup($voGroupId);

		$uid = self::UID_PREFIX . 'diffonly_nochange';
		$this->userManager->createUser($uid, 'irrelevant-password-123!');
		$this->groupManager->get($ncGroupId)->addUser($this->userManager->get($uid));
		$this->assertTrue($this->isUserInNcGroup($uid, $ncGroupId), 'Precondition: user is already a member');

		$apiClient = $this->getMockBuilder(ApiClient::class)->disableOriginalConstructor()->getMock();
		$apiClient->expects($this->never())->method('makeRequest');
		$auth = new UserVOAuth('https://vo.test/org', 'apiuser', 'apipass');
		$ref = new \ReflectionProperty(UserVOAuth::class, 'apiClient');
		$ref->setAccessible(true);
		$ref->setValue($auth, $apiClient);

		// Same group membership VO already reports - nothing changed.
		$this->invokeSyncUserGroupsOnLogin($auth, $uid, ['group_ids' => $voGroupId]);

		[$dirty, $clean] = $this->readSeqs($voGroupId);
		$this->assertSame($dirty, $clean, 'No group sync must have run at all - nothing should have been dirtied either');
	}

	/**
	 * $oldVoGroupIds being derived from *live* NC group membership (not a
	 * cached value) is specifically what makes a manually-edited NC
	 * membership self-heal on the affected user's next login: VO's own
	 * group_ids didn't change, but the diff against actual NC membership
	 * still comes out non-empty, so the group still gets synced and the
	 * manual edit gets corrected. Diffing against a cached snapshot instead
	 * would silently break this property - see the class-level docblock on
	 * syncUserGroupsOnLogin() in lib/UserVOAuth.php.
	 */
	public function testLoginGroupSyncSelfHealsAfterManualNcGroupRemoval(): void {
		$voGroupId = self::GROUP_PREFIX . 'selfheal';
		$ncGroupId = $this->createManagedGroupWithRealNcGroup($voGroupId);

		$uid = self::UID_PREFIX . 'selfheal';
		$voUserId = 'vo_selfheal_user';
		$this->userManager->createUser($uid, 'irrelevant-password-123!');
		// VO's own record already links this uid to a VO member id - as if
		// set up by a prior real login - but NC membership was manually
		// removed since (an admin edit VO never saw).
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('user_vo')->values([
			'uid' => $qb->createNamedParameter($uid),
			'backend' => $qb->createNamedParameter('user_vo'),
			'vo_user_id' => $qb->createNamedParameter($voUserId),
		])->executeStatement();
		$this->assertFalse($this->isUserInNcGroup($uid, $ncGroupId), 'Precondition: user is NOT currently an NC member of the group');

		$auth = $this->authWithMockedApiClient(function (string $url) use ($voGroupId, $voUserId) {
			if (str_contains($url, 'GetGroups')) {
				return [['id' => $voGroupId, 'name' => 'Test UserVOAuth Group', 'parentid' => null, 'pos' => 1]];
			}
			if (str_contains($url, 'GetMembers')) {
				return [['id' => $voUserId, 'name' => 'Self, Heal']];
			}
			return null;
		});

		// VO still reports this group as membership for this user.
		$this->invokeSyncUserGroupsOnLogin($auth, $uid, ['group_ids' => $voGroupId]);

		$this->assertTrue($this->isUserInNcGroup($uid, $ncGroupId), 'The manually-removed membership must have been restored by this login\'s sync');
	}
}
