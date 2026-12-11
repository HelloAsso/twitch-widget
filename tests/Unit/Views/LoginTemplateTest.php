<?php

namespace Tests\Unit\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Rendu réel des pages de connexion et d'inscription, avec et sans « Se connecter avec HelloAsso ».
 */
class LoginTemplateTest extends TestCase
{
    private function render(string $template, array $context = []): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../../src/views'));

        return $twig->render($template, $context);
    }

    public function testLoginPageHasNoHelloAssoButtonByDefault(): void
    {
        $html = $this->render('index.html.twig');

        $this->assertStringNotContainsString('/auth/keycloak', $html);
        $this->assertStringContainsString('Ce compte est distinct de votre compte HelloAsso', $html);
    }

    public function testLoginPageShowsTheHelloAssoButtonWhenEnabled(): void
    {
        $html = $this->render('index.html.twig', ['keycloakEnabled' => true]);

        $this->assertStringContainsString('href="/auth/keycloak"', $html);
        $this->assertStringContainsString('Se connecter avec HelloAsso', $html);
        $this->assertStringContainsString('action="/login"', $html, 'le formulaire email / mot de passe reste disponible');
        $this->assertStringNotContainsString('Ce compte est distinct de votre compte HelloAsso', $html);
    }

    #[DataProvider('keycloakErrors')]
    public function testLoginPageShowsTheKeycloakErrorToast(string $flashKey, string $expectedText): void
    {
        $html = $this->render('index.html.twig', [$flashKey => [true]]);

        $this->assertStringContainsString('id="liveToast"', $html);
        $this->assertStringContainsString($expectedText, $html);
    }

    public static function keycloakErrors(): array
    {
        return [
            'échec générique' => ['keycloak_error', 'La connexion avec HelloAsso a échoué'],
            'compte sans email' => ['keycloak_no_email', 'Email manquant'],
            'compte à vérifier' => ['keycloak_account_conflict', 'lié à un autre compte HelloAsso'],
        ];
    }

    public function testNoToastWithoutError(): void
    {
        $this->assertStringNotContainsString('id="liveToast"', $this->render('index.html.twig', ['keycloakEnabled' => true]));
    }

    public function testRegisterPageMentionsHelloAssoLoginWhenEnabled(): void
    {
        $enabled = $this->render('register.html.twig', ['keycloakEnabled' => true]);
        $disabled = $this->render('register.html.twig');

        $this->assertStringContainsString('href="/auth/keycloak"', $enabled);
        $this->assertStringNotContainsString('vous devez créer ce compte séparément', $enabled);
        $this->assertStringNotContainsString('/auth/keycloak', $disabled);
        $this->assertStringContainsString('vous devez créer ce compte séparément', $disabled);
    }
}
