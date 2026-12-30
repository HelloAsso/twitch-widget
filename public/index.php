<?php

require __DIR__ . '/../vendor/autoload.php';


use App\Controllers\ApiController;
use App\Controllers\HomeController;
use App\Controllers\KeycloakLoginController;
use App\Controllers\LoginController;
use App\Controllers\AdminController;
use App\Controllers\WidgetController;
use App\Logging\LoggerFactory;
use App\Handlers\HttpErrorHandler;
use App\Middlewares\AuthAdminMiddleware;
use App\Middlewares\AuthApiMiddleware;
use App\Middlewares\AuthMiddleware;
use App\Middlewares\LegacyDomainRedirectMiddleware;
use App\Repositories\AccessTokenRepository;
use App\Repositories\AuthorizationCodeRepository;
use App\Repositories\EventRepository;
use App\Repositories\FileManager;
use App\Repositories\GoalRepository;
use App\Repositories\StreamDonationHistoryRepository;
use App\Repositories\StreamRepository;
use App\Repositories\UserRepository;
use App\Repositories\WidgetRepository;
use App\Services\ApiWrapper;
use App\Services\BrevoMailer;
use App\Services\KeycloakAuth;
use App\Services\Mailer;
use DI\Container;
use MicrosoftAzure\Storage\Blob\BlobRestProxy;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

use Slim\Factory\AppFactory;
use Slim\Flash\Messages;
use Slim\Views\Twig;
use Twig\Extra\Intl\IntlExtension;

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();
App\Services\CleverCloudEnv::load();

$container = new Container();
// Fichiers en local, JSON via error_log() (collecté par Clever Cloud puis envoyé à Datadog) si LOG_OUTPUT=errorlog
$container->set('logger.api', fn () => LoggerFactory::create('api', 'api'));
$container->set(Logger::class, fn () => LoggerFactory::create('app', 'app'));

$container->set(PDO::class, function () {
    $dsn = "mysql:host={$_SERVER['DBURL']};port={$_SERVER['DBPORT']};dbname={$_SERVER['DBNAME']};charset=utf8mb4";
    return new PDO($dsn, $_SERVER['DBUSER'], $_SERVER['DBPASSWORD'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
});

$container->set(AccessTokenRepository::class, function ($c) {
    return new AccessTokenRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(AuthorizationCodeRepository::class, function ($c) {
    return new AuthorizationCodeRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(EventRepository::class, function ($c) {
    return new EventRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(StreamRepository::class, function ($c) {
    return new StreamRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(StreamDonationHistoryRepository::class, function ($c) {
    return new StreamDonationHistoryRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(UserRepository::class, function ($c) {
    return new UserRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(AuthMiddleware::class, fn ($c) => new AuthMiddleware($c->get(UserRepository::class)));
$container->set(AuthAdminMiddleware::class, fn ($c) => new AuthAdminMiddleware($c->get(UserRepository::class)));

$container->set(WidgetRepository::class, function ($c) {
    return new WidgetRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(GoalRepository::class, function ($c) {
    return new GoalRepository($c->get(PDO::class), $_SERVER['DBPREFIX']);
});

$container->set(ApiWrapper::class, function ($c) {
    $apiWrapper = new ApiWrapper(
        $c->get(AccessTokenRepository::class),
        $c->get(AuthorizationCodeRepository::class),
        $_SERVER['HA_AUTH_URL'],
        $_SERVER['API_URL'],
        $_SERVER['API_AUTH_URL'],
        $_SERVER['CLIENT_ID'],
        $_SERVER['CLIENT_SECRET'],
        $_SERVER['WEBSITE_DOMAIN'],
        $c->get('logger.api')
    );

    // Cette fabrique tourne à chaque requête HTTP (dont les polls des widgets OBS) : ici, une simple
    // lecture en base. L'API HelloAsso n'est appelée que quand le token global a expiré (~2 fois par heure) :
    // régénération du token, puis envoi du domaine client.
    // Non bloquant : le token global ne sert qu'à ce domaine, les widgets n'en ont pas besoin.
    try {
        $apiWrapper->getGlobalAccessToken();
    } catch (Exception $e) {
        $c->get('logger.api')->warning('Token global indisponible (non bloquant) : ' . $e->getMessage());
    }

    return $apiWrapper;
});

$container->set(FileManager::class, function () {
    $storage = BlobRestProxy::createBlobService($_SERVER['BLOB_CONNECTION_STRING']);
    return new FileManager($storage, $_SERVER['BLOB_URL']);
});

// « Se connecter avec HelloAsso » : désactivé tant que KEYCLOAK_ENABLED n'est pas vrai et que le client n'est pas configuré.
$container->set(KeycloakAuth::class, function () {
    return new KeycloakAuth(
        new \GuzzleHttp\Client(['timeout' => 5, 'connect_timeout' => 3]),
        $_SERVER['KEYCLOAK_ISSUER_URL'] ?? '',
        $_SERVER['KEYCLOAK_CLIENT_ID'] ?? 'stream',
        $_SERVER['KEYCLOAK_CLIENT_SECRET'] ?? '',
        rtrim($_SERVER['WEBSITE_DOMAIN'] ?? '', '/') . '/auth/keycloak/callback',
        filter_var($_SERVER['KEYCLOAK_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN),
    );
});

$container->set(Mailer::class, function () {
    return new BrevoMailer(
        new \GuzzleHttp\Client(),
        $_SERVER['BREVO_API_KEY'] ?? '',
        $_SERVER['MAIL_FROM_EMAIL'] ?? 'contact@helloasso.com',
        $_SERVER['MAIL_FROM_NAME'] ?? 'HelloAsso',
    );
});

$container->set(Twig::class, function ($c): Twig {
    $twig = Twig::create(__DIR__ . '/../src/views', ['cache' => false]);
    $twig->addExtension(new IntlExtension());
    // Charge manifest
    $manifestPath = __DIR__ . '/dist/.vite/manifest.json';
    if (file_exists($manifestPath)) {
    $manifest = json_decode(file_get_contents($manifestPath), true);

    // Pour l'entrée "app"
    $appEntry = 'src/Assets/js/app.js';

    $appCss = $manifest[$appEntry]['css'][0] ?? null;
    $appJs  = $manifest[$appEntry]['file'] ?? null;
    $twig->getEnvironment()->addGlobal('appCss', $appCss);
    $twig->getEnvironment()->addGlobal('appJs', $appJs);

    // Tu peux passer TOUS les scripts dispos comme globals aussi, si besoin :
    $entries = [];
    foreach ($manifest as $entryPath => $entry) {
        if (!empty($entry['isEntry']) && !empty($entry['file'])) {
            $name = basename($entryPath, '.js');
            $entries[$name] = [
                'js'  => $entry['file'],
                'css' => $entry['css'][0] ?? null,
            ];
        }
    }
    $twig->getEnvironment()->addGlobal('viteEntries', $entries);

    }

    $twig->getEnvironment()->addGlobal('appVersion', $_SERVER['APP_VERSION'] ?? null);
    $twig->getEnvironment()->addGlobal('sessionUser', $_SESSION['user'] ?? null);
    $twig->getEnvironment()->addGlobal('keycloakEnabled', $c->get(KeycloakAuth::class)->isEnabled());
    foreach (App\Services\HelloAssoLinks::asTwigGlobals() as $name => $value) {
        $twig->getEnvironment()->addGlobal($name, $value);
    }

    return $twig;
});

$container->set(Messages::class, function () {
    return new Messages();
});

$app = AppFactory::createFromContainer($container);
$app->addRoutingMiddleware();
$app->addBodyParsingMiddleware();

if (!session_id())
    @session_start();

if ($_SERVER['LOGLEVEL'] == 'DEBUG') {
    // Active Whoops uniquement en dev
    $whoops = new \Whoops\Run;
    $whoops->pushHandler(new \Whoops\Handler\PrettyPageHandler);
    // Whoops transforme les dépréciations PHP en exceptions : on ignore celles des dépendances
    // (ex. librairies pas encore compatibles PHP 8.4+), mais on garde celles du code de l'app
    $whoops->silenceErrorsInPaths('~[/\\\\]vendor[/\\\\]~', E_DEPRECATED | E_USER_DEPRECATED);
    $whoops->register();
    $errorMiddleware = $app->addErrorMiddleware(true, true, true, $container->get(Logger::class));
} else {
    $errorMiddleware = $app->addErrorMiddleware(false, true, true, $container->get(Logger::class));
}

// Les erreurs HTTP du client (404, 405, 403...) ne sont pas loggées : bots, scanners, URL erronée.
// Seules les vraies pannes (5xx, exceptions non gérées) le sont, avec leur pile d'appels.
$errorMiddleware->setDefaultErrorHandler(
    new HttpErrorHandler($app->getCallableResolver(), $app->getResponseFactory(), $container->get(Logger::class))
);

// Un 404 renvoie en plus une réponse vide, sans page d'erreur
$errorMiddleware->setErrorHandler(
    \Slim\Exception\HttpNotFoundException::class,
    function (\Psr\Http\Message\ServerRequestInterface $request, \Throwable $exception, bool $displayErrorDetails) use ($app) {
        $response = $app->getResponseFactory()->createResponse();
        return $response->withStatus(404);
    },
    true // handleSubclasses
);

// Ancien(s) domaine(s) (LEGACY_DOMAINS, ex. twitch.helloasso.tech) redirigé(s) vers WEBSITE_DOMAIN.
// Ajouté en dernier : c'est donc le premier middleware exécuté, avant le routage.
$app->add(LegacyDomainRedirectMiddleware::fromEnv($_SERVER['LEGACY_DOMAINS'] ?? null, $_SERVER['WEBSITE_DOMAIN'] ?? null));

$app->get('/',[HomeController::class, 'index'])->setName('app_index');
$app->get('/register', [HomeController::class, 'register'])->setName('app_register');
$app->get('/forgot_password', [HomeController::class, 'forgotPassword'])->setName('app_forgot_password');
$app->get('/reset_password/{token}', [HomeController::class, 'resetPassword'])->setName('app_reset_password');

$app->get('/auth/keycloak', [KeycloakLoginController::class, 'start'])->setName('app_keycloak_start');
$app->get('/auth/keycloak/callback', [KeycloakLoginController::class, 'callback'])->setName('app_keycloak_callback');

$app->post('/login', [LoginController::class, 'login'])->setName('app_login');
$app->post('/register', [LoginController::class, 'register'])->setName('app_register_post');
$app->get('/verify-email/{token}', [LoginController::class, 'verifyEmail'])->setName('app_verify_email');
$app->get('/logout', [LoginController::class, 'logout'])->add(AuthMiddleware::class)->setName('app_logout');
$app->post('/forgot_password', [LoginController::class, 'forgotPassword'])->setName('app_forgot_password_post');
$app->post('/reset_password', [LoginController::class, 'resetPassword'])->setName('app_reset_password_post');
$app->get('/redirect_auth_page', [LoginController::class, 'redirectAuthPage'])->setName('app_redirect_auth_page');
$app->get('/validate_auth_page', [LoginController::class, 'validateAuthPage'])->setName('app_validate_auth_page');

$app->get('/admin', [AdminController::class, 'index'])->add(AuthMiddleware::class)->setName('app_admin_index');
$app->post('/admin/user', [AdminController::class, 'newUser'])->add(AuthAdminMiddleware::class)->setName('app_user_new');
$app->post('/admin/user/{id}/delete', [AdminController::class, 'deleteUser'])->add(AuthAdminMiddleware::class)->setName('app_user_delete');
$app->post('/admin/event', [AdminController::class, 'newEvent'])->add(AuthMiddleware::class)->setName('app_event_new');
$app->post('/admin/event/{id}/delete', [AdminController::class, 'deleteEvent'])->add(AuthMiddleware::class)->setName('app_event_delete');
$app->get('/admin/event/{id}/edit', [AdminController::class, 'editEvent'])->add(AuthMiddleware::class)->setName('app_event_edit');
$app->post('/admin/event/{id}/edit', [AdminController::class, 'editEventPost'])->add(AuthMiddleware::class)->setName('app_event_edit_post');
$app->post('/admin/stream', [AdminController::class, 'newStream'])->add(AuthMiddleware::class)->setName('app_stream_new');
$app->get('/admin/stream/init-auth', [AdminController::class, 'initStreamAuth'])->add(AuthMiddleware::class)->setName('app_stream_init_auth');
$app->get('/admin/stream/auth-callback', [AdminController::class, 'streamAuthCallback'])->add(AuthMiddleware::class)->setName('app_stream_auth_callback');
$app->post('/admin/stream/{id}/delete', [AdminController::class, 'deleteStream'])->add(AuthMiddleware::class)->setName('app_stream_delete');
$app->get('/admin/stream/{id}/edit', [AdminController::class, 'editStream'])->add(AuthMiddleware::class)->setName('app_stream_edit');
$app->post('/admin/stream/{id}/edit', [AdminController::class, 'editStreamPost'])->add(AuthMiddleware::class)->setName('app_stream_edit_post');
$app->get('/admin/stream/{id}/live', [AdminController::class, 'liveView'])->add(AuthMiddleware::class)->setName('app_stream_live');
$app->post('/admin/stream/{id}/live/start', [AdminController::class, 'startLive'])->add(AuthMiddleware::class)->setName('app_stream_live_start');
$app->post('/admin/stream/{id}/live/stop', [AdminController::class, 'stopLive'])->add(AuthMiddleware::class)->setName('app_stream_live_stop');
$app->get('/admin/stream/{id}/live/fetch', [AdminController::class, 'liveFetch'])->add(AuthMiddleware::class)->setName('app_stream_live_fetch');
$app->get('/admin/stream/{id}/live/history', [AdminController::class, 'liveHistory'])->add(AuthMiddleware::class)->setName('app_stream_live_history');

$app->post('/api/stream', [ApiController::class, 'new'])->add(new AuthApiMiddleware())->setName('app_api_stream_new');

$app->get('/widget-stream-alert/{id}', [WidgetController::class, 'widgetAlert'])->setName('app_stream_widget_alert');
$app->get('/widget-stream-alert/{id}/fetch', [WidgetController::class, 'widgetAlertFetch'])->setName('app_stream_widget_alert_fetch');
$app->get('/widget-stream-donation/{id}', [WidgetController::class, 'widgetDonation'])->setName('app_stream_widget_donation');
$app->get('/widget-stream-donation/{id}/fetch', [WidgetController::class, 'widgetDonationFetch'])->setName('app_stream_widget_donation_fetch');
$app->get('/widget-event/{id}', [WidgetController::class, 'widgetEventDonation'])->setName('app_event_widget_donation');
$app->get('/widget-event/{id}/fetch', [WidgetController::class, 'widgetEventDonationFetch'])->setName('app_event_widget_donation_fetch');
$app->get('/widget-stream-card/{id}', [WidgetController::class, 'widgetStreamCard'])->setName('app_stream_widget_card');
$app->get('/widget-stream-card/{id}/fetch', [WidgetController::class, 'widgetStreamCardFetch'])->setName('app_stream_widget_card_fetch');
$app->get('/widget-event-card/{id}', [WidgetController::class, 'widgetEventCard'])->setName('app_event_widget_card');
$app->get('/widget-event-card/{id}/fetch', [WidgetController::class, 'widgetEventCardFetch'])->setName('app_event_widget_card_fetch');

$app->post('/widget-stream/{id}/simulate', [WidgetController::class, 'simulateStreamDonation'])->add(AuthMiddleware::class)->setName('app_stream_simulate_donation');
$app->post('/widget-event/{id}/simulate', [WidgetController::class, 'simulateEventDonation'])->add(AuthMiddleware::class)->setName('app_event_simulate_donation');

$app->run();
