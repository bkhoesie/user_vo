<?php
namespace OCA\UserVO\Tests\Unit\Service;

use OCA\UserVO\Service\ApiClient;
use OCA\UserVO\Service\Exception\VoApiUnavailableException;
use OCA\UserVO\Service\Exception\VoApiUnreachableException;
use OCP\Http\Client\LocalServerException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Unit tests for ApiClient. Now that it goes through Nextcloud's injectable
 * IClientService (previously raw curl_*), every response branch is mockable
 * - no more real network dependency needed to cover 401/403/other-status/
 * malformed-body handling.
 */
class ApiClientTest extends TestCase {
    private LoggerInterface $logger;
    private IClient $client;
    private ApiClient $apiClient;

    protected function setUp(): void {
        parent::setUp();
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->client = $this->createMock(IClient::class);
        $clientService = $this->createMock(IClientService::class);
        $clientService->method('newClient')->willReturn($this->client);
        $this->apiClient = new ApiClient($this->logger, $clientService);
    }

    private function mockResponse(int $statusCode, $body): IResponse {
        $response = $this->createMock(IResponse::class);
        $response->method('getStatusCode')->willReturn($statusCode);
        $response->method('getBody')->willReturn($body);
        return $response;
    }

    public function testCreateTokenFormatsCorrectly(): void {
        $token = $this->apiClient->createToken('apiuser', 'apipass');
        $this->assertEquals('A/apiuser/' . md5('apipass'), $token);
    }

    public function testCreateTokenHashesPasswordNotUsername(): void {
        $token = $this->apiClient->createToken('apiuser', 'apipass');
        $this->assertStringNotContainsString('apipass', $token, 'Raw password must never appear in the token');
    }

    public function testMakeRequestReturnsDecodedArrayOnSuccess(): void {
        $this->client->method('post')->willReturn($this->mockResponse(200, '{"id": "42"}'));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test');

        $this->assertSame(['id' => '42'], $result);
    }

    public function testMakeRequestSendsExpectedRequestShape(): void {
        $this->client->expects($this->once())
            ->method('post')
            ->with(
                'https://vo.example/?api=Test',
                $this->callback(function (array $options) {
                    return $options['headers']['Authorization'] === 'A/test/token'
                        && $options['headers']['Content-Type'] === 'application/json'
                        && $options['body'] === json_encode(['foo' => 'bar'])
                        && $options['http_errors'] === false;
                })
            )
            ->willReturn($this->mockResponse(200, '{}'));

        $this->apiClient->makeRequest('https://vo.example/?api=Test', ['foo' => 'bar'], 'A/test/token');
    }

    public function testMakeRequestReturnsNullOnConnectionFailureWhenNotThrowing(): void {
        $this->client->method('post')->willThrowException(new \Exception('Connection refused'));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: false);

        $this->assertNull($result);
    }

    public function testMakeRequestThrowsOnConnectionFailureWhenThrowOnErrorTrue(): void {
        $this->client->method('post')->willThrowException(new \Exception('Connection refused'));

        $this->expectException(\Exception::class);
        $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: true);
    }

    public function testMakeRequestReturnsNullOn401WhenNotThrowing(): void {
        $this->client->method('post')->willReturn($this->mockResponse(401, ''));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: false);

        $this->assertNull($result);
    }

    public function testMakeRequestThrowsOn403WhenThrowOnErrorTrue(): void {
        $this->client->method('post')->willReturn($this->mockResponse(403, ''));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/Authentication failed/');
        $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: true);
    }

    public function testMakeRequestReturnsNullOnOtherHttpErrorWhenNotThrowing(): void {
        $this->client->method('post')->willReturn($this->mockResponse(500, 'Internal Server Error'));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: false);

        $this->assertNull($result);
    }

    public function testMakeRequestReturnsNullOnNonArrayJsonResponseWhenNotThrowing(): void {
        $this->client->method('post')->willReturn($this->mockResponse(200, '"just a plain string, not an object or array"'));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: false);

        $this->assertNull($result);
    }

    public function testMakeRequestThrowsOnNonArrayJsonResponseWhenThrowOnErrorTrue(): void {
        $this->client->method('post')->willReturn($this->mockResponse(200, 'true'));

        $this->expectException(\Exception::class);
        $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: true);
    }

    public function testMakeRequestReturnsNullOnMalformedJsonWhenNotThrowing(): void {
        $this->client->method('post')->willReturn($this->mockResponse(200, '{not valid json'));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: false);

        $this->assertNull($result);
    }

    public function testMakeRequestReturnsNullWhenBodyIsNotAString(): void {
        // IResponse::getBody() is typed null|resource|string - a non-string body
        // (e.g. a stream resource) must be handled gracefully, not passed to
        // json_decode() directly.
        $this->client->method('post')->willReturn($this->mockResponse(200, null));

        $result = $this->apiClient->makeRequest('https://vo.example/', [], 'A/test/test', throwOnError: false);

        $this->assertNull($result);
    }

    // --- makeRequestWithRetry() ---

    /** Fake clock: each post() takes $postSeconds, pause() advances the clock too. */
    private float $clock = 0.0;
    private float $postSeconds = 0.0;
    private int $pauses = 0;

    private function retryingClient(): ApiClient {
        $clientService = $this->createMock(IClientService::class);
        $clientService->method('newClient')->willReturn($this->client);
        $test = $this;
        return new class($this->logger, $clientService, $test) extends ApiClient {
            private $test;
            public function __construct($logger, $clientService, $test) {
                parent::__construct($logger, $clientService);
                $this->test = $test;
            }
            protected function now(): float {
                return $this->test->clockNow();
            }
            protected function pause(int $microseconds): void {
                $this->test->clockPause($microseconds);
            }
        };
    }

    public function clockNow(): float {
        return $this->clock;
    }

    public function clockPause(int $microseconds): void {
        $this->pauses++;
        $this->clock += $microseconds / 1e6;
    }

    /** Queue of post() outcomes: an IResponse or an exception to throw. */
    private function postSequence(array $outcomes, array &$options = []): void {
        $this->client->method('post')->willReturnCallback(function ($url, $opts) use (&$outcomes, &$options) {
            $options[] = $opts;
            $this->clock += $this->postSeconds;
            $next = array_shift($outcomes);
            if ($next === null) {
                $this->fail('Unexpected extra request');
            }
            if ($next instanceof \Exception) {
                throw $next;
            }
            return $next;
        });
    }

    public function testRetryNotNeededOnSuccess(): void {
        $this->postSequence([$this->mockResponse(200, '["42"]')]);

        $this->assertSame(['42'], $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t'));
        $this->assertSame(0, $this->pauses);
    }

    /** Guzzle's wording for cURL failures, see failedBeforeSending(). */
    private const REFUSED = 'cURL error 7: Failed to connect to vo.example port 443 after 3 ms: Could not connect to server (see https://curl.se/libcurl/c/libcurl-errors.html) for https://vo.example/';
    private const CONNECT_TIMEOUT = 'cURL error 28: Connection timed out after 5001 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html) for https://vo.example/';

    public function testRetriesOnceWhenTheRequestWasNeverSent(): void {
        // Loop, not a data provider: not portable across this app's PHPUnit matrix.
        $cases = [
            'DNS' => 'cURL error 6: Could not resolve host: vo.example (see https://curl.se/libcurl/c/libcurl-errors.html)',
            'refused' => self::REFUSED,
            'connect timeout' => self::CONNECT_TIMEOUT,
            'connect timeout, curl 8.7' => 'cURL error 28: Failed to connect to vo.example port 443 after 5004 ms: Timeout was reached (see https://curl.se/libcurl/c/libcurl-errors.html)',
            'resolve timeout' => 'cURL error 28: Resolving timed out after 5000 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html)',
            'TLS handshake' => 'cURL error 35: OpenSSL SSL_connect: Connection reset by peer (see https://curl.se/libcurl/c/libcurl-errors.html)',
            // NC's own lookup with allow_local_remote_servers off (the default)
            'NC DNS pinning' => new LocalServerException('No DNS record found for vo.example'),
        ];
        foreach ($cases as $name => $failure) {
            $this->client = $this->createMock(IClient::class);
            $this->pauses = 0;
            $this->postSequence([is_string($failure) ? new \Exception($failure) : $failure, $this->mockResponse(200, '["42"]')]);
            $this->assertSame(['42'], $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t'), $name);
            $this->assertSame(1, $this->pauses, $name);
        }
    }

    public function testThrowsWhenRetryFailsToo(): void {
        $this->postSequence([new \Exception(self::REFUSED), new \Exception(self::REFUSED)]);

        $this->expectException(VoApiUnavailableException::class);
        $this->expectExceptionMessageMatches('/Failed to connect/');
        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
    }

    /** VO may already have seen these requests: a retry could count a wrong password twice. */
    public function testNoRetryWhenTheRequestMayHaveReachedVo(): void {
        $cases = [
            'read timeout' => new \Exception('cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received (see https://curl.se/libcurl/c/libcurl-errors.html)'),
            'empty reply' => new \Exception('cURL error 52: Empty reply from server (see https://curl.se/libcurl/c/libcurl-errors.html)'),
            'other exception' => new \Exception('Connection refused'),
            'local access rules' => new LocalServerException('Host "10.0.0.1" (vo.example:443) violates local access rules'),
            '500' => $this->mockResponse(500, ''),
            '503' => $this->mockResponse(503, 'busy'),
            '401' => $this->mockResponse(401, ''),
            '403' => $this->mockResponse(403, ''),
            '404' => $this->mockResponse(404, ''),
            'malformed JSON' => $this->mockResponse(200, '{not json'),
            'non-array JSON' => $this->mockResponse(200, 'true'),
        ];
        foreach ($cases as $name => $outcome) {
            $this->client = $this->createMock(IClient::class);
            $this->pauses = 0;
            $this->postSequence([$outcome]);
            try {
                $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
                $this->fail("$name: expected VoApiUnavailableException");
            } catch (VoApiUnavailableException $e) {
                $this->assertSame(0, $this->pauses, "$name must not be retried");
            }
        }
    }

    public function testRetryGetsOnlyTheRemainingBudget(): void {
        $this->postSeconds = 9.0; // e.g. a slow DNS lookup before the connect timeout
        $options = [];
        $this->postSequence([new \Exception(self::CONNECT_TIMEOUT), $this->mockResponse(200, '["42"]')], $options);

        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');

        $this->assertEquals(10.0, $options[0]['timeout']);
        $this->assertEquals(5.5, $options[1]['timeout']);
        $this->assertEquals(5.0, $options[1]['connect_timeout']);
    }

    public function testNoRetryWhenBudgetIsUsedUp(): void {
        $this->postSeconds = 13.0;
        $this->postSequence([new \Exception(self::CONNECT_TIMEOUT)]);

        $this->expectException(VoApiUnavailableException::class);
        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
    }

    public function testFastFailureRetryKeepsTheNormalTimeouts(): void {
        $options = [];
        $this->postSequence([new \Exception(self::REFUSED), $this->mockResponse(200, '["42"]')], $options);

        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');

        $this->assertEquals(10.0, $options[1]['timeout']);
        $this->assertEquals(5.0, $options[1]['connect_timeout']);
    }

    /** Only a request that never reached VO is VO-wide; anything after sending may depend on it. */
    public function testUnreachableIsToldApartFromABadAnswer(): void {
        $cases = [
            'refused' => [new \Exception(self::REFUSED), true],
            'DNS pinning' => [new LocalServerException('No DNS record found for vo.example'), true],
            'read timeout' => [new \Exception('cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received'), false],
            'reset' => [new \Exception('cURL error 56: Recv failure: Connection reset by peer'), false],
            'empty reply' => [new \Exception('cURL error 52: Empty reply from server'), false],
            '500' => [$this->mockResponse(500, ''), false],
            '403' => [$this->mockResponse(403, ''), false],
            'non-array JSON' => [$this->mockResponse(200, 'true'), false],
        ];
        foreach ($cases as $name => [$outcome, $unreachable]) {
            $this->client = $this->createMock(IClient::class);
            $this->postSequence([$outcome, $outcome]);
            try {
                $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
                $this->fail("$name: expected VoApiUnavailableException");
            } catch (VoApiUnavailableException $e) {
                $this->assertSame($unreachable, $e instanceof VoApiUnreachableException, $name);
            }
        }
    }

    /** Guzzle's exceptions carry cURL's timings, which decide regardless of the message. */
    public function testCurlTimingsDecideWhetherTheRequestWasSent(): void {
        $cases = [
            'connect timeout, other wording' => [28, 0.0, 'Failed to connect to vo.example port 443 after 2004 ms: Timeout was reached', true],
            'timeout, unknown wording' => [28, 0.0, 'Some future wording', true],
            'refused' => [7, 0, 'Failed to connect', true],
            'TLS handshake' => [35, 0.0, 'SSL_connect failed', true],
            'read timeout' => [28, 0.00026, 'Operation timed out after 10001 milliseconds with 0 bytes received', false],
            'timeout after sending, misleading wording' => [28, 0.1, 'Connection timed out after 10001 milliseconds', false],
            'empty reply' => [52, 0.1, 'Empty reply from server', false],
        ];
        foreach ($cases as $name => [$errno, $pretransfer, $text, $neverSent]) {
            $failure = new class("cURL error $errno: $text", ['errno' => $errno, 'pretransfer_time' => $pretransfer]) extends \Exception {
                private array $context;
                public function __construct(string $message, array $context) {
                    parent::__construct($message);
                    $this->context = $context;
                }
                public function getHandlerContext(): array {
                    return $this->context;
                }
            };
            $this->client = $this->createMock(IClient::class);
            $this->pauses = 0;
            $this->postSequence([$failure, $failure]);
            try {
                $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
                $this->fail("$name: expected VoApiUnavailableException");
            } catch (VoApiUnavailableException $e) {
                $this->assertSame($neverSent, $e instanceof VoApiUnreachableException, $name);
                $this->assertSame($neverSent ? 1 : 0, $this->pauses, $name);
            }
        }
    }

    public function testUnencodableDataIsNotSent(): void {
        $this->client->expects($this->never())->method('post');
        try {
            $this->retryingClient()->makeRequestWithRetry('https://vo.example/', ['user' => "bad\xff"], 'A/t/t');
            $this->fail('expected VoApiUnavailableException');
        } catch (VoApiUnavailableException $e) {
            $this->assertNotInstanceOf(VoApiUnreachableException::class, $e);
        }
    }

    public function testTokenAndPayloadAreHiddenFromStackTraces(): void {
        foreach (['makeRequest', 'makeRequestWithRetry'] as $method) {
            $params = (new \ReflectionMethod(ApiClient::class, $method))->getParameters();
            foreach ([$params[1], $params[2]] as $param) {
                $this->assertNotEmpty($param->getAttributes(\SensitiveParameter::class), "$method \$" . $param->getName());
            }
        }
        $password = (new \ReflectionMethod(ApiClient::class, 'createToken'))->getParameters()[1];
        $this->assertNotEmpty($password->getAttributes(\SensitiveParameter::class), 'createToken $password');
    }
}
