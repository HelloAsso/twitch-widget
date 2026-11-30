<?php

declare(strict_types=1);

namespace App\Handlers;

use Slim\Exception\HttpException;
use Slim\Handlers\ErrorHandler;

/**
 * Gestionnaire d'erreurs par défaut de Slim, qui ne logge pas les erreurs HTTP du client.
 *
 * Un 404 (URL inconnue), un 405 (mauvaise méthode) ou un 403 viennent d'un visiteur ou d'un robot qui
 * se trompe, pas d'une panne : Slim les logge pourtant en erreur, avec la pile d'appels, ce qui noie les
 * vraies erreurs. La réponse renvoyée au client ne change pas. Les erreurs 5xx et toutes les autres
 * exceptions restent loggées.
 */
final class HttpErrorHandler extends ErrorHandler
{
    protected function writeToErrorLog(): void
    {
        if ($this->exception instanceof HttpException && $this->exception->getCode() < 500) {
            return;
        }

        parent::writeToErrorLog();
    }
}
