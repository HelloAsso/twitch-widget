<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Controllers\WidgetController;
use App\Models\Event;
use App\Models\Stream;
use App\Models\User;
use App\Models\WidgetAlert;
use App\Models\WidgetCard;
use App\Models\WidgetDonation;
use App\Repositories\EventRepository;
use App\Repositories\FileManager;
use App\Repositories\GoalRepository;
use App\Repositories\StreamDonationHistoryRepository;
use App\Repositories\StreamRepository;
use App\Repositories\WidgetRepository;
use App\Services\ApiWrapper;
use Exception;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

/**
 * Tests d'affichage des widgets (alert et donation) et de leurs endpoints JSON.
 */
class WidgetControllerTest extends TestCase
{
    private Twig&MockObject $view;
    private ApiWrapper&MockObject $apiWrapper;
    private FileManager&MockObject $fileManager;
    private EventRepository&MockObject $eventRepository;
    private StreamRepository&MockObject $streamRepository;
    private WidgetRepository&MockObject $widgetRepository;
    private GoalRepository&MockObject $goalRepository;
    private StreamDonationHistoryRepository&MockObject $donationHistoryRepository;
    private TestHandler $logHandler;
    private Logger $logger;
    private WidgetController $controller;

    protected function setUp(): void
    {
        $this->view = $this->createMock(Twig::class);
        $this->apiWrapper = $this->createMock(ApiWrapper::class);
        $this->fileManager = $this->createMock(FileManager::class);
        $this->eventRepository = $this->createMock(EventRepository::class);
        $this->streamRepository = $this->createMock(StreamRepository::class);
        $this->widgetRepository = $this->createMock(WidgetRepository::class);
        $this->goalRepository = $this->createMock(GoalRepository::class);
        $this->donationHistoryRepository = $this->createMock(StreamDonationHistoryRepository::class);
        // Vrai logger avec un handler qui garde les enregistrements, pour vérifier ce qui est loggé
        $this->logHandler = new TestHandler();
        $this->logger = new Logger('test', [$this->logHandler]);

        $this->goalRepository->method('selectAmountsByStreamGuid')->willReturn([1000]);
        $this->goalRepository->method('selectAmountsByEventGuid')->willReturn([1000]);

        $this->controller = new WidgetController(
            $this->view,
            $this->apiWrapper,
            $this->fileManager,
            $this->eventRepository,
            $this->streamRepository,
            $this->widgetRepository,
            $this->goalRepository,
            $this->donationHistoryRepository,
            $this->logger,
        );
    }

    // =====================================================================
    // Widget Alert — rendu (affichage)
    // =====================================================================

    public function testWidgetAlertRendersWithoutError(): void
    {
        $streamGuid = 'alert-stream-guid';
        $stream = $this->buildStream($streamGuid);
        $alertWidget = $this->buildAlertWidget($streamGuid);

        $this->widgetRepository->method('selectAlertWidgetByGuid')->willReturn($alertWidget);
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectAlertWidgetCacheData')->willReturn(null);
        $this->apiWrapper->method('getAllOrders')->willReturn([
            'amount' => 150,
            'donations' => [],
            'continuation_token' => 'token123',
        ]);
        $this->fileManager->method('getPictureUrl')->willReturn('https://cdn.example.com/img.png');
        $this->fileManager->method('getSoundUrl')->willReturn('https://cdn.example.com/sound.mp3');

        $capturedTemplate = null;
        $capturedData = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate, &$capturedData) {
                    $capturedTemplate = $template;
                    $capturedData = $data;
                    $response->getBody()->write('<html>alert widget</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-alert/{$streamGuid}");
        $result = $this->controller->widgetAlert($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $this->assertEquals('widget/alert.html.twig', $capturedTemplate);
        $this->assertArrayHasKey('alertBoxWidget', $capturedData);
        $this->assertArrayHasKey('alertBoxWidgetPictureUrl', $capturedData);
        $this->assertArrayHasKey('alertBoxWidgetSoundUrl', $capturedData);
    }

    public function testWidgetAlertRendersErrorWhenNoIdProvided(): void
    {
        $capturedTemplate = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate) {
                    $capturedTemplate = $template;
                    $response->getBody()->write('<html>error</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/');
        $this->controller->widgetAlert($request, new Response(), ['id' => '']);

        $this->assertEquals('widget/error.html.twig', $capturedTemplate);
    }

    public function testUnknownWidgetIsLoggedAsWarningNotError(): void
    {
        $this->widgetRepository->method('selectAlertWidgetByGuid')->willReturn(null);
        $this->view->method('render')->willReturnArgument(0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/unknown');
        $this->controller->widgetAlert($request, new Response(), ['id' => 'unknown-guid']);

        $this->assertTrue($this->logHandler->hasWarning('Widget introuvable'));
        $this->assertFalse($this->logHandler->hasErrorRecords());
    }

    public function testMissingWidgetIdIsLoggedAsWarningNotError(): void
    {
        $this->view->method('render')->willReturnArgument(0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation/');
        $this->controller->widgetDonation($request, new Response(), ['id' => '']);

        $this->assertTrue($this->logHandler->hasWarning('Widget introuvable'));
        $this->assertFalse($this->logHandler->hasErrorRecords());
    }

    public function testUnknownStreamBehindAnExistingWidgetIsLoggedAsWarning(): void
    {
        $this->widgetRepository->method('selectAlertWidgetByGuid')->willReturn($this->buildAlertWidget('g'));
        $this->streamRepository->method('selectByGuid')->willReturn(null);
        $this->view->method('render')->willReturnArgument(0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/g');
        $this->controller->widgetAlert($request, new Response(), ['id' => 'g']);

        $this->assertTrue($this->logHandler->hasWarning('Widget introuvable'));
        $this->assertFalse($this->logHandler->hasErrorRecords());
    }

    public function testRealRenderFailureIsStillLoggedAsError(): void
    {
        $this->widgetRepository->method('selectAlertWidgetByGuid')
            ->willThrowException(new \RuntimeException('base de données injoignable'));
        $this->view->method('render')->willReturnArgument(0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/g');
        $this->controller->widgetAlert($request, new Response(), ['id' => 'g']);

        $this->assertTrue($this->logHandler->hasError('Échec du rendu du widget'));
        $record = $this->logHandler->getRecords()[0];
        $this->assertInstanceOf(\RuntimeException::class, $record->context['exception']);
    }

    public function testWidgetAlertRendersErrorWhenWidgetNotFound(): void
    {
        $this->widgetRepository->method('selectAlertWidgetByGuid')->willReturn(null);

        $capturedTemplate = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate) {
                    $capturedTemplate = $template;
                    $response->getBody()->write('<html>error</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/unknown');
        $this->controller->widgetAlert($request, new Response(), ['id' => 'unknown-guid']);

        $this->assertEquals('widget/error.html.twig', $capturedTemplate);
    }

    public function testWidgetAlertRendersErrorWhenStreamNotFound(): void
    {
        $this->widgetRepository->method('selectAlertWidgetByGuid')->willReturn($this->buildAlertWidget('g'));
        $this->streamRepository->method('selectByGuid')->willReturn(null);

        $capturedTemplate = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate) {
                    $capturedTemplate = $template;
                    $response->getBody()->write('<html>error</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/g');
        $this->controller->widgetAlert($request, new Response(), ['id' => 'g']);

        $this->assertEquals('widget/error.html.twig', $capturedTemplate);
    }

    // =====================================================================
    // Widget Alert — endpoint JSON (fetch)
    // =====================================================================

    public function testWidgetAlertFetchReturnsJsonOnSuccess(): void
    {
        $streamGuid = 'fetch-stream-guid';
        $stream = $this->buildStream($streamGuid);
        $ordersResult = [
            'amount' => 0,
            'donations' => [['pseudo' => 'Alice', 'message' => 'Bravo!', 'amount' => 500]],
            'continuation_token' => 'newToken123',
        ];

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectAlertWidgetCacheData')->willReturn(['continuation_token' => '']);
        $this->apiWrapper->method('getAllOrders')->willReturn($ordersResult);
        $this->widgetRepository->method('updateAlertWidgetCacheData');

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-alert/{$streamGuid}/fetch");
        $result = $this->controller->widgetAlertFetch($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $this->assertStringContainsString('application/json', $result->getHeaderLine('Content-Type'));

        $body = json_decode((string) $result->getBody(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('donations', $body);
    }

    public function testWidgetAlertFetchReturns400WhenIdMissing(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert//fetch');
        $result = $this->controller->widgetAlertFetch($request, new Response(), ['id' => '']);

        $this->assertEquals(400, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body);
    }

    public function testWidgetAlertFetchReturns404WhenStreamNotFound(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn(null);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/ghost/fetch');
        $result = $this->controller->widgetAlertFetch($request, new Response(), ['id' => 'ghost-guid']);

        $this->assertEquals(404, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body);
    }

    public function testWidgetAlertFetchReturns500OnApiException(): void
    {
        $stream = $this->buildStream('error-stream');
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectAlertWidgetCacheData')->willReturn(null);
        $this->apiWrapper->method('getAllOrders')->willThrowException(new Exception('API error'));

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/error-stream/fetch');
        $result = $this->controller->widgetAlertFetch($request, new Response(), ['id' => 'error-stream']);

        $this->assertEquals(500, $result->getStatusCode());
        $this->assertTrue($this->logHandler->hasError('Erreur lors du fetch du widget'));
        $record = $this->logHandler->getRecords()[0];
        $this->assertSame('stream_alert', $record->context['widget']);
        $this->assertSame('error-stream', $record->context['stream_id']);
        $this->assertSame(500, $record->context['http_status']);
        $this->assertInstanceOf(Exception::class, $record->context['exception']);
    }

    public function testWidgetAlertFetchLogsExpiredTokenAsWarningOnly(): void
    {
        $stream = $this->buildStream('expired-stream');
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectAlertWidgetCacheData')->willReturn(null);
        $this->apiWrapper->method('getAllOrders')->willThrowException(new Exception('Token expiré', 401));

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/expired-stream/fetch');
        $result = $this->controller->widgetAlertFetch($request, new Response(), ['id' => 'expired-stream']);

        $this->assertEquals(401, $result->getStatusCode());
        // Un token expiré fait boucler OBS sur cette route : un avertissement, pas une erreur
        $this->assertTrue($this->logHandler->hasWarning('Erreur lors du fetch du widget'));
        $this->assertFalse($this->logHandler->hasErrorRecords());
    }

    public function testWidgetAlertFetchInRealModeIgnoresTestAlertCursor(): void
    {
        $streamGuid = 'real-mode-cursor-guid';
        $stream = $this->buildStream($streamGuid);
        $ordersResult = [
            'amount' => 0,
            'donations' => [['pseudo' => 'Alice', 'message' => 'Bravo!', 'amount' => 500]],
            'continuation_token' => 'newToken123',
        ];

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectAlertWidgetCacheData')->willReturn(['continuation_token' => 'oldToken']);
        $this->apiWrapper->expects($this->once())->method('getAllOrders')->willReturn($ordersResult);
        $this->widgetRepository->expects($this->never())->method('selectTestAlertDonations');
        $this->widgetRepository->expects($this->never())->method('selectLastTestAlertDonationId');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', "/widget-stream-alert/{$streamGuid}/fetch")
            ->withQueryParams(['after' => '12']);
        $result = $this->controller->widgetAlertFetch($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $this->assertSame($ordersResult, json_decode((string) $result->getBody(), true));
    }

    // =====================================================================
    // Widget Alert — mode test : dons simulés
    // =====================================================================

    public function testWidgetAlertFetchInTestModeWithoutCursorReturnsCurrentCursorOnly(): void
    {
        $streamGuid = 'test-alert-guid';
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->widgetRepository->expects($this->once())
            ->method('selectLastTestAlertDonationId')
            ->with($streamGuid)
            ->willReturn(42);
        // Les dons simulés avant l'ouverture du widget ne sont pas rejoués
        $this->widgetRepository->expects($this->never())->method('selectTestAlertDonations');
        $this->apiWrapper->expects($this->never())->method('getAllOrders');

        $result = $this->fetchAlerts($streamGuid);

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame([], $body['donations']);
        $this->assertSame(42, $body['cursor']);
    }

    public function testWidgetAlertFetchInTestModeReturnsSimulatedDonationsAfterCursor(): void
    {
        $streamGuid = 'test-alert-guid';
        $donations = [
            ['id' => 43, 'pseudo' => 'Alice', 'message' => 'Bravo !', 'amount' => 1000],
            ['id' => 47, 'pseudo' => 'Bob', 'message' => '', 'amount' => 250],
        ];

        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->widgetRepository->expects($this->once())
            ->method('selectTestAlertDonations')
            ->with($streamGuid, 42, 120)
            ->willReturn($donations);
        $this->apiWrapper->expects($this->never())->method('getAllOrders');

        $result = $this->fetchAlerts($streamGuid, '42');

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame($donations, $body['donations']);
        $this->assertSame(47, $body['cursor']);
    }

    public function testWidgetAlertFetchInTestModeKeepsCursorWhenNoNewDonation(): void
    {
        $streamGuid = 'test-alert-guid';
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->widgetRepository->method('selectTestAlertDonations')->willReturn([]);

        $body = json_decode((string) $this->fetchAlerts($streamGuid, '47')->getBody(), true);

        $this->assertSame([], $body['donations']);
        $this->assertSame(47, $body['cursor']);
    }

    public function testWidgetAlertFetchInTestModeTreatsInvalidCursorAsMissing(): void
    {
        $streamGuid = 'test-alert-guid';
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->widgetRepository->expects($this->exactly(2))->method('selectLastTestAlertDonationId')->willReturn(5);
        $this->widgetRepository->expects($this->never())->method('selectTestAlertDonations');

        foreach (['abc', '-3'] as $after) {
            $body = json_decode((string) $this->fetchAlerts($streamGuid, $after)->getBody(), true);
            $this->assertSame([], $body['donations']);
            $this->assertSame(5, $body['cursor']);
        }
    }

    public function testWidgetAlertFetchInTestModeReturnsNoDonationWhenStorageFails(): void
    {
        $streamGuid = 'test-alert-guid';
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->widgetRepository->method('selectTestAlertDonations')
            ->willThrowException(new \PDOException('Table widget_alert_test_donation doesn\'t exist'));

        $result = $this->fetchAlerts($streamGuid, '7');

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame([], $body['donations']);
        $this->assertSame(7, $body['cursor']);
        $this->assertTrue($this->logHandler->hasWarning('Dons simulés indisponibles pour le widget d\'alerte'));
        $this->assertFalse($this->logHandler->hasErrorRecords());
    }

    /**
     * Deux widgets ouverts (ex. onglet du navigateur + source OBS) : chacun affiche une fois chaque don simulé.
     */
    public function testSimulatedDonationIsShownOnceByEachOpenAlertWidget(): void
    {
        $streamGuid = 'test-alert-guid';
        $stream = $this->buildTestModeStream($streamGuid);
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($stream);
        $this->useInMemoryTestAlertDonations();

        // Les deux widgets s'ouvrent : premier fetch sans curseur
        $obsCursor = $this->fetchAlertsBody($streamGuid)['cursor'];
        $tabCursor = $this->fetchAlertsBody($streamGuid)['cursor'];

        $this->simulateDonation($streamGuid, ['pseudo' => 'Alice', 'amount' => 1500, 'message' => 'Allez !']);

        $obs = $this->fetchAlertsBody($streamGuid, (string) $obsCursor);
        $tab = $this->fetchAlertsBody($streamGuid, (string) $tabCursor);
        $expected = [['id' => 1, 'pseudo' => 'Alice', 'message' => 'Allez !', 'amount' => 1500]];
        $this->assertSame($expected, $obs['donations']);
        $this->assertSame($expected, $tab['donations']);

        // Fetch suivant : rien à rejouer
        $this->assertSame([], $this->fetchAlertsBody($streamGuid, (string) $obs['cursor'])['donations']);
        $this->assertSame([], $this->fetchAlertsBody($streamGuid, (string) $tab['cursor'])['donations']);

        // Un widget ouvert après coup ne rejoue pas le don déjà simulé
        $lateCursor = $this->fetchAlertsBody($streamGuid)['cursor'];
        $this->assertSame([], $this->fetchAlertsBody($streamGuid, (string) $lateCursor)['donations']);
    }

    // =====================================================================
    // Simulation d'un don (stream)
    // =====================================================================

    public function testSimulateStreamDonationUpdatesTestAmountAndQueuesAlert(): void
    {
        $streamGuid = 'simulate-guid';
        $stream = $this->buildTestModeStream($streamGuid);
        $stream->test_amount = 500;

        $this->streamRepository->expects($this->once())
            ->method('selectByUserAndGuid')
            ->with($this->isInstanceOf(User::class), $streamGuid)
            ->willReturn($stream);
        $this->streamRepository->expects($this->once())
            ->method('update')
            ->with($stream, ['test_amount' => 1500]);
        $this->widgetRepository->expects($this->once())
            ->method('insertTestAlertDonation')
            ->with($streamGuid, 'Alice', 'Bravo !', 1000)
            ->willReturn(1);

        $result = $this->simulateDonation($streamGuid, ['pseudo' => 'Alice', 'amount' => 1000, 'message' => 'Bravo !']);

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame(1500, $body['amount']);
        $this->assertSame(['pseudo' => 'Alice', 'message' => 'Bravo !', 'amount' => 1000], $body['donation']);
        $this->assertTrue($body['alertQueued']);
    }

    public function testSimulateStreamDonationAcceptsJsonBody(): void
    {
        $streamGuid = 'simulate-json-guid';
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->widgetRepository->expects($this->once())
            ->method('insertTestAlertDonation')
            ->with($streamGuid, 'Zoé', 'Coucou', 700);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', "/widget-stream/{$streamGuid}/simulate")
            ->withAttribute('user', $this->buildUser());
        $request->getBody()->write(json_encode(['pseudo' => 'Zoé', 'amount' => 700, 'message' => 'Coucou']));
        $result = $this->controller->simulateStreamDonation($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
    }

    public function testSimulateStreamDonationUsesDefaultsAndTruncatesTexts(): void
    {
        $streamGuid = 'simulate-defaults-guid';
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $calls = [];
        $this->widgetRepository->method('insertTestAlertDonation')
            ->willReturnCallback(function (string $guid, string $pseudo, string $message, int $amount) use (&$calls) {
                $calls[] = [$pseudo, $message, $amount];
                return count($calls);
            });

        $this->simulateDonation($streamGuid, []);
        $this->simulateDonation($streamGuid, [
            'pseudo' => '  ' . str_repeat('é', 300),
            'message' => str_repeat('a', 300),
            'amount' => 100,
        ]);

        $this->assertSame([
            ['Testeur', 'Don de test', 1000],
            [str_repeat('é', 255), str_repeat('a', 255), 100],
        ], $calls);
    }

    public function testSimulateStreamDonationStillUpdatesAmountWhenAlertCannotBeQueued(): void
    {
        $streamGuid = 'simulate-no-table-guid';
        $stream = $this->buildTestModeStream($streamGuid);

        $this->streamRepository->method('selectByUserAndGuid')->willReturn($stream);
        $this->streamRepository->expects($this->once())->method('update')->with($stream, ['test_amount' => 1000]);
        $this->widgetRepository->method('insertTestAlertDonation')
            ->willThrowException(new \PDOException('Table widget_alert_test_donation doesn\'t exist'));

        $result = $this->simulateDonation($streamGuid, ['pseudo' => 'Alice', 'amount' => 1000]);

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame(1000, $body['amount']);
        $this->assertFalse($body['alertQueued']);
        $this->assertTrue($this->logHandler->hasError('Alerte simulée non enregistrée'));
        $this->assertSame($streamGuid, $this->logHandler->getRecords()[0]->context['stream_guid']);
    }

    public function testSimulateStreamDonationRejectsStreamNotInTestMode(): void
    {
        $streamGuid = 'simulate-real-guid';
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($this->buildStream($streamGuid));
        $this->streamRepository->expects($this->never())->method('update');
        $this->widgetRepository->expects($this->never())->method('insertTestAlertDonation');

        $result = $this->simulateDonation($streamGuid, ['pseudo' => 'Alice', 'amount' => 1000]);

        $this->assertEquals(400, $result->getStatusCode());
    }

    public function testSimulateStreamDonationRejectsNonPositiveAmount(): void
    {
        $streamGuid = 'simulate-zero-guid';
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->streamRepository->expects($this->never())->method('update');
        $this->widgetRepository->expects($this->never())->method('insertTestAlertDonation');

        foreach ([0, -500] as $amount) {
            $result = $this->simulateDonation($streamGuid, ['pseudo' => 'Alice', 'amount' => $amount]);
            $this->assertEquals(400, $result->getStatusCode());
        }
    }

    public function testSimulateStreamDonationReturns404WhenStreamNotFound(): void
    {
        $this->streamRepository->method('selectByUserAndGuid')->willReturn(null);
        $this->widgetRepository->expects($this->never())->method('insertTestAlertDonation');

        $result = $this->simulateDonation('ghost-guid', ['pseudo' => 'Alice', 'amount' => 1000]);

        $this->assertEquals(404, $result->getStatusCode());
    }

    public function testSimulateStreamDonationIsRefusedToUserWithoutRightOnStream(): void
    {
        $streamGuid = 'someone-else-guid';
        // Le stream existe et est en mode test, mais l'utilisateur connecté n'en est pas admin
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->streamRepository->method('selectByUserAndGuid')->willReturn(null);
        $this->streamRepository->expects($this->never())->method('update');
        $this->widgetRepository->expects($this->never())->method('insertTestAlertDonation');

        $result = $this->simulateDonation($streamGuid, ['pseudo' => 'Intrus', 'amount' => 1000, 'message' => 'Coucou']);

        $this->assertEquals(404, $result->getStatusCode());
    }

    public function testSimulateStreamDonationIsRefusedWithoutUser(): void
    {
        $streamGuid = 'no-user-guid';
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildTestModeStream($streamGuid));
        $this->streamRepository->expects($this->never())->method('selectByUserAndGuid');
        $this->widgetRepository->expects($this->never())->method('insertTestAlertDonation');

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', "/widget-stream/{$streamGuid}/simulate")
            ->withParsedBody(['pseudo' => 'Alice', 'amount' => 1000]);
        $result = $this->controller->simulateStreamDonation($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(404, $result->getStatusCode());
    }

    public function testSimulateEventDonationIsRefusedToUserWithoutRightOnEvent(): void
    {
        $event = new Event();
        $event->guid = 'someone-else-event';
        $event->is_test_mode = 1;
        $this->eventRepository->method('selectByGuid')->willReturn($event);
        $this->eventRepository->method('selectByUserAndGuid')->willReturn(null);
        $this->eventRepository->expects($this->never())->method('update');

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/widget-event/someone-else-event/simulate')
            ->withAttribute('user', new User())
            ->withParsedBody(['amount' => 1000]);
        $result = $this->controller->simulateEventDonation($request, new Response(), ['id' => 'someone-else-event']);

        $this->assertEquals(404, $result->getStatusCode());
    }

    // =====================================================================
    // Stream non autorisé par l'association : aucun don affiché
    // =====================================================================

    #[\PHPUnit\Framework\Attributes\TestWith(['widgetAlertFetch'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['widgetDonationFetch'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['widgetStreamCardFetch'])]
    public function testFetchDoesNotCallTheApiWhenStreamIsNotAuthorized(string $action): void
    {
        $stream = $this->buildStream('pending-guid');
        $stream->is_authorized = 0;
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('isCacheFresh')->willReturn(false);
        $this->apiWrapper->expects($this->never())->method('getAllOrders');
        $this->apiWrapper->expects($this->never())->method('getAllPaymentsAmount');

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/fetch');
        $result = $this->controller->$action($request, new Response(), ['id' => 'pending-guid']);

        $this->assertGreaterThanOrEqual(400, $result->getStatusCode());
        $this->assertStringNotContainsString('"donations"', (string) $result->getBody());
    }

    public function testAlertWidgetRenderDoesNotCallTheApiWhenStreamIsNotAuthorized(): void
    {
        $stream = $this->buildStream('pending-guid');
        $stream->is_authorized = 0;
        $widget = new WidgetAlert();
        $this->widgetRepository->method('selectAlertWidgetByGuid')->willReturn($widget);
        $this->widgetRepository->method('isCacheFresh')->willReturn(false);
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->apiWrapper->expects($this->never())->method('getAllOrders');
        $this->view->method('render')->willReturnArgument(0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-alert/pending-guid');
        $this->controller->widgetAlert($request, new Response(), ['id' => 'pending-guid']);
    }

    public function testEventTotalSkipsStreamsThatAreNotAuthorized(): void
    {
        $event = new Event();
        $event->id = 7;
        $event->guid = 'event-guid';
        $authorized = $this->buildStream('ok-guid');
        $authorized->form_slug = 'form-ok';
        $pending = $this->buildStream('pending-guid');
        $pending->is_authorized = 0;

        $this->eventRepository->method('selectByGuid')->willReturn($event);
        $this->streamRepository->method('selectListByEvent')->willReturn([$pending, $authorized]);
        $this->widgetRepository->method('isCacheFresh')->willReturn(false);
        $this->goalRepository->method('selectAmountsByEventGuid')->willReturn([]);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'form-ok')
            ->willReturn(['amount' => 5000, 'continuation_token' => null]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-event/event-guid/fetch');
        $result = $this->controller->widgetEventDonationFetch($request, new Response(), ['id' => 'event-guid']);

        $this->assertSame(5000, json_decode((string) $result->getBody(), true)['amount']);
    }

    // =====================================================================
    // Widget Donation (stream) — rendu (affichage)
    // =====================================================================

    public function testWidgetDonationRendersWithoutError(): void
    {
        $streamGuid = 'donation-stream-guid';
        $stream = $this->buildStream($streamGuid);
        $donationWidget = $this->buildDonationWidget($streamGuid, null);

        $this->widgetRepository->method('selectDonationWidgetByGuid')->willReturn($donationWidget);
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')->willReturn(null);
        $this->apiWrapper->method('getAllPaymentsAmount')->willReturn([
            'amount' => 3000,
            'continuation_token' => null,
        ]);

        $capturedTemplate = null;
        $capturedData = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate, &$capturedData) {
                    $capturedTemplate = $template;
                    $capturedData = $data;
                    $response->getBody()->write('<html>donation widget</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}");
        $result = $this->controller->widgetDonation($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $this->assertEquals('widget/donation.html.twig', $capturedTemplate);
        $this->assertEquals(3000, $capturedData['currentAmount']);
        $this->assertArrayHasKey('donationGoalWidget', $capturedData);
    }

    public function testWidgetDonationRendersErrorWhenNoIdProvided(): void
    {
        $capturedTemplate = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate) {
                    $capturedTemplate = $template;
                    $response->getBody()->write('<html>error</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation/');
        $this->controller->widgetDonation($request, new Response(), ['id' => '']);

        $this->assertEquals('widget/error.html.twig', $capturedTemplate);
    }

    public function testWidgetDonationRendersErrorWhenWidgetNotFound(): void
    {
        $this->widgetRepository->method('selectDonationWidgetByGuid')->willReturn(null);

        $capturedTemplate = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate) {
                    $capturedTemplate = $template;
                    $response->getBody()->write('<html>error</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation/x');
        $this->controller->widgetDonation($request, new Response(), ['id' => 'x']);

        $this->assertEquals('widget/error.html.twig', $capturedTemplate);
    }

    // =====================================================================
    // Widget Donation (stream) — endpoint JSON (fetch)
    // =====================================================================

    public function testWidgetDonationFetchReturnsJsonOnSuccess(): void
    {
        $streamGuid = 'fetch-donation-guid';
        $stream = $this->buildStream($streamGuid);

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')
            ->willReturn(['amount' => 1000, 'payments_continuation_token' => 'prev_token']);
        $this->apiWrapper->method('getAllPaymentsAmount')->willReturn([
            'amount' => 1500,
            'continuation_token' => 'new_token',
        ]);
        $this->widgetRepository->method('updateStreamDonationWidgetCacheData');

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}/fetch");
        $result = $this->controller->widgetDonationFetch($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $this->assertStringContainsString('application/json', $result->getHeaderLine('Content-Type'));

        $body = json_decode((string) $result->getBody(), true);
        $this->assertEquals(1500, $body['amount']);
    }

    public function testWidgetDonationFetchPassesStartDateToApi(): void
    {
        $streamGuid = 'start-date-guid';
        $stream = $this->buildStream($streamGuid);
        $stream->start_date = '2026-10-21 20:00:00';

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')->willReturn(null);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with(
                'test-org',
                'test-form',
                0,
                null,
                'Donation',
                $this->callback(fn($from) => $from instanceof \DateTimeImmutable
                    && $from->format('Y-m-d H:i:s T') === '2026-10-21 20:00:00 CEST')
            )
            ->willReturn(['amount' => 500, 'continuation_token' => 'tk']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}/fetch");
        $result = $this->controller->widgetDonationFetch($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
    }

    public function testWidgetDonationFetchWithoutStartDateTakesAllPayments(): void
    {
        $streamGuid = 'no-start-date-guid';
        $stream = $this->buildStream($streamGuid);

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')->willReturn(null);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'test-form', 0, null, 'Donation', null)
            ->willReturn(['amount' => 500, 'continuation_token' => 'tk']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}/fetch");
        $result = $this->controller->widgetDonationFetch($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
    }

    public function testWidgetDonationFetchReturns400WhenIdMissing(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation//fetch');
        $result = $this->controller->widgetDonationFetch($request, new Response(), ['id' => '']);

        $this->assertEquals(400, $result->getStatusCode());
    }

    public function testWidgetDonationFetchReturns404WhenStreamNotFound(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn(null);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation/ghost/fetch');
        $result = $this->controller->widgetDonationFetch($request, new Response(), ['id' => 'ghost-guid']);

        $this->assertEquals(404, $result->getStatusCode());
    }

    public function testWidgetDonationFetchUpdatesCacheWhenAmountChanged(): void
    {
        $streamGuid = 'cache-update-guid';
        $stream = $this->buildStream($streamGuid);

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')
            ->willReturn(['amount' => 500, 'payments_continuation_token' => null]);
        $this->apiWrapper->method('getAllPaymentsAmount')->willReturn([
            'amount' => 800,
            'continuation_token' => 'ct_new',
        ]);

        // Vérifie que le cache est mis à jour
        $this->widgetRepository->expects($this->once())
            ->method('updateStreamDonationWidgetCacheData')
            ->with($streamGuid, ['amount' => 800, 'payments_continuation_token' => 'ct_new']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}/fetch");
        $this->controller->widgetDonationFetch($request, new Response(), ['id' => $streamGuid]);
    }

    public function testWidgetDonationFetchResumesFromPaymentsContinuationToken(): void
    {
        $streamGuid = 'resume-payments-guid';
        $stream = $this->buildStream($streamGuid);

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')
            ->willReturn(['amount' => 1000, 'payments_continuation_token' => 'prev_token']);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'test-form', 1000, 'prev_token', 'Donation', null)
            ->willReturn(['amount' => 1500, 'continuation_token' => 'new_token']);
        $this->apiWrapper->expects($this->never())->method('getAllOrders');

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}/fetch");
        $this->controller->widgetDonationFetch($request, new Response(), ['id' => $streamGuid]);
    }

    public function testWidgetDonationFetchRestartsAmountFromZeroWhenCacheComesFromOrders(): void
    {
        $streamGuid = 'legacy-cache-guid';
        $stream = $this->buildStream($streamGuid);

        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        // Cache d'avant le passage aux paiements : montant des commandes, jeton de continuation des commandes
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')
            ->willReturn(['amount' => 17168797, 'continuation_token' => 'orders_token']);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'test-form', 0, null, 'Donation', null)
            ->willReturn(['amount' => 17934097, 'continuation_token' => 'payments_token']);

        $this->widgetRepository->expects($this->once())
            ->method('updateStreamDonationWidgetCacheData')
            ->with($streamGuid, ['amount' => 17934097, 'payments_continuation_token' => 'payments_token']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-donation/{$streamGuid}/fetch");
        $result = $this->controller->widgetDonationFetch($request, new Response(), ['id' => $streamGuid]);

        $body = json_decode((string) $result->getBody(), true);
        $this->assertEquals(17934097, $body['amount']);
    }

    // =====================================================================
    // Widget Donation (event) — endpoint JSON (fetch)
    // =====================================================================

    public function testWidgetEventDonationFetchReturnsJsonOnSuccess(): void
    {
        $eventGuid = 'event-donation-guid';
        $event = $this->buildEvent($eventGuid);
        $streams = [$this->buildStream('s1'), $this->buildStream('s2')];

        $this->eventRepository->method('selectByGuid')->willReturn($event);
        $this->widgetRepository->method('selectEventDonationWidgetCacheData')->willReturn(null);
        $this->streamRepository->method('selectListByEvent')->willReturn($streams);
        $this->apiWrapper->method('getAllPaymentsAmount')->willReturn([
            'amount' => 2000,
            'continuation_token' => null,
        ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-event-donation/{$eventGuid}/fetch");
        $result = $this->controller->widgetEventDonationFetch($request, new Response(), ['id' => $eventGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('amount', $body);
    }

    public function testWidgetEventDonationFetchReturns404WhenEventNotFound(): void
    {
        $this->eventRepository->method('selectByGuid')->willReturn(null);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-event-donation/ghost/fetch');
        $result = $this->controller->widgetEventDonationFetch($request, new Response(), ['id' => 'ghost-event']);

        $this->assertEquals(404, $result->getStatusCode());
    }

    // =====================================================================
    // Mode test : don simulé et vue Live
    // =====================================================================

    public function testSimulateStreamDonationFeedsLiveHistoryWhenLiveStarted(): void
    {
        $stream = $this->buildStream('stream-test');
        $stream->is_test_mode = 1;
        $stream->live_started_at = '2026-10-23 14:00:00.000000';
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($stream);
        $this->streamRepository->expects($this->once())->method('update')->with($stream, ['test_amount' => 1500]);
        $this->donationHistoryRepository->expects($this->once())
            ->method('insertMany')
            ->with('stream-test', [['pseudo' => 'Alice', 'message' => 'Bravo', 'amount' => 1500]]);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/widget-stream/stream-test/simulate')
            ->withAttribute('user', $this->buildUser())
            ->withParsedBody(['amount' => 1500, 'pseudo' => 'Alice', 'message' => 'Bravo']);
        $result = $this->controller->simulateStreamDonation($request, new Response(), ['id' => 'stream-test']);

        $this->assertEquals(200, $result->getStatusCode());
    }

    public function testSimulateStreamDonationSkipsLiveHistoryWhenLiveNotStarted(): void
    {
        $stream = $this->buildStream('stream-test');
        $stream->is_test_mode = 1;
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($stream);
        $this->donationHistoryRepository->expects($this->never())->method('insertMany');

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/widget-stream/stream-test/simulate')
            ->withAttribute('user', $this->buildUser())
            ->withParsedBody(['amount' => 1000]);
        $result = $this->controller->simulateStreamDonation($request, new Response(), ['id' => 'stream-test']);

        $this->assertEquals(200, $result->getStatusCode());
    }

    public function testSimulateStreamDonationRejectsStreamOutsideTestMode(): void
    {
        $stream = $this->buildStream('stream-live');
        $stream->live_started_at = '2026-10-23 14:00:00.000000';
        $this->streamRepository->method('selectByUserAndGuid')->willReturn($stream);
        $this->donationHistoryRepository->expects($this->never())->method('insertMany');

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/widget-stream/stream-live/simulate')
            ->withAttribute('user', $this->buildUser())
            ->withParsedBody(['amount' => 1000]);
        $result = $this->controller->simulateStreamDonation($request, new Response(), ['id' => 'stream-live']);

        $this->assertEquals(400, $result->getStatusCode());
    }

    // =====================================================================
    // Widget Card — start amount / donors
    // =====================================================================

    public function testWidgetEventCardAddsStartOffsetToAmountAndDonors(): void
    {
        $eventGuid = 'event-card-guid';
        $event = $this->buildEvent($eventGuid);
        $event->is_test_mode = 1;
        $event->test_amount = 0;

        $card = $this->buildCardWidget(null, $eventGuid);
        $card->start_amount = 275000;
        $card->start_donors = 35;

        $this->widgetRepository->method('selectCardWidgetByGuid')->willReturn($card);
        $this->eventRepository->method('selectByGuid')->willReturn($event);

        $capturedTemplate = null;
        $capturedData = null;
        $this->view->method('render')
            ->willReturnCallback(
                function (ResponseInterface $response, string $template, array $data) use (&$capturedTemplate, &$capturedData) {
                    $capturedTemplate = $template;
                    $capturedData = $data;
                    $response->getBody()->write('<html>card widget</html>');
                    return $response;
                }
            );

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-event-card/{$eventGuid}");
        $result = $this->controller->widgetEventCard($request, new Response(), ['id' => $eventGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $this->assertEquals('widget/card.html.twig', $capturedTemplate);
        $this->assertEquals(275000, $capturedData['currentAmount']);
        $this->assertEquals(35, $capturedData['donorCount']);
        $this->assertEquals(100, $capturedData['percentage']);
    }

    public function testWidgetEventCardFetchAddsStartOffset(): void
    {
        $eventGuid = 'event-card-fetch-guid';
        $event = $this->buildEvent($eventGuid);
        $event->is_test_mode = 1;
        $event->test_amount = 5000;

        $card = $this->buildCardWidget(null, $eventGuid);
        $card->start_amount = 275000;
        $card->start_donors = 35;

        $this->widgetRepository->method('selectCardWidgetByGuid')->willReturn($card);
        $this->eventRepository->method('selectByGuid')->willReturn($event);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-event-card/{$eventGuid}/fetch");
        $result = $this->controller->widgetEventCardFetch($request, new Response(), ['id' => $eventGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertEquals(280000, $body['amount']);
        $this->assertEquals(35, $body['donors']);
    }

    // =====================================================================
    // Widget Card — montant depuis les paiements, donateurs depuis les commandes
    // =====================================================================

    public function testWidgetStreamCardFetchTakesAmountFromPaymentsAndDonorsFromOrders(): void
    {
        $streamGuid = 'stream-card-guid';
        $stream = $this->buildStream($streamGuid);

        $this->widgetRepository->method('selectCardWidgetByGuid')->willReturn($this->buildCardWidget($streamGuid, null));
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamCardWidgetCacheData')->willReturn([
            'amount' => 1000,
            'donors' => 5,
            'continuation_token' => 'orders_token',
            'payments_continuation_token' => 'payments_token',
        ]);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'test-form', 1000, 'payments_token', 'Donation', null)
            ->willReturn(['amount' => 1800, 'continuation_token' => 'payments_token_2']);
        // Le montant des commandes n'est plus utilisé : on ne leur demande que les nouveaux donateurs
        $this->apiWrapper->expects($this->once())
            ->method('getAllOrders')
            ->with('test-org', 'test-form', 0, 'orders_token', 'Donation', null)
            ->willReturn([
                'amount' => 999999,
                'donations' => [['pseudo' => 'a', 'message' => '', 'amount' => 500], ['pseudo' => 'b', 'message' => '', 'amount' => 300]],
                'continuation_token' => 'orders_token_2',
            ]);

        $this->widgetRepository->expects($this->once())
            ->method('updateStreamCardWidgetCacheData')
            ->with($streamGuid, [
                'amount' => 1800,
                'donors' => 7,
                'continuation_token' => 'orders_token_2',
                'payments_continuation_token' => 'payments_token_2',
            ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-card/{$streamGuid}/fetch");
        $result = $this->controller->widgetStreamCardFetch($request, new Response(), ['id' => $streamGuid]);

        $this->assertEquals(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertEquals(1800, $body['amount']);
        $this->assertEquals(7, $body['donors']);
    }

    public function testWidgetStreamCardFetchRestartsAmountButKeepsDonorsWhenCacheComesFromOrders(): void
    {
        $streamGuid = 'stream-card-legacy-guid';
        $stream = $this->buildStream($streamGuid);

        $this->widgetRepository->method('selectCardWidgetByGuid')->willReturn($this->buildCardWidget($streamGuid, null));
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        // Cache d'avant le passage aux paiements : pas de jeton de continuation des paiements
        $this->widgetRepository->method('selectStreamCardWidgetCacheData')->willReturn([
            'amount' => 17168797,
            'donors' => 2249,
            'continuation_token' => 'orders_token',
        ]);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'test-form', 0, null, 'Donation', null)
            ->willReturn(['amount' => 17934097, 'continuation_token' => 'payments_token']);
        $this->apiWrapper->expects($this->once())
            ->method('getAllOrders')
            ->with('test-org', 'test-form', 0, 'orders_token', 'Donation', null)
            ->willReturn(['amount' => 0, 'donations' => [], 'continuation_token' => 'orders_token']);

        $this->widgetRepository->expects($this->once())
            ->method('updateStreamCardWidgetCacheData')
            ->with($streamGuid, [
                'amount' => 17934097,
                'donors' => 2249,
                'continuation_token' => 'orders_token',
                'payments_continuation_token' => 'payments_token',
            ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-card/{$streamGuid}/fetch");
        $result = $this->controller->widgetStreamCardFetch($request, new Response(), ['id' => $streamGuid]);

        $body = json_decode((string) $result->getBody(), true);
        $this->assertEquals(17934097, $body['amount']);
        $this->assertEquals(2249, $body['donors']);
    }

    public function testWidgetEventCardFetchRestartsStreamAmountButKeepsDonorsWhenCacheComesFromOrders(): void
    {
        $eventGuid = 'event-card-legacy-guid';
        $event = $this->buildEvent($eventGuid);
        $stream = $this->buildStream('event-stream');

        $this->widgetRepository->method('selectCardWidgetByGuid')->willReturn($this->buildCardWidget(null, $eventGuid));
        $this->eventRepository->method('selectByGuid')->willReturn($event);
        $this->streamRepository->method('selectListByEvent')->willReturn([$stream]);
        $this->widgetRepository->method('selectEventCardWidgetCacheData')->willReturn([
            'amount' => 999,
            'donors' => 10,
            'streams' => [['id' => $stream->id, 'amount' => 999, 'continuation_token' => 'orders_token', 'donors' => 10]],
        ]);
        $this->apiWrapper->expects($this->once())
            ->method('getAllPaymentsAmount')
            ->with('test-org', 'test-form', 0, null, 'Donation', null)
            ->willReturn(['amount' => 1800, 'continuation_token' => 'payments_token']);
        $this->apiWrapper->expects($this->once())
            ->method('getAllOrders')
            ->with('test-org', 'test-form', 0, 'orders_token', 'Donation', null)
            ->willReturn([
                'amount' => 0,
                'donations' => [['pseudo' => 'a', 'message' => '', 'amount' => 500]],
                'continuation_token' => 'orders_token_2',
            ]);

        $this->widgetRepository->expects($this->once())
            ->method('updateEventCardWidgetCacheData')
            ->with($eventGuid, [
                'amount' => 1800,
                'donors' => 11,
                'streams' => [[
                    'id' => $stream->id,
                    'amount' => 1800,
                    'continuation_token' => 'orders_token_2',
                    'donors' => 11,
                    'payments_continuation_token' => 'payments_token',
                ]],
            ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-event-card/{$eventGuid}/fetch");
        $result = $this->controller->widgetEventCardFetch($request, new Response(), ['id' => $eventGuid]);

        $body = json_decode((string) $result->getBody(), true);
        $this->assertEquals(1800, $body['amount']);
        $this->assertEquals(11, $body['donors']);
    }

    // =====================================================================
    // Log « Stream en direct » (même critère que le badge « En direct » de l'admin)
    // =====================================================================

    /** @return list<\Monolog\LogRecord> */
    private function liveLogRecords(): array
    {
        return array_values(array_filter(
            $this->logHandler->getRecords(),
            fn ($record) => $record->message === 'Stream en direct'
        ));
    }

    /** @return list<\Monolog\LogRecord> */
    private function activeLogRecords(): array
    {
        return array_values(array_filter(
            $this->logHandler->getRecords(),
            fn ($record) => $record->message === 'Stream actif'
        ));
    }

    /** Stream « live-guid » dont le widget de dons a ce cache (null : jamais consulté ou cache vidé). */
    private function stubLiveStream(?array $cache, bool $testMode = false): void
    {
        $stream = $this->buildStream('live-guid');
        $stream->is_test_mode = $testMode ? 1 : 0;
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectStreamDonationWidgetCacheData')->willReturn($cache);
    }

    private function fetchLiveStreamDonation(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation/live-guid/fetch');
        $this->controller->widgetDonationFetch($request, new Response(), ['id' => 'live-guid']);
    }

    private function fetchDonationWithCache(?array $cache, bool $testMode = false): void
    {
        $this->stubLiveStream($cache, $testMode);
        $this->apiWrapper->method('getAllPaymentsAmount')->willReturn(['amount' => 0, 'continuation_token' => null]);

        $this->fetchLiveStreamDonation();
    }

    public function testWidgetDonationFetchLogsStreamWentLiveOnFirstConsultation(): void
    {
        $this->fetchDonationWithCache(null);

        $records = $this->liveLogRecords();
        $this->assertCount(1, $records);
        $this->assertSame(\Monolog\Level::Info, $records[0]->level);
        $this->assertSame('live-guid', $records[0]->context['stream_guid']);
        $this->assertSame('test-org', $records[0]->context['organization_slug']);
        $this->assertSame('test-form', $records[0]->context['form_slug']);
        $this->assertNull($records[0]->context['last_activity']);
    }

    public function testWidgetDonationFetchLogsStreamLinksForDashboard(): void
    {
        $server = $_SERVER;
        $_SERVER['HA_URL'] = 'https://www.helloasso.com';
        $_SERVER['WEBSITE_DOMAIN'] = 'https://stream.helloasso.com';

        try {
            $this->fetchDonationWithCache(null);
        } finally {
            $_SERVER = $server;
        }

        $context = $this->liveLogRecords()[0]->context;
        $this->assertSame('Stream live-guid', $context['stream_title']);
        $this->assertSame('Donation', $context['form_type']);
        $this->assertSame('https://www.helloasso.com/associations/test-org/formulaires/test-form', $context['campaign_url']);
        $this->assertSame('https://stream.helloasso.com', $context['app_url']);
    }

    public function testWidgetDonationFetchDoesNotLogStreamActiveWhenStreamGoesLive(): void
    {
        $this->fetchDonationWithCache(null);

        $this->assertCount(1, $this->liveLogRecords());
        $this->assertCount(0, $this->activeLogRecords());
    }

    public function testWidgetDonationFetchDoesNotLogStreamActiveTwiceInSameTimeSlot(): void
    {
        // Déjà en direct et déjà consulté dans la tranche de 10 minutes en cours
        $this->fetchDonationWithCache([
            'amount' => 1000,
            'payments_continuation_token' => 'tok',
            '_cache_updated_at' => (new \DateTime())->format('Y-m-d H:i:s.u'),
        ]);

        $this->assertCount(0, $this->liveLogRecords());
        $this->assertCount(0, $this->activeLogRecords());
    }

    public function testWidgetDonationFetchLogsStreamWentLiveAfterMoreThanFiveMinutes(): void
    {
        $lastActivity = (new \DateTime('-10 minutes'))->format('Y-m-d H:i:s.u');
        $this->fetchDonationWithCache(['amount' => 1000, 'payments_continuation_token' => 'tok', '_cache_updated_at' => $lastActivity]);

        $records = $this->liveLogRecords();
        $this->assertCount(1, $records);
        $this->assertSame($lastActivity, $records[0]->context['last_activity']);
    }

    public function testWidgetDonationFetchDoesNotLogWhenStreamAlreadyLive(): void
    {
        // Consulté il y a 2 minutes : déjà « En direct », et le cache (TTL 30 s) est périmé donc l'API est rappelée
        $this->fetchDonationWithCache([
            'amount' => 1000,
            'payments_continuation_token' => 'tok',
            '_cache_updated_at' => (new \DateTime('-2 minutes'))->format('Y-m-d H:i:s.u'),
        ]);

        $this->assertCount(0, $this->liveLogRecords());
    }

    public function testWidgetDonationFetchDoesNotLogForTestModeStream(): void
    {
        $this->fetchDonationWithCache(null, true);

        $this->assertCount(0, $this->liveLogRecords());
    }

    public function testWidgetDonationFetchDoesNotLogWhenApiFails(): void
    {
        // Token expiré : le cache n'est pas rafraîchi et garde sa date de plus de 5 minutes à chaque poll d'OBS
        $this->stubLiveStream([
            'amount' => 1000,
            'payments_continuation_token' => 'tok',
            '_cache_updated_at' => (new \DateTime('-10 minutes'))->format('Y-m-d H:i:s.u'),
        ]);
        $this->apiWrapper->method('getAllPaymentsAmount')->willThrowException(new Exception('Unauthorized', 401));

        $this->fetchLiveStreamDonation();
        $this->fetchLiveStreamDonation();

        $this->assertCount(0, $this->liveLogRecords());
    }

    public function testWidgetDonationFetchDoesNotLogAfterCacheResetWhenStreamAlreadyLive(): void
    {
        // Date de début modifiée en plein live : le cache est vidé mais le widget a été consulté il y a 1 minute
        $this->widgetRepository->method('selectStreamDonationWidgetLastConsultation')
            ->willReturn((new \DateTime('-1 minute'))->format('Y-m-d H:i:s.u'));

        $this->fetchDonationWithCache(null);

        $this->assertCount(0, $this->liveLogRecords());
    }

    public function testWidgetDonationRenderLogsStreamWentLiveOnFirstConsultation(): void
    {
        $this->widgetRepository->method('selectDonationWidgetByGuid')->willReturn($this->buildDonationWidget('live-guid', null));
        $this->stubLiveStream(null);
        $this->apiWrapper->method('getAllPaymentsAmount')->willReturn(['amount' => 0, 'continuation_token' => null]);
        $this->view->method('render')->willReturnArgument(0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/widget-stream-donation/live-guid');
        $this->controller->widgetDonation($request, new Response(), ['id' => 'live-guid']);

        $this->assertCount(1, $this->liveLogRecords());
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function buildStream(string $guid): Stream
    {
        $stream = new Stream();
        $stream->id = rand(1, 9999);
        $stream->guid = $guid;
        $stream->title = 'Stream ' . $guid;
        $stream->organization_slug = 'test-org';
        $stream->form_slug = 'test-form';
        $stream->is_authorized = 1;
        return $stream;
    }

    private function buildTestModeStream(string $guid): Stream
    {
        $stream = $this->buildStream($guid);
        $stream->is_test_mode = 1;
        $stream->test_amount = 0;
        return $stream;
    }

    private function fetchAlerts(string $streamGuid, ?string $after = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', "/widget-stream-alert/{$streamGuid}/fetch");
        if ($after !== null) {
            $request = $request->withQueryParams(['after' => $after]);
        }
        return $this->controller->widgetAlertFetch($request, new Response(), ['id' => $streamGuid]);
    }

    private function fetchAlertsBody(string $streamGuid, ?string $after = null): array
    {
        $result = $this->fetchAlerts($streamGuid, $after);
        $this->assertEquals(200, $result->getStatusCode());
        return json_decode((string) $result->getBody(), true);
    }

    private function simulateDonation(string $streamGuid, array $body): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', "/widget-stream/{$streamGuid}/simulate")
            ->withAttribute('user', $this->buildUser())
            ->withParsedBody($body);
        return $this->controller->simulateStreamDonation($request, new Response(), ['id' => $streamGuid]);
    }

    private function buildUser(): User
    {
        $user = new User();
        $user->id = 7;
        $user->email = 'streamer@example.org';
        $user->role = 'USER';
        return $user;
    }

    /**
     * Branche les méthodes « dons simulés » du WidgetRepository mocké sur un stockage en mémoire.
     */
    private function useInMemoryTestAlertDonations(): void
    {
        $rows = [];

        $this->widgetRepository->method('insertTestAlertDonation')
            ->willReturnCallback(function (string $guid, string $pseudo, string $message, int $amount) use (&$rows) {
                $id = count($rows) + 1;
                $rows[] = ['guid' => $guid, 'id' => $id, 'pseudo' => $pseudo, 'message' => $message, 'amount' => $amount];
                return $id;
            });

        $this->widgetRepository->method('selectTestAlertDonations')
            ->willReturnCallback(function (string $guid, int $afterId) use (&$rows) {
                $donations = [];
                foreach ($rows as $row) {
                    if ($row['guid'] === $guid && $row['id'] > $afterId) {
                        $donations[] = ['id' => $row['id'], 'pseudo' => $row['pseudo'], 'message' => $row['message'], 'amount' => $row['amount']];
                    }
                }
                return $donations;
            });

        $this->widgetRepository->method('selectLastTestAlertDonationId')
            ->willReturnCallback(function (string $guid) use (&$rows) {
                $ids = array_column(array_filter($rows, fn($row) => $row['guid'] === $guid), 'id');
                return $ids ? max($ids) : 0;
            });
    }

    private function buildEvent(string $guid): Event
    {
        $event = new Event();
        $event->id = rand(1, 9999);
        $event->guid = $guid;
        $event->title = 'Event ' . $guid;
        return $event;
    }

    private function buildAlertWidget(string $streamGuid): WidgetAlert
    {
        $widget = new WidgetAlert();
        $widget->id = 1;
        $widget->charity_stream_guid = $streamGuid;
        $widget->alert_duration = 5;
        $widget->message_template = '{pseudo} a donné {amount}';
        $widget->sound_volume = 50;
        $widget->image = 'image.png';
        $widget->sound = 'sound.mp3';
        return $widget;
    }

    private function buildDonationWidget(?string $streamGuid, ?string $eventGuid): WidgetDonation
    {
        $widget = new WidgetDonation();
        $widget->id = 1;
        $widget->charity_stream_guid = $streamGuid;
        $widget->charity_event_guid = $eventGuid;
        $widget->text_content = 'Objectif : {goal}€';
        $widget->bar_color = '#00ff00';
        $widget->background_color = '#000000';
        $widget->text_color_main = '#ffffff';
        $widget->text_color_alt = '#cccccc';
        return $widget;
    }

    private function buildCardWidget(?string $streamGuid, ?string $eventGuid): WidgetCard
    {
        $widget = new WidgetCard();
        $widget->id = 1;
        $widget->charity_stream_guid = $streamGuid;
        $widget->charity_event_guid = $eventGuid;
        $widget->title = 'Campagne test';
        $widget->description = 'Description';
        $widget->start_amount = 0;
        $widget->start_donors = 0;
        return $widget;
    }
}

