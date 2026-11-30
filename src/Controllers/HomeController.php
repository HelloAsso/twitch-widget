<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Flash\Messages;
use Slim\Views\Twig;

class HomeController
{
    public function __construct(
        private Twig $view,
        private Messages $messages,
    ) {}

    /**
     * Page d'accueil et formulaire de connexion.
     * Un utilisateur déjà connecté va directement à son tableau de bord.
     */
    public function index(Request $request, Response $response): Response
    {
        if (isset($_SESSION['user'])) {
            return $this->redirectToDashboard($response);
        }

        $messages = $this->messages->getMessages();
        return $this->view->render($response, 'index.html.twig', $messages);
    }

    public function register(Request $request, Response $response): Response
    {
        if (isset($_SESSION['user'])) {
            return $this->redirectToDashboard($response);
        }

        $messages = $this->messages->getMessages();
        return $this->view->render($response, 'register.html.twig', $messages);
    }

    public function forgotPassword(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'password-forgot.html.twig');
    }

    public function resetPassword(Request $request, Response $response, $args): Response
    {
        $data = [
            "token" => $args['token'],
            "messages" => $this->messages->getMessages(),
        ];

        return $this->view->render($response, 'password-reset.html.twig', $data);
    }

    /**
     * Les messages flash restent en session : le tableau de bord les affiche.
     */
    private function redirectToDashboard(Response $response): Response
    {
        return $response->withHeader('Location', '/admin')->withStatus(302);
    }
}
