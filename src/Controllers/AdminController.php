<?php

namespace App\Controllers;

use App\Models\Stream;
use App\Models\User;
use App\Repositories\AccessTokenRepository;
use App\Repositories\AuthorizationCodeRepository;
use App\Repositories\EventRepository;
use App\Repositories\FileManager;
use App\Repositories\GoalRepository;
use App\Repositories\StreamDonationHistoryRepository;
use App\Repositories\StreamRepository;
use App\Repositories\UserRepository;
use App\Repositories\WidgetRepository;
use App\Services\BrandedEmail;
use App\Services\HelloAssoLinks;
use App\Services\ApiWrapper;
use App\Services\Mailer;
use Exception;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Flash\Messages;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;

class AdminController
{
    use RespondsWithJson;

    private int $cacheTtl;

    public function __construct(
        private Twig $view,
        private FileManager $fileManager,
        private EventRepository $eventRepository,
        private StreamRepository $streamRepository,
        private UserRepository $userRepository,
        private WidgetRepository $widgetRepository,
        private GoalRepository $goalRepository,
        private Messages $messages,
        private ApiWrapper $apiWrapper,
        private AccessTokenRepository $accessTokenRepository,
        private AuthorizationCodeRepository $authorizationCodeRepository,
        private Mailer $mailer,
        private StreamDonationHistoryRepository $donationHistoryRepository,
        private Logger $logger,
    ) {
        $this->cacheTtl = (int) ($_SERVER['WIDGET_CACHE_TTL'] ?? 30);
    }

    /**
     * Retourne les slugs d'organisation dont le token est expiré parmi les streams donnés.
     */
    private function getInvalidTokenSlugs(array $streams): array
    {
        $validSlugs = $this->accessTokenRepository->getValidOrganizationSlugs();
        $invalidSlugs = [];
        foreach ($streams as $stream) {
            $slug = $stream->organization_slug;
            if ($slug && !in_array(strtolower($slug), array_map('strtolower', $validSlugs))) {
                $invalidSlugs[] = $slug;
            }
        }
        return array_unique($invalidSlugs);
    }

    private function redirectToRoute(Request $request, Response $response, string $routeName, array $params = [], array $queryParams = []): Response
    {
        $routeParser = RouteContext::fromRequest($request)->getRouteParser();
        $url = $routeParser->urlFor($routeName, $params);
        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }
        return $response->withHeader('Location', $url)->withStatus(302);
    }

    public function index(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        if ($user->role === "ADMIN") {
            $streams = $this->streamRepository->selectList();
            $events = $this->eventRepository->selectList();
        } else {
            $streams = $this->streamRepository->selectListByUser($user);
            $events = $this->eventRepository->selectListByUser($user);
        }


        $data = [
            "streams" => $streams,
            "events" => $events,
            "messages" => $this->messages->getMessages(),
            "currentUser" => $user,
            "activeTab" => $request->getQueryParams()['tab'] ?? 'events',
            "selectedEventId" => $request->getQueryParams()['eventId'] ?? null,
            "openCreateStream" => isset($request->getQueryParams()['createStream']),
            "openCreateEvent" => isset($request->getQueryParams()['createEvent']),
            "invalidTokenSlugs" => $this->getInvalidTokenSlugs($streams),
            "ownerEmail" => $user->email,
            "streamActivity" => $this->widgetRepository->selectStreamActivityMap(),
        ];

        if ($user->role === "ADMIN") {
            $data["users"] = $this->userRepository->selectAll();
        }

        $template = $user->role === "ADMIN" ? 'stream/index-admin.html.twig' : 'stream/index.html.twig';
        return $this->view->render($response, $template, $data);
    }

    public function newUser(Request $request, Response $response): Response
    {
        $data = $request->getParsedBody();
        $email = trim($data['user_email'] ?? '');

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->messages->addMessage('error', 'Email invalide');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
        }

        $existing = $this->userRepository->select($email);
        if ($existing) {
            $this->messages->addMessage('error', 'Un utilisateur avec cet email existe déjà');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
        }

        $user = $this->userRepository->insert($email);
        $user = $this->userRepository->insertResetToken($user);

        $routeParser = RouteContext::fromRequest($request)->getRouteParser();
        $resetUrl = $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_reset_password', ["token" => $user->reset_token]);

        try {
            $this->mailer->send(
                $user->email,
                "Bienvenue sur HelloAsso Stream",
                $this->buildWelcomeEmail($resetUrl),
            );
        } catch (\Exception $e) {
            $this->logger->error('Échec de l\'envoi de l\'email de bienvenue', [
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
            $this->messages->addMessage('error', 'Utilisateur créé mais l\'email de bienvenue n\'a pas pu être envoyé.');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
        }

        $this->messages->addMessage('success', 'Utilisateur créé : ' . $email . ' — un email de bienvenue a été envoyé.');
        return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
    }

    /**
     * Supprime un utilisateur (réservé aux admins).
     * Un admin ne peut pas se supprimer lui-même.
     */
    public function deleteUser(Request $request, Response $response, array $args): Response
    {
        $currentUser = $request->getAttribute('user');
        $userId = (int) $args['id'];

        if ($currentUser->id == $userId) {
            $this->messages->addMessage('error', 'Vous ne pouvez pas supprimer votre propre compte.');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
        }

        $user = $this->userRepository->selectById($userId);
        if (!$user) {
            $this->messages->addMessage('error', 'Utilisateur introuvable.');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
        }

        $this->userRepository->deleteById($userId);
        $this->messages->addMessage('success', 'Utilisateur ' . $user->email . ' supprimé.');
        return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'users']);
    }

    private function provisionAdminUser(string $email, Request $request): User
    {
        $existing = $this->userRepository->select($email);
        if ($existing) {
            return $existing;
        }
        $user = $this->userRepository->insert($email);
        $user = $this->userRepository->insertResetToken($user);
        $this->sendAdminInvitationEmail($user, $request);
        return $user;
    }

    private function sendAdminInvitationEmail(User $user, Request $request): void
    {
        $routeParser = RouteContext::fromRequest($request)->getRouteParser();
        $resetUrl = $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_reset_password', ["token" => $user->reset_token]);

        try {
            $this->mailer->send(
                $user->email,
                "Bienvenue sur HelloAsso Stream",
                $this->buildWelcomeEmail($resetUrl),
            );
        } catch (\Exception $e) {
            $this->logger->error('Échec de l\'envoi de l\'email d\'invitation admin', [
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
            $this->messages->addMessage('error', 'Admin ajouté mais l\'email d\'invitation n\'a pas pu être envoyé.');
        }
    }

    /**
     * Génère le contenu HTML de l'email de bienvenue envoyé aux nouveaux utilisateurs.
     */
    private function buildWelcomeEmail(string $resetUrl): string
    {
        $e = BrandedEmail::e(...);

        return BrandedEmail::render(
            $_SERVER['WEBSITE_DOMAIN'] ?? '',
            'Bienvenue',
            BrandedEmail::paragraph('Bonjour,')
            . BrandedEmail::paragraph('Un compte <strong>HelloAsso Stream</strong> vient d\'être créé pour vous. Vous pourrez y suivre vos collectes en direct pendant vos lives caritatifs.')
            . BrandedEmail::paragraph('Pour commencer, choisissez votre mot de passe :')
            . BrandedEmail::button('Choisir mon mot de passe', $resetUrl)
            . BrandedEmail::note('Ce lien est valable 1 heure. Passé ce délai, utilisez « Mot de passe oublié » sur la page de connexion. Adresse du lien : ' . $e($resetUrl))
            . BrandedEmail::subtitle('Stream ou événement ?')
            . BrandedEmail::paragraph('<strong>Un stream</strong> est relié à un formulaire de don ou à une campagne de crowdfunding HelloAsso. Il récupère ses dons en temps réel et les affiche pendant le live : carte de don, barre de don et alerte à chaque don.')
            . BrandedEmail::paragraph('<strong>Un événement</strong> regroupe plusieurs streams qui collectent pour la même cause et additionne leurs dons dans un seul compteur.')
            . BrandedEmail::paragraph(BrandedEmail::link('Découvrir comment fonctionne HelloAsso Stream', HelloAssoLinks::HELP_CENTER))
            . BrandedEmail::separator()
            . BrandedEmail::paragraph('À très vite,<br>L\'équipe HelloAsso'),
        );
    }

    /**
     * Champ texte obligatoire d'un formulaire : null s'il est absent, vide ou trop long pour sa colonne.
     */
    private function requiredText(mixed $value, int $maxLength): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' || mb_strlen($value) > $maxLength ? null : $value;
    }

    /**
     * Propriétaire d'un évènement ou d'un stream créé depuis l'admin.
     * Seul un ADMIN peut créer pour quelqu'un d'autre : les autres utilisateurs créent pour eux-mêmes.
     */
    private function resolveOwner(User $user, array $data): User
    {
        if ($user->role !== 'ADMIN') {
            return $user;
        }

        return $this->userRepository->findOrCreate($data['owner_email'] ?? $user->email);
    }

    public function newEvent(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $data = $request->getParsedBody();

        $title = $this->requiredText($data['title'] ?? null, 500);
        if ($title === null) {
            $this->messages->addMessage('error', 'Le titre de l\'évènement est requis');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'events']);
        }

        $owner = $this->resolveOwner($user, $data);
        $event = $this->eventRepository->insert($title);
        $this->userRepository->insertRight($owner, null, $event, true);

        $this->messages->addMessage('success', 'Évènement ajouté');
        return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'events']);
    }

    public function deleteEvent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        $event = $this->eventRepository->selectByUserAndGuid($user, $args['id']);
        if (!$event) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès cet évènement');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'events']);
        }

        $this->eventRepository->delete($event);
        $this->messages->addMessage('success', 'Évènement supprimé');

        return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'events']);
    }

    public function editEvent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $event = $this->eventRepository->selectByUserAndGuid($user, $args['id']);
        if (!$event) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès cet évènement');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'events']);
        }

        $donationGoalWidget = $this->widgetRepository->selectDonationWidgetByGuid(null, $event->guid);
        $cardWidget = $this->widgetRepository->selectCardWidgetByGuid(null, $event->guid);
        $streams = $this->streamRepository->selectListByEvent($event);
        $routeParser = RouteContext::fromRequest($request)->getRouteParser();
        $isEventOwner = $user->role === 'ADMIN' || $this->userRepository->isOwner($user, $event);

        $data = [
            "logged" => true,
            "event" => $event,
            "streams" => $streams,
            "invalidTokenSlugs" => $this->getInvalidTokenSlugs($streams),
            "donationGoalWidget" => $donationGoalWidget,
            "cardWidget" => $cardWidget,
            "cardWidgetPictureUrl" => ($cardWidget && $cardWidget->image) ? $this->fileManager->getPictureUrl($cardWidget->image) : null,
            "widgetDonationGoalUrl" => $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_event_widget_donation', ["id" => $event->guid]),
            "widgetCardUrl" => $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_event_widget_card', ["id" => $event->guid]),
            "eventGoals" => $this->goalRepository->selectAmountsByEventGuid($event->guid),
            "eventAdmins" => $this->userRepository->selectAdmins($event),
            "isEventOwner" => $isEventOwner,
            "currentUserId" => $user->id,
        ];

        return $this->view->render($response, 'event/edit.html.twig', $data);
    }

    public function editEventPost(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $event = $this->eventRepository->selectByUserAndGuid($user, $args['id']);
        if (!$event) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès cet évènement');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'events']);
        }

        $body = $request->getParsedBody();

        if (isset($body['save_event_info'])) {
            $updateData = [];
            if (isset($body['event_title'])) {
                $updateData['title'] = $body['event_title'];
            }
            $this->eventRepository->update($event, $updateData);
        }

        // Toggle mode test
        if (isset($body['toggle_test_mode'])) {
            $newMode = $event->is_test_mode ? 0 : 1;
            $updateData = ['is_test_mode' => $newMode];
            if ($newMode === 0) {
                $updateData['test_amount'] = 0;
            }
            $this->eventRepository->update($event, $updateData);
            $this->messages->addMessage('success', $newMode ? 'Mode test activé' : 'Mode test désactivé (montant réinitialisé)');
        }

        // Reset montant test
        if (isset($body['reset_test_amount'])) {
            $this->eventRepository->update($event, ['test_amount' => 0]);
            $this->messages->addMessage('success', 'Montant test réinitialisé à 0');
        }

        // Objectifs de collecte
        if (isset($body['save_goals'])) {
            $amounts = array_values(array_filter(
                array_map('intval', $body['goal_amounts'] ?? []),
                fn($v) => $v > 0
            ));
            sort($amounts);
            if (!empty($amounts)) {
                $this->goalRepository->replaceForEvent($event->guid, $amounts);
                $this->messages->addMessage('success', 'Objectifs mis à jour');
            }
        }

        // Gestion des admins (owner ou ADMIN global uniquement)
        $isEventOwner = $user->role === 'ADMIN' || $this->userRepository->isOwner($user, $event);

        if ($isEventOwner && isset($body['add_admin'])) {
            $email = trim($body['admin_email'] ?? '');
            if ($email) {
                $existing = $this->userRepository->selectAdmins($event);
                if (in_array($email, array_column($existing, 'email'))) {
                    $this->messages->addMessage('info', "{$email} est déjà admin de cet évènement");
                } else {
                    $newAdmin = $this->provisionAdminUser($email, $request);
                    $this->userRepository->insertRight($newAdmin, null, $event, false);
                    $this->messages->addMessage('success', "Admin {$email} ajouté");
                }
            }
        }

        if ($isEventOwner && isset($body['remove_admin'])) {
            $removeId = (int) ($body['remove_admin'] ?? 0);
            if ($removeId && $removeId !== $user->id) {
                $this->userRepository->deleteRight($removeId, $event);
                $this->messages->addMessage('success', 'Admin retiré');
            }
        }

        $this->handleWidgetFormSave($request, null, $event->guid);

        return $this->redirectToRoute($request, $response, 'app_event_edit', ["id" => $event->guid]);
    }

    public function newStream(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $data = $request->getParsedBody();

        $parentEvent = $data['parent_event'] ?? null;
        $parentStyle = isset($data['parent_style']);

        $title = $this->requiredText($data['title'] ?? null, 500);
        $formSlug = $this->requiredText($data['form_slug'] ?? null, 255);
        $organizationSlug = $this->requiredText($data['organization_slug'] ?? null, 255);
        if ($title === null || $formSlug === null || $organizationSlug === null) {
            $this->messages->addMessage('error', 'Le titre, le formulaire et l\'association sont requis');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        $formType = in_array($data['form_type'] ?? null, ['Donation', 'CrowdFunding'], true) ? $data['form_type'] : 'Donation';

        // Une association déjà connectée ne l'est pas pour tout le monde : si elle n'a jamais été liée à cet
        // utilisateur, le stream attend qu'elle l'autorise avec son lien
        $owner = $this->resolveOwner($user, $data);
        $isAuthorized = $user->role === 'ADMIN'
            || $this->userRepository->hasLinkedOrganization((int) $user->id, Stream::normalizeSlug($organizationSlug));

        $event = null;
        if (!empty($parentEvent)) {
            $event = $this->eventRepository->selectByUserAndId($user, $parentEvent);
        }

        $stream = $this->streamRepository->insert($formSlug, $organizationSlug, $title, $event->id ?? null, $formType, $isAuthorized);
        $this->userRepository->insertRight($owner, $stream, null, true);

        if ($event !== null && $parentStyle) {
            $donationGoalWidget = $this->widgetRepository->selectDonationWidgetByGuid(null, $event->guid);
            if ($donationGoalWidget) {
                $widgetData = [
                    'text_color_main' => $donationGoalWidget->text_color_main,
                    'text_color_alt' => $donationGoalWidget->text_color_alt,
                    'text_content' => $donationGoalWidget->text_content,
                    'bar_color' => $donationGoalWidget->bar_color,
                    'background_color' => $donationGoalWidget->background_color,
                ];
                $this->widgetRepository->updateDonationWidget($stream->guid, null, $widgetData);
            }
        }

        $this->messages->addMessage('success', $isAuthorized
            ? 'Stream ajouté'
            : 'Stream ajouté. Envoie le lien du bouton « Autoriser » à l\'association pour qu\'elle donne accès à ses dons.');
        return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
    }

    public function deleteStream(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        $stream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$stream) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès ce stream');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        $this->streamRepository->delete($stream);
        $this->messages->addMessage('success', 'Stream supprimé');

        return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
    }

    public function editStream(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès ce stream');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        $guid = $charityStream->guid;

        $donationGoalWidget = $this->widgetRepository->selectDonationWidgetByGuid($guid, null);
        $alertBoxWidget = $this->widgetRepository->selectAlertWidgetByGuid($guid);
        $cardWidget = $this->widgetRepository->selectCardWidgetByGuid($guid, null);

        $parentEvent = null;
        if ($charityStream->charity_event_id) {
            $parentEvent = $this->eventRepository->selectByUserAndId($user, $charityStream->charity_event_id);
        }

        // Liste des events accessibles pour le lien stream ↔ event
        if ($user->role === 'ADMIN') {
            $availableEvents = $this->eventRepository->selectList();
        } else {
            $availableEvents = $this->eventRepository->selectListByUser($user);
        }

        $donationUrl = $charityStream->getCampaignUrl($_SERVER['HA_URL']);
        $routeParser = RouteContext::fromRequest($request)->getRouteParser();

        $isStreamOwner = $user->role === 'ADMIN' || $this->userRepository->isOwner($user, $charityStream);

        $data = [
            "logged" => true,
            "charityStream" => $charityStream,
            "parentEvent" => $parentEvent,
            "availableEvents" => $availableEvents,
            "donationGoalWidget" => $donationGoalWidget,
            "alertBoxWidget" => $alertBoxWidget,
            "alertBoxWidgetPictureUrl" => ($alertBoxWidget && $alertBoxWidget->image) ? $this->fileManager->getPictureUrl($alertBoxWidget->image) : null,
            "alertBoxWidgetSoundUrl" => ($alertBoxWidget && $alertBoxWidget->sound) ? $this->fileManager->getSoundUrl($alertBoxWidget->sound) : null,
            "cardWidget" => $cardWidget,
            "cardWidgetPictureUrl" => ($cardWidget && $cardWidget->image) ? $this->fileManager->getPictureUrl($cardWidget->image) : null,
            "donationUrl" => $donationUrl,
            "widgetDonationGoalUrl" => $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_stream_widget_donation', ["id" => $guid]),
            "widgetAlertBoxUrl" => $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_stream_widget_alert', ["id" => $guid]),
            "widgetCardUrl" => $_SERVER['WEBSITE_DOMAIN'] . $routeParser->urlFor('app_stream_widget_card', ["id" => $guid]),
            "messages" => $this->messages->getMessages(),
            "streamGoals" => $this->goalRepository->selectAmountsByStreamGuid($guid),
            "streamAdmins" => $this->userRepository->selectAdmins($charityStream),
            "isStreamOwner" => $isStreamOwner,
            "currentUserId" => $user->id,
        ];

        return $this->view->render($response, 'stream/edit.html.twig', $data);
    }

    /**
     * Normalise la valeur d'un champ datetime-local (heure de Paris).
     *
     * @return string|null|false 'Y-m-d H:i:s', null si vide (= tous les paiements), false si invalide
     */
    private function parseStartDate(mixed $value): string|null|false
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value)
            ?: \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value);

        return $date ? $date->format('Y-m-d H:i:s') : false;
    }

    public function editStreamPost(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès ce stream');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        $guid = $charityStream->guid;

        $body = $request->getParsedBody();

        if (isset($body['save_stream_info'])) {
            $updateData = [];
            if (isset($body['stream_title'])) {
                $updateData['title'] = $body['stream_title'];
            }

            $startDateChanged = false;
            if (array_key_exists('start_date', $body)) {
                $startDate = $this->parseStartDate($body['start_date']);
                if ($startDate === false) {
                    $this->messages->addMessage('error', 'Date de début invalide');
                } elseif ($startDate !== $charityStream->start_date) {
                    $updateData['start_date'] = $startDate;
                    $startDateChanged = true;
                }
            }

            $this->streamRepository->update($charityStream, $updateData);

            // Les montants en cache ont été calculés avec l'ancienne date : on repart de zéro
            if ($startDateChanged) {
                $this->widgetRepository->resetStreamCaches($charityStream);
            }
        }

        if (isset($body['link_event'])) {
            $eventId = !empty($body['event_id']) ? (int) $body['event_id'] : null;
            if ($eventId) {
                $event = $this->eventRepository->selectByUserAndId($user, $eventId);
                if ($event) {
                    $this->streamRepository->updateEventLink($charityStream, $event->id);
                    $this->messages->addMessage('success', 'Stream lié à l\'événement « ' . $event->title . ' »');
                } else {
                    $this->messages->addMessage('error', 'Événement introuvable ou non autorisé');
                }
            }
        }

        if (isset($body['unlink_event'])) {
            $this->streamRepository->updateEventLink($charityStream, null);
            $this->messages->addMessage('success', 'Stream délié de son événement');
        }

        // Toggle mode test
        if (isset($body['toggle_test_mode'])) {
            $newMode = $charityStream->is_test_mode ? 0 : 1;
            $updateData = ['is_test_mode' => $newMode];
            if ($newMode === 0) {
                $updateData['test_amount'] = 0;
            }
            $this->streamRepository->update($charityStream, $updateData);
            $this->messages->addMessage('success', $newMode ? 'Mode test activé' : 'Mode test désactivé (montant réinitialisé)');

            // Dons de test et dons réels ne doivent pas se mélanger dans le fil du live,
            // et le curseur API n'est posé qu'en mode réel : on repart d'une session vierge
            if ($charityStream->live_started_at !== null) {
                $this->endLiveSession($charityStream);
                $this->messages->addMessage('info', 'Le live en cours a été arrêté et son historique supprimé car le mode test a changé. Redémarre-le depuis la vue Live.');
            }
        }

        // Reset montant test
        if (isset($body['reset_test_amount'])) {
            $this->streamRepository->update($charityStream, ['test_amount' => 0]);
            $this->messages->addMessage('success', 'Montant test réinitialisé à 0');
        }

        if (isset($body['save_alert_box'])) {
            $uploadedFiles = $request->getUploadedFiles();
            $image = isset($uploadedFiles['image']) && $uploadedFiles['image']->getSize() > 0
                ? $this->fileManager->uploadPicture($uploadedFiles['image'])
                : null;
            $sound = isset($uploadedFiles['sound']) && $uploadedFiles['sound']->getSize() > 0
                ? $this->fileManager->uploadSound($uploadedFiles['sound'])
                : null;

            $this->widgetRepository->updateAlertWidget($guid, $body, $image, $sound);
        }

        if (isset($body['save_goals'])) {
            $amounts = array_values(array_filter(
                array_map('intval', $body['goal_amounts'] ?? []),
                fn($v) => $v > 0
            ));
            sort($amounts);
            if (!empty($amounts)) {
                $this->goalRepository->replaceForStream($guid, $amounts);
                $this->messages->addMessage('success', 'Objectifs mis à jour');
            }
        }

        // Gestion des admins (owner ou ADMIN global uniquement)
        $isStreamOwner = $user->role === 'ADMIN' || $this->userRepository->isOwner($user, $charityStream);

        if ($isStreamOwner && isset($body['add_admin'])) {
            $email = trim($body['admin_email'] ?? '');
            if ($email) {
                $existing = $this->userRepository->selectAdmins($charityStream);
                if (in_array($email, array_column($existing, 'email'))) {
                    $this->messages->addMessage('info', "{$email} est déjà admin de ce stream");
                } else {
                    $newAdmin = $this->provisionAdminUser($email, $request);
                    $this->userRepository->insertRight($newAdmin, $charityStream, null, false);
                    $this->messages->addMessage('success', "Admin {$email} ajouté");
                }
            }
        }

        if ($isStreamOwner && isset($body['remove_admin'])) {
            $removeId = (int) ($body['remove_admin'] ?? 0);
            if ($removeId && $removeId !== $user->id) {
                $this->userRepository->deleteRight($removeId, $charityStream);
                $this->messages->addMessage('success', 'Admin retiré');
            }
        }

        $this->handleWidgetFormSave($request, $guid, null);

        return $this->redirectToRoute($request, $response, 'app_stream_edit', ["id" => $guid]);
    }

    // ── Vue "Live" : relecture des dons en temps réel ──────────────

    private function serializeDonationEntries(array $entries): array
    {
        return array_map(fn($entry) => [
            'id' => (int) $entry->id,
            'pseudo' => $entry->pseudo,
            'message' => $entry->message,
            'amount' => (int) $entry->amount,
            // ISO 8601 avec fuseau : le navigateur l'affiche dans son heure locale
            'received_at' => (new \DateTimeImmutable($entry->received_at))->format(DATE_ATOM),
        ], $entries);
    }

    /**
     * Termine la session de live : purge l'historique puis remet le curseur à zéro.
     */
    private function endLiveSession(Stream $stream): void
    {
        $this->donationHistoryRepository->deleteByStreamGuid($stream->guid);
        $this->streamRepository->update($stream, [
            'live_started_at' => null,
            'live_continuation_token' => null,
            'live_cache_updated_at' => null,
        ]);
    }

    public function liveView(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès ce stream');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        $entries = [];
        if ($charityStream->live_started_at !== null) {
            $entries = $this->donationHistoryRepository->selectPage($charityStream->guid, null);
        }

        return $this->view->render($response, 'stream/live.html.twig', [
            "logged" => true,
            "charityStream" => $charityStream,
            "entries" => $entries,
            "pageSize" => StreamDonationHistoryRepository::PAGE_SIZE,
            "pollLimit" => StreamDonationHistoryRepository::POLL_LIMIT,
            "messages" => $this->messages->getMessages(),
        ]);
    }

    public function startLive(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès ce stream');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        // Idempotent : un double submit ne doit pas réinitialiser la session en cours
        if ($charityStream->live_started_at !== null) {
            return $this->redirectToRoute($request, $response, 'app_stream_live', ["id" => $charityStream->guid]);
        }

        // Avance le curseur à la fin du flux de commandes pour ne capter
        // que les dons reçus après le démarrage du live
        $continuationToken = null;
        if (!$charityStream->is_test_mode) {
            try {
                $charityStream->assertAuthorized();
                $result = $this->apiWrapper->getAllOrders(
                    $charityStream->organization_slug,
                    $charityStream->form_slug,
                    0,
                    null,
                    $charityStream->form_type ?? 'Donation',
                );
            } catch (Exception $e) {
                // Un 401 (token de l'association expiré) est attendu et déjà expliqué à l'utilisateur
                $this->logger->log($e->getCode() === 401 ? Level::Warning : Level::Error, 'Échec du démarrage du live : appel API HelloAsso', [
                    'stream_guid' => $charityStream->guid,
                    'exception' => $e,
                ]);
                // Sans curseur, le premier poll relirait tout l'historique du formulaire : on ne démarre pas
                $reason = $e->getCode() === 401 ? $e->getMessage() : 'HelloAsso ne répond pas, réessaie dans un instant.';
                $this->messages->addMessage('error', 'Impossible de démarrer le live : ' . $reason);
                return $this->redirectToRoute($request, $response, 'app_stream_live', ["id" => $charityStream->guid]);
            }

            $continuationToken = $result['continuation_token'];
            if ($continuationToken === null && !empty($result['donations'])) {
                $this->logger->error('Échec du démarrage du live : aucun curseur renvoyé par l\'API HelloAsso', [
                    'stream_guid' => $charityStream->guid,
                ]);
                $this->messages->addMessage('error', 'Impossible de démarrer le live : réponse inattendue de HelloAsso, réessaie dans un instant.');
                return $this->redirectToRoute($request, $response, 'app_stream_live', ["id" => $charityStream->guid]);
            }
        }

        // Écarte d'éventuels restes d'une session précédente (poll en vol au moment de l'arrêt)
        $this->donationHistoryRepository->deleteByStreamGuid($charityStream->guid);
        $this->streamRepository->update($charityStream, [
            'live_started_at' => date('Y-m-d H:i:s.u'),
            'live_continuation_token' => $continuationToken,
            'live_cache_updated_at' => date('Y-m-d H:i:s.u'),
        ]);
        $this->messages->addMessage('success', 'Le live est démarré, les dons vont apparaître ici.');

        return $this->redirectToRoute($request, $response, 'app_stream_live', ["id" => $charityStream->guid]);
    }

    public function stopLive(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            $this->messages->addMessage('error', 'Tu n\'as pas accès ce stream');
            return $this->redirectToRoute($request, $response, 'app_admin_index', [], ['tab' => 'streams']);
        }

        $this->endLiveSession($charityStream);
        $this->messages->addMessage('info', 'Le live est terminé, l\'historique des dons a été supprimé.');

        return $this->redirectToRoute($request, $response, 'app_stream_live', ["id" => $charityStream->guid]);
    }

    /**
     * Endpoint JSON de polling : rafraîchit l'historique depuis l'API HelloAsso
     * si le cache est périmé, puis retourne les dons plus récents que ?since_id=.
     */
    public function liveFetch(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            return $this->jsonError($response, 'Stream non trouvé ou non autorisé.', 404);
        }

        if ($charityStream->live_started_at === null) {
            return $this->jsonResponse($response, []);
        }

        // En mode test, les dons simulés sont insérés directement dans l'historique :
        // pas d'appel API, on retourne juste les nouvelles lignes.
        // Le cache du live suit le même TTL que les widgets (WIDGET_CACHE_TTL, 30s par défaut) ;
        // claimLiveRefresh garantit qu'un seul poll à la fois consomme le curseur.
        if (!$charityStream->is_test_mode && $this->streamRepository->claimLiveRefresh($charityStream, $this->cacheTtl)) {
            try {
                $charityStream->assertAuthorized();
                $result = $this->apiWrapper->getAllOrders(
                    $charityStream->organization_slug,
                    $charityStream->form_slug,
                    0,
                    $charityStream->live_continuation_token,
                    $charityStream->form_type ?? 'Donation',
                );

                if (!empty($result['donations'])) {
                    $this->donationHistoryRepository->insertMany($charityStream->guid, $result['donations']);
                }

                // Le curseur n'avance qu'après l'insertion, et jamais vers null : un curseur
                // perdu ferait relire tout l'historique du formulaire
                if ($result['continuation_token'] !== null) {
                    $this->streamRepository->update($charityStream, [
                        'live_continuation_token' => $result['continuation_token'],
                    ]);
                }
            } catch (Exception $e) {
                // On sert quand même ce qui est déjà en base, le prochain rafraîchissement réessaiera
                $this->logger->warning('Erreur API au rafraîchissement du live, historique servi depuis la base', [
                    'stream_guid' => $charityStream->guid,
                    'exception' => $e,
                ]);
            }
        }

        $sinceId = (int) ($request->getQueryParams()['since_id'] ?? 0);
        $entries = $this->donationHistoryRepository->selectSince($charityStream->guid, $sinceId);

        return $this->jsonResponse($response, $this->serializeDonationEntries($entries));
    }

    /**
     * Endpoint JSON du scroll infini : page suivante de l'historique avant ?before_id=.
     */
    public function liveHistory(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $charityStream = $this->streamRepository->selectByUserAndGuid($user, $args['id']);
        if (!$charityStream) {
            return $this->jsonError($response, 'Stream non trouvé ou non autorisé.', 404);
        }

        $queryParams = $request->getQueryParams();
        $beforeId = isset($queryParams['before_id']) ? (int) $queryParams['before_id'] : null;
        $entries = $this->donationHistoryRepository->selectPage($charityStream->guid, $beforeId);

        return $this->jsonResponse($response, $this->serializeDonationEntries($entries));
    }

    /**
     * Traite les sauvegardes communes des widgets donation goal et card widget.
     */
    private function handleWidgetFormSave(Request $request, ?string $streamGuid, ?string $eventGuid): void
    {
        $body = $request->getParsedBody();

        if (isset($body['save_donation_goal'])) {
            $this->widgetRepository->updateDonationWidget($streamGuid, $eventGuid, $body);
        }

        if (isset($body['save_card_widget'])) {
            $uploadedFiles = $request->getUploadedFiles();
            $image = isset($uploadedFiles['card_image']) && $uploadedFiles['card_image']->getSize() > 0
                ? $this->fileManager->uploadPicture($uploadedFiles['card_image'])
                : null;
            $this->widgetRepository->updateCardWidget($streamGuid, $eventGuid, $body, $image);
        }
    }

    /**
     * Génère l'URL d'autorisation OAuth HelloAsso pour connecter une association dans le cadre de la création d'un stream.
     * Retourne un JSON { "url": "..." } pour que le front puisse ouvrir la mire dans un nouvel onglet.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function initStreamAuth(Request $request, Response $response): Response
    {
        $streamCallbackUrl = $_SERVER['WEBSITE_DOMAIN'] . '/admin/stream/auth-callback';
        $authorizationUrl = $this->apiWrapper->generateAuthorizationUrl(null, $streamCallbackUrl);

        $response->getBody()->write(json_encode(['url' => $authorizationUrl]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Callback OAuth pour la connexion d'une association lors de la création d'un stream.
     * Échange le code d'autorisation, stocke les tokens et récupère la liste des formulaires de don.
     * Retourne une page HTML qui transmet les données à la fenêtre parente via postMessage.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function streamAuthCallback(Request $request, Response $response): Response
    {
        $error = $request->getQueryParams()['error'] ?? null;
        $errorDescription = $request->getQueryParams()['error_description'] ?? null;

        if ($error) {
            $response->getBody()->write($this->buildCallbackPage(null, [], $errorDescription));
            return $response;
        }

        $state = $request->getQueryParams()['state'] ?? null;
        $code = $request->getQueryParams()['code'] ?? null;

        if (!$state || !$code) {
            $response->getBody()->write($this->buildCallbackPage(null, [], 'Paramètres manquants dans la réponse.'));
            return $response;
        }

        try {
            $authorizationCodeData = $this->authorizationCodeRepository->selectById($state);
            if (!$authorizationCodeData) {
                throw new Exception("State invalide ou expiré.");
            }

            $tokenData = $this->apiWrapper->exchangeAuthorizationCode(
                $code,
                $authorizationCodeData->redirect_uri,
                $authorizationCodeData->code_verifier
            );

            $organizationSlug = $tokenData['organization_slug'];

            // Stocker / mettre à jour les tokens
            $this->apiWrapper->storeOrUpdateToken($tokenData);
            $this->userRepository->linkOrganization((int) $request->getAttribute('user')->id, $organizationSlug);

            // Récupérer les formulaires de don et de crowdfunding
            $forms = $this->apiWrapper->getOrganizationForms($organizationSlug, ['Donation', 'CrowdFunding']);
        } catch (Exception $e) {
            $response->getBody()->write($this->buildCallbackPage(null, [], $e->getMessage()));
            return $response;
        }

        $response->getBody()->write($this->buildCallbackPage($organizationSlug, $forms));
        return $response;
    }

    /**
     * Construit la page HTML de callback OAuth qui communique les données à la fenêtre parente via postMessage.
     */
    private function buildCallbackPage(?string $organizationSlug, array $forms, ?string $error = null): string
    {
        $organizationSlugJson = json_encode($organizationSlug);
        $formsJson = json_encode($forms);
        $errorJson = json_encode($error);

        return <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connexion HelloAsso · HelloAsso Stream</title>
    <style>
        @font-face { font-family: "ITC Franklin Gothic"; src: url("/fonts/ITCFranklinGothic-700-v2.woff2") format("woff2"); font-weight: 100 900; }
        @font-face { font-family: "ABC Diatype Rounded"; src: url("/fonts/ABCDiatypeRounded-500.woff2") format("woff2"); font-weight: 500; }
        body { font-family: "ABC Diatype Rounded", Arial, sans-serif; font-weight: 500; line-height: 1.3; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 16px; box-sizing: border-box; background: #FFFFFF; color: #434649; }
        .card { border: 1px solid #CDCED0; padding: 40px; max-width: 480px; width: 100%; box-sizing: border-box; }
        .title { font-family: "ITC Franklin Gothic", Impact, sans-serif; font-weight: 400; font-size: 26px; line-height: 1; text-transform: uppercase; color: #101010; margin: 0 0 16px; }
        p { margin: 0 0 8px; }
    </style>
</head>
<body>
<div class="card">
    <p class="title" id="title">Connexion en cours</p>
    <p id="msg">Veuillez patienter…</p>
</div>
<script>
    var organizationSlug = {$organizationSlugJson};
    var forms = {$formsJson};
    var error = {$errorJson};

    function show(title, message) {
        document.getElementById('title').textContent = title;
        document.getElementById('msg').textContent = message;
    }

    if (error) {
        show('Erreur', error + ' Vous pouvez fermer cet onglet.');
    } else if (window.opener && !window.opener.closed) {
        window.opener.postMessage({
            type: 'ha_stream_auth_success',
            organizationSlug: organizationSlug,
            forms: forms
        }, window.location.origin);
        show('Association connectée', 'Fermeture de la fenêtre en cours…');
        setTimeout(function() { window.close(); }, 1500);
    } else {
        show('Association connectée', 'Vous pouvez fermer cet onglet et revenir à HelloAsso Stream.');
    }
</script>
</body>
</html>
HTML;
    }
}
