<?php

declare(strict_types=1);

namespace Tests\Unit\Handlers;

use App\Handlers\HttpErrorHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\CallableResolver;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpInternalServerErrorException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

class HttpErrorHandlerTest extends TestCase
{
    private TestHandler $logHandler;
    private HttpErrorHandler $handler;

    protected function setUp(): void
    {
        $this->logHandler = new TestHandler();
        $this->handler = new HttpErrorHandler(
            new CallableResolver(),
            new ResponseFactory(),
            new Logger('test', [$this->logHandler]),
        );
    }

    /**
     * @return iterable<string, array{0: callable(ServerRequestInterface): \Throwable, 1: int}>
     */
    public static function clientErrors(): iterable
    {
        yield '400' => [fn (ServerRequestInterface $r) => new HttpBadRequestException($r), 400];
        yield '401' => [fn (ServerRequestInterface $r) => new HttpUnauthorizedException($r), 401];
        yield '403' => [fn (ServerRequestInterface $r) => new HttpForbiddenException($r), 403];
        yield '404' => [fn (ServerRequestInterface $r) => new HttpNotFoundException($r), 404];
        yield '405' => [fn (ServerRequestInterface $r) => new HttpMethodNotAllowedException($r), 405];
    }

    #[DataProvider('clientErrors')]
    public function testClientErrorsAreNotLoggedButStillAnswered(callable $makeException, int $status): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/login');

        $response = ($this->handler)($request, $makeException($request), false, true, true);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame([], $this->logHandler->getRecords());
    }

    public function testServerErrorsAreStillLogged(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin');

        $response = ($this->handler)($request, new HttpInternalServerErrorException($request), false, true, true);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertTrue($this->logHandler->hasErrorRecords());
    }

    public function testUnhandledExceptionsAreStillLogged(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin');

        $response = ($this->handler)($request, new \RuntimeException('base de données injoignable'), false, true, true);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertTrue($this->logHandler->hasErrorThatContains('base de données injoignable'));
    }

    public function testLoggingStaysOffWhenDisabledByTheMiddleware(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin');

        ($this->handler)($request, new \RuntimeException('boom'), false, false, false);

        $this->assertSame([], $this->logHandler->getRecords());
    }
}
