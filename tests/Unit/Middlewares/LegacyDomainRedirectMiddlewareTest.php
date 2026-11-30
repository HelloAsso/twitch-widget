<?php

namespace Tests\Unit\Middlewares;

use App\Middlewares\LegacyDomainRedirectMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

class LegacyDomainRedirectMiddlewareTest extends TestCase
{
    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public bool $called = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;
                return new Response(200);
            }
        };
    }

    private function middleware(): LegacyDomainRedirectMiddleware
    {
        return LegacyDomainRedirectMiddleware::fromEnv(
            'twitch.helloasso.tech, twitch-sandbox.helloasso.tech',
            'https://stream.helloasso.com/'
        );
    }

    public function testRedirectsLegacyHostKeepingPathAndQuery(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'https://twitch.helloasso.tech/widget-stream-donation/abc-123?x=1&y=2'
        );
        $handler = $this->handler();

        $response = $this->middleware()($request, $handler);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            'https://stream.helloasso.com/widget-stream-donation/abc-123?x=1&y=2',
            $response->getHeaderLine('Location')
        );
        $this->assertFalse($handler->called);
    }

    public function testRedirectsRootWithoutQuery(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://TWITCH.helloasso.tech/');

        $response = $this->middleware()($request, $this->handler());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://stream.helloasso.com/', $response->getHeaderLine('Location'));
    }

    public function testUsesTemporaryRedirectPreservingMethodForPost(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://twitch.helloasso.tech/api/stream');

        $response = $this->middleware()($request, $this->handler());

        $this->assertSame(307, $response->getStatusCode());
        $this->assertSame('https://stream.helloasso.com/api/stream', $response->getHeaderLine('Location'));
    }

    public function testPassesThroughCurrentHost(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://stream.helloasso.com/widget-event/abc');
        $handler = $this->handler();

        $response = $this->middleware()($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->called);
    }

    public function testDisabledWhenNoLegacyDomainConfigured(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://twitch.helloasso.tech/');
        $handler = $this->handler();

        $response = LegacyDomainRedirectMiddleware::fromEnv(null, 'https://stream.helloasso.com')($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->called);
    }
}
