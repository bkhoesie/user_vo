<?php
namespace OCA\UserVO\Tests\Integration\Service;

use OCA\UserVO\Service\LoginBackoffStore;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IMemcache;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * LoginBackoffStore without a memcache (the user_vo_login_backoff table),
 * and that it uses the memcache when there is one.
 *
 * @group DB
 */
class LoginBackoffStoreTest extends TestCase {
	private IDBConnection $connection;
	private int $now = 1000000;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = \OC::$server->get(IDBConnection::class);
		$this->connection->getQueryBuilder()->delete('user_vo_login_backoff')->executeStatement();
	}

	protected function tearDown(): void {
		$this->connection->getQueryBuilder()->delete('user_vo_login_backoff')->executeStatement();
		parent::tearDown();
	}

	/** Each call is a separate store, like separate requests. */
	private function store(bool $memcache = false): LoginBackoffStore {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn($memcache);
		$factory->method('createDistributed')->willReturn(new \OC\Memcache\ArrayCache('user_vo-login-test'));
		$test = $this;
		return new class($factory, $this->connection, $test) extends LoginBackoffStore {
			private LoginBackoffStoreTest $test;
			public function __construct(ICacheFactory $factory, IDBConnection $db, LoginBackoffStoreTest $test) {
				parent::__construct($factory, $db, \OC::$server->get(LoggerInterface::class));
				$this->test = $test;
			}
			protected function now(): int {
				return $this->test->now();
			}
		};
	}

	public function now(): int {
		return $this->now;
	}

	private function rowCount(): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('user_vo_login_backoff');
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function testEntriesExpire(): void {
		$this->store()->set('down', '1', 60);
		$this->now += 59;
		$this->assertSame('1', $this->store()->get('down'));
		$this->now += 1;
		$this->assertNull($this->store()->get('down'));
	}

	public function testSetReplacesTheValue(): void {
		$this->store()->set('down', '1', 60);
		$this->store()->set('down', '2', 60);
		$this->assertSame('2', $this->store()->get('down'));
	}

	public function testAddOnlySetsAMissingOrExpiredKey(): void {
		$this->assertTrue($this->store()->add('probe', 'a', 120));
		$this->assertFalse($this->store()->add('probe', 'b', 120));
		$this->assertSame('a', $this->store()->get('probe'));
		$this->now += 120;
		$this->assertTrue($this->store()->add('probe', 'b', 120));
		$this->assertSame('b', $this->store()->get('probe'));
	}

	public function testRemoveIfEqualsLeavesAnotherOwnersValue(): void {
		foreach ([false, true] as $memcache) {
			$store = $this->store($memcache);
			$store->set('probe', 'theirs', 120);
			$store->removeIfEquals('probe', 'mine');
			$this->assertSame('theirs', $store->get('probe'), $memcache ? 'memcache' : 'table');
			$store->removeIfEquals('probe', 'theirs');
			$this->assertNull($store->get('probe'), $memcache ? 'memcache' : 'table');
		}
	}

	public function testExpiredRowsAreDeletedOnTheNextWrite(): void {
		for ($i = 0; $i < 5; $i++) {
			$this->store()->set("name$i", '1', 60);
		}
		$this->now += 60;
		$this->store()->set('down', '1', 60);
		$this->assertSame(1, $this->rowCount());
	}

	public function testDatabaseErrorsCountAsNoFlag(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willThrowException(new \Exception('table missing'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(5))->method('error');
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(false);
		$store = new LoginBackoffStore($factory, $db, $logger);

		$store->set('down', '1', 60);
		$this->assertNull($store->get('down'));
		$this->assertTrue($store->add('probe', 'a', 120), 'a login must not wait for a lock nobody holds');
		$store->removeIfEquals('probe', 'a');
		$store->remove('down');
	}

	public function testMemcachedFailureCountsAsNoFlag(): void {
		$cache = $this->createMock(IMemcache::class);
		$cache->method('get')->willReturn(false);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($cache);
		$store = new LoginBackoffStore($factory, $this->connection, $this->createMock(LoggerInterface::class));
		$this->assertNull($store->get('down'));
	}

	public function testMemcacheIsUsedWhenAvailable(): void {
		$store = $this->store(true);
		$store->set('down', '1', 60);
		$this->assertTrue($store->add('probe', 'a', 120));
		$this->assertFalse($store->add('probe', 'b', 120));
		$this->assertSame('1', $store->get('down'));
		$this->assertSame(0, $this->rowCount());
	}
}
