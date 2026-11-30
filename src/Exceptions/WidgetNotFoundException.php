<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

/**
 * Le visiteur a demandé un widget qui n'existe pas (identifiant absent, inconnu ou supprimé).
 *
 * C'est une URL erronée, pas une panne de l'application : la page d'erreur s'affiche, mais le log
 * reste au niveau « warning » au lieu de remonter comme une erreur.
 */
final class WidgetNotFoundException extends Exception
{
}
