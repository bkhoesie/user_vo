<?php
declare(strict_types=1);

namespace OCA\UserVO\Service;

use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IMemcache;

/**
 * Short-lived flags that limit VerifyLogin calls while VereinOnline is
 * unavailable (see UserVOAuth::checkCanonicalPassword()). Kept in the
 * distributed memcache; without one, in the user_vo_login_backoff table,
 * where add() and removeIfEquals() are single atomic statements too.
 */
class LoginBackoffStore {
    private const TABLE = 'user_vo_login_backoff';

    private ?IMemcache $cache;
    private IDBConnection $db;

    public function __construct(ICacheFactory $cacheFactory, IDBConnection $db) {
        $cache = $cacheFactory->isAvailable() ? $cacheFactory->createDistributed('user_vo-login') : null;
        $this->cache = $cache instanceof IMemcache ? $cache : null;
        $this->db = $db;
    }

    public function get(string $key): ?string {
        if ($this->cache !== null) {
            $value = $this->cache->get($key);
            return $value === null ? null : (string)$value;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('backoff_value')->from(self::TABLE)
            ->where($qb->expr()->eq('backoff_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $value = $result->fetchOne();
        $result->closeCursor();
        return $value === false ? null : (string)$value;
    }

    public function set(string $key, string $value, int $ttl): void {
        if ($this->cache !== null) {
            $this->cache->set($key, $value, $ttl);
            return;
        }
        $this->deleteExpired();
        $this->remove($key);
        // A concurrent set() of the same key may win; its value is as good.
        $this->insert($key, $value, $ttl);
    }

    /** Sets the key only if it is not set. @return bool Whether it was set. */
    public function add(string $key, string $value, int $ttl): bool {
        if ($this->cache !== null) {
            return (bool)$this->cache->add($key, $value, $ttl);
        }
        $this->deleteExpired();
        return $this->insert($key, $value, $ttl);
    }

    public function remove(string $key): void {
        if ($this->cache !== null) {
            $this->cache->remove($key);
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('backoff_key', $qb->createNamedParameter($key)))
            ->executeStatement();
    }

    /** Removes the key only if it still holds $value, e.g. a lock this request took. */
    public function removeIfEquals(string $key, string $value): void {
        if ($this->cache !== null) {
            $this->cache->cad($key, $value);
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('backoff_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->eq('backoff_value', $qb->createNamedParameter($value)))
            ->executeStatement();
    }

    /** @return bool False if the key exists already (the primary key makes this atomic). */
    private function insert(string $key, string $value, int $ttl): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::TABLE)->values([
            'backoff_key' => $qb->createNamedParameter($key),
            'backoff_value' => $qb->createNamedParameter($value),
            'expires_at' => $qb->createNamedParameter($this->now() + $ttl, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $qb->executeStatement();
            return true;
        } catch (DBException $e) {
            if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false;
            }
            throw $e;
        }
    }

    /** Rows are only written during outages, so cleaning up on write keeps the table small. */
    private function deleteExpired(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->lte('expires_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /** Overridden in tests. */
    protected function now(): int {
        return time();
    }
}
