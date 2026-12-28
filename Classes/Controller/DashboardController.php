<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Signalhost\ServerSideTagging\Api;
use Signalhost\ServerSideTagging\Pkce;
use Signalhost\ServerSideTagging\Store;
use Signalhost\ServerSideTagging\Sync;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * The extension's backend module (Site Management › SignalHost).
 *
 * One panel, one row per TYPO3 site; each site has its own connection. Routes:
 *   _default    the rows, and the end of a connection: `code` and `state`
 *               arrive here from ReturnController.
 *   refresh     "Check again": the home-page check plus a heartbeat.
 *   disconnect  revokes the site token (POST, confirmed in a modal).
 *
 * "Connect with SignalHost" is NOT a route of ours: modules run in an iframe,
 * signalhost.io refuses to be framed, and TYPO3 puts any top-level visit to a
 * module URL back into the frame (`main?redirect=…`), so a route that answers
 * with a redirect to signalhost.io always ends up framed. The PKCE pair is
 * made when the card is drawn instead, and the button goes straight to
 * signalhost.io with target="_top". The return lands on the site's frontend
 * (ReturnController: the backend cookie is SameSite=Strict and stays behind on
 * a cross-site arrival), which refreshes to this module; TYPO3 carries `code`
 * and `state` into the frame as redirect parameters. That refresh is same-site
 * only when this backend is on the site's host or a subdomain of it, which is
 * what canReturnHere() requires.
 *
 * Every route carries TYPO3's route token. The PKCE verifiers and states live
 * in the admin's backend session only; a code is worthless without its
 * verifier, which never leaves this server.
 */
#[AsController]
final class DashboardController
{
    private const MODULE = 'signalhost_server_side_tagging';

    private const SESSION_KEY = 'signalhost_server_side_tagging.pkce';

    private const LL = 'LLL:EXT:signalhost_server_side_tagging/Resources/Private/Language/locallang.xlf:';

    /**
     * A connection may take a sign-up, an e-mail check and a new container.
     */
    private const PKCE_TTL = 12 * 3600;

    /**
     * Pending connections kept per admin session (one per row drawn).
     */
    private const PKCE_KEEP = 12;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly UriBuilder $uriBuilder,
        private readonly SiteFinder $siteFinder,
        private readonly FlashMessageService $flashMessageService,
        private readonly PageRenderer $pageRenderer,
        private readonly Store $store,
        private readonly Sync $sync,
        private readonly Api $api,
    ) {}

    /**
     * The cards, or the end of a connection.
     */
    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        if (isset($request->getQueryParams()['state'])) {
            return $this->finishConnect($request);
        }
        $sites = [];
        $ranHeartbeat = false;
        foreach ($this->siteFinder->getAllSites() as $site) {
            $id = $site->getIdentifier();
            // An admin visit is also the fallback heartbeat when nothing else ran one.
            if (!$ranHeartbeat && $this->sync->due($id)) {
                $ranHeartbeat = true;
                $this->sync->run($id, Store::siteUrl($site, $request), true, true);
            }
            $sites[] = $this->card($site, $request);
        }
        // One dark button per screen: the first site that can be connected from here.
        foreach ($sites as $index => $card) {
            if ($card['connectUrl'] !== null) {
                $sites[$index]['mint'] = true;
                break;
            }
        }

        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/modal.js');
        $this->pageRenderer->addCssFile('EXT:signalhost_server_side_tagging/Resources/Public/Css/signalhost.css');
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($this->ll('module.title'));
        $view->assignMultiple([
            'sites' => $sites,
            'apiHost' => (string)parse_url($this->api->base(), PHP_URL_HOST),
            'siteCount' => count($sites),
            'liveCount' => count(array_filter($sites, static fn(array $card): bool => $card['status'] === 'live')),
            'connectedCount' => count(array_filter($sites, static fn(array $card): bool => $card['connected'])),
            'siteConfigUrl' => $this->siteConfigUrl(),
        ]);
        return $view->renderResponse('Dashboard/Index');
    }

    /**
     * "Check again": the home-page check plus a heartbeat.
     */
    public function refreshAction(ServerRequestInterface $request): ResponseInterface
    {
        $site = $this->site($request);
        if ($site !== null) {
            $result = $this->sync->run($site->getIdentifier(), Store::siteUrl($site, $request), true);
            if ($result['ok']) {
                $this->flash($this->ll('flash.checked'), ContextualFeedbackSeverity::OK);
            } else {
                $this->flash(sprintf($this->ll('flash.syncFailed'), (string)$result['error']), ContextualFeedbackSeverity::WARNING);
            }
        }
        return $this->back();
    }

    /**
     * Disconnects one site: revokes its token at SignalHost and forgets it.
     */
    public function disconnectAction(ServerRequestInterface $request): ResponseInterface
    {
        $site = $this->site($request);
        if ($site !== null && $request->getMethod() === 'POST') {
            $id = $site->getIdentifier();
            $token = $this->store->token($id);
            if ($token !== null) {
                $this->api->revoke($token);
            }
            $this->store->forget($id);
            $this->flash($this->ll('flash.disconnected'), ContextualFeedbackSeverity::OK);
        }
        return $this->back();
    }

    /**
     * The return from signalhost.io: exchange the code for a site token.
     */
    private function finishConnect(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $state = (string)($query['state'] ?? '');
        $expired = $this->ll('flash.expired');
        $pendings = $this->pendings();
        $pending = null;
        foreach ($pendings as $key => $candidate) {
            if (hash_equals((string)$key, $state)) {
                $pending = $candidate;
                unset($pendings[$key]);
            }
        }
        $this->backendUser()->setAndSaveSessionData(self::SESSION_KEY, $pendings);

        if (!is_array($pending) || time() - (int)($pending['at'] ?? 0) > self::PKCE_TTL) {
            $this->flash($expired, ContextualFeedbackSeverity::WARNING);
            return $this->back();
        }
        if (($query['error'] ?? '') === 'access_denied') {
            $this->flash($this->ll('flash.cancelled'), ContextualFeedbackSeverity::INFO);
            return $this->back();
        }
        $code = (string)($query['code'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{8,200}$/', $code) !== 1) {
            $this->flash($expired, ContextualFeedbackSeverity::WARNING);
            return $this->back();
        }

        $id = (string)$pending['site'];
        $answer = $this->api->exchange($code, (string)$pending['verifier'], (string)$pending['site_url'], (string)$pending['return']);
        $token = is_array($answer['body']) ? ($answer['body']['token'] ?? null) : null;
        if ($answer['error'] !== null || !is_string($token) || preg_match('/^shs_[a-f0-9]{24}_[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            $this->flash(
                sprintf($this->ll('flash.connectFailed'), (string)($answer['error'] ?? 'invalid_answer')),
                ContextualFeedbackSeverity::ERROR
            );
            return $this->back();
        }

        $this->store->forget($id);
        $this->store->save($id, ['token' => $this->store->seal($token), 'connected_url' => (string)$pending['site_url']]);
        $this->sync->apply($id, $answer);
        // Check the home page now and report it: the page shows the truth at once.
        $this->sync->run($id, (string)$pending['site_url'], true);
        $this->flash($this->ll('flash.connected'), ContextualFeedbackSeverity::OK);
        return $this->back();
    }

    /**
     * Everything one site's row shows.
     *
     * @return array<string, mixed>
     */
    private function card(Site $site, ServerRequestInterface $request): array
    {
        $id = $site->getIdentifier();
        $entry = $this->store->entry($id);
        $siteUrl = Store::siteUrl($site, $request);
        $payload = $this->store->payload($id, $entry);
        $check = is_array($entry['self_check'] ?? null) ? $entry['self_check'] : [];
        $state = (string)($check['state'] ?? 'unknown');
        $lastSync = (int)($entry['last_sync'] ?? 0);
        $here = $siteUrl !== null && $this->canReturnHere($siteUrl, $request);
        $params = ['site' => $id];
        $connected = $this->store->connected($id);
        $connect = $here && !$connected && $siteUrl !== null ? $this->connectUrl($site, $siteUrl) : null;
        $moved = !$this->store->isConnectedSite($id, $siteUrl, $entry);
        $check = in_array($state, ['found', 'missing', 'stale', 'duplicate', 'blocked'], true) ? $state : 'unknown';
        $status = self::status($connected, $siteUrl, $payload, $moved, $check);

        return [
            'id' => $id,
            'name' => $this->siteName($site),
            'url' => $siteUrl,
            'host' => $siteUrl !== null ? (string)parse_url($siteUrl, PHP_URL_HOST) : '',
            'connected' => $connected,
            'here' => $here,
            'openThere' => $siteUrl !== null && !$here ? $this->openThere($siteUrl) : null,
            'moved' => $moved,
            'payload' => $payload,
            'check' => $check,
            'status' => $status,
            'checks' => $connected ? self::checks($payload, $check, $status) : null,
            'mint' => false,
            'siteConfigUrl' => $siteUrl === null ? $this->siteConfigUrl($id) : null,
            'lastSync' => $lastSync > 0 ? date('Y-m-d H:i', $lastSync) : '',
            'lastError' => is_string($entry['last_error'] ?? null) ? $entry['last_error'] : '',
            'connectUrl' => $connect,
            'signupUrl' => $connect !== null ? $connect . '&intent=signup' : null,
            'refreshUrl' => (string)$this->uriBuilder->buildUriFromRoute(self::MODULE . '.refresh', $params),
            'disconnectUrl' => (string)$this->uriBuilder->buildUriFromRoute(self::MODULE . '.disconnect', $params),
        ];
    }

    /**
     * The one word a site's row shows (its status pill), from what the row
     * already knows: live, setup, attention, paused (a copy under another
     * address), off (not connected) or noUrl.
     *
     * @param array<string, mixed>|null $payload
     */
    private static function status(bool $connected, ?string $siteUrl, ?array $payload, bool $moved, string $check): string
    {
        if (!$connected) {
            return $siteUrl === null ? 'noUrl' : 'off';
        }
        if ($moved) {
            return 'paused';
        }
        if ($payload === null || empty($payload['ready'])) {
            return 'setup';
        }
        $adopted = !empty($payload['adopted']) && !empty($payload['gtm_public_id']);
        return $adopted || in_array($check, ['missing', 'stale', 'duplicate'], true) ? 'attention' : 'live';
    }

    /**
     * A connected site's checklist, from what its row already knows: connected,
     * the code on the home page, data arriving. Each step is done, waiting or
     * a problem, with the label key of its one-line detail; the heading is
     * "Checks" once all are done, else the state in words.
     *
     * @param array<string, mixed>|null $payload
     * @return array{steps: list<array{key: string, state: string, detail: string, arg: string|int}>, done: int, total: int, heading: string}
     */
    private static function checks(?array $payload, string $check, string $status): array
    {
        $ready = $payload !== null && !empty($payload['ready']);
        $hits = (int)($payload['hits_7d'] ?? 0);
        $email = (string)($payload['email_hint'] ?? '');
        if (!$ready) {
            $onSite = ['waiting', 'step.onSite.setup'];
        } elseif ($check === 'found') {
            $onSite = ['done', 'checkDetail.found'];
        } elseif ($check === 'blocked' || $check === 'unknown') {
            $onSite = ['waiting', 'checkDetail.' . $check];
        } else {
            $onSite = ['problem', 'checkDetail.' . $check];
        }
        $steps = [
            ['key' => 'connected', 'state' => 'done', 'detail' => $email !== '' ? 'step.connected.as' : '', 'arg' => $email],
            ['key' => 'onSite', 'state' => $onSite[0], 'detail' => $onSite[1], 'arg' => ''],
            ['key' => 'data', 'state' => $hits > 0 ? 'done' : 'waiting', 'detail' => $hits > 0 ? 'step.data.yes' : 'step.data.no', 'arg' => $hits],
        ];
        $done = count(array_filter($steps, static fn(array $step): bool => $step['state'] === 'done'));
        $heading = match (true) {
            $done === count($steps) => 'checks.title',
            $status === 'paused' => 'checks.paused',
            $status === 'setup' => 'checks.setup',
            $status === 'attention' || $onSite[0] === 'problem' => 'checks.attention',
            default => 'checks.waiting',
        };
        return ['steps' => $steps, 'done' => $done, 'total' => count($steps), 'heading' => $heading];
    }

    /**
     * The site configuration module (one site's form when $site is given), or
     * null where this TYPO3 has no such route.
     */
    private function siteConfigUrl(?string $site = null): ?string
    {
        try {
            return (string)($site !== null
                ? $this->uriBuilder->buildUriFromRoute('site_configuration.edit', ['site' => $site])
                : $this->uriBuilder->buildUriFromRoute('site_configuration'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Starts a connection for one site: a fresh PKCE pair, kept in the admin's
     * session under its state, and the signalhost.io URL the button opens.
     */
    private function connectUrl(Site $site, string $siteUrl): string
    {
        $verifier = Pkce::verifier();
        $state = Pkce::state();
        $return = $siteUrl . '/?eID=signalhost_server_side_tagging';
        $this->store->rememberReturn(
            $state,
            (string)$this->uriBuilder->buildUriFromRoute(self::MODULE, [], UriBuilder::SHAREABLE_URL)
        );
        $pendings = $this->pendings();
        $pendings[$state] = [
            'verifier' => $verifier,
            'site' => $site->getIdentifier(),
            'site_url' => $siteUrl,
            'return' => $return,
            'at' => time(),
        ];
        $this->backendUser()->setAndSaveSessionData(self::SESSION_KEY, array_slice($pendings, -self::PKCE_KEEP, null, true));
        $query = [
            'v' => '1',
            'platform' => 'typo3',
            'site_url' => $siteUrl,
            'return_url' => $return,
            'site_name' => mb_substr($this->siteName($site), 0, 80),
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'plugin_version' => Api::VERSION,
        ];
        return $this->api->base() . '/api/sites/connect?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The admin's pending connections that have not expired, oldest first.
     *
     * @return array<string, array<string, mixed>>
     */
    private function pendings(): array
    {
        $stored = $this->backendUser()->getSessionData(self::SESSION_KEY);
        if (!is_array($stored)) {
            return [];
        }
        return array_filter(
            $stored,
            static fn(mixed $pending): bool => is_array($pending) && time() - (int)($pending['at'] ?? 0) <= self::PKCE_TTL
        );
    }

    /**
     * Whether signalhost.io may send the admin back to this backend for
     * $siteUrl: SignalHost returns only to the site's own host, its `www.`
     * twin or a subdomain of it, on the same scheme and port.
     */
    private function canReturnHere(string $siteUrl, ServerRequestInterface $request): bool
    {
        $params = $request->getAttribute('normalizedParams');
        if (!$params instanceof NormalizedParams) {
            return false;
        }
        $bare = static fn(string $host): string => (string)preg_replace('/^www\./', '', strtolower($host));
        $siteHost = $bare((string)parse_url($siteUrl, PHP_URL_HOST));
        $here = strtolower($params->getRequestHostOnly());
        $sitePort = (int)(parse_url($siteUrl, PHP_URL_PORT) ?: 0);
        $herePort = $params->getRequestPort();
        $defaultPort = $params->isHttps() ? 443 : 80;
        return ($bare($here) === $siteHost || str_ends_with($here, '.' . $siteHost))
            && (parse_url($siteUrl, PHP_URL_SCHEME) === 'https') === $params->isHttps()
            && ($sitePort ?: $defaultPort) === ($herePort ?: $defaultPort);
    }

    /**
     * This module under another site's host: TYPO3 asks for a login there and
     * then opens the module (a module URL without its token does exactly that).
     */
    private function openThere(string $siteUrl): string
    {
        $path = (string)parse_url((string)$this->uriBuilder->buildUriFromRoute(self::MODULE), PHP_URL_PATH);
        $port = parse_url($siteUrl, PHP_URL_PORT);
        return parse_url($siteUrl, PHP_URL_SCHEME) . '://' . parse_url($siteUrl, PHP_URL_HOST) . ($port ? ':' . $port : '') . $path;
    }

    private function site(ServerRequestInterface $request): ?Site
    {
        $id = (string)($request->getQueryParams()['site'] ?? $request->getParsedBody()['site'] ?? '');
        try {
            return $id !== '' ? $this->siteFinder->getSiteByIdentifier($id) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function siteName(Site $site): string
    {
        $title = $site->getConfiguration()['websiteTitle'] ?? '';
        if (!is_string($title) || trim($title) === '') {
            $title = $site->getDefaultLanguage()->getWebsiteTitle();
        }
        return trim($title) !== '' ? trim($title) : $site->getIdentifier();
    }

    private function back(): ResponseInterface
    {
        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute(self::MODULE), 303);
    }

    private function flash(string $message, ContextualFeedbackSeverity $severity): void
    {
        $this->flashMessageService->getMessageQueueByIdentifier()->enqueue(
            new FlashMessage($message, '', $severity, true)
        );
    }

    private function ll(string $key): string
    {
        $language = $GLOBALS['LANG'] ?? null;
        $text = $language instanceof LanguageService ? $language->sL(self::LL . $key) : '';
        return $text !== '' ? $text : $key;
    }

    private function backendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
