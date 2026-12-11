<?php

namespace App\Controllers;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\KeycloakAuth;
use App\Services\KeycloakAuthException;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Flash\Messages;
use Throwable;

/**
 * « Se connecter avec HelloAsso » (Keycloak), à côté du formulaire email / mot de passe.
 *
 * Après le retour de Keycloak, l'utilisateur est identifié par son `sub` ; à la première connexion, un compte
 * local portant le même email est rattaché automatiquement, sinon un compte sans aucun droit est créé.
 * Les droits (user_right) et le rôle restent 100 % locaux.
 */
class KeycloakLoginController
{
    /** Durée de validité d'une demande de connexion (redirection puis retour de Keycloak), en secondes. */
    private const AUTH_REQUEST_TTL = 600;

    public function __construct(
        private KeycloakAuth $keycloak,
        private UserRepository $userRepository,
        private Messages $messages,
        private Logger $logger,
    ) {}

    /**
     * Redirige vers la page de connexion de Keycloak.
     */
    public function start(Request $request, Response $response): Response
    {
        if (!$this->keycloak->isEnabled()) {
            return $this->redirect($response, '/');
        }
        if (isset($_SESSION['user'])) {
            return $this->redirect($response, '/admin');
        }

        try {
            $authRequest = $this->keycloak->createAuthorizationRequest();
        } catch (KeycloakAuthException $e) {
            $this->logger->error('Connexion Keycloak : préparation de la redirection impossible', ['error' => $e->getMessage()]);
            return $this->fail($response, 'keycloak_error');
        }

        $_SESSION['keycloak_auth'] = [
            'state' => $authRequest['state'],
            'nonce' => $authRequest['nonce'],
            'code_verifier' => $authRequest['code_verifier'],
            'created_at' => time(),
        ];

        return $this->redirect($response, $authRequest['url']);
    }

    /**
     * Retour de Keycloak : vérifie la demande, lit l'identité et ouvre la session locale.
     */
    public function callback(Request $request, Response $response): Response
    {
        if (!$this->keycloak->isEnabled()) {
            return $this->redirect($response, '/');
        }

        // Une demande de connexion ne sert qu'une fois, même si elle échoue.
        $pending = $_SESSION['keycloak_auth'] ?? null;
        unset($_SESSION['keycloak_auth']);

        $query = $request->getQueryParams();
        $state = (string) ($query['state'] ?? '');

        if (
            !is_array($pending)
            || $state === ''
            || !hash_equals((string) $pending['state'], $state)
            || time() - (int) $pending['created_at'] > self::AUTH_REQUEST_TTL
        ) {
            $this->logger->warning('Connexion Keycloak : state absent, invalide ou expiré');
            return $this->fail($response, 'keycloak_error');
        }

        if (!empty($query['error'])) {
            $this->logger->info('Connexion Keycloak refusée par le fournisseur', [
                'error' => substr((string) $query['error'], 0, 64),
            ]);
            return $this->fail($response, 'keycloak_error');
        }

        $code = (string) ($query['code'] ?? '');
        if ($code === '') {
            $this->logger->warning('Connexion Keycloak : retour sans code');
            return $this->fail($response, 'keycloak_error');
        }

        try {
            $claims = $this->keycloak->fetchClaims($code, (string) $pending['code_verifier'], (string) $pending['nonce']);

            $email = strtolower(trim((string) ($claims['email'] ?? '')));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->logger->warning('Connexion Keycloak : compte HelloAsso sans email exploitable');
                return $this->fail($response, 'keycloak_no_email');
            }

            $user = $this->resolveUser((string) $claims['sub'], $email);
        } catch (KeycloakAuthException $e) {
            $this->logger->error('Connexion Keycloak : identité non vérifiable', ['error' => $e->getMessage()]);
            return $this->fail($response, 'keycloak_error');
        } catch (Throwable $e) {
            $this->logger->error('Connexion Keycloak : erreur inattendue', ['error' => $e->getMessage()]);
            return $this->fail($response, 'keycloak_error');
        }

        if (!$user instanceof User) {
            return $this->fail($response, $user);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user'] = $this->sessionUser($user);

        return $this->redirect($response, '/admin');
    }

    /**
     * Retrouve le compte local de cette identité : par `sub`, sinon par email (rattachement automatique),
     * sinon création.
     *
     * @return User|string L'utilisateur, ou la clé du message à afficher quand la connexion est refusée
     */
    private function resolveUser(string $sub, string $email): User|string
    {
        $user = $this->userRepository->selectByKeycloakSub($sub);
        if ($user !== null) {
            if (strcasecmp((string) $user->email, $email) !== 0) {
                // L'email local n'est jamais synchronisé : on mesure seulement l'écart.
                $this->logger->warning('Connexion Keycloak : l\'email HelloAsso diffère de l\'email local', ['user_id' => $user->id]);
            }
            return $user;
        }

        $candidates = $this->userRepository->selectAllByEmail($email);

        if (count($candidates) > 1) {
            $this->logger->warning('Connexion Keycloak : plusieurs comptes locaux pour le même email', ['count' => count($candidates)]);
            return 'keycloak_account_conflict';
        }

        if (count($candidates) === 1) {
            $local = $candidates[0];
            if (!empty($local->keycloak_sub)) {
                $this->logger->warning('Connexion Keycloak : le compte local est déjà lié à une autre identité HelloAsso', ['user_id' => $local->id]);
                return 'keycloak_account_conflict';
            }

            $wasVerified = (int) $local->email_verified === 1;
            $user = $this->userRepository->linkKeycloakAccount($local, $sub);
            $this->logger->info('Connexion Keycloak : compte local rattaché', [
                'user_id' => $user->id,
                'local_password_replaced' => !$wasVerified,
            ]);
            return $user;
        }

        $user = $this->userRepository->insertFromKeycloak($email, $sub);
        $this->logger->info('Connexion Keycloak : compte créé', ['user_id' => $user->id]);
        return $user;
    }

    /**
     * L'utilisateur gardé en session ne contient ni hash de mot de passe ni token de réinitialisation.
     */
    private function sessionUser(User $user): User
    {
        $sessionUser = clone $user;
        $sessionUser->password = null;
        $sessionUser->reset_token = null;
        $sessionUser->reset_token_expires_at = null;

        return $sessionUser;
    }

    private function fail(Response $response, string $messageKey): Response
    {
        $this->messages->addMessage($messageKey, true);
        return $this->redirect($response, '/');
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
