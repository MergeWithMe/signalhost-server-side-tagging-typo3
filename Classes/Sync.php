<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;

/**
 * The hourly heartbeat of one site.
 *
 * Sends what the site knows (versions, the last home-page check) and receives
 * the install payload. What may stop the loader is narrow on purpose (the
 * SignalHost site protocol):
 *
 *   SITE_TOKEN_REVOKED  stop at once and forget the token.
 *   SITE_TOKEN_INVALID  only when seen again six hours later: one bad deploy
 *                       on SignalHost's side must not switch off every site.
 *   anything else       (network, 5xx, 429, non-JSON, a payload that does not
 *                       validate) changes nothing that is served.
 *
 * Nothing here touches TYPO3's caches: the loader is added after the page
 * cache, so the next response carries whatever was stored last.
 */
final class Sync
{
    /**
     * How long SITE_TOKEN_INVALID must persist before it is believed.
     */
    public const INVALID_GRACE = 6 * 3600;

    public function __construct(
        private readonly Store $store,
        private readonly Api $api,
        private readonly SelfCheck $selfCheck,
        private readonly LockFactory $lockFactory,
    ) {}

    /**
     * Whether a site's heartbeat is due.
     *
     * @param array<string, mixed>|null $entry An entry already read, to spare a lookup.
     */
    public function due(string $site, ?array $entry = null): bool
    {
        $entry ??= $this->store->entry($site);
        if (!isset($entry['token'])) {
            return false;
        }
        $payload = $this->store->payload($site, $entry);
        $every = $payload ? (int)$payload['refresh_after'] : 300;
        return time() - (int)($entry['last_sync'] ?? 0) >= max(60, min(3600, $every));
    }

    /**
     * Runs one heartbeat (with the home-page check when $withCheck).
     *
     * $onlyIfDue re-checks under the lock: several visitors can find a
     * heartbeat due at once, and only the first may send it.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function run(string $site, ?string $siteUrl, bool $withCheck = true, bool $onlyIfDue = false): array
    {
        $token = $this->store->token($site);
        if ($token === null) {
            return ['ok' => false, 'error' => 'not_connected'];
        }
        if ($siteUrl === null) {
            return ['ok' => false, 'error' => 'no_site_url'];
        }
        try {
            $lock = $this->lockFactory->createLocker(
                'signalhost_server_side_tagging_' . sha1($site),
                LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK
            );
            if (!$lock->acquire(LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK)) {
                return ['ok' => false, 'error' => 'busy'];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'busy'];
        }
        try {
            if ($onlyIfDue && !$this->due($site)) {
                return ['ok' => true, 'error' => null];
            }
            // Copy guard: a staging copy must never report as the live site.
            if (!$this->store->isConnectedSite($site, $siteUrl)) {
                $this->store->save($site, ['last_sync' => time(), 'last_error' => 'site_moved']);
                return ['ok' => false, 'error' => 'site_moved'];
            }
            $this->store->save($site, ['last_sync' => time()]);

            $check = $withCheck
                ? $this->selfCheck->run($site, $siteUrl, $this->store->payload($site))
                : $this->store->get($site, 'self_check');
            $body = [
                'plugin' => Api::VERSION,
                'cms' => (new Typo3Version())->getVersion(),
                'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                'siteUrl' => $siteUrl,
            ];
            if (is_array($check) && isset($check['state'])) {
                $body['selfCheck'] = [
                    'state' => $check['state'],
                    'host' => $check['host'] ?? null,
                    'checkedAt' => gmdate('Y-m-d\TH:i:s\Z', (int)($check['checked_at'] ?? time())),
                ];
            }
            return $this->apply($site, $this->api->heartbeat($token, $body));
        } finally {
            $lock->release();
        }
    }

    /**
     * Applies an answer of the token exchange or of a heartbeat.
     *
     * @param array{status: int, body: ?array, error: ?string} $answer
     * @return array{ok: bool, error: ?string}
     */
    public function apply(string $site, array $answer): array
    {
        $now = time();
        $code = is_array($answer['body']) ? (string)($answer['body']['code'] ?? '') : '';
        if ($answer['status'] === 401 && $code === 'SITE_TOKEN_REVOKED') {
            $this->store->forget($site);
            return ['ok' => false, 'error' => 'revoked'];
        }
        if ($answer['status'] === 401 && $code === 'SITE_TOKEN_INVALID') {
            $since = (int)$this->store->get($site, 'invalid_since', 0);
            if ($since === 0) {
                $this->store->save($site, ['invalid_since' => $now, 'last_error' => 'SITE_TOKEN_INVALID']);
            } elseif ($now - $since >= self::INVALID_GRACE) {
                $this->store->forget($site);
                return ['ok' => false, 'error' => 'invalid'];
            }
            return ['ok' => false, 'error' => 'SITE_TOKEN_INVALID'];
        }
        if ($answer['error'] !== null) {
            $this->store->save($site, ['last_error' => (string)$answer['error']]);
            return ['ok' => false, 'error' => (string)$answer['error']];
        }

        $payload = Payload::normalize($answer['body']['payload'] ?? $answer['body'], $this->api->base());
        if ($payload === null) {
            $this->store->save($site, ['last_error' => 'invalid_payload']);
            return ['ok' => false, 'error' => 'invalid_payload'];
        }
        $this->store->save($site, ['payload' => $payload, 'last_error' => null, 'invalid_since' => null]);
        return ['ok' => true, 'error' => null];
    }
}
