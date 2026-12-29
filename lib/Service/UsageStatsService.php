<?php
declare(strict_types=1);

namespace OCA\UserVO\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Token\IToken;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * How many VO members use Nextcloud, and with which apps and systems.
 *
 * Reads Nextcloud's login tokens (oc_authtoken, read-only: there is no public
 * API to list all of them) and each member's last login. Only totals get
 * stored, never names or client strings.
 *
 * Every snapshot stores all periods, since members active in 30 days can't be
 * worked out from daily totals. Nextcloud deletes browser sessions on logout
 * or after 1-15 idle days, so browser and system counts are minimums. The last
 * login makes up for most of that in the overall active counts, but it is the
 * login's date, not the date the session was last used.
 */
class UsageStatsService {
    private const PERIOD_DAYS = [1, 7, 30];
    /** IToken::ONETIME_TOKEN, missing in older Nextcloud: only exchanged for the app's real token. */
    private const ONETIME_TOKEN = 3;
    /**
     * Members first active between midnight and the snapshot count for the day
     * before, since a token only has its latest activity. This limits that.
     */
    private const MAX_SNAPSHOT_DELAY = 2 * 3600;

    private IDBConnection $connection;
    private IConfig $config;
    private ITimeFactory $time;
    private ClientClassifier $classifier;

    public function __construct(
        IDBConnection $connection,
        IConfig $config,
        ITimeFactory $time,
        ClientClassifier $classifier
    ) {
        $this->connection = $connection;
        $this->config = $config;
        $this->time = $time;
        $this->classifier = $classifier;
    }

    /**
     * Metric names in display order, e.g. accounts, active_7d, app_desktop_30d.
     *
     * @return list<string>
     */
    public static function metricNames(): array {
        $prefixes = ['active'];
        foreach (ClientClassifier::APPS as $app) {
            $prefixes[] = 'app_' . $app;
        }
        // Active by last login only: logged out, session expired, or a client using the account password without cookies.
        $prefixes[] = 'app_unknown';
        foreach (ClientClassifier::SYSTEMS as $system) {
            $prefixes[] = 'system_' . $system;
        }
        foreach (ClientClassifier::BROWSERS as $browser) {
            $prefixes[] = 'browser_' . $browser;
        }

        $names = ['accounts'];
        foreach ($prefixes as $prefix) {
            foreach (self::PERIOD_DAYS as $days) {
                $names[] = $prefix . '_' . $days . 'd';
            }
        }

        return $names;
    }

    /**
     * Current numbers. A member counts once per metric, however many devices
     * they use.
     *
     * @return array<string, int> keyed by metricNames()
     */
    public function getCurrentStats(): array {
        return $this->countActiveSince($this->time->getTime());
    }

    /**
     * @param int $end the periods count back from this Unix timestamp
     * @return array<string, int> keyed by metricNames()
     */
    private function countActiveSince(int $end): array {
        $members = $this->members();

        /** @var array<string, array<string, true>> $seen metric => members */
        $seen = [];
        $add = static function (string $member, int $lastActive, array $prefixes) use (&$seen, $end): void {
            foreach (self::PERIOD_DAYS as $days) {
                if ($lastActive >= $end - $days * 86400) {
                    foreach ($prefixes as $prefix) {
                        $seen[$prefix . '_' . $days . 'd'][$member] = true;
                    }
                }
            }
        };

        foreach ($this->lastLogins(array_map('strval', array_keys($members))) as $uid => $lastLogin) {
            if (isset($members[$uid])) {
                $add($members[$uid], $lastLogin, ['active']);
            }
        }

        foreach ($this->tokensSince($end - max(self::PERIOD_DAYS) * 86400, $members) as $token) {
            $client = $this->classifier->classify($token['name'], $token['session']);
            $prefixes = ['active', 'known', 'app_' . $client['app'], 'system_' . $client['system']];
            if ($client['browser'] !== null) {
                $prefixes[] = 'browser_' . $client['browser'];
            }
            $add($token['member'], $token['last_activity'], $prefixes);
        }

        foreach (self::PERIOD_DAYS as $days) {
            $unknown = array_diff_key($seen['active_' . $days . 'd'] ?? [], $seen['known_' . $days . 'd'] ?? []);
            $seen['app_unknown_' . $days . 'd'] = $unknown;
            $seen['system_unknown_' . $days . 'd'] = ($seen['system_unknown_' . $days . 'd'] ?? []) + $unknown;
        }

        $stats = [];
        foreach (self::metricNames() as $metric) {
            $stats[$metric] = count($seen[$metric] ?? []);
        }
        $stats['accounts'] = count(array_unique($members));

        return $stats;
    }

    /**
     * The client names behind the 30-day numbers and how each is counted, to
     * check the classification. Names are anonymized and say nothing about
     * whose they are; those a member may have chosen are left out (name null).
     *
     * @return list<array{name: ?string, app: string, system: string, browser: ?string, logins: int}>
     */
    public function getClientNames(): array {
        $clients = [];
        $since = $this->time->getTime() - max(self::PERIOD_DAYS) * 86400;
        foreach ($this->tokensSince($since, $this->members()) as $token) {
            $client = ['name' => $this->classifier->anonymize($token['name'])] + $this->classifier->classify($token['name'], $token['session']);
            $key = json_encode($client, JSON_INVALID_UTF8_SUBSTITUTE);
            $clients[$key] ??= $client + ['logins' => 0];
            $clients[$key]['logins']++;
        }

        $apps = array_flip(ClientClassifier::APPS);
        usort($clients, static fn (array $a, array $b): int => [$apps[$a['app']], -$a['logins'], $a['name']] <=> [$apps[$b['app']], -$b['logins'], $b['name']]);

        return $clients;
    }

    /**
     * Saves the snapshot for the UTC day that just ended, unless there is one
     * already or it's too late. Nextcloud only keeps each client's latest
     * activity, so a missed day can't be made up for.
     *
     * @return bool whether a snapshot was saved
     */
    public function recordDailyStats(): bool {
        $now = $this->time->getTime();
        $midnight = $now - $now % 86400;
        if ($now - $midnight > self::MAX_SNAPSHOT_DELAY) {
            return false;
        }
        $day = gmdate('Y-m-d', $midnight - 86400);

        $qb = $this->connection->getQueryBuilder();
        $qb->select('metric')
            ->from('user_vo_daily_stats')
            ->where($qb->expr()->eq('stat_day', $qb->createNamedParameter($day)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $exists = $result->fetchOne() !== false;
        $result->closeCursor();
        if ($exists) {
            return false;
        }

        $stats = $this->countActiveSince($midnight);

        // All or nothing: a partial day would never be completed.
        $this->connection->beginTransaction();
        try {
            foreach ($stats as $metric => $value) {
                $qb = $this->connection->getQueryBuilder();
                $qb->insert('user_vo_daily_stats')
                    ->values([
                        'stat_day' => $qb->createNamedParameter($day),
                        'metric' => $qb->createNamedParameter($metric),
                        'metric_value' => $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT),
                    ])
                    ->executeStatement();
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            // A failed commit may have ended the transaction already.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            if ($e instanceof DBException && $e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false; // Another cron process saved the day first.
            }
            throw $e;
        }

        return true;
    }

    /**
     * @return array{days: int, first_day: ?string, last_day: ?string}
     */
    public function getRecordingStatus(): array {
        $qb = $this->connection->getQueryBuilder();
        $qb->select('stat_day')
            ->from('user_vo_daily_stats')
            ->where($qb->expr()->eq('metric', $qb->createNamedParameter('accounts')))
            ->orderBy('stat_day', 'ASC');
        $result = $qb->executeQuery();
        $days = $result->fetchAll();
        $result->closeCursor();

        return [
            'days' => count($days),
            'first_day' => $days === [] ? null : (string)$days[0]['stat_day'],
            'last_day' => $days === [] ? null : (string)$days[count($days) - 1]['stat_day'],
        ];
    }

    /**
     * All snapshots, oldest first: one row per day, one column per metric. A
     * metric that didn't exist yet on a day is left empty.
     */
    public function getDailyStatsAsCsv(): string {
        $qb = $this->connection->getQueryBuilder();
        $qb->select('stat_day', 'metric', 'metric_value')
            ->from('user_vo_daily_stats')
            ->orderBy('stat_day', 'ASC');
        $result = $qb->executeQuery();
        $days = [];
        while ($row = $result->fetch()) {
            $days[(string)$row['stat_day']][(string)$row['metric']] = (int)$row['metric_value'];
        }
        $result->closeCursor();

        $metrics = self::metricNames();
        $lines = [implode(',', ['date', ...$metrics])];
        foreach ($days as $day => $values) {
            $line = [$day];
            foreach ($metrics as $metric) {
                $line[] = (string)($values[$metric] ?? '');
            }
            $lines[] = implode(',', $line);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Members' login tokens used since a Unix timestamp.
     *
     * @param array<array-key, string> $members see members()
     * @return iterable<array{member: string, name: string, session: bool, last_activity: int}>
     */
    private function tokensSince(int $since, array $members): iterable {
        $qb = $this->connection->getQueryBuilder();
        $qb->select('uid', 'name', 'type', 'last_activity')
            ->from('authtoken')
            ->where($qb->expr()->gte('last_activity', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        while ($row = $result->fetch()) {
            $member = $members[(string)$row['uid']] ?? null;
            if ($member !== null && (int)$row['type'] !== self::ONETIME_TOKEN) {
                yield ['member' => $member, 'name' => (string)$row['name'], 'session' => (int)$row['type'] === IToken::TEMPORARY_TOKEN, 'last_activity' => (int)$row['last_activity']];
            }
        }
        $result->closeCursor();
    }

    /**
     * Nextcloud uid => member. Accounts differing only in case, left over from
     * before uids were lowercased, are one member.
     *
     * @return array<array-key, string>
     */
    private function members(): array {
        $qb = $this->connection->getQueryBuilder();
        $qb->select('uid')
            ->from('user_vo')
            ->where($qb->expr()->eq('backend', $qb->createNamedParameter('user_vo')));
        $result = $qb->executeQuery();
        $members = [];
        while ($row = $result->fetch()) {
            $uid = (string)preg_replace('/!duplicate$/', '', (string)$row['uid']);
            $members[$uid] = strtolower($uid);
        }
        $result->closeCursor();

        return $members;
    }

    /**
     * @param list<string> $uids
     * @return array<array-key, int> uid => Unix timestamp
     */
    private function lastLogins(array $uids): array {
        return array_map('intval', $this->config->getUserValueForUsers('login', 'lastLogin', $uids));
    }
}
