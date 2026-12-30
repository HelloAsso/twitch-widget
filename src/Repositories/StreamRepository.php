<?php

namespace App\Repositories;

use App\Models\Event;
use App\Models\Stream;
use App\Models\User;
use DateTime;
use Exception;
use PDO;

class StreamRepository
{
    public function __construct(
        private PDO $pdo,
        private string $prefix
    ) {}

    public function selectList(): array
    {
        // LEFT JOIN : un stream sans droit reste listé. Une ligne remonte par admin,
        // repliées ensuite en une seule (propriétaire en premier dans la colonne admin).
        $stmt = $this->pdo->query('
            SELECT c.*, u.email as admin
            FROM ' . $this->prefix . 'charity_stream c
            LEFT JOIN ' . $this->prefix . 'user_right r ON r.id_charity_stream = c.id
            LEFT JOIN ' . $this->prefix . 'users u ON u.id = r.id_user
            ORDER BY c.creation_date DESC, c.id DESC, r.is_owner DESC, u.email ASC
        ');

        $stmt->setFetchMode(PDO::FETCH_CLASS, Stream::class);
        return AdminListMerger::mergeByEntity($stmt->fetchAll());
    }

    public function selectByGuid(string $guid): ?Stream
    {
        $stmt = $this->pdo->prepare('
            SELECT * 
            FROM ' . $this->prefix . 'charity_stream 
            WHERE guid = ?
        ');
        $stmt->setFetchMode(PDO::FETCH_CLASS, Stream::class);
        $stmt->execute([$guid]);
        return $stmt->fetch() ?: null;
    }

    public function selectListByUser(User $user): array
    {
        $stmt = $this->pdo->prepare('
            SELECT c.*, u.email as admin
            FROM ' . $this->prefix . 'charity_stream c
            INNER JOIN ' . $this->prefix . 'user_right ur on ur.id_charity_stream = c.id
            INNER JOIN ' . $this->prefix . 'users u ON u.id = ur.id_user
            WHERE ur.id_user = :id_user

            UNION 

            SELECT c.*, u.email as admin
            FROM ' . $this->prefix . 'charity_stream c
            INNER JOIN ' . $this->prefix . 'user_right ur on ur.id_charity_event = c.charity_event_id
            INNER JOIN ' . $this->prefix . 'users u ON u.id = ur.id_user
            WHERE ur.id_user = :id_user

            ORDER BY creation_date DESC
        ');
        $stmt->setFetchMode(PDO::FETCH_CLASS, Stream::class);
        $stmt->execute([':id_user' => $user->id]);
        return $stmt->fetchAll();
    }

    public function selectListByEvent(Event $event): array
    {
        $stmt = $this->pdo->prepare('
            SELECT *
            FROM ' . $this->prefix . 'charity_stream
            WHERE charity_event_id = :id
        ');
        $stmt->setFetchMode(PDO::FETCH_CLASS, Stream::class);
        $stmt->execute([':id' => $event->id]);
        return $stmt->fetchAll();
    }

    public function selectByUserAndGuid(User $user, string $guid): ?Stream
    {
        if ($user->role === "ADMIN") {
            $stmt = $this->pdo->prepare('
            SELECT c.* 
            FROM ' . $this->prefix . 'charity_stream c
            WHERE c.guid = ?
        ');
            $stmt->setFetchMode(PDO::FETCH_CLASS, Stream::class);
            $stmt->execute([$guid]);
        } else {
            $stmt = $this->pdo->prepare('
            SELECT c.* 
            FROM ' . $this->prefix . 'charity_stream c
            INNER JOIN ' . $this->prefix . 'user_right ur on ur.id_charity_stream = c.id
            WHERE ur.id_user = :id_user 
            AND c.guid = :guid
            UNION
            SELECT c.* 
            FROM ' . $this->prefix . 'charity_stream c
            INNER JOIN ' . $this->prefix . 'user_right ur on ur.id_charity_event = c.charity_event_id
            WHERE ur.id_user = :id_user
            AND c.guid = :guid
        ');
            $stmt->setFetchMode(PDO::FETCH_CLASS, Stream::class);
            $stmt->execute([":id_user" => $user->id, ":guid" => $guid]);
        }

        $stream = $stmt->fetch();
        return $stream ?: null;
    }

    public function insert(string $form_slug, string $organization_slug, string $title, ?int $parent = null, string $form_type = 'Donation', bool $is_authorized = false): Stream
    {
        $guid = bin2hex(random_bytes(16));
        $form_slug = Stream::normalizeSlug($form_slug);
        $organization_slug = Stream::normalizeSlug($organization_slug);

        $this->pdo->beginTransaction();

        try {
            $query = 'INSERT INTO ' . $this->prefix . 'charity_stream (guid, form_slug, form_type, organization_slug, title, charity_event_id, is_authorized)
                VALUES (:guid, :form_slug, :form_type, :organization_slug, :title, :charity_event_id, :is_authorized)';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([
                ':guid' => $guid,
                ':form_slug' => $form_slug,
                ':form_type' => $form_type,
                ':organization_slug' => $organization_slug,
                ':title' => $title,
                ':charity_event_id' => $parent,
                ':is_authorized' => (int) $is_authorized,
            ]);

            $id = $this->pdo->lastInsertId();

            $query = 'INSERT INTO ' . $this->prefix . 'widget_donation_goal_bar (charity_stream_guid)
                VALUES (:guid)';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([
                ':guid' => $guid
            ]);

            $query = 'INSERT INTO ' . $this->prefix . 'widget_alert_box (charity_stream_guid, alert_duration, message_template, sound_volume)
                VALUES (:guid, 5, "{pseudo} vient de donner {amount}<br/>{message}", 50)';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([
                ':guid' => $guid
            ]);

            $query = 'INSERT INTO ' . $this->prefix . 'widget_card (charity_stream_guid, description)
                VALUES (:guid, "")';
            try {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute([':guid' => $guid]);
            } catch (Exception $e) {
                // Table may not exist yet (migration not run) — skip silently
            }

            $this->pdo->commit();

            $stream = new Stream();
            $stream->id = $id;
            $stream->guid = $guid;
            $stream->form_slug = $form_slug;
            $stream->form_type = $form_type;
            $stream->organization_slug = $organization_slug;
            $stream->title = $title;
            $stream->is_authorized = (int) $is_authorized;
            return $stream;
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Autorise un stream à lire les dons de son association, qui vient de se connecter avec ce slug.
     */
    public function authorize(string $guid, string $organizationSlug): void
    {
        $stmt = $this->pdo->prepare('
            UPDATE ' . $this->prefix . 'charity_stream
            SET is_authorized = 1
            WHERE guid = ?
            AND organization_slug = ?
        ');
        $stmt->execute([$guid, $organizationSlug]);
    }

    public function updateEventLink(Stream $stream, ?int $eventId): void
    {
        $stmt = $this->pdo->prepare('
            UPDATE ' . $this->prefix . 'charity_stream
            SET charity_event_id = ?
            WHERE id = ?
        ');
        $stmt->execute([$eventId, $stream->id]);
        $stream->charity_event_id = $eventId;
    }

    public function update(Stream $stream, array $data): void
    {
        $fields = [];
        $params = [];

        if (array_key_exists('title', $data)) {
            $fields[] = 'title = ?';
            $params[] = $data['title'];
        }
        if (array_key_exists('is_test_mode', $data)) {
            $fields[] = 'is_test_mode = ?';
            $params[] = (int) $data['is_test_mode'];
        }
        if (array_key_exists('test_amount', $data)) {
            $fields[] = 'test_amount = ?';
            $params[] = (int) $data['test_amount'];
        }
        if (array_key_exists('start_date', $data)) {
            $fields[] = 'start_date = ?';
            $params[] = $data['start_date'];
        }
        if (array_key_exists('live_started_at', $data)) {
            $fields[] = 'live_started_at = ?';
            $params[] = $data['live_started_at'];
        }
        if (array_key_exists('live_continuation_token', $data)) {
            $fields[] = 'live_continuation_token = ?';
            $params[] = $data['live_continuation_token'];
        }
        if (array_key_exists('live_cache_updated_at', $data)) {
            $fields[] = 'live_cache_updated_at = ?';
            $params[] = $data['live_cache_updated_at'];
        }

        if (empty($fields)) return;

        $params[] = $stream->id;
        $sql = 'UPDATE ' . $this->prefix . 'charity_stream SET ' . implode(', ', $fields) . ' WHERE id = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * Réserve le rafraîchissement du live auprès de l'API HelloAsso : compare-and-set sur
     * live_cache_updated_at, de sorte qu'un seul des polls concurrents obtient true (et
     * peut donc consommer le curseur). Les autres servent l'historique déjà en base.
     */
    public function claimLiveRefresh(Stream $stream, int $ttlSeconds): bool
    {
        $now = new DateTime();
        $threshold = (clone $now)->modify('-' . $ttlSeconds . ' seconds');

        $stmt = $this->pdo->prepare('
            UPDATE ' . $this->prefix . 'charity_stream
            SET live_cache_updated_at = ?
            WHERE id = ?
            AND live_started_at IS NOT NULL
            AND (live_cache_updated_at IS NULL OR live_cache_updated_at < ?)
        ');
        $stmt->execute([
            $now->format('Y-m-d H:i:s.u'),
            $stream->id,
            $threshold->format('Y-m-d H:i:s.u'),
        ]);

        return $stmt->rowCount() === 1;
    }

    public function delete(Stream $stream): void
    {
        $this->pdo->beginTransaction();

        try {
            $query = 'DELETE FROM ' . $this->prefix . 'goals
                WHERE charity_stream_guid = ?';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$stream->guid]);

            $query = 'DELETE FROM ' . $this->prefix . 'widget_donation_goal_bar
                WHERE charity_stream_guid = ?';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$stream->guid]);

            $query = 'DELETE FROM ' . $this->prefix . 'widget_alert_box
                WHERE charity_stream_guid = ?';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$stream->guid]);

            $query = 'DELETE FROM ' . $this->prefix . 'widget_card
                WHERE charity_stream_guid = ?';
            try {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute([$stream->guid]);
            } catch (Exception $e) {
                // Table may not exist yet — skip silently
            }

            $query = 'DELETE FROM ' . $this->prefix . 'stream_donation_history
                WHERE charity_stream_guid = ?';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$stream->guid]);

            $query = 'DELETE FROM ' . $this->prefix . 'widget_alert_test_donation
                WHERE charity_stream_guid = ?';
            try {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute([$stream->guid]);
            } catch (Exception $e) {
                // Table may not exist yet — skip silently
            }

            $query = 'DELETE FROM ' . $this->prefix . 'user_right
                WHERE id_charity_stream = ?';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$stream->id]);

            $query = 'DELETE FROM ' . $this->prefix . 'charity_stream
                WHERE id = ?';
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$stream->id]);

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
