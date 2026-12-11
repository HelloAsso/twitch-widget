<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use App\Models\User;
use App\Repositories\UserRepository;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Rattachement et création de comptes via Keycloak.
 * Utilise SQLite en mémoire pour éviter toute dépendance à MySQL.
 */
class UserRepositoryKeycloakTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $repository;
    private string $prefix = 'test_';

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->pdo->exec("CREATE TABLE {$this->prefix}users (
            id                     INTEGER PRIMARY KEY AUTOINCREMENT,
            email                  TEXT NOT NULL,
            password               TEXT NOT NULL,
            email_verified         INTEGER NOT NULL DEFAULT 1,
            keycloak_sub           TEXT NULL DEFAULT NULL,
            role                   TEXT NOT NULL DEFAULT 'USER',
            reset_token            TEXT NULL,
            reset_token_expires_at TEXT NULL,
            creation_date          TEXT NULL,
            last_update            TEXT NULL
        )");
        $this->pdo->exec("CREATE UNIQUE INDEX ux_{$this->prefix}users_keycloak_sub ON {$this->prefix}users (keycloak_sub)");

        $this->repository = new UserRepository($this->pdo, $this->prefix);
    }

    // =====================================================================
    // insertFromKeycloak()
    // =====================================================================

    public function testInsertFromKeycloakCreatesAVerifiedUserWithoutRights(): void
    {
        $user = $this->repository->insertFromKeycloak('zoe@example.org', 'f:abc:42');

        $this->assertSame('zoe@example.org', $user->email);
        $this->assertSame('f:abc:42', $user->keycloak_sub);
        $this->assertSame(1, (int) $user->email_verified);
        $this->assertSame('USER', $user->role);
    }

    public function testInsertFromKeycloakStoresAnUnguessablePassword(): void
    {
        $first = $this->repository->insertFromKeycloak('zoe@example.org', 'f:abc:1');
        $second = $this->repository->insertFromKeycloak('alice@example.org', 'f:abc:2');

        $this->assertNotSame('', $first->password);
        $this->assertNotSame($first->password, $second->password);
        $this->assertStringStartsWith('$', $first->password, 'le mot de passe est stocké haché');
    }

    public function testSubIsUnique(): void
    {
        $this->repository->insertFromKeycloak('zoe@example.org', 'f:abc:42');

        $this->expectException(PDOException::class);
        $this->repository->insertFromKeycloak('alice@example.org', 'f:abc:42');
    }

    // =====================================================================
    // selectByKeycloakSub() / selectAllByEmail()
    // =====================================================================

    public function testSelectByKeycloakSub(): void
    {
        $created = $this->repository->insertFromKeycloak('zoe@example.org', 'f:abc:42');

        $found = $this->repository->selectByKeycloakSub('f:abc:42');

        $this->assertInstanceOf(User::class, $found);
        $this->assertSame($created->id, $found->id);
        $this->assertNull($this->repository->selectByKeycloakSub('f:abc:other'));
    }

    public function testSelectAllByEmailReturnsEveryAccountWithThatEmail(): void
    {
        $this->insertLocalUser('zoe@example.org');
        $this->insertLocalUser('zoe@example.org');
        $this->insertLocalUser('alice@example.org');

        $this->assertCount(2, $this->repository->selectAllByEmail('zoe@example.org'));
        $this->assertCount(1, $this->repository->selectAllByEmail('alice@example.org'));
        $this->assertSame([], $this->repository->selectAllByEmail('nobody@example.org'));
    }

    // =====================================================================
    // linkKeycloakAccount()
    // =====================================================================

    public function testLinkKeepsThePasswordOfAVerifiedAccount(): void
    {
        $local = $this->insertLocalUser('zoe@example.org', verified: true, password: 'Secret-123!');
        $hashBefore = $local->password;

        $linked = $this->repository->linkKeycloakAccount($local, 'f:abc:42');

        $this->assertSame('f:abc:42', $linked->keycloak_sub);
        $this->assertSame($hashBefore, $linked->password);
        $this->assertTrue(password_verify('Secret-123!', $linked->password));
        $this->assertSame($local->id, $linked->id);
    }

    public function testLinkReplacesThePasswordOfAnUnverifiedAccount(): void
    {
        // Pre-hijacking : un tiers a inscrit l'email de la victime avec son propre mot de passe.
        $local = $this->insertLocalUser('victim@example.org', verified: false, password: 'Attacker-123!', resetToken: 'pending-token');

        $linked = $this->repository->linkKeycloakAccount($local, 'f:abc:42');

        $this->assertFalse(password_verify('Attacker-123!', $linked->password), 'le mot de passe choisi par le tiers ne doit plus fonctionner');
        $this->assertSame(1, (int) $linked->email_verified);
        $this->assertNull($linked->reset_token);
        $this->assertNull($linked->reset_token_expires_at);
        $this->assertSame('f:abc:42', $linked->keycloak_sub);
    }

    public function testLinkDoesNotTouchOtherAccounts(): void
    {
        $zoe = $this->insertLocalUser('zoe@example.org', verified: false, password: 'Zoe-pass-123!');
        $alice = $this->insertLocalUser('alice@example.org', verified: false, password: 'Alice-pass-123!');

        $this->repository->linkKeycloakAccount($zoe, 'f:abc:42');

        $untouched = $this->repository->selectById((int) $alice->id);
        $this->assertNull($untouched->keycloak_sub);
        $this->assertSame(0, (int) $untouched->email_verified);
        $this->assertTrue(password_verify('Alice-pass-123!', $untouched->password));
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function insertLocalUser(string $email, bool $verified = true, string $password = 'Local-pass-123!', ?string $resetToken = null): User
    {
        $stmt = $this->pdo->prepare("INSERT INTO {$this->prefix}users (email, password, email_verified, reset_token, reset_token_expires_at) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            $verified ? 1 : 0,
            $resetToken,
            $resetToken ? '2099-01-01 00:00:00' : null,
        ]);

        return $this->repository->selectById((int) $this->pdo->lastInsertId());
    }
}
