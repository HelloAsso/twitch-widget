<?php

namespace App\Controllers;

use App\Exceptions\WidgetNotFoundException;
use App\Models\Stream;
use App\Models\User;
use App\Models\WidgetCard;
use App\Repositories\EventRepository;
use App\Repositories\FileManager;
use App\Repositories\GoalRepository;
use App\Repositories\StreamDonationHistoryRepository;
use App\Repositories\StreamRepository;
use App\Repositories\WidgetRepository;
use App\Services\ApiWrapper;
use App\Services\CounterImageCache;
use App\Services\CounterImageRenderer;
use Exception;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class WidgetController
{
    use RespondsWithJson;

    /** Un stream est « en direct » si son widget de dons a été consulté il y a moins de 5 minutes (badge de l'admin). */
    private const LIVE_WINDOW_SECONDS = 300;

    /**
     * Tranche des logs « Stream actif » : un log par stream en direct et par tranche de 10 minutes, pour compter
     * les streams en direct dans le temps sur Datadog (environ 6 logs par heure de live).
     */
    private const ACTIVITY_LOG_SLOT_SECONDS = 600;

    /** Durée pendant laquelle un don simulé peut encore s'afficher sur un widget d'alerte déjà ouvert. */
    private const TEST_ALERT_MAX_AGE_SECONDS = 120;

    /** Longueur maximale du pseudo et du message d'un don simulé. */
    private const TEST_DONATION_TEXT_MAX_LENGTH = 255;

    private int $cacheTtl;

    public function __construct(
        private Twig $view,
        private ApiWrapper $apiWrapper,
        private FileManager $fileManager,
        private EventRepository $eventRepository,
        private StreamRepository $streamRepository,
        private WidgetRepository $widgetRepository,
        private GoalRepository $goalRepository,
        private StreamDonationHistoryRepository $donationHistoryRepository,
        private Logger $logger,
        private CounterImageRenderer $counterImageRenderer,
        private CounterImageCache $counterImageCache,
    ) {
        $this->cacheTtl = (int) ($_SERVER['WIDGET_CACHE_TTL'] ?? 30);
    }

    private function resolveActiveGoal(array $goals, int $amountInCents): int
    {
        if (empty($goals)) {
            return 1;
        }
        $amountInEuros = $amountInCents / 100;
        foreach ($goals as $goal) {
            if ($goal > $amountInEuros) {
                return $goal;
            }
        }
        return end($goals);
    }

    // ── Helpers ───────────────────────────────────────────────────

    private function calculatePercentage(int $amountInCents, int $goal): int
    {
        $safeGoal = $goal ?: 1;
        return min(100, (int) round(($amountInCents / 100) / $safeGoal * 100));
    }

    /**
     * Ajoute le montant / nombre de donateurs de départ configurés sur la carte.
     */
    private function withCardStartOffset(?WidgetCard $card, int $amount, int $donors): array
    {
        if (!$card) {
            return ['amount' => $amount, 'donors' => $donors];
        }

        return [
            'amount' => $amount + max(0, (int) $card->start_amount),
            'donors' => $donors + max(0, (int) $card->start_donors),
        ];
    }

    private function requireIdArg(array $args, string $label): string
    {
        $id = $args['id'] ?? '';
        if (!$id) {
            throw new WidgetNotFoundException("$label ID manquant ou incorrect.");
        }
        return $id;
    }

    private function renderWidgetError(Response $response, string $message, Exception $e): Response
    {
        if ($e instanceof WidgetNotFoundException) {
            // URL erronée (identifiant absent, inconnu ou widget supprimé) : pas une panne, donc pas une erreur
            $this->logger->warning('Widget introuvable', ['reason' => $message, 'detail' => $e->getMessage()]);
        } else {
            $this->logger->error('Échec du rendu du widget', ['reason' => $message, 'exception' => $e]);
        }

        return $this->view->render($response, 'widget/error.html.twig', [
            'message' => $message,
        ]);
    }

    /**
     * L'appel API d'initialisation a échoué mais le widget s'affiche quand même avec son cache : simple avertissement.
     *
     * @param array<string, string> $ids Identifiants de la ressource concernée (stream_guid, event_guid...)
     */
    private function logApiInitFallback(string $widget, array $ids, Exception $e): void
    {
        $this->logger->warning('Erreur API à l\'initialisation du widget, rendu avec le cache', [
            'widget' => $widget,
            ...$ids,
            'exception' => $e,
        ]);
    }

    /**
     * Les routes /fetch sont appelées en boucle par OBS : un 401 (token expiré, attendu et déjà signalé
     * dans l'admin) n'est qu'un avertissement, pour ne pas inonder les logs à chaque poll.
     *
     * @param array<string, string> $ids Identifiants de la ressource concernée
     */
    private function logFetchError(string $widget, array $ids, Exception $e, int $status): void
    {
        $this->logger->log($status === 401 ? Level::Warning : Level::Error, 'Erreur lors du fetch du widget', [
            'widget' => $widget,
            'http_status' => $status,
            ...$ids,
            'exception' => $e,
        ]);
    }

    /**
     * Cumule le montant encaissé d'un stream (paiements autorisés, mensualités comprises) à partir de son cache.
     * Le montant ne vient pas des commandes : celui d'une commande ne compte que sa première échéance.
     *
     * @param array $cache Cache du stream, avec `amount` et `payments_continuation_token`
     * @return array{amount: int, payments_continuation_token: ?string}
     */
    private function fetchStreamPaymentsAmount(Stream $stream, array $cache): array
    {
        // Cache d'avant le passage aux paiements : son montant venait des commandes, on repart de zéro
        if (!array_key_exists('payments_continuation_token', $cache)) {
            $cache['amount'] = 0;
            $cache['payments_continuation_token'] = null;
        }

        $result = $this->apiWrapper->getAllPaymentsAmount(
            $stream->organization_slug,
            $stream->form_slug,
            (int) $cache['amount'],
            $cache['payments_continuation_token'],
            $stream->form_type ?? 'Donation',
            $stream->getStartDateTime()
        );

        return ['amount' => $result['amount'], 'payments_continuation_token' => $result['continuation_token']];
    }

    /**
     * Agrège les montants de tous les streams d'un event via le cache par stream.
     */
    private function aggregateEventStreams(array $streams, array $cacheData, bool $trackDonors = false): array
    {
        $totalAmount = 0;
        $totalDonors = 0;

        foreach ($streams as $stream) {
            $streamCache = null;

            foreach ($cacheData['streams'] as &$cachedStream) {
                if ($cachedStream !== null && $cachedStream['id'] === $stream->id) {
                    $streamCache = &$cachedStream;
                    break;
                }
            }
            unset($cachedStream);

            if (!$streamCache) {
                $defaultCache = ['id' => $stream->id, 'amount' => 0, 'payments_continuation_token' => null];
                if ($trackDonors) {
                    $defaultCache['donors'] = 0;
                    $defaultCache['continuation_token'] = null;
                }
                $streamCache = $defaultCache;
                $cacheData['streams'][] = &$streamCache;
            }

            $payments = $this->fetchStreamPaymentsAmount($stream, $streamCache);
            $streamCache['amount'] = $payments['amount'];
            $streamCache['payments_continuation_token'] = $payments['payments_continuation_token'];

            if ($trackDonors) {
                // Les donateurs restent comptés à partir des commandes
                $result = $this->apiWrapper->getAllOrders(
                    $stream->organization_slug,
                    $stream->form_slug,
                    0,
                    $streamCache['continuation_token'] ?? null,
                    $stream->form_type ?? 'Donation',
                    $stream->getStartDateTime()
                );

                $streamCache['continuation_token'] = $result['continuation_token'];
                $streamCache['donors'] = ($streamCache['donors'] ?? 0) + count($result['donations'] ?? []);
                $totalDonors += $streamCache['donors'];
            }

            $totalAmount += $streamCache['amount'];
            unset($streamCache);
        }

        $cacheData['amount'] = $totalAmount;
        if ($trackDonors) {
            $cacheData['donors'] = $totalDonors;
        }

        return $cacheData;
    }

    // ── Stream donation: shared logic ────────────────────────────

    private function fetchStreamDonationData(string $streamGuid): array
    {
        $charityStream = $this->streamRepository->selectByGuid($streamGuid);
        if (!$charityStream) {
            throw new Exception("Charity Stream non trouvé.");
        }

        // Mode test : retourner le montant simulé sans appeler l'API
        if ($charityStream->is_test_mode) {
            return ['stream' => $charityStream, 'result' => [
                'amount' => (int) $charityStream->test_amount,
                'donations' => [],
                'continuation_token' => '',
            ]];
        }

        $cacheData = $this->widgetRepository->selectStreamDonationWidgetCacheData($charityStream)
            ?? ['amount' => 0, 'payments_continuation_token' => null];

        // Si le cache est encore frais, on retourne les données en cache sans appeler l'API
        if ($this->widgetRepository->isCacheFresh($cacheData, $this->cacheTtl)) {
            return ['stream' => $charityStream, 'result' => [
                'amount' => $cacheData['amount'],
                'donations' => [],
                'continuation_token' => $cacheData['payments_continuation_token'] ?? '',
            ]];
        }

        // Lue avant la mise à jour du cache. Un cache vidé (ex. date de début modifiée) garde cette date en base.
        $lastConsultation = $cacheData['_cache_updated_at']
            ?? $this->widgetRepository->selectStreamDonationWidgetLastConsultation($charityStream);

        $payments = $this->fetchStreamPaymentsAmount($charityStream, $cacheData);

        // Met aussi à jour le timestamp du cache quand rien n'a changé
        $this->widgetRepository->updateStreamDonationWidgetCacheData($charityStream->guid, $payments);

        // Après la mise à jour seulement : si l'API échoue, le cache garde son ancienne date et chaque poll d'OBS
        // repasserait le critère des 5 minutes
        $this->logStreamActivity($charityStream, $lastConsultation);

        return ['stream' => $charityStream, 'result' => [
            'amount' => $payments['amount'],
            'donations' => [],
            'continuation_token' => $payments['payments_continuation_token'],
        ]];
    }

    /**
     * Logs d'activité d'un stream, à chaque rafraîchissement du widget de dons :
     * - « Stream en direct » quand le stream devient actif : la dernière consultation remonte à plus de 5 minutes
     *   (ou n'a jamais eu lieu). C'est le critère du badge « En direct » de l'admin (colonne Activité). Un seul log
     *   par passage en direct, pas un par appel d'OBS.
     * - « Stream actif » ensuite, une fois par tranche de 10 minutes tant que le stream reste en direct.
     *
     * @param ?string $lastConsultation cache_updated_at du widget de dons avant cette consultation
     */
    private function logStreamActivity(Stream $stream, ?string $lastConsultation): void
    {
        if (!WidgetRepository::isRecent($lastConsultation, self::LIVE_WINDOW_SECONDS)) {
            $this->logger->info('Stream en direct', $this->streamLogContext($stream) + ['last_activity' => $lastConsultation]);
            return;
        }

        if (WidgetRepository::isInNewTimeSlot($lastConsultation, self::ACTIVITY_LOG_SLOT_SECONDS, time())) {
            $this->logger->info('Stream actif', $this->streamLogContext($stream));
        }
    }

    /**
     * Contexte des logs d'activité d'un stream. app_url et campaign_url servent aux liens du dashboard Datadog
     * (widgets, page d'admin et campagne HelloAsso du stream).
     */
    private function streamLogContext(Stream $stream): array
    {
        return [
            'stream_guid' => $stream->guid,
            'stream_title' => $stream->title,
            'organization_slug' => $stream->organization_slug,
            'form_slug' => $stream->form_slug,
            'form_type' => $stream->form_type,
            'campaign_url' => $stream->getCampaignUrl($_SERVER['HA_URL'] ?? ''),
            'app_url' => $_SERVER['WEBSITE_DOMAIN'] ?? '',
        ];
    }

    // ── Event donation: shared logic ─────────────────────────────

    private function fetchEventDonationData(string $eventGuid): array
    {
        $event = $this->eventRepository->selectByGuid($eventGuid);
        if (!$event) {
            throw new Exception("Event non trouvé.");
        }

        // Mode test : retourner le montant simulé sans appeler l'API
        if ($event->is_test_mode) {
            return ['event' => $event, 'cacheData' => [
                'amount' => (int) $event->test_amount,
                'streams' => [],
            ]];
        }

        $cacheData = $this->widgetRepository->selectEventDonationWidgetCacheData($event)
            ?? ['amount' => 0, 'streams' => []];

        // Si le cache est encore frais, on retourne les données en cache sans appeler l'API
        if ($this->widgetRepository->isCacheFresh($cacheData, $this->cacheTtl)) {
            return ['event' => $event, 'cacheData' => $cacheData];
        }

        $streams = $this->streamRepository->selectListByEvent($event);
        $oldAmount = $cacheData['amount'];
        $cacheData = $this->aggregateEventStreams($streams, $cacheData);

        if ($oldAmount !== $cacheData['amount']) {
            $this->widgetRepository->updateEventDonationWidgetCacheData($event->guid, $cacheData);
        } else {
            // Même si rien n'a changé, on met à jour le timestamp du cache
            $this->widgetRepository->updateEventDonationWidgetCacheData($event->guid, $cacheData);
        }

        return ['event' => $event, 'cacheData' => $cacheData];
    }

    // ── Stream card: shared logic ────────────────────────────────

    private function fetchStreamCardData(string $streamGuid): array
    {
        $charityStream = $this->streamRepository->selectByGuid($streamGuid);
        if (!$charityStream) {
            throw new Exception("Charity Stream non trouvé.");
        }

        // Mode test : retourner le montant simulé sans appeler l'API
        if ($charityStream->is_test_mode) {
            return [
                'stream' => $charityStream,
                'amount' => (int) $charityStream->test_amount,
                'donors' => 0,
            ];
        }

        $cacheData = $this->widgetRepository->selectStreamCardWidgetCacheData($charityStream)
            ?? ['amount' => 0, 'donors' => 0, 'continuation_token' => '', 'payments_continuation_token' => null];

        // Si le cache est encore frais, on retourne les données en cache sans appeler l'API
        if ($this->widgetRepository->isCacheFresh($cacheData, $this->cacheTtl)) {
            return ['stream' => $charityStream, 'amount' => $cacheData['amount'], 'donors' => $cacheData['donors'] ?? 0];
        }

        $payments = $this->fetchStreamPaymentsAmount($charityStream, $cacheData);

        // Les donateurs restent comptés à partir des commandes
        $result = $this->apiWrapper->getAllOrders(
            $charityStream->organization_slug,
            $charityStream->form_slug,
            0,
            $cacheData['continuation_token'],
            $charityStream->form_type ?? 'Donation',
            $charityStream->getStartDateTime(),
        );

        $newDonors = count($result['donations'] ?? []);
        $donors = ($cacheData['donors'] ?? 0) + $newDonors;

        // Met aussi à jour le timestamp du cache quand rien n'a changé
        $this->widgetRepository->updateStreamCardWidgetCacheData($charityStream->guid, [
            'amount' => $payments['amount'],
            'donors' => $donors,
            'continuation_token' => $result['continuation_token'],
            'payments_continuation_token' => $payments['payments_continuation_token'],
        ]);

        return ['stream' => $charityStream, 'amount' => $payments['amount'], 'donors' => $donors];
    }

    // ── Event card: shared logic ─────────────────────────────────

    private function fetchEventCardData(string $eventGuid): array
    {
        $event = $this->eventRepository->selectByGuid($eventGuid);
        if (!$event) {
            throw new Exception("Event non trouvé.");
        }

        // Mode test : retourner le montant simulé sans appeler l'API
        if ($event->is_test_mode) {
            return [
                'event' => $event,
                'amount' => (int) $event->test_amount,
                'donors' => 0,
            ];
        }

        $cacheData = $this->widgetRepository->selectEventCardWidgetCacheData($event)
            ?? ['amount' => 0, 'donors' => 0, 'streams' => []];

        // Si le cache est encore frais, on retourne les données en cache sans appeler l'API
        if ($this->widgetRepository->isCacheFresh($cacheData, $this->cacheTtl)) {
            return ['event' => $event, 'amount' => $cacheData['amount'], 'donors' => $cacheData['donors'] ?? 0];
        }

        $streams = $this->streamRepository->selectListByEvent($event);
        $oldAmount = $cacheData['amount'];
        $cacheData = $this->aggregateEventStreams($streams, $cacheData, true);

        if ($oldAmount !== $cacheData['amount']) {
            $this->widgetRepository->updateEventCardWidgetCacheData($event->guid, $cacheData);
        } else {
            // Même si rien n'a changé, on met à jour le timestamp du cache
            $this->widgetRepository->updateEventCardWidgetCacheData($event->guid, $cacheData);
        }

        return ['event' => $event, 'amount' => $cacheData['amount'], 'donors' => $cacheData['donors']];
    }

    // ── Event Donation ───────────────────────────────────────────

    public function widgetEventDonation(Request $request, Response $response, array $args): Response
    {
        try {
            $eventGuid = $this->requireIdArg($args, 'Event');

            $donationGoalWidget = $this->widgetRepository->selectDonationWidgetByGuid(null, $eventGuid);
            if (!$donationGoalWidget) {
                throw new WidgetNotFoundException("Aucun widget trouvé pour le Event ID fourni.");
            }

            try {
                $data = $this->fetchEventDonationData($eventGuid);
                $currentAmount = $data['cacheData']['amount'];
                $event = $data['event'];
            } catch (Exception $e) {
                $this->logApiInitFallback('event_donation', ['event_guid' => $eventGuid], $e);
                $event = $this->eventRepository->selectByGuid($eventGuid);
                $cacheData = $this->widgetRepository->selectEventDonationWidgetCacheData($event);
                $currentAmount = $cacheData['amount'] ?? 0;
            }

            $goals = $this->goalRepository->selectAmountsByEventGuid($eventGuid);
            $goal = $this->resolveActiveGoal($goals, $currentAmount);

            return $this->view->render($response, 'widget/donation.html.twig', [
                'donationGoalWidget' => $donationGoalWidget,
                'currentAmount' => $currentAmount,
                'goal' => $goal,
                'event' => 1,
                'isTestMode' => (bool) $event->is_test_mode,
            ]);
        } catch (Exception $e) {
            return $this->renderWidgetError($response, 'Impossible de charger le widget de don.', $e);
        }
    }

    public function widgetEventDonationFetch(Request $request, Response $response, array $args): Response
    {
        $eventGuid = $args['id'] ?? '';
        if (!$eventGuid) {
            return $this->jsonError($response, 'Event ID manquant ou incorrect.', 400);
        }

        $event = $this->eventRepository->selectByGuid($eventGuid);
        if (!$event) {
            return $this->jsonError($response, 'Event non trouvé.', 404);
        }

        try {
            $data = $this->fetchEventDonationData($eventGuid);
            $goals = $this->goalRepository->selectAmountsByEventGuid($eventGuid);
            $goal = $this->resolveActiveGoal($goals, $data['cacheData']['amount']);
            $allGoalsReached = !empty($goals) && ($data['cacheData']['amount'] / 100) >= end($goals);
            return $this->jsonResponse($response, ['amount' => $data['cacheData']['amount'], 'goal' => $goal, 'allGoalsReached' => $allGoalsReached]);
        } catch (Exception $e) {
            return $this->jsonError($response, 'Impossible de récupérer le montant', 500);
        }
    }

    // ── Stream Alert ─────────────────────────────────────────────

    /**
     * Dons simulés (mode test) à afficher par une instance du widget d'alerte.
     *
     * Chaque instance (onglet, source OBS) renvoie dans `after` le `cursor` reçu au fetch précédent :
     * elle reçoit une fois chaque don simulé depuis, sans gêner les autres instances.
     * Sans curseur (premier fetch), elle reçoit seulement le curseur courant,
     * pour ne pas rejouer les dons simulés avant son ouverture.
     */
    private function fetchTestAlertDonations(Stream $stream, ?int $afterId): array
    {
        $result = [
            'amount' => 0,
            'donations' => [],
            'continuation_token' => '',
            'cursor' => $afterId,
        ];

        try {
            if ($afterId === null) {
                $result['cursor'] = $this->widgetRepository->selectLastTestAlertDonationId($stream->guid);
                return $result;
            }

            $donations = $this->widgetRepository->selectTestAlertDonations(
                $stream->guid,
                $afterId,
                self::TEST_ALERT_MAX_AGE_SECONDS
            );
            foreach ($donations as $donation) {
                $result['cursor'] = max($result['cursor'], (int) $donation['id']);
            }
            $result['donations'] = $donations;
        } catch (Exception $e) {
            // Table absente (migration non jouée) ou erreur SQL : pas d'alerte simulée, le widget continue de tourner
            $this->logger->warning('Dons simulés indisponibles pour le widget d\'alerte', [
                'stream_guid' => $stream->guid,
                'exception' => $e,
            ]);
        }

        return $result;
    }

    public function widgetAlert(Request $request, Response $response, array $args): Response
    {
        try {
            $charityStreamId = $this->requireIdArg($args, 'Charity Stream');

            $alertBoxWidget = $this->widgetRepository->selectAlertWidgetByGuid($charityStreamId);
            if (!$alertBoxWidget) {
                throw new WidgetNotFoundException("Aucun widget trouvé pour le Charity Stream ID fourni.");
            }

            $charityStream = $this->streamRepository->selectByGuid($charityStreamId);
            if (!$charityStream) {
                throw new WidgetNotFoundException("Charity Stream non trouvé.");
            }

            // En mode test, on ne fait pas d'appel API pour l'init
            if (!$charityStream->is_test_mode) {
                $cacheData = $this->widgetRepository->selectAlertWidgetCacheData($charityStream)
                    ?? ['continuation_token' => ''];

                if (!$this->widgetRepository->isCacheFresh($cacheData, $this->cacheTtl)) {
                    try {
                        $result = $this->apiWrapper->getAllOrders(
                            $charityStream->organization_slug,
                            $charityStream->form_slug,
                            0,
                            $cacheData['continuation_token'],
                            $charityStream->form_type ?? 'Donation',
                            $charityStream->getStartDateTime(),
                        );

                        if ($cacheData['continuation_token'] !== $result['continuation_token']) {
                            $this->widgetRepository->updateAlertWidgetCacheData($charityStream->guid, [
                                'continuation_token' => $result['continuation_token'],
                            ]);
                        } else {
                            $this->widgetRepository->updateAlertWidgetCacheData($charityStream->guid, [
                                'continuation_token' => $cacheData['continuation_token'],
                            ]);
                        }
                    } catch (Exception $e) {
                        // Token invalide ou erreur API : on rend le widget avec le cache existant
                        // Le polling (fetch) réessaiera automatiquement
                        $this->logApiInitFallback('stream_alert', ['stream_guid' => $charityStream->guid], $e);
                    }
                }
            }

            return $this->view->render($response, 'widget/alert.html.twig', [
                'alertBoxWidget' => $alertBoxWidget,
                'alertBoxWidgetPictureUrl' => $this->fileManager->getPictureUrl($alertBoxWidget->image),
                'alertBoxWidgetSoundUrl' => $this->fileManager->getSoundUrl($alertBoxWidget->sound),
                'isTestMode' => (bool) $charityStream->is_test_mode,
            ]);
        } catch (Exception $e) {
            return $this->renderWidgetError($response, 'Impossible de charger le widget d\'alerte.', $e);
        }
    }

    public function widgetAlertFetch(Request $request, Response $response, array $args): Response
    {
        $charityStreamId = $args['id'] ?? '';
        if (!$charityStreamId) {
            return $this->jsonError($response, 'Charity Stream ID manquant ou incorrect.', 400);
        }

        $charityStream = $this->streamRepository->selectByGuid($charityStreamId);
        if (!$charityStream) {
            return $this->jsonError($response, 'Charity Stream non trouvé.', 404);
        }

        // En mode test, retourner les dons simulés (via l'endpoint dédié) pas encore affichés par ce widget
        if ($charityStream->is_test_mode) {
            $after = filter_var($request->getQueryParams()['after'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            return $this->jsonResponse($response, $this->fetchTestAlertDonations($charityStream, $after === false ? null : $after));
        }

        $cacheData = $this->widgetRepository->selectAlertWidgetCacheData($charityStream)
            ?? ['continuation_token' => ''];

        try {
            // Si le cache est encore frais, on retourne un résultat vide (pas de nouvelles donations)
            if ($this->widgetRepository->isCacheFresh($cacheData, $this->cacheTtl)) {
                return $this->jsonResponse($response, [
                    'amount' => 0,
                    'donations' => [],
                    'continuation_token' => $cacheData['continuation_token'],
                ]);
            }

            $result = $this->apiWrapper->getAllOrders(
                $charityStream->organization_slug,
                $charityStream->form_slug,
                0,
                $cacheData['continuation_token'],
                $charityStream->form_type ?? 'Donation',
                $charityStream->getStartDateTime()
            );

            if ($cacheData['continuation_token'] !== $result['continuation_token']) {
                $this->widgetRepository->updateAlertWidgetCacheData($charityStream->guid, [
                    'continuation_token' => $result['continuation_token'],
                ]);
            } else {
                // Même si rien n'a changé, on met à jour le timestamp du cache
                $this->widgetRepository->updateAlertWidgetCacheData($charityStream->guid, [
                    'continuation_token' => $cacheData['continuation_token'],
                ]);
            }

            return $this->jsonResponse($response, $result);
        } catch (Exception $e) {
            $status = $e->getCode() === 401 ? 401 : 500;
            $message = $status === 401
                ? 'Token invalide ou expiré pour ce stream. Reconnectez l\'association.'
                : 'Impossible de récupérer les commandes.';
            $this->logFetchError('stream_alert', ['stream_id' => $charityStreamId], $e, $status);
            return $this->jsonError($response, $message, $status);
        }
    }

    // ── Stream Donation ──────────────────────────────────────────

    public function widgetDonation(Request $request, Response $response, array $args): Response
    {
        try {
            $streamGuid = $this->requireIdArg($args, 'Charity Stream');

            $donationGoalWidget = $this->widgetRepository->selectDonationWidgetByGuid($streamGuid, null);
            if (!$donationGoalWidget) {
                throw new WidgetNotFoundException("Aucun widget trouvé pour le Charity Stream ID fourni.");
            }

            try {
                $data = $this->fetchStreamDonationData($streamGuid);
                $currentAmount = $data['result']['amount'];
                $stream = $data['stream'];
            } catch (Exception $e) {
                // Token invalide ou erreur API : on rend le widget avec le cache existant
                $this->logApiInitFallback('stream_donation', ['stream_guid' => $streamGuid], $e);
                $stream = $this->streamRepository->selectByGuid($streamGuid);
                $cacheData = $this->widgetRepository->selectStreamDonationWidgetCacheData($stream);
                $currentAmount = $cacheData['amount'] ?? 0;
            }

            $goals = $this->goalRepository->selectAmountsByStreamGuid($streamGuid);
            $goal = $this->resolveActiveGoal($goals, $currentAmount);

            return $this->view->render($response, 'widget/donation.html.twig', [
                'donationGoalWidget' => $donationGoalWidget,
                'currentAmount' => $currentAmount,
                'goal' => $goal,
                'stream' => 1,
                'isTestMode' => (bool) $stream->is_test_mode,
            ]);
        } catch (Exception $e) {
            return $this->renderWidgetError($response, 'Impossible de charger le widget de don.', $e);
        }
    }

    public function widgetDonationFetch(Request $request, Response $response, array $args): Response
    {
        $charityStreamId = $args['id'] ?? '';
        if (!$charityStreamId) {
            return $this->jsonError($response, 'Charity Stream ID manquant ou incorrect.', 400);
        }

        $charityStream = $this->streamRepository->selectByGuid($charityStreamId);
        if (!$charityStream) {
            return $this->jsonError($response, 'Charity Stream non trouvé.', 404);
        }

        try {
            $data = $this->fetchStreamDonationData($charityStreamId);
            $goals = $this->goalRepository->selectAmountsByStreamGuid($charityStreamId);
            $goal = $this->resolveActiveGoal($goals, $data['result']['amount']);
            $allGoalsReached = !empty($goals) && ($data['result']['amount'] / 100) >= end($goals);
            return $this->jsonResponse($response, array_merge($data['result'], ['goal' => $goal, 'allGoalsReached' => $allGoalsReached]));
        } catch (Exception $e) {
            $status = $e->getCode() === 401 ? 401 : 500;
            $message = $status === 401
                ? 'Token invalide ou expiré pour ce stream. Reconnectez l\'association.'
                : 'Impossible de récupérer les commandes.';
            $this->logFetchError('stream_donation', ['stream_id' => $charityStreamId], $e, $status);
            return $this->jsonError($response, $message, $status);
        }
    }

    // ── Widget Card (Stream) ─────────────────────────────────────

    public function widgetStreamCard(Request $request, Response $response, array $args): Response
    {
        try {
            $streamGuid = $this->requireIdArg($args, 'Charity Stream');

            $cardWidget = $this->widgetRepository->selectCardWidgetByGuid($streamGuid, null);
            if (!$cardWidget) {
                throw new WidgetNotFoundException("Aucun widget card trouvé pour le Charity Stream ID fourni.");
            }

            try {
                $data = $this->fetchStreamCardData($streamGuid);
                $currentAmount = $data['amount'];
                $donors = $data['donors'];
                $stream = $data['stream'];
            } catch (Exception $e) {
                // Token invalide ou erreur API : on rend le widget avec le cache existant
                $this->logApiInitFallback('stream_card', ['stream_guid' => $streamGuid], $e);
                $stream = $this->streamRepository->selectByGuid($streamGuid);
                $cacheData = $this->widgetRepository->selectStreamCardWidgetCacheData($stream);
                $currentAmount = $cacheData['amount'] ?? 0;
                $donors = $cacheData['donors'] ?? 0;
            }

            $offset = $this->withCardStartOffset($cardWidget, $currentAmount, $donors);
            $currentAmount = $offset['amount'];
            $donors = $offset['donors'];

            $formTypeUrlSegment = ($stream->form_type === 'CrowdFunding') ? 'collectes' : 'formulaires';
            $donationUrl = ($_SERVER['HA_URL'] ?? 'https://www.helloasso.com')
                . '/associations/' . $stream->organization_slug
                . '/' . $formTypeUrlSegment . '/' . $stream->form_slug;

            $goals = $this->goalRepository->selectAmountsByStreamGuid($streamGuid);
            $goal = $this->resolveActiveGoal($goals, $currentAmount);

            return $this->view->render($response, 'widget/card.html.twig', [
                'cardWidget' => $cardWidget,
                'cardWidgetPictureUrl' => $cardWidget->image ? $this->fileManager->getPictureUrl($cardWidget->image) : null,
                'currentAmount' => $currentAmount,
                'donorCount' => $donors,
                'percentage' => $this->calculatePercentage($currentAmount, $goal),
                'goal' => $goal,
                'stream' => 1,
                'isTestMode' => (bool) $stream->is_test_mode,
                'donationUrl' => $donationUrl,
            ]);
        } catch (Exception $e) {
            return $this->renderWidgetError($response, 'Impossible de charger le widget carte.', $e);
        }
    }

    public function widgetStreamCardFetch(Request $request, Response $response, array $args): Response
    {
        $charityStreamId = $args['id'] ?? '';
        if (!$charityStreamId) {
            return $this->jsonError($response, 'Charity Stream ID manquant ou incorrect.', 400);
        }

        try {
            $data = $this->fetchStreamCardData($charityStreamId);
            $cardWidget = $this->widgetRepository->selectCardWidgetByGuid($charityStreamId, null);
            $offset = $this->withCardStartOffset($cardWidget, $data['amount'], $data['donors']);
            $goals = $this->goalRepository->selectAmountsByStreamGuid($charityStreamId);
            $goal = $this->resolveActiveGoal($goals, $offset['amount']);
            $allGoalsReached = !empty($goals) && ($offset['amount'] / 100) >= end($goals);
            return $this->jsonResponse($response, ['amount' => $offset['amount'], 'donors' => $offset['donors'], 'goal' => $goal, 'allGoalsReached' => $allGoalsReached]);
        } catch (Exception $e) {
            $status = $e->getCode() === 401 ? 401 : 500;
            $message = $status === 401
                ? 'Token invalide ou expiré pour ce stream. Reconnectez l\'association.'
                : 'Impossible de récupérer les données.';
            $this->logFetchError('stream_card', ['stream_id' => $charityStreamId], $e, $status);
            return $this->jsonError($response, $message, $status);
        }
    }

    // ── Widget Card (Event) ──────────────────────────────────────

    public function widgetEventCard(Request $request, Response $response, array $args): Response
    {
        try {
            $eventGuid = $this->requireIdArg($args, 'Event');

            $cardWidget = $this->widgetRepository->selectCardWidgetByGuid(null, $eventGuid);
            if (!$cardWidget) {
                throw new WidgetNotFoundException("Aucun widget card trouvé pour le Event ID fourni.");
            }

            try {
                $data = $this->fetchEventCardData($eventGuid);
                $currentAmount = $data['amount'];
                $donors = $data['donors'];
                $event = $data['event'];
            } catch (Exception $e) {
                $this->logApiInitFallback('event_card', ['event_guid' => $eventGuid], $e);
                $event = $this->eventRepository->selectByGuid($eventGuid);
                $cacheData = $this->widgetRepository->selectEventCardWidgetCacheData($event);
                $currentAmount = $cacheData['amount'] ?? 0;
                $donors = $cacheData['donors'] ?? 0;
            }

            $offset = $this->withCardStartOffset($cardWidget, $currentAmount, $donors);
            $currentAmount = $offset['amount'];
            $donors = $offset['donors'];

            $goals = $this->goalRepository->selectAmountsByEventGuid($eventGuid);
            $goal = $this->resolveActiveGoal($goals, $currentAmount);

            return $this->view->render($response, 'widget/card.html.twig', [
                'cardWidget' => $cardWidget,
                'cardWidgetPictureUrl' => $cardWidget->image ? $this->fileManager->getPictureUrl($cardWidget->image) : null,
                'currentAmount' => $currentAmount,
                'donorCount' => $donors,
                'percentage' => $this->calculatePercentage($currentAmount, $goal),
                'goal' => $goal,
                'event' => 1,
                'isTestMode' => (bool) $event->is_test_mode,
            ]);
        } catch (Exception $e) {
            return $this->renderWidgetError($response, 'Impossible de charger le widget carte.', $e);
        }
    }

    public function widgetEventCardFetch(Request $request, Response $response, array $args): Response
    {
        $eventId = $args['id'] ?? '';
        if (!$eventId) {
            return $this->jsonError($response, 'Event ID manquant ou incorrect.', 400);
        }

        try {
            $data = $this->fetchEventCardData($eventId);
            $cardWidget = $this->widgetRepository->selectCardWidgetByGuid(null, $eventId);
            $offset = $this->withCardStartOffset($cardWidget, $data['amount'], $data['donors']);
            $goals = $this->goalRepository->selectAmountsByEventGuid($eventId);
            $goal = $this->resolveActiveGoal($goals, $offset['amount']);
            $allGoalsReached = !empty($goals) && ($offset['amount'] / 100) >= end($goals);
            return $this->jsonResponse($response, ['amount' => $offset['amount'], 'donors' => $offset['donors'], 'goal' => $goal, 'allGoalsReached' => $allGoalsReached]);
        } catch (Exception $e) {
            return $this->jsonError($response, 'Impossible de récupérer les données.', 500);
        }
    }

    // ── Image du compteur (pour les emails) ──────────────────────

    /**
     * Compteur d'un stream en PNG : un email ne peut embarquer ni iframe ni JS, il charge cette image à l'ouverture.
     */
    public function widgetStreamCardImage(Request $request, Response $response, array $args): Response
    {
        $streamGuid = $args['id'] ?? '';

        return $this->cardImageResponse($response, 'stream:' . $streamGuid, fn () => $this->loadStreamCardImageData($streamGuid));
    }

    /**
     * Compteur d'un événement en PNG (somme de ses streams).
     */
    public function widgetEventCardImage(Request $request, Response $response, array $args): Response
    {
        $eventGuid = $args['id'] ?? '';

        return $this->cardImageResponse($response, 'event:' . $eventGuid, fn () => $this->loadEventCardImageData($eventGuid));
    }

    /**
     * Sert l'image du compteur, depuis le cache disque s'il est frais.
     *
     * Le cache est consulté avant toute lecture en base : un email envoyé à plusieurs milliers de personnes
     * provoque une rafale d'ouvertures. Un échec de l'API n'arrive jamais jusqu'au lecteur du mail (image cassée) :
     * `$loadData` retombe sur le dernier montant connu.
     *
     * @param callable(): ?array $loadData Données de l'image, null si le stream ou l'événement n'existe pas
     */
    private function cardImageResponse(Response $response, string $cacheKey, callable $loadData): Response
    {
        $png = $this->counterImageCache->get($cacheKey, $this->cacheTtl);

        if ($png === null) {
            try {
                $data = $loadData();
                if ($data === null) {
                    return $response->withStatus(404);
                }

                $png = $this->counterImageRenderer->render(
                    $data['amount'],
                    $data['goal'],
                    $data['donors'],
                    $data['allGoalsReached'],
                    $data['title'],
                    $data['style'],
                );
            } catch (\Throwable $e) {
                error_log('[WidgetCardImage] Erreur pour ' . $cacheKey . ' : ' . $e->getMessage());
                return $response->withStatus(500);
            }

            $this->counterImageCache->put($cacheKey, $png);
        }

        $response->getBody()->write($png);

        // Même durée que le cache des données : le client mail (ou son proxy) redemande l'image au bout de ce délai
        return $response
            ->withHeader('Content-Type', 'image/png')
            ->withHeader('Cache-Control', 'public, max-age=' . $this->cacheTtl)
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function loadStreamCardImageData(string $streamGuid): ?array
    {
        $stream = $streamGuid !== '' ? $this->streamRepository->selectByGuid($streamGuid) : null;
        if (!$stream) {
            return null;
        }

        try {
            $data = $this->fetchStreamCardData($streamGuid);
            $amount = (int) $data['amount'];
            $donors = (int) $data['donors'];
        } catch (Exception $e) {
            // Token invalide ou erreur API : dernier montant en cache, ou image sans chiffres s'il n'y en a pas
            error_log('[WidgetCardImage] Erreur API pour stream ' . $streamGuid . ' : ' . $e->getMessage());
            $cacheData = $this->widgetRepository->selectStreamCardWidgetCacheData($stream);
            $amount = isset($cacheData['amount']) ? (int) $cacheData['amount'] : null;
            $donors = (int) ($cacheData['donors'] ?? 0);
        }

        return $this->buildCardImageData(
            $this->widgetRepository->selectCardWidgetByGuid($streamGuid, null),
            $amount,
            $donors,
            $this->goalRepository->selectAmountsByStreamGuid($streamGuid),
            (string) $stream->title,
        );
    }

    private function loadEventCardImageData(string $eventGuid): ?array
    {
        $event = $eventGuid !== '' ? $this->eventRepository->selectByGuid($eventGuid) : null;
        if (!$event) {
            return null;
        }

        try {
            $data = $this->fetchEventCardData($eventGuid);
            $amount = (int) $data['amount'];
            $donors = (int) $data['donors'];
        } catch (Exception $e) {
            error_log('[WidgetCardImage] Erreur API pour event ' . $eventGuid . ' : ' . $e->getMessage());
            $cacheData = $this->widgetRepository->selectEventCardWidgetCacheData($event);
            $amount = isset($cacheData['amount']) ? (int) $cacheData['amount'] : null;
            $donors = (int) ($cacheData['donors'] ?? 0);
        }

        return $this->buildCardImageData(
            $this->widgetRepository->selectCardWidgetByGuid(null, $eventGuid),
            $amount,
            $donors,
            $this->goalRepository->selectAmountsByEventGuid($eventGuid),
            (string) $event->title,
        );
    }

    /**
     * Données de l'image : montant et donateurs de départ du widget carte compris, objectif actif résolu comme dans
     * les endpoints `/fetch`. Sans objectif défini, `goal` vaut 0 et l'image n'affiche pas de jauge.
     *
     * @param int[] $goals Objectifs en euros, triés
     * @return array{amount: ?int, donors: int, goal: int, allGoalsReached: bool, title: string, style: WidgetCard}
     */
    private function buildCardImageData(?WidgetCard $card, ?int $amount, int $donors, array $goals, string $fallbackTitle): array
    {
        $goal = 0;
        $allGoalsReached = false;

        if ($amount !== null) {
            $offset = $this->withCardStartOffset($card, $amount, $donors);
            $amount = $offset['amount'];
            $donors = $offset['donors'];

            if (!empty($goals)) {
                $goal = $this->resolveActiveGoal($goals, $amount);
                $allGoalsReached = ($amount / 100) >= end($goals);
            }
        }

        $style = $card ?? new WidgetCard();

        return [
            'amount' => $amount,
            'donors' => $donors,
            'goal' => $goal,
            'allGoalsReached' => $allGoalsReached,
            'title' => $style->title !== '' ? $style->title : $fallbackTitle,
            'style' => $style,
        ];
    }

    // ── Test mode: simulate donation ─────────────────────────────

    public function simulateStreamDonation(Request $request, Response $response, array $args): Response
    {
        $streamGuid = $args['id'] ?? '';
        if (!$streamGuid) {
            return $this->jsonError($response, 'Stream ID manquant.', 400);
        }

        // Seuls les admins du stream peuvent simuler un don : il s'affiche sur leur widget d'alerte
        $user = $request->getAttribute('user');
        $charityStream = $user instanceof User ? $this->streamRepository->selectByUserAndGuid($user, $streamGuid) : null;
        if (!$charityStream) {
            return $this->jsonError($response, 'Stream non trouvé.', 404);
        }

        if (!$charityStream->is_test_mode) {
            return $this->jsonError($response, 'Le stream n\'est pas en mode test.', 400);
        }

        $body = $request->getParsedBody();
        if (empty($body)) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
        }
        $amount = (int) ($body['amount'] ?? 1000);
        if ($amount <= 0) {
            return $this->jsonError($response, 'Le montant doit être supérieur à 0.', 400);
        }
        $pseudo = $this->testDonationText($body['pseudo'] ?? null, 'Testeur');
        $message = $this->testDonationText($body['message'] ?? null, 'Don de test');

        $newAmount = (int) $charityStream->test_amount + $amount;
        $this->streamRepository->update($charityStream, ['test_amount' => $newAmount]);

        // Si un live est en cours, le don simulé alimente aussi la vue "Live"
        if ($charityStream->live_started_at !== null) {
            $this->donationHistoryRepository->insertMany($charityStream->guid, [[
                'pseudo' => $pseudo,
                'message' => $message,
                'amount' => $amount,
            ]]);
        }

        // Met le don en attente pour le widget d'alerte, qui le récupère à son prochain fetch
        $alertQueued = true;
        try {
            $this->widgetRepository->insertTestAlertDonation($charityStream->guid, $pseudo, $message, $amount);
        } catch (Exception $e) {
            $alertQueued = false;
            $this->logger->error('Alerte simulée non enregistrée', [
                'stream_guid' => $charityStream->guid,
                'exception' => $e,
            ]);
        }

        return $this->jsonResponse($response, [
            'amount' => $newAmount,
            'donation' => [
                'pseudo' => $pseudo,
                'message' => $message,
                'amount' => $amount,
            ],
            'alertQueued' => $alertQueued,
        ]);
    }

    /**
     * Pseudo ou message d'un don simulé : texte tronqué à la taille de la colonne, valeur par défaut si absent.
     */
    private function testDonationText(mixed $value, string $default): string
    {
        if (!is_scalar($value)) {
            return $default;
        }

        return mb_substr(trim((string) $value), 0, self::TEST_DONATION_TEXT_MAX_LENGTH);
    }

    public function simulateEventDonation(Request $request, Response $response, array $args): Response
    {
        $eventGuid = $args['id'] ?? '';
        if (!$eventGuid) {
            return $this->jsonError($response, 'Event ID manquant.', 400);
        }

        $event = $this->eventRepository->selectByGuid($eventGuid);
        if (!$event) {
            return $this->jsonError($response, 'Event non trouvé.', 404);
        }

        if (!$event->is_test_mode) {
            return $this->jsonError($response, 'L\'événement n\'est pas en mode test.', 400);
        }

        $body = $request->getParsedBody();
        if (empty($body)) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
        }
        $amount = (int) ($body['amount'] ?? 1000);
        $pseudo = $body['pseudo'] ?? 'Testeur';
        $message = $body['message'] ?? 'Don de test';

        $newAmount = (int) $event->test_amount + $amount;
        $this->eventRepository->update($event, ['test_amount' => $newAmount]);

        return $this->jsonResponse($response, [
            'amount' => $newAmount,
            'donation' => [
                'pseudo' => $pseudo,
                'message' => $message,
                'amount' => $amount,
            ],
        ]);
    }
}
