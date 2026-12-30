<?php

declare(strict_types=1);

namespace Tests\Unit\Middlewares;

use App\Middlewares\AuthAdminMiddleware;
use App\Middlewares\AuthMiddleware;
use App\Models\User;
use App\Repositories\UserRepository;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * La session garde une copie de l'utilisateur : elle ne doit pas survivre à la suppression du compte.
 * Les middlewares sont branchés comme dans public/index.php (résolus par le conteneur à chaque route).
 */
class AuthMiddlewareTest extends TestCase
{
    /** @var array<int, User> Utilisateurs « en base » */
    private array $users = [];

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->users = [];
    }

    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    public function testVisitorWithoutSessionIsRedirected(): void
    {
        $this->assertRefused($this->get('/user'));
    }

    public function testLoggedInUserReachesThePage(): void
    {
        $this->logIn($this->user(1, 'USER'));

        $this->assertSame('ok 1 USER', (string) $this->get('/user')->getBody());
    }

    public function testDeletedAccountLosesItsSession(): void
    {
        $this->logIn($this->user(1, 'USER'));
        unset($this->users[1]);

        $this->assertRefused($this->get('/user'));
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testRoleIsReadFromDatabaseNotFromSession(): void
    {
        $this->logIn($this->user(1, 'ADMIN'));
        $this->users[1] = $this->user(1, 'USER');

        $this->assertRefused($this->get('/admin-only'));
        $this->assertSame('ok 1 USER', (string) $this->get('/user')->getBody());
    }

    public function testAdminReachesAdminPage(): void
    {
        $this->logIn($this->user(1, 'ADMIN'));

        $this->assertSame('ok 1 ADMIN', (string) $this->get('/admin-only')->getBody());
    }

    private function get(string $path): ResponseInterface
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('selectById')->willReturnCallback(fn (int $id) => $this->users[$id] ?? null);

        $container = new Container();
        $container->set(AuthMiddleware::class, fn () => new AuthMiddleware($userRepository));
        $container->set(AuthAdminMiddleware::class, fn () => new AuthAdminMiddleware($userRepository));

        $app = AppFactory::createFromContainer($container);
        $page = function ($request, $response) {
            $user = $request->getAttribute('user');
            $response->getBody()->write("ok {$user->id} {$user->role}");
            return $response;
        };
        $app->get('/user', $page)->add(AuthMiddleware::class);
        $app->get('/admin-only', $page)->add(AuthAdminMiddleware::class);

        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
    }

    private function logIn(User $user): void
    {
        $this->users[$user->id] = $user;
        $_SESSION['user'] = clone $user;
    }

    private function user(int $id, string $role): User
    {
        $user = new User();
        $user->id = $id;
        $user->role = $role;
        return $user;
    }

    private function assertRefused(ResponseInterface $response): void
    {
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
    }
}
