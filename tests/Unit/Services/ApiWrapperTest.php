<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\AccessToken;
use App\Repositories\AccessTokenRepository;
use App\Repositories\AuthorizationCodeRepository;
use App\Services\ApiWrapper;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests de la génération, du rafraîchissement et de la récupération des tokens.
 */
class ApiWrapperTest extends TestCase
{
    private AccessTokenRepository&MockObject $accessTokenRepository;
    private AuthorizationCodeRepository&MockObject $authorizationCodeRepository;
    private Logger $logger;
    private ApiWrapper $apiWrapper;
    private PDO&MockObject $pdoMock;
    private string $authRateLimitFile;

    protected function setUp(): void
    {
        $this->accessTokenRepository = $this->createMock(AccessTokenRepository::class);
        $this->authorizationCodeRepository = $this->createMock(AuthorizationCodeRepository::class);

        $this->pdoMock = $this->createMock(PDO::class);
        $this->pdoMock->method('beginTransaction')->willReturn(true);
        $this->pdoMock->method('commit')->willReturn(true);
        $this->pdoMock->method('rollBack')->willReturn(true);
        $this->pdoMock->method('inTransaction')->willReturn(false);

        $this->accessTokenRepository->method('getPdo')->willReturn($this->pdoMock);

        $this->logger = new Logger('test');
        $this->logger->pushHandler(new NullHandler());

        $this->apiWrapper = new ApiWrapper(
            $this->accessTokenRepository,
            $this->authorizationCodeRepository,
            'https://auth.helloasso.com',
            'https://api.helloasso.com',
            'https://api.helloasso.com/oauth2/token',
            'test_client_id',
            'test_client_secret',
            'https://my-widget.test',
            $this->logger
        );

        // Fichier de rate limit auth propre au test : sinon les appels auth s'accumulent entre les tests
        // (et entre les lancements de la suite) dans le fichier partagé, et finissent par déclencher l'attente.
        $this->authRateLimitFile = tempnam(sys_get_temp_dir(), 'auth_rate_limit_test_');
        (new ReflectionClass($this->apiWrapper))->getProperty('authRateLimitFile')
            ->setValue($this->apiWrapper, $this->authRateLimitFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->authRateLimitFile);
    }

    /**
     * Injecte un client Guzzle mockée dans ApiWrapper via Reflection.
     */
    private function injectMockHttpClient(array $responses): void
    {
        $mockHandler = new MockHandler($responses);
        $handlerStack = HandlerStack::create($mockHandler);
        $mockClient = new Client(['handler' => $handlerStack]);

        $reflection = new ReflectionClass($this->apiWrapper);
        $clientProperty = $reflection->getProperty('client');
        $clientProperty->setValue($this->apiWrapper, $mockClient);
    }

    // =====================================================================
    // Génération du token global (client_credentials)
    // =====================================================================

    public function testGetGlobalAccessTokenReturnsExistingValidToken(): void
    {
        $token = new AccessToken();
        $token->access_token = 'existing_valid_token';
        $token->access_token_expires_at = (new DateTime())->add(new DateInterval('PT30M'));
        $token->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P28D'));

        $this->accessTokenRepository
            ->expects($this->once())
            ->method('selectBySlug')
            ->with(null)
            ->willReturn($token);

        $history = [];
        $this->injectMockHttpClientWithHistory([], $history);

        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertSame($token, $result);
        $this->assertEquals('existing_valid_token', $result->access_token);
        // Appelé à chaque requête HTTP : avec un token valide, aucun appel à HelloAsso (ni token, ni domaine)
        $this->assertCount(0, $history);
    }

    public function testGetGlobalAccessTokenGeneratesNewWhenNoneExists(): void
    {
        $newToken = new AccessToken();
        $newToken->access_token = 'brand_new_token';
        $newToken->refresh_token = 'brand_new_refresh';
        $newToken->access_token_expires_at = (new DateTime())->add(new DateInterval('PT28M'));
        $newToken->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P28D'));

        $this->accessTokenRepository
            ->method('selectBySlug')
            ->with(null)
            ->willReturn(null);

        $this->accessTokenRepository
            ->method('selectBySlugForUpdate')
            ->with(null)
            ->willReturn(null);

        $this->accessTokenRepository
            ->expects($this->once())
            ->method('insert')
            ->willReturn($newToken);

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(200, [], json_encode([
                'access_token' => 'brand_new_token',
                'refresh_token' => 'brand_new_refresh',
                'expires_in' => 1700,
            ])),
            new Response(200),
        ], $history);

        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertEquals('brand_new_token', $result->access_token);
        $this->assertEquals('brand_new_refresh', $result->refresh_token);

        // Le domaine client est envoyé une fois, avec le token qui vient d'être généré
        $this->assertCount(2, $history);
        $this->assertDomainRequest($history[1]['request'], 'brand_new_token');
    }

    public function testGetGlobalAccessTokenRegeneratesWhenExpired(): void
    {
        $expiredToken = new AccessToken();
        $expiredToken->id = 1;
        $expiredToken->access_token = 'expired_token';
        $expiredToken->refresh_token = 'old_refresh';
        $expiredToken->access_token_expires_at = (new DateTime())->sub(new DateInterval('PT10M'));
        $expiredToken->refresh_token_expires_at = (new DateTime())->sub(new DateInterval('P1D'));

        $refreshedToken = new AccessToken();
        $refreshedToken->access_token = 'refreshed_token';
        $refreshedToken->refresh_token = 'refreshed_refresh';
        $refreshedToken->access_token_expires_at = (new DateTime())->add(new DateInterval('PT28M'));
        $refreshedToken->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P28D'));

        $this->accessTokenRepository
            ->method('selectBySlug')
            ->willReturn($expiredToken);

        $this->accessTokenRepository
            ->method('selectBySlugForUpdate')
            ->willReturn($expiredToken);

        $this->accessTokenRepository
            ->expects($this->once())
            ->method('update')
            ->willReturn($refreshedToken);

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(200, [], json_encode([
                'access_token' => 'refreshed_token',
                'refresh_token' => 'refreshed_refresh',
                'expires_in' => 1700,
            ])),
            new Response(200),
        ], $history);

        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertEquals('refreshed_token', $result->access_token);
        $this->assertCount(2, $history);
        $this->assertDomainRequest($history[1]['request'], 'refreshed_token');
    }

    public function testGetGlobalAccessTokenSkipsDomainWhenAnotherProcessRegeneratedTheToken(): void
    {
        $expiredToken = new AccessToken();
        $expiredToken->access_token = 'expired_token';
        $expiredToken->access_token_expires_at = (new DateTime())->sub(new DateInterval('PT1M'));

        $tokenFromOtherProcess = new AccessToken();
        $tokenFromOtherProcess->access_token = 'other_process_token';
        $tokenFromOtherProcess->access_token_expires_at = (new DateTime())->add(new DateInterval('PT28M'));

        $this->accessTokenRepository->method('selectBySlug')->willReturn($expiredToken);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn($tokenFromOtherProcess);

        $history = [];
        $this->injectMockHttpClientWithHistory([], $history);

        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertSame($tokenFromOtherProcess, $result);
        $this->assertCount(0, $history);
    }

    public function testGetGlobalAccessTokenRegeneratesAndRetriesOnceWhenDomainCallIsUnauthorized(): void
    {
        $this->accessTokenRepository->method('selectBySlug')->willReturn(null);
        $this->accessTokenRepository->method('insert')->willReturnArgument(0);
        // Sous verrou, la 2e lecture retrouve le token que HelloAsso vient de refuser
        $this->accessTokenRepository->method('selectBySlugForUpdate')
            ->willReturnOnConsecutiveCalls(null, $this->buildValidGlobalToken('rejected_token'));

        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildGlobalTokenResponse('rejected_token'),
            new Response(401),
            $this->buildGlobalTokenResponse('second_token'),
            new Response(200),
        ], $history);

        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertEquals('second_token', $result->access_token);
        $this->assertCount(4, $history);
        $this->assertDomainRequest($history[1]['request'], 'rejected_token');
        $this->assertDomainRequest($history[3]['request'], 'second_token');
    }

    public function testGetGlobalAccessTokenRetriesOnlyOnceWhenDomainCallStaysUnauthorized(): void
    {
        $this->accessTokenRepository->method('selectBySlug')->willReturn(null);
        $this->accessTokenRepository->method('insert')->willReturnArgument(0);
        $this->accessTokenRepository->method('selectBySlugForUpdate')
            ->willReturnOnConsecutiveCalls(null, $this->buildValidGlobalToken('rejected_token'));

        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildGlobalTokenResponse('rejected_token'),
            new Response(401),
            $this->buildGlobalTokenResponse('second_token'),
            new Response(401),
        ], $history);

        // Non bloquant : le token est retourné, sans exception ni nouvelle tentative
        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertEquals('second_token', $result->access_token);
        $this->assertCount(4, $history);
    }

    public function testGetGlobalAccessTokenDoesNotRetryWhenDomainCallFailsWithAnotherError(): void
    {
        $this->accessTokenRepository->method('selectBySlug')->willReturn(null);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn(null);
        $this->accessTokenRepository->method('insert')->willReturnArgument(0);

        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildGlobalTokenResponse('new_token'),
            new Response(500),
        ], $history);

        $result = $this->apiWrapper->getGlobalAccessToken();

        $this->assertEquals('new_token', $result->access_token);
        $this->assertCount(2, $history);
    }

    private function buildGlobalTokenResponse(string $accessToken): Response
    {
        return new Response(200, [], json_encode([
            'access_token' => $accessToken,
            'refresh_token' => $accessToken . '_refresh',
            'expires_in' => 1800,
        ]));
    }

    private function buildValidGlobalToken(string $accessToken): AccessToken
    {
        $token = new AccessToken();
        $token->access_token = $accessToken;
        $token->access_token_expires_at = (new DateTime())->add(new DateInterval('PT28M'));

        return $token;
    }

    private function assertDomainRequest(\Psr\Http\Message\RequestInterface $request, string $expectedAccessToken): void
    {
        $this->assertEquals('PUT', $request->getMethod());
        $this->assertEquals('https://api.helloasso.com/partners/me/api-clients', (string) $request->getUri());
        $this->assertEquals('Bearer ' . $expectedAccessToken, $request->getHeaderLine('Authorization'));
        $this->assertEquals(['Domain' => 'https://my-widget.test'], json_decode((string) $request->getBody(), true));
    }

    public function testGetGlobalAccessTokenThrowsOnMissingTokensInResponse(): void
    {
        $this->accessTokenRepository
            ->method('selectBySlug')
            ->willReturn(null);

        $this->accessTokenRepository
            ->method('selectBySlugForUpdate')
            ->willReturn(null);

        $this->injectMockHttpClient([
            new Response(200, [], json_encode(['error' => 'invalid_client'])),
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/Les tokens ne sont pas présents/');

        $this->apiWrapper->getGlobalAccessToken();
    }

    public function testGetGlobalAccessTokenThrowsOnApiConnectionError(): void
    {
        $this->accessTokenRepository
            ->method('selectBySlug')
            ->willReturn(null);

        $this->accessTokenRepository
            ->method('selectBySlugForUpdate')
            ->willReturn(null);

        $request = new GuzzleRequest('POST', 'https://api.helloasso.com/oauth2/token');
        $this->injectMockHttpClient([
            new RequestException('Connection refused', $request),
        ]);

        $this->expectException(Exception::class);

        $this->apiWrapper->getGlobalAccessToken();
    }

    public function testGetGlobalAccessTokenThrowsOnInvalidJson(): void
    {
        $this->accessTokenRepository
            ->method('selectBySlug')
            ->willReturn(null);

        $this->accessTokenRepository
            ->method('selectBySlugForUpdate')
            ->willReturn(null);

        $this->injectMockHttpClient([
            new Response(200, [], 'not_valid_json{{{'),
        ]);

        $this->expectException(Exception::class);

        $this->apiWrapper->getGlobalAccessToken();
    }

    // =====================================================================
    // Rafraîchissement du token organisation (refresh_token)
    // =====================================================================

    public function testRefreshTokenSuccess(): void
    {
        $updatedToken = new AccessToken();
        $updatedToken->id = 1;
        $updatedToken->access_token = 'new_access_token';
        $updatedToken->refresh_token = 'new_refresh_token';
        $updatedToken->organization_slug = 'test-org';
        $updatedToken->access_token_expires_at = (new DateTime())->add(new DateInterval('PT28M'));
        $updatedToken->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P28D'));

        // Simule un token existant pour la mise à jour en base
        $existingToken = new AccessToken();
        $existingToken->id = 1;
        $existingToken->organization_slug = 'test-org';
        $existingToken->refresh_token = 'old_refresh_token';

        $this->accessTokenRepository
            ->expects($this->once())
            ->method('updateById')
            ->willReturn($updatedToken);

        $this->injectMockHttpClient([
            new Response(200, [], json_encode([
                'access_token' => 'new_access_token',
                'refresh_token' => 'new_refresh_token',
            ])),
        ]);

        $result = $this->apiWrapper->refreshToken($existingToken);

        $this->assertNotNull($result);
        $this->assertEquals('new_access_token', $result->access_token);
        $this->assertEquals('new_refresh_token', $result->refresh_token);
    }

    public function testRefreshTokenThrowsOnInvalidApiResponse(): void
    {
        $token = new AccessToken();
        $token->id = 1;
        $token->refresh_token = 'invalid_refresh';
        $token->organization_slug = 'test-org';

        $this->injectMockHttpClient([
            new Response(200, [], json_encode(['error' => 'invalid_grant'])),
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/Les tokens ne sont pas présents/');

        $this->apiWrapper->refreshToken($token);
    }

    public function testRefreshTokenThrowsOnApiError(): void
    {
        $token = new AccessToken();
        $token->id = 1;
        $token->refresh_token = 'expired_token';
        $token->organization_slug = 'test-org';

        $request = new GuzzleRequest('POST', 'https://api.helloasso.com/oauth2/token');
        $this->injectMockHttpClient([
            new RequestException('Unauthorized', $request, new Response(401)),
        ]);

        $this->expectException(Exception::class);

        $this->apiWrapper->refreshToken($token);
    }

    // =====================================================================
    // Récupération du token organisation avec gestion d'expiration
    // =====================================================================

    public function testGetOrganizationAccessTokenReturnsValidToken(): void
    {
        $token = new AccessToken();
        $token->organization_slug = 'my-org';
        $token->access_token = 'valid_org_token';
        $token->refresh_token = 'valid_refresh';
        $token->access_token_expires_at = (new DateTime())->add(new DateInterval('PT20M'));
        $token->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P20D'));

        $this->accessTokenRepository
            ->expects($this->once())
            ->method('selectBySlug')
            ->with('my-org')
            ->willReturn($token);

        $result = $this->apiWrapper->getOrganizationAccessToken('my-org');

        $this->assertEquals('valid_org_token', $result->access_token);
        $this->assertEquals('my-org', $result->organization_slug);
    }

    public function testGetOrganizationAccessTokenRefreshesWhenAccessTokenExpired(): void
    {
        $expiredToken = new AccessToken();
        $expiredToken->id = 1;
        $expiredToken->organization_slug = 'my-org';
        $expiredToken->access_token = 'expired_access';
        $expiredToken->refresh_token = 'valid_refresh';
        $expiredToken->access_token_expires_at = (new DateTime())->sub(new DateInterval('PT5M'));
        $expiredToken->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P20D'));

        $refreshedToken = new AccessToken();
        $refreshedToken->id = 1;
        $refreshedToken->organization_slug = 'my-org';
        $refreshedToken->access_token = 'new_access_token';
        $refreshedToken->refresh_token = 'new_refresh_token';
        $refreshedToken->access_token_expires_at = (new DateTime())->add(new DateInterval('PT28M'));
        $refreshedToken->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P28D'));

        $this->accessTokenRepository
            ->method('selectBySlug')
            ->with('my-org')
            ->willReturn($expiredToken);

        $this->accessTokenRepository
            ->method('selectBySlugForUpdate')
            ->with('my-org')
            ->willReturn($expiredToken);

        $this->accessTokenRepository
            ->expects($this->once())
            ->method('updateById')
            ->willReturn($refreshedToken);

        $this->injectMockHttpClient([
            new Response(200, [], json_encode([
                'access_token' => 'new_access_token',
                'refresh_token' => 'new_refresh_token',
            ])),
        ]);

        $result = $this->apiWrapper->getOrganizationAccessToken('my-org');

        $this->assertEquals('new_access_token', $result->access_token);
    }

    public function testGetOrganizationAccessTokenThrowsWhenRefreshTokenIsExpired(): void
    {
        $tokenWithExpiredRefresh = new AccessToken();
        $tokenWithExpiredRefresh->organization_slug = 'my-org';
        $tokenWithExpiredRefresh->access_token = 'still_valid_access';
        $tokenWithExpiredRefresh->refresh_token = 'expired_refresh';
        $tokenWithExpiredRefresh->access_token_expires_at = (new DateTime())->add(new DateInterval('PT20M'));
        $tokenWithExpiredRefresh->refresh_token_expires_at = (new DateTime())->sub(new DateInterval('P1D'));

        $this->accessTokenRepository
            ->method('selectBySlug')
            ->willReturn($tokenWithExpiredRefresh);

        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/refresh_token is expired/');

        $this->apiWrapper->getOrganizationAccessToken('my-org');
    }

    // =====================================================================
    // Récupération des commandes (filtre par date de début)
    // =====================================================================

    private function stubValidOrganizationToken(): void
    {
        $token = new AccessToken();
        $token->organization_slug = 'my-org';
        $token->access_token = 'org_access_token';
        $token->refresh_token = 'org_refresh_token';
        $token->access_token_expires_at = (new DateTime())->add(new DateInterval('PT20M'));
        $token->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P20D'));

        $this->accessTokenRepository->method('selectBySlug')->willReturn($token);
    }

    /**
     * Comme injectMockHttpClient, en conservant l'historique des requêtes envoyées.
     */
    private function injectMockHttpClientWithHistory(array $responses, array &$history): void
    {
        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::history($history));

        $clientProperty = (new ReflectionClass($this->apiWrapper))->getProperty('client');
        $clientProperty->setValue($this->apiWrapper, new Client(['handler' => $handlerStack]));
    }

    private function buildOrdersResponse(array $orders): Response
    {
        $data = array_map(fn(array $order) => [
            'date' => $order['date'],
            'amount' => ['total' => $order['amount']],
            'items' => [],
        ], $orders);

        return new Response(200, [], json_encode(['data' => $data, 'pagination' => ['continuationToken' => null]]));
    }

    public function testGetAllOrdersSendsNoFromFilterByDefault(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildOrdersResponse([['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000]]),
        ], $history);

        $result = $this->apiWrapper->getAllOrders('my-org', 'my-form');

        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        $this->assertArrayNotHasKey('from', $query);
        $this->assertSame(1000, $result['amount']);
    }

    public function testGetAllOrdersSendsFromFilterInUtc(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildOrdersResponse([['date' => '2026-10-21T21:00:00+02:00', 'amount' => 1000]]),
        ], $history);

        $from = new DateTimeImmutable('2026-10-21 20:00:00', new DateTimeZone('Europe/Paris'));
        $this->apiWrapper->getAllOrders('my-org', 'my-form', 0, null, 'Donation', $from);

        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame('2026-10-21T18:00:00Z', $query['from']);
    }

    public function testGetAllOrdersIgnoresOrdersBeforeFromDate(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildOrdersResponse([
                ['date' => '2026-10-21T19:59:59+02:00', 'amount' => 5000],
                ['date' => '2026-10-21T20:00:00+02:00', 'amount' => 1000],
                ['date' => '2026-10-22T09:00:00+02:00', 'amount' => 2000],
            ]),
        ], $history);

        $from = new DateTimeImmutable('2026-10-21 20:00:00', new DateTimeZone('Europe/Paris'));
        $result = $this->apiWrapper->getAllOrders('my-org', 'my-form', 0, null, 'Donation', $from);

        $this->assertSame(3000, $result['amount']);
        $this->assertCount(2, $result['donations']);
    }

    // =====================================================================
    // Récupération des paiements (montant encaissé, mensualités comprises)
    // =====================================================================

    private function buildPaymentsResponse(array $payments, ?string $continuationToken = null): Response
    {
        $data = array_map(fn(array $payment) => [
            'date' => $payment['date'],
            'amount' => $payment['amount'],
            'state' => $payment['state'] ?? 'Authorized',
        ] + (isset($payment['amountTip']) ? ['amountTip' => $payment['amountTip']] : []), $payments);

        return new Response(200, [], json_encode(['data' => $data, 'pagination' => ['continuationToken' => $continuationToken]]));
    }

    public function testGetAllPaymentsAmountRequestsAuthorizedPaymentsOldestFirst(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildPaymentsResponse([['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000]]),
        ], $history);

        $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');

        $uri = $history[0]['request']->getUri();
        $this->assertStringEndsWith('/organizations/my-org/forms/Donation/my-form/payments', $uri->getPath());
        parse_str($uri->getQuery(), $query);
        $this->assertSame('Authorized', $query['states']);
        $this->assertSame('Date', $query['sortField']);
        $this->assertSame('Asc', $query['sortOrder']);
        $this->assertArrayNotHasKey('from', $query);
        $this->assertArrayNotHasKey('continuationToken', $query);
    }

    public function testGetAllPaymentsAmountSumsEveryInstallmentWithoutTip(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildPaymentsResponse([
                ['date' => '2026-08-01T10:00:00+02:00', 'amount' => 1500, 'amountTip' => 100],
                ['date' => '2026-09-01T10:00:00+02:00', 'amount' => 1500],
                ['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1500],
            ]),
        ], $history);

        $result = $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form', 2500);

        $this->assertSame(7000, $result['amount']);
    }

    public function testGetAllPaymentsAmountIgnoresPaymentsThatAreNotAuthorized(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildPaymentsResponse([
                ['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000, 'state' => 'Refused'],
                ['date' => '2026-10-02T10:00:00+02:00', 'amount' => 2000, 'state' => 'Authorized'],
            ]),
        ], $history);

        $result = $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');

        $this->assertSame(2000, $result['amount']);
    }

    public function testGetAllPaymentsAmountSendsFromFilterInUtcAndIgnoresEarlierPayments(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildPaymentsResponse([
                ['date' => '2026-10-21T19:59:59+02:00', 'amount' => 5000],
                ['date' => '2026-10-21T20:00:00+02:00', 'amount' => 1000],
                ['date' => '2026-10-22T09:00:00+02:00', 'amount' => 2000],
            ]),
        ], $history);

        $from = new DateTimeImmutable('2026-10-21 20:00:00', new DateTimeZone('Europe/Paris'));
        $result = $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form', 0, null, 'Donation', $from);

        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame('2026-10-21T18:00:00Z', $query['from']);
        $this->assertSame(3000, $result['amount']);
    }

    public function testGetAllPaymentsAmountResumesFromContinuationTokenAndReturnsTheLastOne(): void
    {
        $this->stubValidOrganizationToken();
        $history = [];
        $this->injectMockHttpClientWithHistory([
            $this->buildPaymentsResponse([['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000]], 'tk_1'),
            $this->buildPaymentsResponse([['date' => '2026-10-02T10:00:00+02:00', 'amount' => 2000]], 'tk_2'),
            $this->buildPaymentsResponse([], 'tk_2'),
        ], $history);

        $result = $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form', 500, 'tk_0');

        parse_str($history[0]['request']->getUri()->getQuery(), $firstQuery);
        parse_str($history[1]['request']->getUri()->getQuery(), $secondQuery);
        $this->assertSame('tk_0', $firstQuery['continuationToken']);
        $this->assertSame('tk_1', $secondQuery['continuationToken']);
        $this->assertSame(3500, $result['amount']);
        $this->assertSame('tk_2', $result['continuation_token']);
    }

    // =====================================================================
    // Token d'organisation refusé par HelloAsso (401) avant son expiration
    // =====================================================================

    /**
     * Token d'organisation valide localement, obtenu il y a $ageInMinutes minutes (expiration = obtention + 28 min).
     */
    private function buildOrganizationToken(string $accessToken, int $ageInMinutes): AccessToken
    {
        $token = new AccessToken();
        $token->id = 7;
        $token->organization_slug = 'my-org';
        $token->access_token = $accessToken;
        $token->refresh_token = $accessToken . '_refresh';
        $token->access_token_expires_at = (new DateTime())->add(new DateInterval('PT' . (28 - $ageInMinutes) . 'M'));
        $token->refresh_token_expires_at = (new DateTime())->add(new DateInterval('P20D'));

        return $token;
    }

    private function buildRefreshResponse(string $accessToken): Response
    {
        return new Response(200, [], json_encode([
            'access_token' => $accessToken,
            'refresh_token' => $accessToken . '_refresh',
        ]));
    }

    private function assertBearer(string $expectedAccessToken, array $historyEntry): void
    {
        $this->assertSame('Bearer ' . $expectedAccessToken, $historyEntry['request']->getHeaderLine('Authorization'));
    }

    public function testGetAllPaymentsAmountRefreshesARejectedTokenAndKeepsItForNextPages(): void
    {
        $rejectedToken = $this->buildOrganizationToken('rejected_token', 15);
        $this->accessTokenRepository->method('selectBySlug')->willReturn($rejectedToken);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn($rejectedToken);
        $this->accessTokenRepository->expects($this->once())->method('updateById')->willReturnArgument(0);

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(401),
            $this->buildRefreshResponse('new_token'),
            $this->buildPaymentsResponse([['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000]], 'tk_1'),
            $this->buildPaymentsResponse([['date' => '2026-10-02T10:00:00+02:00', 'amount' => 2000]]),
        ], $history);

        $result = $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');

        $this->assertSame(3000, $result['amount']);
        $this->assertCount(4, $history);
        $this->assertBearer('rejected_token', $history[0]);
        $this->assertSame('POST', $history[1]['request']->getMethod());
        $this->assertBearer('new_token', $history[2]);
        $this->assertBearer('new_token', $history[3]);
    }

    public function testGetAllOrdersRefreshesARejectedTokenAndRetriesOnce(): void
    {
        $rejectedToken = $this->buildOrganizationToken('rejected_token', 15);
        $this->accessTokenRepository->method('selectBySlug')->willReturn($rejectedToken);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn($rejectedToken);
        $this->accessTokenRepository->method('updateById')->willReturnArgument(0);

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(401),
            $this->buildRefreshResponse('new_token'),
            $this->buildOrdersResponse([['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000]]),
        ], $history);

        $result = $this->apiWrapper->getAllOrders('my-org', 'my-form');

        $this->assertSame(1000, $result['amount']);
        $this->assertCount(3, $history);
        $this->assertBearer('new_token', $history[2]);
    }

    public function testGetAllPaymentsAmountThrows401WhenTheRefreshedTokenIsStillRejected(): void
    {
        $rejectedToken = $this->buildOrganizationToken('rejected_token', 15);
        $this->accessTokenRepository->method('selectBySlug')->willReturn($rejectedToken);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn($rejectedToken);
        $this->accessTokenRepository->method('updateById')->willReturnArgument(0);

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(401),
            $this->buildRefreshResponse('new_token'),
            new Response(401),
        ], $history);

        try {
            $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');
            $this->fail('Une exception 401 était attendue.');
        } catch (Exception $e) {
            $this->assertSame(401, $e->getCode());
        }

        // Un seul nouvel essai
        $this->assertCount(3, $history);
    }

    public function testGetAllPaymentsAmountThrows401WhenTheRejectedTokenCannotBeRefreshed(): void
    {
        $rejectedToken = $this->buildOrganizationToken('rejected_token', 15);
        $this->accessTokenRepository->method('selectBySlug')->willReturn($rejectedToken);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn($rejectedToken);
        $this->accessTokenRepository->expects($this->never())->method('updateById');

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(401),
            new Response(400, [], json_encode(['error' => 'invalid_grant'])),
        ], $history);

        try {
            $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');
            $this->fail('Une exception 401 était attendue.');
        } catch (Exception $e) {
            $this->assertSame(401, $e->getCode());
        }

        $this->assertCount(2, $history);
    }

    public function testGetAllPaymentsAmountDoesNotRefreshARecentlyIssuedToken(): void
    {
        // Refusé 2 minutes après son obtention : un refresh n'y changerait rien et coûterait un appel auth par poll
        $this->accessTokenRepository->method('selectBySlug')->willReturn($this->buildOrganizationToken('fresh_token', 2));
        $this->accessTokenRepository->expects($this->never())->method('selectBySlugForUpdate');

        $history = [];
        $this->injectMockHttpClientWithHistory([new Response(401)], $history);

        try {
            $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');
            $this->fail('Une exception 401 était attendue.');
        } catch (Exception $e) {
            $this->assertSame(401, $e->getCode());
        }

        $this->assertCount(1, $history);
    }

    public function testGetAllPaymentsAmountUsesATokenAlreadyRefreshedByAnotherProcess(): void
    {
        $tokenFromOtherProcess = $this->buildOrganizationToken('other_process_token', 0);
        $this->accessTokenRepository->method('selectBySlug')
            ->willReturnOnConsecutiveCalls($this->buildOrganizationToken('rejected_token', 15), $tokenFromOtherProcess);
        $this->accessTokenRepository->method('selectBySlugForUpdate')->willReturn($tokenFromOtherProcess);
        $this->accessTokenRepository->expects($this->never())->method('updateById');

        $history = [];
        $this->injectMockHttpClientWithHistory([
            new Response(401),
            $this->buildPaymentsResponse([['date' => '2026-10-01T10:00:00+02:00', 'amount' => 1000]]),
        ], $history);

        $result = $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');

        $this->assertSame(1000, $result['amount']);
        // Pas d'appel auth : le token rafraîchi par l'autre process est réutilisé
        $this->assertCount(2, $history);
        $this->assertBearer('other_process_token', $history[1]);
    }

    public function testGetAllPaymentsAmountDoesNotRefreshOnOtherErrors(): void
    {
        $this->accessTokenRepository->method('selectBySlug')->willReturn($this->buildOrganizationToken('org_token', 15));
        $this->accessTokenRepository->expects($this->never())->method('selectBySlugForUpdate');

        $history = [];
        $this->injectMockHttpClientWithHistory([new Response(500)], $history);

        try {
            $this->apiWrapper->getAllPaymentsAmount('my-org', 'my-form');
            $this->fail('Une exception était attendue.');
        } catch (Exception $e) {
            $this->assertNotSame(401, $e->getCode());
        }

        $this->assertCount(1, $history);
    }
}


