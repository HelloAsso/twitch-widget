<?php

namespace App\Repositories;

use App\Models\Event;
use App\Models\HasRight;
use App\Models\Stream;
use App\Models\User;
use DateTime;
use PDO;

class UserRepository
{
    public function __construct(
        private PDO $pdo,
        private string $prefix
    ) {}

    public function insert(string $email): User
    {
        $password = bin2hex(random_bytes(15));

        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->prefix . 'users (email, password) VALUES (:email, :password)');
        $stmt->execute([
            ':email' => $email,
            ':password' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        $user = new User();
        $user->id = $this->pdo->lastInsertId();
        $user->email = $email;

        return $user;
    }

    /**
     * Crée un utilisateur avec un mot de passe choisi et l'email non vérifié.
     */
    public function insertWithPassword(string $email, string $password): User
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->prefix . 'users (email, password, email_verified) VALUES (:email, :password, 0)');
        $stmt->execute([
            ':email' => $email,
            ':password' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        $user = new User();
        $user->id = $this->pdo->lastInsertId();
        $user->email = $email;
        $user->email_verified = 0;

        return $user;
    }

    /**
     * Marque l'email d'un utilisateur comme vérifié.
     */
    public function verifyEmail(User $user): void
    {
        $stmt = $this->pdo->prepare('UPDATE ' . $this->prefix . 'users SET email_verified = 1, reset_token = NULL, reset_token_expires_at = NULL WHERE id = :id');
        $stmt->execute([':id' => $user->id]);
        $user->email_verified = 1;
        $user->reset_token = null;
        $user->reset_token_expires_at = null;
    }

    public function insertRight(User $user, ?Stream $stream, ?Event $event, bool $isOwner = false): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->prefix . 'user_right (id_user, id_charity_event, id_charity_stream, is_owner) VALUES (:id_user, :id_charity_event, :id_charity_stream, :is_owner)');
        $stmt->execute([
            ':id_user' => $user->id,
            ':id_charity_event' => $event?->id,
            ':id_charity_stream' => $stream?->id,
            ':is_owner' => (int) $isOwner,
        ]);
    }

    /**
     * L'association a donné accès à ses dons à cet utilisateur : elle s'est connectée depuis son compte,
     * ou elle a autorisé un de ses streams.
     */
    public function hasLinkedOrganization(int $userId, string $organizationSlug): bool
    {
        $stmt = $this->pdo->prepare('
            SELECT 1 FROM ' . $this->prefix . 'user_organization
            WHERE id_user = ? AND organization_slug = ?
        ');
        $stmt->execute([$userId, strtolower($organizationSlug)]);
        return (bool) $stmt->fetch();
    }

    /**
     * Lie l'utilisateur à l'association et autorise ses streams en attente pour elle.
     * À appeler seulement quand l'association vient de prouver son accord (mire HelloAsso ou admin HelloAsso).
     */
    public function linkOrganization(int $userId, string $organizationSlug): void
    {
        if (!$this->hasLinkedOrganization($userId, $organizationSlug)) {
            $stmt = $this->pdo->prepare('
                INSERT INTO ' . $this->prefix . 'user_organization (id_user, organization_slug) VALUES (?, ?)
            ');
            $stmt->execute([$userId, strtolower($organizationSlug)]);
        }

        $stmt = $this->pdo->prepare('
            UPDATE ' . $this->prefix . 'charity_stream
            SET is_authorized = 1
            WHERE is_authorized = 0
            AND LOWER(organization_slug) = ?
            AND id IN (
                SELECT id_charity_stream FROM ' . $this->prefix . 'user_right
                WHERE id_user = ? AND is_owner = 1 AND id_charity_stream IS NOT NULL
            )
        ');
        $stmt->execute([strtolower($organizationSlug), $userId]);
    }

    public function selectAdmins(HasRight $entity): array
    {
        $col = $entity->getRightColumn();
        $stmt = $this->pdo->prepare("
            SELECT u.id, u.email, ur.is_owner
            FROM {$this->prefix}user_right ur
            INNER JOIN {$this->prefix}users u ON u.id = ur.id_user
            WHERE ur.{$col} = ?
            ORDER BY ur.is_owner DESC, u.email ASC
        ");
        $stmt->execute([$entity->getRightId()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function isOwner(User $user, HasRight $entity): bool
    {
        $col = $entity->getRightColumn();
        $stmt = $this->pdo->prepare("
            SELECT 1 FROM {$this->prefix}user_right
            WHERE id_user = ? AND {$col} = ? AND is_owner = 1
            LIMIT 1
        ");
        $stmt->execute([$user->id, $entity->getRightId()]);
        return (bool) $stmt->fetch();
    }

    public function deleteRight(int $userId, HasRight $entity): void
    {
        $col = $entity->getRightColumn();
        $stmt = $this->pdo->prepare("
            DELETE FROM {$this->prefix}user_right
            WHERE id_user = ? AND {$col} = ?
        ");
        $stmt->execute([$userId, $entity->getRightId()]);
    }

    public function select(string $email): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->prefix . 'users WHERE email = ?');
        $stmt->execute([$email]);
        $stmt->setFetchMode(PDO::FETCH_CLASS, User::class);
        return $stmt->fetch() ?: null;
    }

    /**
     * Tous les comptes locaux portant cet email : la colonne n'est pas unique en base,
     * le rattachement Keycloak doit donc vérifier qu'il n'y en a qu'un.
     *
     * @return User[]
     */
    public function selectAllByEmail(string $email): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->prefix . 'users WHERE email = ? ORDER BY id');
        $stmt->execute([$email]);
        $stmt->setFetchMode(PDO::FETCH_CLASS, User::class);
        return $stmt->fetchAll();
    }

    public function selectByKeycloakSub(string $sub): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->prefix . 'users WHERE keycloak_sub = ?');
        $stmt->execute([$sub]);
        $stmt->setFetchMode(PDO::FETCH_CLASS, User::class);
        return $stmt->fetch() ?: null;
    }

    /**
     * Crée l'utilisateur d'une première connexion Keycloak.
     * Le mot de passe local est aléatoire : l'utilisateur en choisit un via « Mot de passe oublié » s'il le souhaite.
     */
    public function insertFromKeycloak(string $email, string $sub): User
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . $this->prefix . 'users (email, password, email_verified, keycloak_sub) VALUES (:email, :password, 1, :sub)');
        $stmt->execute([
            ':email' => $email,
            ':password' => password_hash(bin2hex(random_bytes(15)), PASSWORD_DEFAULT),
            ':sub' => $sub,
        ]);

        return $this->selectById((int) $this->pdo->lastInsertId());
    }

    /**
     * Rattache un compte local existant à une identité Keycloak.
     *
     * Si l'email du compte n'avait jamais été vérifié, quelqu'un d'autre a pu l'inscrire avec un mot de passe
     * de son choix (pre-hijacking) : on le remplace par un mot de passe aléatoire, on invalide les tokens en
     * cours et on marque l'email comme vérifié, la connexion Keycloak faisant foi. Un compte déjà vérifié
     * garde son mot de passe.
     */
    public function linkKeycloakAccount(User $user, string $sub): User
    {
        if ((int) $user->email_verified === 1) {
            $stmt = $this->pdo->prepare('UPDATE ' . $this->prefix . 'users SET keycloak_sub = :sub WHERE id = :id');
            $stmt->execute([':sub' => $sub, ':id' => $user->id]);
        } else {
            $stmt = $this->pdo->prepare('UPDATE ' . $this->prefix . 'users SET keycloak_sub = :sub, password = :password, email_verified = 1, reset_token = NULL, reset_token_expires_at = NULL WHERE id = :id');
            $stmt->execute([
                ':sub' => $sub,
                ':password' => password_hash(bin2hex(random_bytes(15)), PASSWORD_DEFAULT),
                ':id' => $user->id,
            ]);
        }

        return $this->selectById((int) $user->id);
    }

    public function selectAll(): array
    {
        $stmt = $this->pdo->query('SELECT id, email, role, email_verified, creation_date FROM ' . $this->prefix . 'users ORDER BY creation_date DESC');
        $stmt->setFetchMode(PDO::FETCH_CLASS, User::class);
        return $stmt->fetchAll();
    }

    public function selectById(int $id): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->prefix . 'users WHERE id = ?');
        $stmt->execute([$id]);
        $stmt->setFetchMode(PDO::FETCH_CLASS, User::class);
        return $stmt->fetch() ?: null;
    }

    public function findOrCreate(string $email): User
    {
        return $this->select($email) ?? $this->insert($email);
    }

    /**
     * Recherche un utilisateur par son token de réinitialisation, uniquement si le token n'est pas expiré.
     */
    public function selectByToken(string $token): ?User
    {
        $stmt = $this->pdo->prepare('
            SELECT * FROM ' . $this->prefix . 'users
            WHERE reset_token = ?
            AND reset_token_expires_at > NOW()
        ');
        $stmt->execute([$token]);
        $stmt->setFetchMode(PDO::FETCH_CLASS, User::class);
        return $stmt->fetch() ?: null;
    }

    /**
     * Génère un token de réinitialisation valable 1 heure.
     */
    public function insertResetToken(User $user): User
    {
        $token = bin2hex(random_bytes(30));
        $expiresAt = (new DateTime())->modify('+1 hour')->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare('UPDATE ' . $this->prefix . 'users SET reset_token = :token, reset_token_expires_at = :expires WHERE id = :id');
        $stmt->execute([
            ':id' => $user->id,
            ':token' => $token,
            ':expires' => $expiresAt,
        ]);

        $user->reset_token = $token;
        return $user;
    }

    public function updatePassword(User $user, ?string $password = null): User
    {
        if (!$password) {
            $password = bin2hex(random_bytes(15));
        }

        $stmt = $this->pdo->prepare('UPDATE ' . $this->prefix . 'users SET password = :password, reset_token = null, reset_token_expires_at = null WHERE email = :email');
        $stmt->execute([
            ':email' => $user->email,
            ':password' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        return $user;
    }

    public function delete(string $email): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->prefix . 'users WHERE email = ?');
        $stmt->execute([$email]);
    }

    public function deleteById(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->prefix . 'user_right WHERE id_user = ?');
        $stmt->execute([$id]);

        $stmt = $this->pdo->prepare('DELETE FROM ' . $this->prefix . 'users WHERE id = ?');
        $stmt->execute([$id]);
    }
}
