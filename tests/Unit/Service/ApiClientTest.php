<?php
namespace OCA\UserVO\Tests\Unit\Service;

use OCA\UserVO\Service\ApiClient;
use OCA\UserVO\Service\Exception\VoApiUnavailableException;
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

    public function testRetriesOnceAfterConnectionFailure(): void {
        $this->postSequence([new \Exception('Connection refused'), $this->mockResponse(200, '["42"]')]);

        $this->assertSame(['42'], $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t'));
        $this->assertSame(1, $this->pauses);
    }

    public function testRetriesOnceAfterHttp5xx(): void {
        $this->postSequence([$this->mockResponse(503, 'busy'), $this->mockResponse(200, '[""]')]);

        $this->assertSame([''], $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t'));
    }

    public function testThrowsWhenRetryFailsToo(): void {
        $this->postSequence([new \Exception('Connection refused'), new \Exception('Connection refused')]);

        $this->expectException(VoApiUnavailableException::class);
        $this->expectExceptionMessageMatches('/Connection refused/');
        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
    }

    public function testNoRetryOnNonTransientFailure(): void {
        // Loop, not a data provider: not portable across this app's PHPUnit matrix.
        $cases = [
            '401' => [401, ''],
            '403' => [403, ''],
            '404' => [404, ''],
            'malformed JSON' => [200, '{not json'],
            'non-array JSON' => [200, 'true'],
        ];
        foreach ($cases as $name => [$status, $body]) {
            $this->client = $this->createMock(IClient::class);
            $this->pauses = 0;
            $this->postSequence([$this->mockResponse($status, $body)]);
            try {
                $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
                $this->fail("$name: expected VoApiUnavailableException");
            } catch (VoApiUnavailableException $e) {
                $this->assertSame(0, $this->pauses, "$name must not be retried");
            }
        }
    }

    public function testRetryGetsOnlyTheRemainingBudgetAfterATimeout(): void {
        $this->postSeconds = 10.0; // first attempt runs into the full timeout
        $options = [];
        $this->postSequence([new \Exception('Operation timed out'), $this->mockResponse(200, '["42"]')], $options);

        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');

        $this->assertEquals(10.0, $options[0]['timeout']);
        $this->assertEquals(4.5, $options[1]['timeout']);
        $this->assertEquals(4.5, $options[1]['connect_timeout']);
    }

    public function testNoRetryWhenBudgetIsUsedUp(): void {
        $this->postSeconds = 13.0;
        $this->postSequence([new \Exception('Operation timed out')]);

        $this->expectException(VoApiUnavailableException::class);
        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');
    }

    public function testFastFailureRetryKeepsTheNormalTimeouts(): void {
        $options = [];
        $this->postSequence([new \Exception('Connection refused'), $this->mockResponse(200, '["42"]')], $options);

        $this->retryingClient()->makeRequestWithRetry('https://vo.example/', [], 'A/t/t');

        $this->assertEquals(10.0, $options[1]['timeout']);
        $this->assertEquals(5.0, $options[1]['connect_timeout']);
    }
}
