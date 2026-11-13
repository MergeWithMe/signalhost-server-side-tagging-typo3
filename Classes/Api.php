<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * The SignalHost site API (`/api/sites/v1`).
 *
 * The same public contract the WordPress plugin, the Joomla extension and the
 * Drupal module speak. Every answer is ['status' => int, 'body' => ?array,
 * 'error' => ?string]; nothing here throws. Redirects are never followed: the
 * API is on the apex host, `www.` answers 301, and a client that follows a
 * redirected POST turns it into a GET. A non-JSON answer or a 3xx is "blocked"
 * (by a firewall, as a rule).
 */
final class Api
{
    /**
     * The extension's version, sent with every request.
     */
    public const VERSION = '1.0.0';

    public function __construct(private readonly RequestFactory $requestFactory) {}

    /**
     * The SignalHost base URL.
     *
     * Overridable for a local SignalHost in development, in settings.php or
     * additional.php:
     * $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['signalhost_server_side_tagging']['apiBase'].
     */
    public function base(): string
    {
        $base = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['signalhost_server_side_tagging']['apiBase'] ?? null;
        return is_string($base) && $base !== '' ? rtrim($base, '/') : 'https://signalhost.io';
    }

    /**
     * Exchanges a one-time code (and the PKCE verifier) for a site token.
     *
     * @return array{status: int, body: ?array, error: ?string}
     */
    public function exchange(string $code, string $verifier, string $siteUrl, string $returnUrl): array
    {
        return $this->request('POST', '/api/sites/v1/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'site_url' => $siteUrl,
            'return_url' => $returnUrl,
        ]);
    }

    /**
     * The heartbeat: what the site knows in, the install payload out.
     *
     * @param array<string, mixed> $body
     * @return array{status: int, body: ?array, error: ?string}
     */
    public function heartbeat(string $token, array $body): array
    {
        return $this->request('POST', '/api/sites/v1/sync', $body, $token);
    }

    /**
     * Revokes the site token at SignalHost.
     *
     * @return array{status: int, body: ?array, error: ?string}
     */
    public function revoke(string $token, int $timeout = 10): array
    {
        return $this->request('DELETE', '/api/sites/v1/self', null, $token, $timeout);
    }

    /**
     * One request; never throws.
     *
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: ?array, error: ?string}
     */
    private function request(string $method, string $path, ?array $body = null, ?string $token = null, int $timeout = 15): array
    {
        $options = [
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'SignalHost-TYPO3/' . self::VERSION . ' (+https://signalhost.io)',
            ],
            'allow_redirects' => false,
            'http_errors' => false,
            'timeout' => $timeout,
            'connect_timeout' => min(10, $timeout),
        ];
        if ($body !== null) {
            $options['json'] = $body;
        }
        if ($token !== null) {
            $options['headers']['Authorization'] = 'Bearer ' . $token;
        }

        try {
            $response = $this->requestFactory->request($this->base() . $path, $method, $options);
        } catch (\Throwable $e) {
            return ['status' => 0, 'body' => null, 'error' => 'network: ' . $e->getMessage()];
        }

        $status = $response->getStatusCode();
        if ($status === 204) {
            return ['status' => 204, 'body' => [], 'error' => null];
        }
        $decoded = json_decode((string)$response->getBody(), true);
        if (($status >= 300 && $status < 400) || !is_array($decoded)) {
            return ['status' => $status, 'body' => null, 'error' => 'blocked'];
        }
        $error = $status >= 400 ? (string)($decoded['code'] ?? 'HTTP ' . $status) : null;
        return ['status' => $status, 'body' => $decoded, 'error' => $error];
    }
}
