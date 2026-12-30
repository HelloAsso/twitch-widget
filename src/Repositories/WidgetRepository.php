<?php

namespace App\Repositories;

use App\Models\Event;
use App\Models\Stream;
use App\Models\WidgetAlert;
use App\Models\WidgetCard;
use App\Models\WidgetDonation;
use Exception;
use PDO;

class WidgetRepository
{
    /** Âge au-delà duquel un don simulé (mode test) est purgé. */
    private const TEST_ALERT_DONATION_RETENTION = 'PT1H';

    /** Valeur maximale d'une colonne INT : au-delà, MySQL refuse la mise à jour. */
    private const MAX_INT = 2147483647;

    public function __construct(
        private PDO $pdo,
        private string $prefix
    ) {}

    public function selectDonationWidgetByGuid(?string $streamGuid, ?string $eventGuid): ?WidgetDonation
    {
        $stmt = $this->pdo->prepare('
            SELECT
                id,
                charity_event_guid,
                charity_stream_guid,
                text_color_main,
                text_color_alt,
                text_content,
                bar_color,
                background_color,
                cache_data,
                creation_date,
                last_update
            FROM ' . $this->prefix . 'widget_donation_goal_bar
            WHERE charity_stream_guid = ?
            OR charity_event_guid = ?
        ');
        $stmt->setFetchMode(PDO::FETCH_CLASS, WidgetDonation::class);
        $stmt->execute([$streamGuid, $eventGuid]);
        return $stmt->fetch() ?: null;
    }

    public function selectAlertWidgetByGuid(string $guid): ?WidgetAlert
    {
        $stmt = $this->pdo->prepare('
            SELECT
                id,
                charity_stream_guid,
                image,
                alert_duration,
                message_template,
                sound,
                sound_volume,
                cache_data,
                creation_date,
                last_update
            FROM ' . $this->prefix . 'widget_alert_box
            WHERE charity_stream_guid = ?
        ');
        $stmt->setFetchMode(PDO::FETCH_CLASS, WidgetAlert::class);
        $stmt->execute([$guid]);
        return $stmt->fetch() ?: null;
    }

    public function updateDonationWidget(?string $streamGuid, ?string $eventGuid, array $data): void
    {
        $stmt = $this->pdo->prepare('
            UPDATE ' . $this->prefix . 'widget_donation_goal_bar
            SET text_color_main = ?, text_color_alt = ?, text_content = ?, bar_color = ?, background_color = ?
            WHERE charity_stream_guid = ?
            OR charity_event_guid = ?
        ');
        $stmt->execute([
            $data['text_color_main'],
            $data['text_color_alt'],
            $data['text_content'],
            $data['bar_color'],
            $data['background_color'],
            $streamGuid,
            $eventGuid
        ]);
    }

    public function updateAlertWidget(string $guid, array $postData, ?string $image = null, ?string $sound = null): void
    {
        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare('
                UPDATE ' . $this->prefix . 'widget_alert_box
                SET alert_duration = ?, message_template = ?, sound_volume = ?
                WHERE charity_stream_guid = ?
            ');
            $stmt->execute([
                $postData['alert_duration'],
                $postData['message_template'],
                $postData['sound_volume'],
                $guid
            ]);

            if (isset($image)) {
                $stmt = $this->pdo->prepare('
                UPDATE ' . $this->prefix . 'widget_alert_box
                SET image = ?
                WHERE charity_stream_guid = ?
            ');
                $stmt->execute([
                    $image,
                    $guid
                ]);
            }

            if (isset($sound)) {
                $stmt = $this->pdo->prepare('
                UPDATE ' . $this->prefix . 'widget_alert_box
                SET sound = ?
                WHERE charity_stream_guid = ?
            ');
                $stmt->execute([
                    $sound,
                    $guid
                ]);
            }

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    // ── Generic cache helpers ────────────────────────────────────

    private function selectCacheData(string $table, string $column, string $guid): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT cache_data, cache_updated_at FROM ' . $this->prefix . $table . ' WHERE ' . $column . ' = ?'
        );
        $stmt->execute([$guid]);
        $data = $stmt->fetch();

        if (!$data || !$data['cache_data']) {
            return null;
        }

        $result = json_decode($data['cache_data'], true);
        if ($result !== null && isset($data['cache_updated_at'])) {
            $result['_cache_updated_at'] = $data['cache_updated_at'];
        }

        return $result;
    }

    private function updateCacheData(string $table, string $column, string $guid, array $data): void
    {
        // Remove internal metadata before persisting
        unset($data['_cache_updated_at']);

        $stmt = $this->pdo->prepare(
            'UPDATE ' . $this->prefix . $table . ' SET cache_data = ?, cache_updated_at = NOW(6) WHERE ' . $column . ' = ?'
        );
        $stmt->execute([json_encode($data), $guid]);
    }

    /**
     * Vérifie si le cache est encore frais (non expiré) selon le TTL donné en secondes.
     */
    public function isCacheFresh(?array $cacheData, int $ttlSeconds): bool
    {
        return self::isRecent($cacheData['_cache_updated_at'] ?? null, $ttlSeconds);
    }

    /**
     * Vérifie si un horodatage de la base (cache_updated_at...) date de moins de $seconds secondes.
     */
    public static function isRecent(?string $timestamp, int $seconds): bool
    {
        if ($timestamp === null) {
            return false;
        }

        return time() - (new \DateTime($timestamp))->getTimestamp() < $seconds;
    }

    /**
     * Indique si l'instant $now tombe dans une autre tranche de $slotSeconds secondes que $timestamp.
     * Les tranches sont alignées sur l'horloge (ex. :00, :10, :20 pour 10 minutes), comme les intervalles
     * des graphes Datadog.
     */
    public static function isInNewTimeSlot(?string $timestamp, int $slotSeconds, int $now): bool
    {
        if ($timestamp === null) {
            return true;
        }

        return intdiv($now, $slotSeconds) !== intdiv((new \DateTime($timestamp))->getTimestamp(), $slotSeconds);
    }

    /**
     * Vide les caches (montant, jetons de continuation) d'un stream et de l'event auquel il est lié.
     * À appeler quand les paramètres de récupération des commandes changent (ex. date de début).
     * cache_updated_at est conservé : c'est la date de dernière consultation du widget (log « Stream en direct »).
     */
    public function resetStreamCaches(Stream $stream): void
    {
        foreach (['widget_alert_box', 'widget_donation_goal_bar', 'widget_card'] as $table) {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . $this->prefix . $table . ' SET cache_data = NULL WHERE charity_stream_guid = ?'
            );
            $stmt->execute([$stream->guid]);
        }

        if (!$stream->charity_event_id) {
            return;
        }

        // Le cache d'un event agrège celui de ses streams : il doit être recalculé
        foreach (['widget_donation_goal_bar', 'widget_card'] as $table) {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . $this->prefix . $table . ' SET cache_data = NULL
                 WHERE charity_event_guid = (SELECT guid FROM ' . $this->prefix . 'charity_event WHERE id = ?)'
            );
            $stmt->execute([$stream->charity_event_id]);
        }
    }

    // ── Alert widget cache ────────────────────────────────────────

    public function selectAlertWidgetCacheData(Stream $stream): ?array
    {
        return $this->selectCacheData('widget_alert_box', 'charity_stream_guid', $stream->guid);
    }

    public function updateAlertWidgetCacheData(string $streamGuid, array $data): void
    {
        $this->updateCacheData('widget_alert_box', 'charity_stream_guid', $streamGuid, $data);
    }

    // ── Alert widget: dons simulés (mode test) ────────────────────

    /**
     * Met un don simulé en attente pour le widget d'alerte du stream, et purge les dons simulés trop anciens.
     *
     * @return int Id du don simulé
     */
    public function insertTestAlertDonation(string $streamGuid, string $pseudo, string $message, int $amount): int
    {
        $now = $this->nowUtc();

        $stmt = $this->pdo->prepare(
            'DELETE FROM ' . $this->prefix . 'widget_alert_test_donation WHERE creation_date < ?'
        );
        $stmt->execute([$this->formatDateTime($now->sub(new \DateInterval(self::TEST_ALERT_DONATION_RETENTION)))]);

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->prefix . 'widget_alert_test_donation (charity_stream_guid, pseudo, message, amount, creation_date)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$streamGuid, $pseudo, $message, $amount, $this->formatDateTime($now)]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Dons simulés d'un stream dont l'id est supérieur à $afterId et qui datent de moins de $maxAgeSeconds,
     * du plus ancien au plus récent.
     *
     * @return list<array{id: int, pseudo: string, message: string, amount: int}>
     */
    public function selectTestAlertDonations(string $streamGuid, int $afterId, int $maxAgeSeconds, int $limit = 20): array
    {
        $since = $this->nowUtc()->sub(new \DateInterval('PT' . max(0, $maxAgeSeconds) . 'S'));

        $stmt = $this->pdo->prepare(
            'SELECT id, pseudo, message, amount
             FROM ' . $this->prefix . 'widget_alert_test_donation
             WHERE charity_stream_guid = ? AND id > ? AND creation_date >= ?
             ORDER BY id
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$streamGuid, $afterId, $this->formatDateTime($since)]);

        return array_map(fn(array $row) => [
            'id' => (int) $row['id'],
            'pseudo' => (string) $row['pseudo'],
            'message' => (string) $row['message'],
            'amount' => (int) $row['amount'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Id du dernier don simulé d'un stream (0 s'il n'y en a pas).
     */
    public function selectLastTestAlertDonationId(string $streamGuid): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(MAX(id), 0) FROM ' . $this->prefix . 'widget_alert_test_donation WHERE charity_stream_guid = ?'
        );
        $stmt->execute([$streamGuid]);

        return (int) $stmt->fetchColumn();
    }

    private function nowUtc(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function formatDateTime(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->format('Y-m-d H:i:s.u');
    }

    // ── Donation widget cache ─────────────────────────────────────

    public function selectStreamDonationWidgetCacheData(Stream $stream): ?array
    {
        return $this->selectCacheData('widget_donation_goal_bar', 'charity_stream_guid', $stream->guid);
    }

    public function updateStreamDonationWidgetCacheData(string $streamGuid, array $data): void
    {
        $this->updateCacheData('widget_donation_goal_bar', 'charity_stream_guid', $streamGuid, $data);
    }

    /**
     * Date de dernière consultation du widget de dons d'un stream, y compris quand son cache a été vidé
     * (selectStreamDonationWidgetCacheData renvoie alors null).
     */
    public function selectStreamDonationWidgetLastConsultation(Stream $stream): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT cache_updated_at FROM ' . $this->prefix . 'widget_donation_goal_bar WHERE charity_stream_guid = ?'
        );
        $stmt->execute([$stream->guid]);
        $updatedAt = $stmt->fetchColumn();

        return is_string($updatedAt) ? $updatedAt : null;
    }

    public function selectEventDonationWidgetCacheData(Event $event): ?array
    {
        return $this->selectCacheData('widget_donation_goal_bar', 'charity_event_guid', $event->guid);
    }

    public function updateEventDonationWidgetCacheData(string $eventGuid, array $data): void
    {
        $this->updateCacheData('widget_donation_goal_bar', 'charity_event_guid', $eventGuid, $data);
    }

    // ── Widget Card ──────────────────────────────────────────────

    public function selectCardWidgetByGuid(?string $streamGuid, ?string $eventGuid): ?WidgetCard
    {
        try {
            $stmt = $this->pdo->prepare('
                SELECT
                    id,
                    charity_stream_guid,
                    charity_event_guid,
                    image,
                    tag,
                    title,
                    description,
                    background_color,
                    bar_color,
                    bar_background_color,
                    text_color,
                    tag_color,
                    tag_background_color,
                    start_amount,
                    start_donors,
                    cache_data,
                    creation_date,
                    last_update
                FROM ' . $this->prefix . 'widget_card
                WHERE charity_stream_guid = ?
                OR charity_event_guid = ?
            ');
            $stmt->setFetchMode(PDO::FETCH_CLASS, WidgetCard::class);
            $stmt->execute([$streamGuid, $eventGuid]);
            return $stmt->fetch() ?: null;
        } catch (Exception $e) {
            // Table may not exist yet (migration not run)
            return null;
        }
    }

    public function insertCardWidget(?string $streamGuid, ?string $eventGuid): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO ' . $this->prefix . 'widget_card (charity_stream_guid, charity_event_guid, description)
            VALUES (?, ?, "")
        ');
        $stmt->execute([$streamGuid, $eventGuid]);
    }

    public function updateCardWidget(?string $streamGuid, ?string $eventGuid, array $data, ?string $image = null): void
    {
        $this->pdo->beginTransaction();

        try {
            $startAmountCents = (int) round(min(max(0, (float) ($data['card_start_amount'] ?? 0)) * 100, self::MAX_INT));
            $startDonors = min(max(0, (int) ($data['card_start_donors'] ?? 0)), self::MAX_INT);

            $stmt = $this->pdo->prepare('
                UPDATE ' . $this->prefix . 'widget_card
                SET tag = ?, title = ?, description = ?,
                    background_color = ?, bar_color = ?, bar_background_color = ?,
                    text_color = ?, tag_color = ?, tag_background_color = ?,
                    start_amount = ?, start_donors = ?
                WHERE charity_stream_guid = ?
                OR charity_event_guid = ?
            ');
            $stmt->execute([
                trim($data['card_tag'] ?? ''),
                $data['card_title'] ?? '',
                $data['card_description'] ?? '',
                $data['card_background_color'] ?? '#ffffff',
                $data['card_bar_color'] ?? '#4a8100',
                $data['card_bar_background_color'] ?? '#cdced0',
                $data['card_text_color'] ?? '#101010',
                $data['card_tag_color'] ?? '#572a37',
                $data['card_tag_background_color'] ?? '#f1edff',
                $startAmountCents,
                $startDonors,
                $streamGuid,
                $eventGuid
            ]);

            if ($image !== null) {
                $stmt = $this->pdo->prepare('
                    UPDATE ' . $this->prefix . 'widget_card
                    SET image = ?
                    WHERE charity_stream_guid = ?
                    OR charity_event_guid = ?
                ');
                $stmt->execute([$image, $streamGuid, $eventGuid]);
            }

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    // ── Stream activity map ──────────────────────────────────────

    /**
     * Retourne une map guid => {amount, widget_last_update} pour tous les streams.
     * Utilisé pour afficher un indicateur d'activité dans l'admin.
     */
    public function selectStreamActivityMap(): array
    {
        $stmt = $this->pdo->query('
            SELECT charity_stream_guid AS guid, cache_data, last_update AS widget_last_update
            FROM ' . $this->prefix . 'widget_donation_goal_bar
            WHERE charity_stream_guid IS NOT NULL
        ');

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cacheData = json_decode($row['cache_data'] ?? '', true);
            $map[$row['guid']] = [
                'amount' => $cacheData['amount'] ?? 0,
                'widget_last_update' => $row['widget_last_update'],
            ];
        }
        return $map;
    }

    // ── Card widget cache ─────────────────────────────────────────

    public function selectStreamCardWidgetCacheData(Stream $stream): ?array
    {
        return $this->selectCacheData('widget_card', 'charity_stream_guid', $stream->guid);
    }

    public function updateStreamCardWidgetCacheData(string $streamGuid, array $data): void
    {
        $this->updateCacheData('widget_card', 'charity_stream_guid', $streamGuid, $data);
    }

    public function selectEventCardWidgetCacheData(Event $event): ?array
    {
        return $this->selectCacheData('widget_card', 'charity_event_guid', $event->guid);
    }

    public function updateEventCardWidgetCacheData(string $eventGuid, array $data): void
    {
        $this->updateCacheData('widget_card', 'charity_event_guid', $eventGuid, $data);
    }
}
