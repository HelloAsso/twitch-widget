<?php

namespace App\Middlewares;

use App\Models\User;
use App\Repositories\UserRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

class AuthMiddleware
{
    public function __construct(
        private UserRepository $userRepository,
        private ?string $requiredRole = null,
    ) {}

    public function __invoke(Request $request, Handler $handler): Response
    {
        $user = $this->refreshSessionUser();

        if ($user !== null && ($this->requiredRole === null || $user->role === $this->requiredRole)) {
            return $handler->handle($request->withAttribute('user', $user));
        }

        $response = new SlimResponse();
        return $response->withHeader('Location', '/')->withStatus(302);
    }

    /**
     * Relit l'utilisateur en base à chaque requête : la session garde une copie, qui resterait valable
     * après la suppression du compte ou un changement de rôle.
     */
    private function refreshSessionUser(): ?User
    {
        if (!isset($_SESSION['user'])) {
            return null;
        }

        $user = $this->userRepository->selectById((int) $_SESSION['user']->id);

        if ($user === null) {
            // Sans ça, la page d'accueil renverrait en boucle vers le tableau de bord
            unset($_SESSION['user']);
            return null;
        }

        return $_SESSION['user'] = $user;
    }
}
