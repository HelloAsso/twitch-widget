<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Controllers\KeycloakLoginController;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\KeycloakAuth;
use App\Services\KeycloakAuthException;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Flash\Messages;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * « Se connecter avec HelloAsso » : démarrage, retour de Keycloak, rattachement et création de compte.
 */
class KeycloakLoginControllerTest extends TestCase
{
    private KeycloakAuth&MockObject $keycloak;
    private UserRepository&MockObject $userRepository;
    private Messages&MockObject $messages;
    private Logger&MockObject $logger;
    private KeycloakLoginController $controller;
    private mixed $previousSession;

    protected function setUp(): void
    {
        $this->previousSession = $_SESSION ?? null;
        $_SESSION = [];

        $this->keycloak = $this->createMock(KeycloakAuth::class);
        $this->keycloak->method('isEnabled')->willReturn(true);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->messages = $this->createMock(Messages::class);
        $this->logger = $this->createMock(Logger::class);

        $this->controller = new KeycloakLoginController(
            $this->keycloak,
            $this->userRepository,
            $this->messages,
            $this->logger,
        );
    }

    protected function tearDown(): void
    {
        if ($this->previousSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->previousSession;
        }
    }

    // =====================================================================
    // start()
    // =====================================================================

    public function testStartRedirectsToKeycloakAndRemembersTheRequest(): void
    {
        $this->keycloak->method('createAuthorizationRequest')->willReturn([
            'url' => 'https://connect.example.test/auth?x=1',
            'state' => 'state-1',
            'nonce' => 'nonce-1',
            'code_verifier' => 'verifier-1',
        ]);

        $response = $this->controller->start($this->request('/auth/keycloak'), new Response());

        $this->assertRedirect($response, 'https://connect.example.test/auth?x=1');
        $this->assertSame('state-1', $_SESSION['keycloak_auth']['state']);
        $this->assertSame('nonce-1', $_SESSION['keycloak_auth']['nonce']);
        $this->assertSame('verifier-1', $_SESSION['keycloak_auth']['code_verifier']);
    }

    public function testStartGoesBackHomeWhenTheFeatureIsDisabled(): void
    {
        $keycloak = $this->createMock(KeycloakAuth::class);
        $keycloak->method('isEnabled')->willReturn(false);
        $keycloak->expects($this->never())->method('createAuthorizationRequest');
        $controller = new KeycloakLoginController($keycloak, $this->userRepository, $this->messages, $this->logger);

        $response = $controller->start($this->request('/auth/keycloak'), new Response());

        $this->assertRedirect($response, '/');
    }

    public function testStartSendsALoggedInUserToTheDashboard(): void
    {
        $_SESSION['user'] = $this->user(1);
        $this->keycloak->expects($this->never())->method('createAuthorizationRequest');

        $response = $this->controller->start($this->request('/auth/keycloak'), new Response());

        $this->assertRedirect($response, '/admin');
    }

    public function testStartShowsAnErrorWhenKeycloakIsUnreachable(): void
    {
        $this->keycloak->method('createAuthorizationRequest')->willThrowException(new KeycloakAuthException('down'));
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->start($this->request('/auth/keycloak'), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('keycloak_auth', $_SESSION);
    }

    // =====================================================================
    // callback() : vérification de la demande
    // =====================================================================

    public function testCallbackRejectsAReturnWithoutPendingRequest(): void
    {
        $this->keycloak->expects($this->never())->method('fetchClaims');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->callback($this->request('/auth/keycloak/callback', ['state' => 's', 'code' => 'c']), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testCallbackRejectsAnotherState(): void
    {
        $this->pendingRequest();
        $this->keycloak->expects($this->never())->method('fetchClaims');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->callback($this->request('/auth/keycloak/callback', ['state' => 'forged', 'code' => 'c']), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testCallbackRejectsAnExpiredRequest(): void
    {
        $this->pendingRequest(createdAt: time() - 3600);
        $this->keycloak->expects($this->never())->method('fetchClaims');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->callback($this->request('/auth/keycloak/callback', ['state' => 'state-1', 'code' => 'c']), new Response());

        $this->assertRedirect($response, '/');
    }

    public function testCallbackRejectsAnErrorReturnedByKeycloak(): void
    {
        $this->pendingRequest();
        $this->keycloak->expects($this->never())->method('fetchClaims');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->callback($this->request('/auth/keycloak/callback', ['state' => 'state-1', 'error' => 'access_denied']), new Response());

        $this->assertRedirect($response, '/');
    }

    public function testCallbackRejectsAReturnWithoutCode(): void
    {
        $this->pendingRequest();
        $this->keycloak->expects($this->never())->method('fetchClaims');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $this->controller->callback($this->request('/auth/keycloak/callback', ['state' => 'state-1']), new Response());
    }

    public function testAPendingRequestCanOnlyBeUsedOnce(): void
    {
        $this->pendingRequest();
        $this->keycloak->method('fetchClaims')->willReturn(['sub' => 'f:abc:42', 'email' => 'zoe@example.org']);
        $this->userRepository->method('selectByKeycloakSub')->willReturn($this->user(1));

        $query = ['state' => 'state-1', 'code' => 'c'];
        $first = $this->controller->callback($this->request('/auth/keycloak/callback', $query), new Response());
        unset($_SESSION['user']);
        $replay = $this->controller->callback($this->request('/auth/keycloak/callback', $query), new Response());

        $this->assertRedirect($first, '/admin');
        $this->assertRedirect($replay, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testCallbackShowsAnErrorWhenTheIdentityCannotBeVerified(): void
    {
        $this->pendingRequest();
        $this->keycloak->method('fetchClaims')->willThrowException(new KeycloakAuthException('bad signature'));
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testCallbackPassesTheStoredVerifierAndNonceToKeycloak(): void
    {
        $this->pendingRequest();
        $this->keycloak->expects($this->once())->method('fetchClaims')
            ->with('the-code', 'verifier-1', 'nonce-1')
            ->willReturn(['sub' => 'f:abc:42', 'email' => 'zoe@example.org']);
        $this->userRepository->method('selectByKeycloakSub')->willReturn($this->user(1));

        $this->controller->callback($this->request('/auth/keycloak/callback', ['state' => 'state-1', 'code' => 'the-code']), new Response());
    }

    // =====================================================================
    // callback() : résolution du compte
    // =====================================================================

    public function testKnownIdentityLogsInWithoutTouchingTheAccount(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', 'zoe@example.org');
        $this->userRepository->method('selectByKeycloakSub')->with('f:abc:42')->willReturn($this->user(7));
        $this->userRepository->expects($this->never())->method('linkKeycloakAccount');
        $this->userRepository->expects($this->never())->method('insertFromKeycloak');

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/admin');
        $this->assertSame(7, $_SESSION['user']->id);
    }

    public function testSessionUserHasNeitherPasswordHashNorResetToken(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', 'zoe@example.org');
        $user = $this->user(7);
        $user->password = '$2y$10$secret-hash';
        $user->reset_token = 'pending-token';
        $user->reset_token_expires_at = '2099-01-01 00:00:00';
        $this->userRepository->method('selectByKeycloakSub')->willReturn($user);

        $this->controller->callback($this->validReturn(), new Response());

        $this->assertSame(7, $_SESSION['user']->id);
        $this->assertNull($_SESSION['user']->password);
        $this->assertNull($_SESSION['user']->reset_token);
        $this->assertNull($_SESSION['user']->reset_token_expires_at);
        $this->assertSame('$2y$10$secret-hash', $user->password, 'l\'objet d\'origine n\'est pas modifié');
    }

    public function testLocalAccountWithTheSameEmailIsLinkedAutomatically(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', 'Zoe@Example.org');
        $local = $this->user(7);
        $linked = $this->user(7);
        $linked->keycloak_sub = 'f:abc:42';
        $this->userRepository->method('selectByKeycloakSub')->willReturn(null);
        $this->userRepository->method('selectAllByEmail')->with('zoe@example.org')->willReturn([$local]);
        $this->userRepository->expects($this->once())->method('linkKeycloakAccount')->with($local, 'f:abc:42')->willReturn($linked);
        $this->userRepository->expects($this->never())->method('insertFromKeycloak');

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/admin');
        $this->assertSame(7, $_SESSION['user']->id);
    }

    public function testUnknownEmailCreatesAnAccount(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', 'zoe@example.org');
        $this->userRepository->method('selectByKeycloakSub')->willReturn(null);
        $this->userRepository->method('selectAllByEmail')->willReturn([]);
        $this->userRepository->expects($this->once())->method('insertFromKeycloak')->with('zoe@example.org', 'f:abc:42')->willReturn($this->user(9));
        $this->userRepository->expects($this->never())->method('linkKeycloakAccount');

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/admin');
        $this->assertSame(9, $_SESSION['user']->id);
    }

    public function testSeveralLocalAccountsWithTheSameEmailAreNotLinked(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', 'zoe@example.org');
        $this->userRepository->method('selectByKeycloakSub')->willReturn(null);
        $this->userRepository->method('selectAllByEmail')->willReturn([$this->user(1), $this->user(2)]);
        $this->userRepository->expects($this->never())->method('linkKeycloakAccount');
        $this->userRepository->expects($this->never())->method('insertFromKeycloak');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_account_conflict', true);

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testLocalAccountAlreadyLinkedToAnotherIdentityIsNotRelinked(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:NEW', 'zoe@example.org');
        $local = $this->user(7);
        $local->keycloak_sub = 'f:abc:OLD';
        $this->userRepository->method('selectByKeycloakSub')->willReturn(null);
        $this->userRepository->method('selectAllByEmail')->willReturn([$local]);
        $this->userRepository->expects($this->never())->method('linkKeycloakAccount');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_account_conflict', true);

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testAccountWithoutEmailIsRefused(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', '');
        $this->userRepository->expects($this->never())->method('selectByKeycloakSub');
        $this->userRepository->expects($this->never())->method('insertFromKeycloak');
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_no_email', true);

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testUnexpectedFailureShowsAGenericError(): void
    {
        $this->pendingRequest();
        $this->claims('f:abc:42', 'zoe@example.org');
        $this->userRepository->method('selectByKeycloakSub')->willThrowException(new \PDOException('db down'));
        $this->messages->expects($this->once())->method('addMessage')->with('keycloak_error', true);

        $response = $this->controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/');
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testCallbackGoesBackHomeWhenTheFeatureIsDisabled(): void
    {
        $keycloak = $this->createMock(KeycloakAuth::class);
        $keycloak->method('isEnabled')->willReturn(false);
        $keycloak->expects($this->never())->method('fetchClaims');
        $controller = new KeycloakLoginController($keycloak, $this->userRepository, $this->messages, $this->logger);

        $response = $controller->callback($this->validReturn(), new Response());

        $this->assertRedirect($response, '/');
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function request(string $path, array $query = []): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path)->withQueryParams($query);
    }

    private function validReturn(): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->request('/auth/keycloak/callback', ['state' => 'state-1', 'code' => 'the-code']);
    }

    private function pendingRequest(?int $createdAt = null): void
    {
        $_SESSION['keycloak_auth'] = [
            'state' => 'state-1',
            'nonce' => 'nonce-1',
            'code_verifier' => 'verifier-1',
            'created_at' => $createdAt ?? time(),
        ];
    }

    private function claims(string $sub, string $email): void
    {
        $this->keycloak->method('fetchClaims')->willReturn(['sub' => $sub, 'email' => $email]);
    }

    private function user(int $id): User
    {
        $user = new User();
        $user->id = $id;
        $user->email = 'zoe@example.org';
        $user->email_verified = 1;
        $user->role = 'USER';

        return $user;
    }

    private function assertRedirect(ResponseInterface $response, string $location): void
    {
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($location, $response->getHeaderLine('Location'));
    }
}
