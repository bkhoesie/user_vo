<?php
declare(strict_types=1);

namespace OCA\UserVO\Service;

use OCA\UserVO\Service\Exception\VoApiUnavailableException;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Centralized API client for VereinOnline API communication
 *
 * Eliminates duplicate makeRequest implementations and provides
 * consistent error handling across the application.
 */
class ApiClient {
    private const TIMEOUT_SECONDS = 10.0;
    private const CONNECT_TIMEOUT_SECONDS = 5.0;
    /** Total wall time of makeRequestWithRetry(), both attempts and the pause included. */
    private const RETRY_BUDGET_SECONDS = 15.0;
    private const RETRY_PAUSE_MICROSECONDS = 500000;
    /** A retry with less time left than this is skipped. */
    private const MIN_RETRY_TIMEOUT_SECONDS = 2.0;

    private LoggerInterface $logger;
    private IClientService $clientService;

    public function __construct(LoggerInterface $logger, IClientService $clientService) {
        $this->logger = $logger;
        $this->clientService = $clientService;
    }

    /**
     * Make an API request to VereinOnline
     *
     * @param string $url Full API endpoint URL
     * @param array $data Request payload
     * @param string $token Authorization token (format: A/{username}/{md5(password)})
     * @param bool $throwOnError If true, throws exceptions on failure. If false, returns null and logs error.
     * @return array|null Response data or null on failure (when throwOnError=false)
     * @throws \Exception When throwOnError=true and request fails
     */
    public function makeRequest(string $url, array $data, string $token, bool $throwOnError = true): ?array {
        $result = $this->attempt($url, $data, $token, self::TIMEOUT_SECONDS, self::CONNECT_TIMEOUT_SECONDS);
        if ($result['error'] === null) {
            return $result['data'];
        }

        $this->logger->error($result['error'], ['app' => 'user_vo', 'url' => $url]);
        if ($throwOnError) {
            throw new \Exception($result['error']);
        }
        return null;
    }

    /**
     * Like makeRequest(), but retries once after a short pause on a transport
     * failure (exception, timeout, HTTP 5xx). The retry gets only what is left
     * of RETRY_BUDGET_SECONDS, so a login never waits much longer than before.
     *
     * @throws VoApiUnavailableException When no usable response arrived
     */
    public function makeRequestWithRetry(string $url, array $data, string $token): array {
        $start = $this->now();
        $result = $this->attempt($url, $data, $token, self::TIMEOUT_SECONDS, self::CONNECT_TIMEOUT_SECONDS);

        if ($result['error'] !== null && $result['transient']) {
            $remaining = self::RETRY_BUDGET_SECONDS - ($this->now() - $start) - self::RETRY_PAUSE_MICROSECONDS / 1e6;
            if ($remaining >= self::MIN_RETRY_TIMEOUT_SECONDS) {
                $this->logger->warning($result['error'] . ' - retrying once', ['app' => 'user_vo', 'url' => $url]);
                $this->pause(self::RETRY_PAUSE_MICROSECONDS);
                $result = $this->attempt(
                    $url, $data, $token,
                    min(self::TIMEOUT_SECONDS, $remaining),
                    min(self::CONNECT_TIMEOUT_SECONDS, $remaining)
                );
            }
        }

        if ($result['data'] === null) {
            $error = $result['error'] ?? 'API request failed';
            $this->logger->error($error, ['app' => 'user_vo', 'url' => $url]);
            throw new VoApiUnavailableException($error);
        }
        return $result['data'];
    }

    /**
     * One POST to VO. 'transient' marks failures worth retrying: VO or the
     * network may answer differently a moment later.
     *
     * @return array{data: ?array, error: ?string, transient: bool}
     */
    private function attempt(string $url, array $data, string $token, float $timeout, float $connectTimeout): array {
        try {
            $response = $this->clientService->newClient()->post($url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $token,
                ],
                'body' => json_encode($data),
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                // Handle non-2xx status codes ourselves below (matching the previous
                // raw-curl behavior) rather than having the client throw on them.
                'http_errors' => false,
            ]);
        } catch (\Exception $e) {
            return ['data' => null, 'error' => 'API request failed: ' . $e->getMessage(), 'transient' => true];
        }

        $httpCode = $response->getStatusCode();

        if ($httpCode === 401 || $httpCode === 403) {
            return ['data' => null, 'error' => 'Authentication failed (HTTP ' . $httpCode . ')', 'transient' => false];
        }

        if ($httpCode !== 200) {
            return ['data' => null, 'error' => 'API request returned HTTP ' . $httpCode, 'transient' => $httpCode >= 500];
        }

        $body = $response->getBody();
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            return ['data' => null, 'error' => 'API returned invalid or non-array JSON response', 'transient' => false];
        }

        return ['data' => $decoded, 'error' => null, 'transient' => false];
    }

    /** @return float Seconds, for the retry budget. Overridden in tests. */
    protected function now(): float {
        return microtime(true);
    }

    /**
     * Overridden in tests.
     * @param int<0, max> $microseconds
     */
    protected function pause(int $microseconds): void {
        usleep($microseconds);
    }

    /**
     * Create authorization token for VO API
     *
     * @param string $username VO API username
     * @param string $password VO API password
     * @return string Token in format: A/{username}/{md5(password)}
     */
    public function createToken(string $username, string $password): string {
        return 'A/' . $username . '/' . md5($password);
    }
}
