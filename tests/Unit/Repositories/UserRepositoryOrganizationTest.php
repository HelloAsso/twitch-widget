<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use App\Repositories\UserRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Lien entre un utilisateur et une association : une seule autorisation suffit pour tous ses streams.
 * Utilise SQLite en mémoire pour éviter toute dépendance à MySQL.
 */
class UserRepositoryOrganizationTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE test_user_organization (id_user INTEGER, organization_slug TEXT, PRIMARY KEY (id_user, organization_slug))');
        $this->pdo->exec('CREATE TABLE test_charity_stream (id INTEGER PRIMARY KEY, organization_slug TEXT, is_authorized INTEGER DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE test_user_right (id_user INTEGER, id_charity_event INTEGER, id_charity_stream INTEGER, is_owner INTEGER)');
        $this->repository = new UserRepository($this->pdo, 'test_');
    }

    public function testLinkIsPersonalAndIgnoresCase(): void
    {
        $this->assertFalse($this->repository->hasLinkedOrganization(1, 'wwf-france'));

        $this->repository->linkOrganization(1, 'WWF-France');

        $this->assertTrue($this->repository->hasLinkedOrganization(1, 'wwf-france'));
        $this->assertFalse($this->repository->hasLinkedOrganization(2, 'wwf-france'));
        $this->assertFalse($this->repository->hasLinkedOrganization(1, 'lpo'));
    }

    public function testLinkingTwiceIsHarmless(): void
    {
        $this->repository->linkOrganization(1, 'wwf-france');
        $this->repository->linkOrganization(1, 'wwf-france');

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM test_user_organization')->fetchColumn());
    }

    public function testLinkAuthorizesOnlyThePendingStreamsTheUserOwnsForThatOrganization(): void
    {
        $this->pdo->exec("INSERT INTO test_charity_stream (id, organization_slug) VALUES (1, 'WWF-France'), (2, 'lpo'), (3, 'wwf-france'), (4, 'wwf-france')");
        // Stream 1 et 2 : à lui. Stream 3 : seulement invité. Stream 4 : à quelqu'un d'autre.
        $this->pdo->exec('INSERT INTO test_user_right VALUES (1, NULL, 1, 1), (1, NULL, 2, 1), (1, NULL, 3, 0), (2, NULL, 4, 1), (1, 9, NULL, 1)');

        $this->repository->linkOrganization(1, 'wwf-france');

        $this->assertEquals([1], $this->pdo->query('SELECT id FROM test_charity_stream WHERE is_authorized = 1')->fetchAll(PDO::FETCH_COLUMN));
    }
}
