<?php
declare(strict_types=1);

namespace OCA\UserVO\Service;

use OCA\UserVO\Service\Exception\VoApiUnavailableException;
use OCA\UserVO\Service\Exception\VoApiUnreachableException;
use OCP\Http\Client\LocalServerException;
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
    public function makeRequest(
        string $url,
        #[\SensitiveParameter] array $data,
        #[\SensitiveParameter] string $token,
        bool $throwOnError = true
    ): ?array {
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
     * Like makeRequest(), but retries once after a short pause when the request
     * certainly never reached VO (DNS failure, connection refused or timed out).
     * Read timeouts and HTTP 5xx are not retried: VO may already have counted
     * the attempt, and a wrong password must not count twice toward a lockout.
     * The retry gets only what is left of RETRY_BUDGET_SECONDS (NC's own DNS
     * lookup for DNS pinning runs outside it).
     *
     * @throws VoApiUnreachableException When VO could not be reached
     * @throws VoApiUnavailableException When VO answered, but not usably
     */
    public function makeRequestWithRetry(
        string $url,
        #[\SensitiveParameter] array $data,
        #[\SensitiveParameter] string $token
    ): array {
        $start = $this->now();
        $result = $this->attempt($url, $data, $token, self::TIMEOUT_SECONDS, self::CONNECT_TIMEOUT_SECONDS);

        if ($result['error'] !== null && $result['retryable']) {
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
            if ($result['unreachable']) {
                throw new VoApiUnreachableException($error);
            }
            throw new VoApiUnavailableException($error);
        }
        return $result['data'];
    }

    /**
     * One POST to VO. 'unreachable': no HTTP answer at all. 'retryable': the
     * request was never sent.
     *
     * @return array{data: ?array, error: ?string, retryable: bool, unreachable: bool}
     */
    private function attempt(
        string $url,
        #[\SensitiveParameter] array $data,
        #[\SensitiveParameter] string $token,
        float $timeout,
        float $connectTimeout
    ): array {
        $body = json_encode($data);
        if ($body === false) {
            return ['data' => null, 'error' => 'Request data could not be encoded as JSON', 'retryable' => false, 'unreachable' => false];
        }
        try {
            $response = $this->clientService->newClient()->post($url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $token,
                ],
                'body' => $body,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                // Handle non-2xx status codes ourselves below (matching the previous
                // raw-curl behavior) rather than having the client throw on them.
                'http_errors' => false,
            ]);
        } catch (\Exception $e) {
            return ['data' => null, 'error' => 'API request failed: ' . $e->getMessage(), 'retryable' => self::failedBeforeSending($e), 'unreachable' => true];
        }

        $httpCode = $response->getStatusCode();

        if ($httpCode === 401 || $httpCode === 403) {
            return ['data' => null, 'error' => 'Authentication failed (HTTP ' . $httpCode . ')', 'retryable' => false, 'unreachable' => false];
        }

        if ($httpCode !== 200) {
            return ['data' => null, 'error' => 'API request returned HTTP ' . $httpCode, 'retryable' => false, 'unreachable' => false];
        }

        $body = $response->getBody();
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            return ['data' => null, 'error' => 'API returned invalid or non-array JSON response', 'retryable' => false, 'unreachable' => false];
        }

        return ['data' => $decoded, 'error' => null, 'retryable' => false, 'unreachable' => false];
    }

    /**
     * Guzzle reports cURL failures as "cURL error <errno>: <curl text>". Only
     * these happen before any request byte is sent: 6 (DNS), 7 (connect),
     * 35 (TLS handshake), and 28 while still resolving or connecting. With
     * allow_local_remote_servers off (the default), NC resolves the host
     * itself and reports a failed lookup as a LocalServerException.
     */
    private static function failedBeforeSending(\Exception $e): bool {
        if ($e instanceof LocalServerException) {
            return str_starts_with($e->getMessage(), 'No DNS record found for ');
        }
        return preg_match(
            '/^cURL error (?:6|7|35): |^cURL error 28: (?:Connection|Resolving) timed out/',
            $e->getMessage()
        ) === 1;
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
    public function createToken(string $username, #[\SensitiveParameter] string $password): string {
        return 'A/' . $username . '/' . md5($password);
    }
}
