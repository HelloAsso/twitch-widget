<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Controllers\LoginController;
use App\Models\AccessToken;
use App\Models\AuthorizationCode;
use App\Models\Stream;
use App\Repositories\AccessTokenRepository;
use App\Repositories\AuthorizationCodeRepository;
use App\Repositories\StreamRepository;
use App\Repositories\UserRepository;
use App\Services\ApiWrapper;
use App\Services\Mailer;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Slim\Flash\Messages;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

/**
 * Lien « Autoriser » d'un stream : l'association passe par la mire HelloAsso, puis le stream peut lire ses dons.
 */
class LoginControllerAuthorizationTest extends TestCase
{
    private const MIRE = 'https://auth.test/authorize';

    private ApiWrapper&MockObject $apiWrapper;
    private AccessTokenRepository&MockObject $accessTokenRepository;
    private AuthorizationCodeRepository&MockObject $authorizationCodeRepository;
    private StreamRepository&MockObject $streamRepository;
    private UserRepository&MockObject $userRepository;
    private LoginController $controller;

    protected function setUp(): void
    {
        $this->apiWrapper = $this->createMock(ApiWrapper::class);
        $this->accessTokenRepository = $this->createMock(AccessTokenRepository::class);
        $this->authorizationCodeRepository = $this->createMock(AuthorizationCodeRepository::class);
        $this->streamRepository = $this->createMock(StreamRepository::class);
        $this->userRepository = $this->createMock(UserRepository::class);

        $this->controller = new LoginController(
            $this->createMock(Twig::class),
            $this->apiWrapper,
            $this->accessTokenRepository,
            $this->authorizationCodeRepository,
            $this->streamRepository,
            $this->userRepository,
            $this->createMock(Mailer::class),
            $this->createMock(Messages::class),
            $this->createMock(Logger::class),
        );
    }

    public function testPendingStreamGoesThroughTheMireEvenWhenTheOrganizationIsAlreadyConnected(): void
    {
        $this->accessTokenRepository->method('selectBySlug')->willReturn(new AccessToken());
        $this->streamRepository->method('selectByGuid')->with('guid-1')->willReturn($this->stream(false));
        $this->apiWrapper->expects($this->once())
            ->method('generateAuthorizationUrl')
            ->with('test-org', null, 'guid-1')
            ->willReturn(self::MIRE);

        $response = $this->redirect(['organizationSlug' => 'test-org', 'stream' => 'guid-1']);

        $this->assertSame(self::MIRE, $response->getHeaderLine('Location'));
    }

    public function testPendingStreamUsesItsOwnOrganizationNotTheOneInTheUrl(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->stream(false));
        $this->apiWrapper->expects($this->once())
            ->method('generateAuthorizationUrl')
            ->with('test-org', null, 'guid-1')
            ->willReturn(self::MIRE);

        $this->redirect(['organizationSlug' => 'autre-asso', 'stream' => 'guid-1']);
    }

    public function testAuthorizedStreamOnlyRefreshesTheToken(): void
    {
        $this->accessTokenRepository->method('selectBySlug')->willReturn(new AccessToken());
        $this->streamRepository->method('selectByGuid')->willReturn($this->stream(true));
        $this->apiWrapper->expects($this->once())->method('getOrganizationAccessToken')->with('test-org');
        $this->apiWrapper->expects($this->never())->method('generateAuthorizationUrl');

        $this->assertSame(200, $this->redirect(['organizationSlug' => 'test-org', 'stream' => 'guid-1'])->getStatusCode());
    }

    public function testOrganizationConnectionAuthorizesTheStreamOfTheLink(): void
    {
        $this->givenAuthorizationCode('test-org', 'guid-1');
        $this->apiWrapper->method('exchangeAuthorizationCode')->willReturn(['organization_slug' => 'test-org']);
        $this->accessTokenRepository->method('selectBySlug')->willReturn(new AccessToken());
        $this->streamRepository->expects($this->once())->method('authorize')->with('guid-1', 'test-org');
        $this->streamRepository->method('selectByGuid')->willReturn($this->stream(true, '<b>Live</b>'));
        // Le propriétaire est lié à l'association, pas les personnes invitées sur ce seul stream
        $this->userRepository->method('selectAdmins')->willReturn([
            ['id' => 5, 'email' => 'streamer@example.org', 'is_owner' => 1],
            ['id' => 6, 'email' => 'invite@example.org', 'is_owner' => 0],
        ]);
        $this->userRepository->expects($this->once())->method('linkOrganization')->with(5, 'test-org');

        $response = $this->validate(['state' => 's', 'code' => 'c']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('&lt;b&gt;Live&lt;/b&gt;', (string) $response->getBody());
    }

    public function testConnectionWithAnotherOrganizationDoesNotAuthorizeTheStream(): void
    {
        $this->givenAuthorizationCode('test-org', 'guid-1');
        $this->apiWrapper->method('exchangeAuthorizationCode')->willReturn(['organization_slug' => 'asso-de-l-intrus']);
        $this->streamRepository->expects($this->never())->method('authorize');
        $this->userRepository->expects($this->never())->method('linkOrganization');
        $this->apiWrapper->expects($this->never())->method('storeOrUpdateToken');

        $this->assertSame(400, $this->validate(['state' => 's', 'code' => 'c'])->getStatusCode());
    }

    public function testTokenRenewalWithoutStreamAuthorizesNothing(): void
    {
        $this->givenAuthorizationCode('test-org', null);
        $this->apiWrapper->method('exchangeAuthorizationCode')->willReturn(['organization_slug' => 'test-org']);
        $this->accessTokenRepository->method('selectBySlug')->willReturn(new AccessToken());
        $this->streamRepository->expects($this->never())->method('authorize');

        $this->assertSame(200, $this->validate(['state' => 's', 'code' => 'c'])->getStatusCode());
    }

    public function testUnknownStateIsRefusedWithoutError(): void
    {
        $this->authorizationCodeRepository->method('selectById')->willReturn(null);
        $this->apiWrapper->expects($this->never())->method('exchangeAuthorizationCode');

        $this->assertSame(400, $this->validate(['state' => 'faux', 'code' => 'c'])->getStatusCode());
        $this->assertSame(400, $this->validate([])->getStatusCode());
    }

    public function testErrorDescriptionFromTheUrlIsEscaped(): void
    {
        $response = $this->validate(['error' => '1', 'error_description' => '<script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script>', (string) $response->getBody());
    }

    private function redirect(array $query): Response
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/redirect_auth_page')->withQueryParams($query);
        return $this->controller->redirectAuthPage($request, new Response());
    }

    private function validate(array $query): Response
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/validate_auth_page')->withQueryParams($query);
        return $this->controller->validateAuthPage($request, new Response());
    }

    private function givenAuthorizationCode(string $organizationSlug, ?string $streamGuid): void
    {
        $code = new AuthorizationCode();
        $code->redirect_uri = 'https://stream.test/validate_auth_page';
        $code->code_verifier = 'verifier';
        $code->organization_slug = $organizationSlug;
        $code->charity_stream_guid = $streamGuid;
        $this->authorizationCodeRepository->method('selectById')->willReturn($code);
    }

    private function stream(bool $isAuthorized, string $title = 'Live'): Stream
    {
        $stream = new Stream();
        $stream->guid = 'guid-1';
        $stream->title = $title;
        $stream->organization_slug = 'test-org';
        $stream->is_authorized = (int) $isAuthorized;
        return $stream;
    }
}
