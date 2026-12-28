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
     * @throws VoApiUnreachableException When the request never reached VO
     * @throws VoApiUnavailableException When it reached VO but got no usable
     *     answer (also no answer at all: read timeout, connection reset)
     */
    public function makeRequestWithRetry(
        string $url,
        #[\SensitiveParameter] array $data,
        #[\SensitiveParameter] string $token
    ): array {
        $start = $this->now();
        $result = $this->attempt($url, $data, $token, self::TIMEOUT_SECONDS, self::CONNECT_TIMEOUT_SECONDS);

        if ($result['error'] !== null && $result['neverSent']) {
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
            if ($result['neverSent']) {
                throw new VoApiUnreachableException($error);
            }
            throw new VoApiUnavailableException($error);
        }
        return $result['data'];
    }

    /**
     * One POST to VO. 'neverSent': the request certainly never reached VO, so
     * the failure can't depend on it and a retry can't count twice.
     *
     * @return array{data: ?array, error: ?string, neverSent: bool}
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
            return ['data' => null, 'error' => 'Request data could not be encoded as JSON', 'neverSent' => false];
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
            return ['data' => null, 'error' => 'API request failed: ' . $e->getMessage(), 'neverSent' => self::failedBeforeSending($e)];
        }

        $httpCode = $response->getStatusCode();

        if ($httpCode === 401 || $httpCode === 403) {
            return ['data' => null, 'error' => 'Authentication failed (HTTP ' . $httpCode . ')', 'neverSent' => false];
        }

        if ($httpCode !== 200) {
            return ['data' => null, 'error' => 'API request returned HTTP ' . $httpCode, 'neverSent' => false];
        }

        $body = $response->getBody();
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            return ['data' => null, 'error' => 'API returned invalid or non-array JSON response', 'neverSent' => false];
        }

        return ['data' => $decoded, 'error' => null, 'neverSent' => false];
    }

    /**
     * cURL errors that can happen before any request byte is sent: 6 (DNS),
     * 7 (connect), 35 (TLS handshake), 28 (timeout; also while waiting for the
     * answer). cURL's pretransfer_time is 0 until it is ready to send. The
     * message is only a fallback: its wording differs between cURL versions.
     * With allow_local_remote_servers off (the default), NC resolves the host
     * itself and reports a failed lookup as a LocalServerException.
     */
    private static function failedBeforeSending(\Exception $e): bool {
        if ($e instanceof LocalServerException) {
            return str_starts_with($e->getMessage(), 'No DNS record found for ');
        }
        // Guzzle's ConnectException and RequestException
        $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : null;
        if (is_array($context) && isset($context['errno'], $context['pretransfer_time'])) {
            return in_array((int)$context['errno'], [6, 7, 28, 35], true)
                && (float)$context['pretransfer_time'] <= 0.0;
        }
        return preg_match(
            '/^cURL error (?:6|7|35): |^cURL error 28: (?:Connection timed out|Connection timeout|Resolving timed out|Failed to connect|Failed to resolve|SSL connection timeout)/',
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
