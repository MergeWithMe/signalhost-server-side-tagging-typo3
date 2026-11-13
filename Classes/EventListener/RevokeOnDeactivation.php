<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging\EventListener;

use Signalhost\ServerSideTagging\Api;
use Signalhost\ServerSideTagging\Store;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Package\Event\AfterPackageDeactivationEvent;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Deactivating the extension (Extension Manager, classic mode) revokes every
 * site token at SignalHost and removes everything the extension stored.
 *
 * `composer remove` runs no TYPO3 code, so a Composer-mode site that removes
 * the extension leaves its tokens to lapse: SignalHost shows the site as not
 * checking in, and Settings › Connected sites removes it there.
 */
#[AsEventListener(identifier: 'signalhost-server-side-tagging/revoke-on-deactivation')]
final class RevokeOnDeactivation
{
    public function __construct(
        private readonly Store $store,
        private readonly Api $api,
        private readonly SiteFinder $siteFinder,
    ) {}

    public function __invoke(AfterPackageDeactivationEvent $event): void
    {
        if ($event->getPackageKey() !== 'signalhost_server_side_tagging') {
            return;
        }
        try {
            foreach ($this->siteFinder->getAllSites(false) as $site) {
                $token = $this->store->token($site->getIdentifier());
                if ($token !== null) {
                    $this->api->revoke($token, 5);
                }
            }
        } catch (\Throwable $e) {
            // Removing the extension must never fail over a revoke.
        }
        $this->store->forgetAll();
    }
}
