<?php

namespace App\Middlewares;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Redirige les requêtes arrivant sur un ancien domaine (ex. twitch.helloasso.tech)
 * vers le domaine courant (WEBSITE_DOMAIN), en conservant le chemin et la query string.
 *
 * Les widgets déjà intégrés dans OBS et les images des emails envoyés pointent encore
 * vers l'ancien domaine : la redirection doit donc garder l'URL complète.
 *
 * GET/HEAD : 302. Autres méthodes : 307, pour que le client renvoie la même méthode et le même corps.
 */
class LegacyDomainRedirectMiddleware
{
    /** @var string[] */
    private array $legacyHosts;
    private string $targetBaseUrl;

    /**
     * @param string[] $legacyHosts   hôtes à rediriger (sans schéma ni port)
     * @param string   $targetBaseUrl domaine cible, ex. https://stream.helloasso.com
     */
    public function __construct(array $legacyHosts, string $targetBaseUrl)
    {
        $this->legacyHosts = array_values(array_filter(array_map(
            fn (string $host) => strtolower(trim($host)),
            $legacyHosts
        )));
        $this->targetBaseUrl = rtrim($targetBaseUrl, '/');
    }

    /**
     * Construit le middleware à partir de LEGACY_DOMAINS (hôtes séparés par des virgules).
     */
    public static function fromEnv(?string $legacyDomains, ?string $websiteDomain): self
    {
        return new self(explode(',', $legacyDomains ?? ''), $websiteDomain ?? '');
    }

    public function __invoke(Request $request, Handler $handler): Response
    {
        $host = strtolower($request->getUri()->getHost());

        if ($this->targetBaseUrl === '' || !in_array($host, $this->legacyHosts, true)) {
            return $handler->handle($request);
        }

        $uri = $request->getUri();
        $location = $this->targetBaseUrl . $uri->getPath();
        if ($uri->getQuery() !== '') {
            $location .= '?' . $uri->getQuery();
        }

        $status = in_array($request->getMethod(), ['GET', 'HEAD'], true) ? 302 : 307;

        return (new SlimResponse())
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus($status);
    }
}
