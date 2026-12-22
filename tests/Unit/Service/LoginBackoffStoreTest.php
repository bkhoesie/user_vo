<?php
namespace OCA\UserVO\Tests\Unit\Service;

use OCA\UserVO\Service\LoginBackoffStore;
use OCP\ICacheFactory;
use OCP\IConfig;
use Test\TestCase;

/** The app config fallback, used when the server has no memcache. */
class LoginBackoffStoreTest extends TestCase {
    /** @var array<string, string> app config values of user_vo */
    private array $appConfig = [];
    private int $now = 1000000;
    private int $configWrites = 0;

    private function store(bool $memcache = false): LoginBackoffStore {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            fn($app, $key, $default = '') => $this->appConfig[$key] ?? $default
        );
        $config->method('setAppValue')->willReturnCallback(function ($app, $key, $value) {
            $this->configWrites++;
            $this->appConfig[$key] = $value;
        });
        $config->method('deleteAppValue')->willReturnCallback(function ($app, $key) {
            $this->configWrites++;
            unset($this->appConfig[$key]);
        });
        $factory = $this->createMock(ICacheFactory::class);
        $factory->method('isAvailable')->willReturn($memcache);
        $factory->method('createDistributed')->willReturn(new \OC\Memcache\ArrayCache('user_vo-login-unit'));

        $test = $this;
        return new class($factory, $config, $test) extends LoginBackoffStore {
            private LoginBackoffStoreTest $test;
            public function __construct(ICacheFactory $factory, IConfig $config, LoginBackoffStoreTest $test) {
                parent::__construct($factory, $config);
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

    public function testEntriesExpireAndTheValueIsDeletedAfterwards(): void {
        $store = $this->store();
        $store->set('down', '1', 60);
        $this->now += 59;
        $this->assertSame('1', $this->store()->get('down'));
        $this->now += 1;
        $this->assertNull($this->store()->get('down'));
        $this->assertArrayNotHasKey('login_backoff', $this->appConfig);
    }

    public function testAddOnlySetsAMissingKey(): void {
        $store = $this->store();
        $this->assertTrue($store->add('probe', 'a', 120));
        $this->assertFalse($store->add('probe', 'b', 120));
        $this->assertSame('a', $store->get('probe'));
        $this->now += 120;
        $this->assertTrue($store->add('probe', 'b', 120));
    }

    public function testRemoveIfEqualsLeavesAnotherOwnersValue(): void {
        foreach ([false, true] as $memcache) {
            $store = $this->store($memcache);
            $store->set('probe', 'theirs', 120);
            $store->removeIfEquals('probe', 'mine');
            $this->assertSame('theirs', $store->get('probe'));
            $store->removeIfEquals('probe', 'theirs');
            $this->assertNull($store->get('probe'));
        }
    }

    public function testBoundedEntriesAreCappedWithoutTouchingOthers(): void {
        $store = $this->store();
        $store->set('down', '1', 10);
        for ($i = 0; $i < 105; $i++) {
            $store->set("name$i", '1', 60 + $i, true);
        }
        $entries = json_decode($this->appConfig['login_backoff'], true);
        $this->assertCount(101, $entries);
        $this->assertArrayHasKey('down', $entries);
        $this->assertArrayNotHasKey('name4', $entries, 'soonest to expire go first');
        $this->assertArrayHasKey('name5', $entries);
    }

    public function testMemcacheIsUsedWhenAvailable(): void {
        $store = $this->store(true);
        $store->set('down', '1', 60);
        $this->assertTrue($store->add('probe', 'a', 120));
        $this->assertSame('1', $store->get('down'));
        $this->assertSame(0, $this->configWrites);
    }
}
