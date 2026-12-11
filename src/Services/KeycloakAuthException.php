<?php

namespace App\Services;

use RuntimeException;

/**
 * Échec de la connexion via Keycloak (indisponibilité, code refusé, ID token invalide).
 * Le message est destiné aux logs, jamais à l'utilisateur.
 */
class KeycloakAuthException extends RuntimeException {}
