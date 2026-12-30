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
        $this->assertStringContainsString('Se connecter ou s’inscrire avec HelloAsso', $html);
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

    public function testOneButtonSignsInOrSignsUpWithHelloAsso(): void
    {
        $html = $this->render('index.html.twig', ['keycloakEnabled' => true]);

        $this->assertStringContainsString('Connexion ou inscription', $html);
        $this->assertStringContainsString('Se connecter ou s’inscrire avec HelloAsso', $html);
        $this->assertStringContainsString('Vous n’en avez pas encore&nbsp;? Vous pourrez le créer à l’étape suivante.', $html);
        $this->assertSame(1, substr_count($html, 'btn-primary'), 'un seul bouton primaire vert dans la carte');
    }

    public function testEmailLoginIsHiddenBehindADisclosureWhenKeycloakIsEnabled(): void
    {
        $html = $this->render('index.html.twig', ['keycloakEnabled' => true]);

        $this->assertMatchesRegularExpression('#<details >#', $html, 'fermé par défaut');
        $this->assertStringContainsString('<summary class="small">J’ai un compte Stream avec un email et un mot de passe</summary>', $html);
        $this->assertStringNotContainsString('text-muted', $html, 'le gris #888C8F ne porte pas de texte courant');
        $this->assertLessThan(strpos($html, '<details'), strpos($html, 'Se connecter ou s’inscrire avec HelloAsso'), 'le bouton HelloAsso passe avant');
        $this->assertLessThan(strpos($html, 'action="/login"'), strpos($html, '<details'), 'le formulaire est dans le bloc replié');
        $this->assertStringContainsString('btn btn-secondary w-100 mt-2', $html);
    }

    #[DataProvider('failedEmailLogins')]
    public function testEmailLoginOpensItselfAfterAFailure(string $flashKey): void
    {
        $html = $this->render('index.html.twig', ['keycloakEnabled' => true, $flashKey => [true]]);

        $this->assertMatchesRegularExpression('#<details open>#', $html);
    }

    public static function failedEmailLogins(): array
    {
        return [
            'mauvais identifiants' => ['login_failed'],
            'email non vérifié' => ['email_not_verified'],
        ];
    }

    public function testEmailLoginStaysVisibleWithoutKeycloak(): void
    {
        $html = $this->render('index.html.twig');

        $this->assertStringNotContainsString('<details', $html);
        $this->assertStringContainsString('action="/login"', $html);
        $this->assertStringContainsString('btn btn-primary w-100 mt-2', $html);
    }

    public function testThereIsNoSelfRegistrationAnymore(): void
    {
        foreach ([[], ['keycloakEnabled' => true]] as $context) {
            $html = $this->render('index.html.twig', $context);

            $this->assertStringNotContainsString('/register', $html);
            $this->assertStringNotContainsString('Créer un compte', $html);
        }
    }
}
