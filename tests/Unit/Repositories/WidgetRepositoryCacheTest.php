<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use App\Models\Stream;
use App\Repositories\WidgetRepository;
use DateTime;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Tests du cache des widgets : vidage, date de dernière consultation, fraîcheur.
 * Utilise SQLite en mémoire pour éviter toute dépendance à MySQL.
 */
class WidgetRepositoryCacheTest extends TestCase
{
    private PDO $pdo;
    private WidgetRepository $repository;
    private string $prefix = 'test_';

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        foreach (['widget_donation_goal_bar', 'widget_alert_box', 'widget_card'] as $table) {
            $this->pdo->exec("CREATE TABLE `{$this->prefix}{$table}` (
                id                  INTEGER PRIMARY KEY AUTOINCREMENT,
                charity_stream_guid TEXT NULL,
                cache_data          TEXT NULL,
                cache_updated_at    TEXT NULL
            )");
        }

        $this->repository = new WidgetRepository($this->pdo, $this->prefix);
    }

    // =====================================================================
    // Vidage du cache et date de dernière consultation
    // =====================================================================

    public function testResetStreamCachesKeepsLastConsultation(): void
    {
        $stream = $this->buildStream('guid-a');
        $this->insertDonationCache('guid-a', '{"amount":1000,"payments_continuation_token":"tok"}', '2026-11-30 10:00:00.000000');

        $this->repository->resetStreamCaches($stream);

        $this->assertNull($this->repository->selectStreamDonationWidgetCacheData($stream));
        $this->assertSame('2026-11-30 10:00:00.000000', $this->repository->selectStreamDonationWidgetLastConsultation($stream));
    }

    public function testLastConsultationIsNullWhenNeverConsulted(): void
    {
        $stream = $this->buildStream('guid-a');
        $this->insertDonationCache('guid-a', null, null);

        $this->assertNull($this->repository->selectStreamDonationWidgetLastConsultation($stream));
    }

    public function testLastConsultationIsNullWhenNoWidget(): void
    {
        $this->assertNull($this->repository->selectStreamDonationWidgetLastConsultation($this->buildStream('unknown')));
    }

    // =====================================================================
    // Fraîcheur
    // =====================================================================

    public function testIsRecent(): void
    {
        $this->assertFalse(WidgetRepository::isRecent(null, 300));
        $this->assertTrue(WidgetRepository::isRecent((new DateTime('-1 minute'))->format('Y-m-d H:i:s.u'), 300));
        $this->assertFalse(WidgetRepository::isRecent((new DateTime('-10 minutes'))->format('Y-m-d H:i:s.u'), 300));
    }

    public function testIsInNewTimeSlot(): void
    {
        // 1 800 000 000 est un multiple de 600 : début d'une tranche de 10 minutes
        $slotStart = 1_800_000_000;
        $at = fn (int $timestamp) => (new DateTime('@' . $timestamp))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s.u');

        $this->assertTrue(WidgetRepository::isInNewTimeSlot(null, 600, $slotStart));
        $this->assertFalse(WidgetRepository::isInNewTimeSlot($at($slotStart + 10), 600, $slotStart + 590));
        $this->assertTrue(WidgetRepository::isInNewTimeSlot($at($slotStart - 10), 600, $slotStart + 5));
    }

    public function testIsCacheFresh(): void
    {
        $this->assertFalse($this->repository->isCacheFresh(null, 30));
        $this->assertFalse($this->repository->isCacheFresh(['amount' => 1000], 30));
        $this->assertTrue($this->repository->isCacheFresh(['_cache_updated_at' => (new DateTime('-10 seconds'))->format('Y-m-d H:i:s.u')], 30));
        $this->assertFalse($this->repository->isCacheFresh(['_cache_updated_at' => (new DateTime('-1 minute'))->format('Y-m-d H:i:s.u')], 30));
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function buildStream(string $guid): Stream
    {
        $stream = new Stream();
        $stream->guid = $guid;
        $stream->charity_event_id = null;
        return $stream;
    }

    private function insertDonationCache(string $streamGuid, ?string $cacheData, ?string $cacheUpdatedAt): void
    {
        $stmt = $this->pdo->prepare("INSERT INTO `{$this->prefix}widget_donation_goal_bar` (charity_stream_guid, cache_data, cache_updated_at) VALUES (?, ?, ?)");
        $stmt->execute([$streamGuid, $cacheData, $cacheUpdatedAt]);
    }
}
