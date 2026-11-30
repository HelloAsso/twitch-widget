<?php

namespace Tests\Unit\Views;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Rendu réel du template d'inscription : les erreurs passent par les messages flash,
 * qui arrivent sous forme de liste et doivent s'afficher en texte.
 */
class RegisterTemplateTest extends TestCase
{
    private function render(array $context): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../../src/views'));

        return $twig->render('register.html.twig', $context);
    }

    public function testRegisterErrorShowsFlashMessageText(): void
    {
        $html = $this->render(['register_error' => ['Un compte avec cet email existe déjà.']]);

        $this->assertStringContainsString('Un compte avec cet email existe déjà.', $html);
        $this->assertStringNotContainsString('Array', $html);
    }

    public function testNoToastWithoutError(): void
    {
        $html = $this->render([]);

        $this->assertStringNotContainsString('id="liveToast"', $html);
    }
}
