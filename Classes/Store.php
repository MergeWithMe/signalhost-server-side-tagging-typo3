<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Everything the extension keeps: one Registry entry per TYPO3 site.
 *
 * The Registry (sys_registry), not the site configuration: none of it may
 * travel to another environment with config/sites/ in Git (the token is this
 * installation's alone), and a staging copy made from a database dump is
 * caught by the copy guard below. Each site of a multi-site installation has
 * its own connection, keyed by the site identifier:
 *
 *   token          the site token, sealed under the installation's encryptionKey
 *   connected_url  the site URL the connection was made under (copy guard)
 *   payload        the last GOOD install payload (Payload::normalize)
 *   last_sync      unix time of the last heartbeat; last_error its error
 *   invalid_since  first SITE_TOKEN_INVALID seen (believed only 6 h later)
 *   self_check     the last home-page check
 */
final class Store
{
    public const NAMESPACE = 'signalhost_server_side_tagging';

    public function __construct(private readonly Registry $registry) {}

    /**
     * The whole entry of one site.
     *
     * @return array<string, mixed>
     */
    public function entry(string $site): array
    {
        $entry = $this->registry->get(self::NAMESPACE, self::key($site), []);
        return is_array($entry) ? $entry : [];
    }

    public function get(string $site, string $key, mixed $default = null): mixed
    {
        $entry = $this->entry($site);
        return array_key_exists($key, $entry) ? $entry[$key] : $default;
    }

    /**
     * Merges $values into the site's entry; null deletes a key.
     *
     * @param array<string, mixed> $values
     */
    public function save(string $site, array $values): void
    {
        $entry = $this->entry($site);
        foreach ($values as $key => $value) {
            if ($value === null) {
                unset($entry[$key]);
            } else {
                $entry[$key] = $value;
            }
        }
        $this->registry->set(self::NAMESPACE, self::key($site), $entry);
    }

    /**
     * Forgets a site's connection (after a disconnect or a revoked token).
     */
    public function forget(string $site): void
    {
        $this->registry->remove(self::NAMESPACE, self::key($site));
    }

    /**
     * Forgets every site (the extension is being deactivated).
     */
    public function forgetAll(): void
    {
        $this->registry->removeAllByNamespace(self::NAMESPACE);
    }

    /**
     * The site token, or null when not connected (or the encryption key changed).
     */
    public function token(string $site): ?string
    {
        $stored = $this->get($site, 'token');
        if (!is_string($stored) || preg_match('/^(?:[0-9a-f]{2})+$/', $stored) !== 1) {
            return null;
        }
        $raw = sodium_hex2bin($stored);
        if (strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::secretKey()
        );
        return $plain === false ? null : $plain;
    }

    /**
     * Seals a site token for storage.
     *
     * A database dump alone does not yield a usable token: the key comes from
     * settings.php. If the encryption key changes, the token no longer opens and
     * the page asks to connect again, while the stored payload keeps serving.
     */
    public function seal(string $token): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return sodium_bin2hex($nonce . sodium_crypto_secretbox($token, $nonce, self::secretKey()));
    }

    public function connected(string $site): bool
    {
        return $this->token($site) !== null;
    }

    /**
     * The last good payload of a site, or null.
     *
     * @param array<string, mixed>|null $entry An entry already read, to spare a lookup.
     * @return array<string, mixed>|null
     */
    public function payload(string $site, ?array $entry = null): ?array
    {
        $payload = ($entry ?? $this->entry($site))['payload'] ?? null;
        return is_array($payload)
            && Validate::host($payload['host'] ?? null) !== null
            && Validate::loaderPath($payload['loader_path'] ?? null) !== null ? $payload : null;
    }

    /**
     * A site's address as the connection names it: scheme, host, base path,
     * no trailing slash, no language prefix.
     *
     * A base with a host (https://example.com/) is the site's address wherever
     * the request came from; a relative base (/) belongs to whatever host the
     * request used, and is null without one.
     */
    public static function siteUrl(Site $site, ?ServerRequestInterface $request): ?string
    {
        $base = $site->getBase();
        $path = rtrim($base->getPath(), '/');
        $params = $request?->getAttribute('normalizedParams');
        if ($base->getHost() !== '') {
            $scheme = $base->getScheme() !== '' ? $base->getScheme()
                : ($params instanceof NormalizedParams && !$params->isHttps() ? 'http' : 'https');
            $port = $base->getPort();
            return $scheme . '://' . strtolower($base->getHost()) . ($port ? ':' . $port : '') . $path;
        }
        if (!$params instanceof NormalizedParams) {
            return null;
        }
        return rtrim($params->getRequestHost(), '/') . $path;
    }

    /**
     * Whether $current is the site the connection was made under.
     *
     * A staging copy keeps the code it had but never reports or prints under
     * another address. "www." and the scheme are not differences.
     */
    public function isConnectedSite(string $site, ?string $current, ?array $entry = null): bool
    {
        $connected = (string)(($entry ?? $this->entry($site))['connected_url'] ?? '');
        if ($connected === '' || $current === null) {
            return $connected === '';
        }
        return self::comparable($connected) === self::comparable($current);
    }

    /**
     * A site URL reduced to what identifies the site.
     */
    public static function comparable(string $url): string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT);
        $path = rtrim((string)parse_url($url, PHP_URL_PATH), '/');
        return preg_replace('/^www\./', '', $host) . ($port ? ':' . $port : '') . $path;
    }

    /**
     * Remembers where the backend module lives, for the return of a connection.
     *
     * The return lands on the site's frontend (ReturnController), which cannot
     * read the admin's backend session and does not know the backend URL (its
     * entry point is configurable, and may sit on another subdomain). Keyed by
     * a hash of the state; kept 12 hours, at most 50.
     */
    public function rememberReturn(string $state, string $moduleUrl): void
    {
        $now = time();
        $returns = array_filter(
            (array)$this->registry->get(self::NAMESPACE, 'returns', []),
            static fn(mixed $entry): bool => is_array($entry) && $now - (int)($entry['at'] ?? 0) <= 12 * 3600
        );
        $returns[hash('sha256', $state)] = ['url' => $moduleUrl, 'at' => $now];
        $this->registry->set(self::NAMESPACE, 'returns', array_slice($returns, -50, null, true));
    }

    /**
     * The module URL remembered for a state, or null.
     */
    public function returnTo(string $state): ?string
    {
        $entry = ((array)$this->registry->get(self::NAMESPACE, 'returns', []))[hash('sha256', $state)] ?? null;
        if (!is_array($entry) || time() - (int)($entry['at'] ?? 0) > 12 * 3600) {
            return null;
        }
        $url = (string)($entry['url'] ?? '');
        return preg_match('~^https?://[^\s"<>]+$~', $url) === 1 ? $url : null;
    }

    private static function key(string $site): string
    {
        return 'site:' . $site;
    }

    /**
     * The secretbox key, derived from this installation's encryptionKey.
     */
    private static function secretKey(): string
    {
        $encryptionKey = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');
        return sodium_crypto_generichash(
            $encryptionKey . '|signalhost-site-token',
            '',
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES
        );
    }
}
