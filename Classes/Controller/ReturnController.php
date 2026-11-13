<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Signalhost\ServerSideTagging\Store;
use TYPO3\CMS\Core\Http\HtmlResponse;

/**
 * Where signalhost.io sends the admin back after "Connect with SignalHost":
 * `<site>/?eID=signalhost_server_side_tagging&code=…&state=…`, on the site's
 * own address — the return URL SignalHost accepts for TYPO3.
 *
 * Not a backend route, because none can take it: TYPO3's backend cookie is
 * SameSite=Strict by default, so a browser arriving from signalhost.io does not
 * send it, and every backend route but the login screens then answers with the
 * login form ('access' => 'public' only skips the route token; measured on 13.4
 * and 14.3). This frontend handler needs no session. It looks up the module URL
 * the backend stored for that state and REFRESHES to it — a refresh is a new
 * navigation started by this page, so it is same-site and carries the cookie,
 * where a redirect would continue the cross-site one.
 *
 * It reads and stores nothing else: the module checks the state against the
 * admin's session and exchanges the code, so a forged link does nothing.
 */
final class ReturnController
{
    public function __construct(private readonly Store $store) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $state = (string)($query['state'] ?? '');
        $module = preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state) === 1 ? $this->store->returnTo($state) : null;
        if ($module === null) {
            return $this->page(
                '<p>This connection request has expired. Open SignalHost in your TYPO3 backend and press Connect with SignalHost again.</p>',
                null
            );
        }
        $params = ['state' => $state];
        $code = (string)($query['code'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{8,200}$/', $code) === 1) {
            $params['code'] = $code;
        } elseif (($query['error'] ?? '') === 'access_denied') {
            $params['error'] = 'access_denied';
        }
        $target = $module . (str_contains($module, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $href = htmlspecialchars($target, ENT_QUOTES | ENT_HTML5);
        return $this->page('<p><a href="' . $href . '">Continue to SignalHost in your TYPO3 backend</a></p>', $href);
    }

    private function page(string $body, ?string $refresh): ResponseInterface
    {
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex">'
            . ($refresh !== null ? '<meta http-equiv="refresh" content="0;url=' . $refresh . '">' : '')
            . '<title>SignalHost</title></head><body>' . $body . '</body></html>';
        return new HtmlResponse($html, 200, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'same-origin',
        ]);
    }
}
