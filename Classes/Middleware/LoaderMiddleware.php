<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Signalhost\ServerSideTagging\Snippet;
use Signalhost\ServerSideTagging\Store;
use Signalhost\ServerSideTagging\Sync;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Puts the loader in the <head> of every frontend page of a connected site,
 * and runs the site's hourly heartbeat after the response has gone out.
 *
 * It works on the RESPONSE, after TYPO3's page cache: a page cached before the
 * site connected, or before the tagging host changed, still goes out with the
 * current loader, and nothing ever needs a cache flush. The script goes just
 * before </head>, after any cookie banner the head already carries — Consent
 * Mode needs the banner's defaults first.
 *
 * Ordered inside the CSP middleware, so a site that enforces a Content
 * Security Policy gets the nonce on the script (CspMutation adds the tagging
 * host to the policy). Any failure here returns the page untouched.
 */
final class LoaderMiddleware implements MiddlewareInterface
{
    /**
     * Pages larger than this are passed through: rewriting them costs memory.
     */
    private const MAX_BODY = 8 * 1024 * 1024;

    public function __construct(
        private readonly Store $store,
        private readonly Sync $sync,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        try {
            $site = $request->getAttribute('site');
            if (!$site instanceof Site) {
                return $response;
            }
            $id = $site->getIdentifier();
            $entry = $this->store->entry($id);
            if ($entry === []) {
                return $response;
            }
            $siteUrl = Store::siteUrl($site, $request);
            if ($this->sync->due($id, $entry)) {
                $this->heartbeatAfterResponse($id, $siteUrl);
            }
            return $this->withLoader($request, $response, $id, $entry, $siteUrl);
        } catch (\Throwable $e) {
            return $response;
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function withLoader(ServerRequestInterface $request, ResponseInterface $response, string $id, array $entry, ?string $siteUrl): ResponseInterface
    {
        $payload = $this->store->payload($id, $entry);
        if (!$payload || empty($payload['ready']) || !$this->store->isConnectedSite($id, $siteUrl, $entry)) {
            return $response;
        }
        if ($request->getMethod() !== 'GET' || $response->getStatusCode() !== 200
            || !str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/html')
            || $response->hasHeader('Content-Encoding')
        ) {
            return $response;
        }
        $size = $response->getBody()->getSize();
        if ($size !== null && $size > self::MAX_BODY) {
            return $response;
        }
        $html = (string)$response->getBody();
        $at = stripos($html, '</head>');
        if ($at === false) {
            return $response;
        }
        $tag = Snippet::tag($payload['host'], $payload['loader_path'], $this->nonce($request));
        if ($tag === null) {
            return $response;
        }
        $body = new Stream('php://temp', 'rw');
        $body->write(substr($html, 0, $at) . $tag . substr($html, $at));
        $response = $response->withBody($body);
        if ($response->hasHeader('Content-Length')) {
            $response = $response->withHeader('Content-Length', (string)$body->getSize());
        }
        return $response;
    }

    /**
     * The CSP nonce, when this site sends a Content Security Policy.
     *
     * TYPO3 sets the attribute only for a site whose policy is enabled.
     * Consuming it is what makes TYPO3 put the nonce into the header.
     */
    private function nonce(ServerRequestInterface $request): ?string
    {
        $nonce = $request->getAttribute('nonce');
        if (is_object($nonce) && method_exists($nonce, 'consume')) {
            $value = $nonce->consume();
            return is_string($value) ? $value : null;
        }
        return null;
    }

    /**
     * Runs the heartbeat once the visitor has the page.
     *
     * Where PHP can close the connection first (PHP-FPM, LiteSpeed) the
     * home-page check runs too; elsewhere only the short heartbeat, so nobody
     * waits for it. A site needs no scheduler task for any of this.
     */
    private function heartbeatAfterResponse(string $id, ?string $siteUrl): void
    {
        $sync = $this->sync;
        register_shutdown_function(static function () use ($sync, $id, $siteUrl): void {
            $closed = false;
            if (function_exists('fastcgi_finish_request')) {
                $closed = fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                $closed = litespeed_finish_request();
            }
            try {
                $sync->run($id, $siteUrl, $closed, true);
            } catch (\Throwable $e) {
                // Never break a page over a heartbeat; the next one tries again.
            }
        });
    }
}
