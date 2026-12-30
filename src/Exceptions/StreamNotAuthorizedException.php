<?php

namespace App\Exceptions;

use Exception;

/**
 * Le stream demande les dons d'une association qui ne l'a pas (encore) autorisé.
 * Code 401 : traité comme un token expiré (avertissement dans les logs, message clair à l'utilisateur).
 */
class StreamNotAuthorizedException extends Exception
{
    public function __construct()
    {
        parent::__construct("L'association n'a pas encore autorisé ce stream à lire ses dons.", 401);
    }
}
