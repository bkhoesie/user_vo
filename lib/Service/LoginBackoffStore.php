<?php
declare(strict_types=1);

namespace OCA\UserVO\Service;

use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IMemcache;

/**
 * Short-lived flags that limit VerifyLogin calls while VereinOnline is
 * unavailable (see UserVOAuth::checkCanonicalPassword()). Kept in the
 * distributed memcache; without one, in a single app config value, so the
 * limits still apply. That fallback is not atomic: add() and
 * removeIfEquals() are best effort there.
 *
 * @psalm-suppress DeprecatedMethod IConfig app values: IAppConfig's typed API needs NC 29.
 */
class LoginBackoffStore {
    private const APP_CONFIG_KEY = 'login_backoff';
    /** Bounded entries kept in the app config fallback; the soonest to expire go first. */
    private const MAX_BOUNDED_ENTRIES = 100;

    private ?IMemcache $cache;
    private IConfig $config;

    public function __construct(ICacheFactory $cacheFactory, IConfig $config) {
        $cache = $cacheFactory->isAvailable() ? $cacheFactory->createDistributed('user_vo-login') : null;
        $this->cache = $cache instanceof IMemcache ? $cache : null;
        $this->config = $config;
    }

    public function get(string $key): ?string {
        if ($this->cache !== null) {
            $value = $this->cache->get($key);
            return $value === null ? null : (string)$value;
        }
        $entries = $this->load();
        return isset($entries[$key]) ? $entries[$key]['v'] : null;
    }

    /**
     * @param bool $bounded Entry may be dropped early from the app config
     *     fallback when there are too many (one per login name, say).
     */
    public function set(string $key, string $value, int $ttl, bool $bounded = false): void {
        if ($this->cache !== null) {
            $this->cache->set($key, $value, $ttl);
            return;
        }
        $entries = $this->load();
        $entries[$key] = ['v' => $value, 'x' => $this->now() + $ttl, 'b' => $bounded];
        $this->save($entries);
    }

    /** Sets the key only if it is not set. @return bool Whether it was set. */
    public function add(string $key, string $value, int $ttl): bool {
        if ($this->cache !== null) {
            return (bool)$this->cache->add($key, $value, $ttl);
        }
        if ($this->get($key) !== null) {
            return false;
        }
        $this->set($key, $value, $ttl);
        return true;
    }

    public function remove(string $key): void {
        if ($this->cache !== null) {
            $this->cache->remove($key);
            return;
        }
        $entries = $this->load();
        if (isset($entries[$key])) {
            unset($entries[$key]);
            $this->save($entries);
        }
    }

    /** Removes the key only if it still holds $value, e.g. a lock this request took. */
    public function removeIfEquals(string $key, string $value): void {
        if ($this->cache !== null) {
            $this->cache->cad($key, $value);
            return;
        }
        if ($this->get($key) === $value) {
            $this->remove($key);
        }
    }

    /**
     * Deletes the app config value once everything in it has expired, so it
     * doesn't stay behind after an outage.
     *
     * @return array<string, array{v: string, x: int, b: bool}> Unexpired entries.
     */
    private function load(): array {
        $raw = $this->config->getAppValue('user_vo', self::APP_CONFIG_KEY, '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        $entries = [];
        if (is_array($decoded)) {
            $now = $this->now();
            foreach ($decoded as $key => $entry) {
                if (is_array($entry) && isset($entry['v'], $entry['x']) && is_string($entry['v'])
                    && is_int($entry['x']) && $entry['x'] > $now) {
                    $entries[(string)$key] = ['v' => $entry['v'], 'x' => $entry['x'], 'b' => !empty($entry['b'])];
                }
            }
        }
        if ($entries === []) {
            $this->config->deleteAppValue('user_vo', self::APP_CONFIG_KEY);
        }
        return $entries;
    }

    /** @param array<string, array{v: string, x: int, b: bool}> $entries */
    private function save(array $entries): void {
        $bounded = array_filter($entries, static fn (array $entry): bool => $entry['b']);
        if (count($bounded) > self::MAX_BOUNDED_ENTRIES) {
            uasort($bounded, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            foreach (array_slice(array_keys($bounded), 0, count($bounded) - self::MAX_BOUNDED_ENTRIES) as $key) {
                unset($entries[$key]);
            }
        }
        if ($entries === []) {
            $this->config->deleteAppValue('user_vo', self::APP_CONFIG_KEY);
            return;
        }
        $this->config->setAppValue('user_vo', self::APP_CONFIG_KEY, (string)json_encode($entries));
    }

    /** Overridden in tests. */
    protected function now(): int {
        return time();
    }
}
