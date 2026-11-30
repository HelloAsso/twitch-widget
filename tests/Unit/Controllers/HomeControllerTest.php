<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Controllers\HomeController;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Flash\Messages;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

/**
 * Pages publiques : un utilisateur connecté ne voit plus la mire de connexion ni l'inscription.
 */
class HomeControllerTest extends TestCase
{
    private Twig&MockObject $view;
    private Messages&MockObject $messages;
    private HomeController $controller;
    private ServerRequestInterface $request;

    protected function setUp(): void
    {
        $this->view = $this->createMock(Twig::class);
        $this->messages = $this->createMock(Messages::class);
        $this->controller = new HomeController($this->view, $this->messages);
        $this->request = (new ServerRequestFactory())->createServerRequest('GET', '/');
        unset($_SESSION['user']);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user']);
    }

    public function testIndexRendersTheLoginPageForVisitors(): void
    {
        $this->messages->method('getMessages')->willReturn(['login_failed' => [true]]);
        $this->view->expects($this->once())
            ->method('render')
            ->with($this->isInstanceOf(Response::class), 'index.html.twig', ['login_failed' => [true]])
            ->willReturnArgument(0);

        $response = $this->controller->index($this->request, new Response());

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testIndexRedirectsLoggedInUsersToTheDashboard(): void
    {
        $_SESSION['user'] = (object) ['id' => 1, 'email' => 'tresorier@asso.test'];
        $this->view->expects($this->never())->method('render');
        // Les messages flash ne sont pas consommés : le tableau de bord les affichera
        $this->messages->expects($this->never())->method('getMessages');

        $response = $this->controller->index($this->request, new Response());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin', $response->getHeaderLine('Location'));
    }

    public function testRegisterRedirectsLoggedInUsersToTheDashboard(): void
    {
        $_SESSION['user'] = (object) ['id' => 1, 'email' => 'tresorier@asso.test'];
        $this->view->expects($this->never())->method('render');

        $response = $this->controller->register($this->request, new Response());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin', $response->getHeaderLine('Location'));
    }

    public function testRegisterRendersTheFormForVisitors(): void
    {
        $this->messages->method('getMessages')->willReturn([]);
        $this->view->expects($this->once())
            ->method('render')
            ->with($this->isInstanceOf(Response::class), 'register.html.twig', [])
            ->willReturnArgument(0);

        $response = $this->controller->register($this->request, new Response());

        $this->assertSame(200, $response->getStatusCode());
    }
}
