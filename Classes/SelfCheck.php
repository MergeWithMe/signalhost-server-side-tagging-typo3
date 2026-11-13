<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Decides "installed" from the site: a logged-out fetch of the home page.
 *
 * `stale` (an old host is on the page) wins over everything, then
 * `duplicate`, then `found`; `blocked` when the page cannot be fetched — many
 * hosts refuse a request to themselves, which is common and harmless.
 *
 * No cache-busting query string: the loader is added after TYPO3's page cache
 * (LoaderMiddleware), so a cached page is current, and an unknown parameter
 * without a cHash is a 404 wherever cacheHash.enforceValidation is on.
 */
final class SelfCheck
{
    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly Store $store,
    ) {}

    /**
     * Fetches a site's home page, classifies it and stores the result.
     *
     * @param array<string, mixed>|null $payload
     * @return array{state: string, host: ?string, checked_at: int}
     */
    public function run(string $site, string $siteUrl, ?array $payload): array
    {
        $status = 0;
        $html = '';
        try {
            $response = $this->requestFactory->request($siteUrl . '/', 'GET', [
                'headers' => [
                    'Cache-Control' => 'no-cache',
                    'Pragma' => 'no-cache',
                    'User-Agent' => 'SignalHost-TYPO3/' . Api::VERSION . ' self-check',
                ],
                'allow_redirects' => ['max' => 3],
                'http_errors' => false,
                'timeout' => 15,
                'connect_timeout' => 5,
            ]);
            $status = $response->getStatusCode();
            $html = (string)$response->getBody();
        } catch (\Throwable $e) {
            $status = 0;
        }
        $result = $status === 200
            ? self::classify($html, $payload['host'] ?? null, $payload['loader_path'] ?? null, $payload['known_hosts'] ?? [])
            : ['state' => 'blocked', 'host' => null];
        $result['checked_at'] = time();
        $this->store->save($site, ['self_check' => $result]);
        return $result;
    }

    /**
     * Classifies a page's HTML against the expected host and loader path.
     *
     * @param array<int, string> $knownHosts
     * @return array{state: string, host: ?string}
     */
    public static function classify(string $html, ?string $host, ?string $loaderPath, array $knownHosts): array
    {
        $result = ['state' => 'missing', 'host' => null];
        if ($host === null || $loaderPath === null) {
            return $result;
        }
        preg_match_all('~https://([a-z0-9.-]+)/[\'"]\s*\+\s*p\s*\+\s*[\'"]\.js~i', $html, $hosts);
        $found = array_map('strtolower', $hosts[1]);
        $ours = preg_match_all('~[\'"]dataLayer[\'"]\s*,\s*[\'"]' . preg_quote($loaderPath, '~') . '[\'"]\s*\)~', $html);
        $current = count(array_keys($found, $host, true));
        $older = array_diff(array_intersect($found, $knownHosts), [$host]);

        if (!empty($older)) {
            return ['state' => 'stale', 'host' => reset($older)];
        }
        if ($current > 1 || $ours > 1) {
            return ['state' => 'duplicate', 'host' => $host];
        }
        if ($current === 1 && $ours >= 1) {
            return ['state' => 'found', 'host' => $host];
        }
        return $result;
    }
}
