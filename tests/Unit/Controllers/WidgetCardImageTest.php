<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use App\Controllers\WidgetController;
use App\Models\Event;
use App\Models\Stream;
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
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

/**
 * Tests de l'image PNG du compteur (`/widget-stream-card/{id}/image.png`, `/widget-event-card/{id}/image.png`),
 * à intégrer dans un email.
 */
class WidgetCardImageTest extends TestCase
{
    private ApiWrapper&MockObject $apiWrapper;
    private EventRepository&MockObject $eventRepository;
    private StreamRepository&MockObject $streamRepository;
    private WidgetRepository&MockObject $widgetRepository;
    private string $cacheDirectory;
    private CounterImageCache $imageCache;

    protected function setUp(): void
    {
        $this->apiWrapper = $this->createMock(ApiWrapper::class);
        $this->eventRepository = $this->createMock(EventRepository::class);
        $this->streamRepository = $this->createMock(StreamRepository::class);
        $this->widgetRepository = $this->createMock(WidgetRepository::class);

        $this->cacheDirectory = sys_get_temp_dir() . '/ha-stream-counter-test-' . bin2hex(random_bytes(4));
        $this->imageCache = new CounterImageCache($this->cacheDirectory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->cacheDirectory)) {
            rmdir($this->cacheDirectory);
        }
    }

    // =====================================================================
    // Réponse HTTP
    // =====================================================================

    public function testStreamImageReturnsAPngWithShortCacheHeaders(): void
    {
        $stream = $this->buildStream('stream-1', testAmount: 50000);
        $this->streamRepository->method('selectByGuid')->willReturn($stream);

        $result = $this->controller()->widgetStreamCardImage($this->request('/widget-stream-card/stream-1/image.png'), new Response(), ['id' => 'stream-1']);

        $this->assertSame(200, $result->getStatusCode());
        $this->assertSame('image/png', $result->getHeaderLine('Content-Type'));
        $this->assertSame('public, max-age=30', $result->getHeaderLine('Cache-Control'));
        $this->assertSame('nosniff', $result->getHeaderLine('X-Content-Type-Options'));

        $body = (string) $result->getBody();
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $body);
        $this->assertSame(1200, getimagesizefromstring($body)[0]);
    }

    public function testEventImageReturnsAPng(): void
    {
        $event = $this->buildEvent('event-1', testAmount: 125000);
        $this->eventRepository->method('selectByGuid')->willReturn($event);

        $result = $this->controller()->widgetEventCardImage($this->request('/widget-event-card/event-1/image.png'), new Response(), ['id' => 'event-1']);

        $this->assertSame(200, $result->getStatusCode());
        $this->assertSame('image/png', $result->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", (string) $result->getBody());
    }

    public function testStreamImageReturns404WhenStreamDoesNotExist(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn(null);

        $result = $this->controller()->widgetStreamCardImage($this->request('/widget-stream-card/nope/image.png'), new Response(), ['id' => 'nope']);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame('', (string) $result->getBody());
    }

    public function testEventImageReturns404WhenEventDoesNotExist(): void
    {
        $this->eventRepository->method('selectByGuid')->willReturn(null);

        $result = $this->controller()->widgetEventCardImage($this->request('/widget-event-card/nope/image.png'), new Response(), ['id' => 'nope']);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function testImageReturns500WhenTheRendererFails(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1', testAmount: 1000));
        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->method('render')->willThrowException(new \RuntimeException('Police introuvable'));

        $result = $this->controller($renderer)->widgetStreamCardImage($this->request('/widget-stream-card/stream-1/image.png'), new Response(), ['id' => 'stream-1']);

        $this->assertSame(500, $result->getStatusCode());
        $this->assertNull($this->imageCache->get('stream:stream-1', 60), 'Une erreur ne doit pas être mise en cache');
    }

    // =====================================================================
    // Cache : une rafale d'ouvertures ne redessine pas l'image
    // =====================================================================

    public function testSecondRequestIsServedFromTheCacheWithoutTouchingTheDatabase(): void
    {
        $lookups = 0;
        $stream = $this->buildStream('stream-1', testAmount: 50000);
        $this->streamRepository->method('selectByGuid')->willReturnCallback(function () use (&$lookups, $stream) {
            $lookups++;
            return $stream;
        });
        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')->willReturn('PNG-BYTES');
        $controller = $this->controller($renderer);

        $first = $controller->widgetStreamCardImage($this->request('/widget-stream-card/stream-1/image.png'), new Response(), ['id' => 'stream-1']);
        $lookupsAfterFirst = $lookups;
        $second = $controller->widgetStreamCardImage($this->request('/widget-stream-card/stream-1/image.png'), new Response(), ['id' => 'stream-1']);

        $this->assertGreaterThan(0, $lookupsAfterFirst);
        $this->assertSame($lookupsAfterFirst, $lookups, 'La 2e requête ne doit pas interroger la base');
        $this->assertSame('PNG-BYTES', (string) $first->getBody());
        $this->assertSame('PNG-BYTES', (string) $second->getBody());
        $this->assertSame(200, $second->getStatusCode());
    }

    public function testStreamsAndEventsDoNotShareTheirCachedImage(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('same-guid', testAmount: 1000));
        $this->eventRepository->method('selectByGuid')->willReturn($this->buildEvent('same-guid', testAmount: 2000));
        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->method('render')->willReturnOnConsecutiveCalls('STREAM-PNG', 'EVENT-PNG');
        $controller = $this->controller($renderer);

        $stream = $controller->widgetStreamCardImage($this->request('/widget-stream-card/same-guid/image.png'), new Response(), ['id' => 'same-guid']);
        $event = $controller->widgetEventCardImage($this->request('/widget-event-card/same-guid/image.png'), new Response(), ['id' => 'same-guid']);

        $this->assertSame('STREAM-PNG', (string) $stream->getBody());
        $this->assertSame('EVENT-PNG', (string) $event->getBody());
    }

    // =====================================================================
    // Données dessinées
    // =====================================================================

    public function testStreamImageAddsStartOffsetAndResolvesTheActiveGoal(): void
    {
        $stream = $this->buildStream('stream-1', testAmount: 50000);
        $card = $this->buildCardWidget();
        $card->start_amount = 25000;
        $card->start_donors = 3;
        $this->streamRepository->method('selectByGuid')->willReturn($stream);
        $this->widgetRepository->method('selectCardWidgetByGuid')->with('stream-1', null)->willReturn($card);

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(75000, 1000, 3, false, 'Campagne test', $card)
            ->willReturn('PNG');

        $this->controller($renderer, [500, 1000, 2000])->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);
    }

    public function testStreamImageMovesToTheNextGoalOnceTheCurrentOneIsReached(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1', testAmount: 60000));

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(60000, 1000, 0, false, $this->anything(), $this->anything())
            ->willReturn('PNG');

        $this->controller($renderer, [500, 1000, 2000])->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);
    }

    public function testStreamImageFlagsThatAllGoalsAreReached(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1', testAmount: 300000));

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(300000, 2000, 0, true, $this->anything(), $this->anything())
            ->willReturn('PNG');

        $this->controller($renderer, [500, 2000])->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);
    }

    public function testStreamImageHasNoGoalWhenNoneIsDefined(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1', testAmount: 8950));

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(8950, 0, 0, false, $this->anything(), $this->anything())
            ->willReturn('PNG');

        $this->controller($renderer, [])->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);
    }

    public function testStreamImageFallsBackToTheStreamTitleAndDefaultStyleWithoutCardWidget(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1', testAmount: 1000));
        $this->widgetRepository->method('selectCardWidgetByGuid')->willReturn(null);

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(1000, 1000, 0, false, 'Stream stream-1', $this->isInstanceOf(WidgetCard::class))
            ->willReturn('PNG');

        $this->controller($renderer)->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);
    }

    public function testEventImageUsesTheEventGoalsAndTitle(): void
    {
        $this->eventRepository->method('selectByGuid')->willReturn($this->buildEvent('event-1', testAmount: 125000));
        $this->widgetRepository->method('selectCardWidgetByGuid')->with(null, 'event-1')->willReturn(null);

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(125000, 2000, 0, false, 'Event event-1', $this->isInstanceOf(WidgetCard::class))
            ->willReturn('PNG');

        $this->controller($renderer, [500, 2000])->widgetEventCardImage($this->request('/x'), new Response(), ['id' => 'event-1']);
    }

    // =====================================================================
    // Panne de l'API : jamais d'image cassée dans le mail
    // =====================================================================

    public function testStreamImageFallsBackToTheCachedAmountWhenTheApiFails(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1'));
        $this->widgetRepository->method('selectStreamCardWidgetCacheData')->willReturn(['amount' => 42000, 'donors' => 9]);
        $this->apiWrapper->method('getAllPaymentsAmount')->willThrowException(new Exception('Token expiré', 401));

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(42000, 1000, 9, false, $this->anything(), $this->anything())
            ->willReturn('PNG');

        $result = $this->controller($renderer)->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);

        $this->assertSame(200, $result->getStatusCode());
    }

    public function testStreamImageHasNoFiguresWhenTheApiFailsAndNothingIsCached(): void
    {
        $this->streamRepository->method('selectByGuid')->willReturn($this->buildStream('stream-1'));
        $this->widgetRepository->method('selectStreamCardWidgetCacheData')->willReturn(null);
        $this->apiWrapper->method('getAllPaymentsAmount')->willThrowException(new Exception('API indisponible', 500));

        $renderer = $this->createMock(CounterImageRenderer::class);
        $renderer->expects($this->once())->method('render')
            ->with(null, 0, 0, false, $this->anything(), $this->anything())
            ->willReturn('PNG');

        $result = $this->controller($renderer)->widgetStreamCardImage($this->request('/x'), new Response(), ['id' => 'stream-1']);

        $this->assertSame(200, $result->getStatusCode());
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * @param int[] $goals Objectifs en euros renvoyés pour le stream et pour l'événement
     */
    private function controller(?CounterImageRenderer $renderer = null, array $goals = [1000]): WidgetController
    {
        $goalRepository = $this->createMock(GoalRepository::class);
        $goalRepository->method('selectAmountsByStreamGuid')->willReturn($goals);
        $goalRepository->method('selectAmountsByEventGuid')->willReturn($goals);

        return new WidgetController(
            $this->createMock(Twig::class),
            $this->apiWrapper,
            $this->createMock(FileManager::class),
            $this->eventRepository,
            $this->streamRepository,
            $this->widgetRepository,
            $goalRepository,
            $this->createMock(StreamDonationHistoryRepository::class),
            new Logger('test', [new NullHandler()]),
            $renderer ?? new CounterImageRenderer(),
            $this->imageCache,
        );
    }

    private function request(string $path): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path);
    }

    /** Stream en mode test : le montant est celui simulé, sans appel à l'API (sauf `$testAmount` null). */
    private function buildStream(string $guid, ?int $testAmount = null): Stream
    {
        $stream = new Stream();
        $stream->id = 1;
        $stream->guid = $guid;
        $stream->title = 'Stream ' . $guid;
        $stream->organization_slug = 'test-org';
        $stream->form_slug = 'test-form';
        if ($testAmount !== null) {
            $stream->is_test_mode = 1;
            $stream->test_amount = $testAmount;
        }

        return $stream;
    }

    private function buildEvent(string $guid, int $testAmount): Event
    {
        $event = new Event();
        $event->id = 1;
        $event->guid = $guid;
        $event->title = 'Event ' . $guid;
        $event->is_test_mode = 1;
        $event->test_amount = $testAmount;

        return $event;
    }

    private function buildCardWidget(): WidgetCard
    {
        $card = new WidgetCard();
        $card->id = 1;
        $card->title = 'Campagne test';

        return $card;
    }
}
