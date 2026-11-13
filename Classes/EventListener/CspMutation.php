<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging\EventListener;

use Signalhost\ServerSideTagging\Snippet;
use Signalhost\ServerSideTagging\Store;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Directive;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Event\PolicyMutatedEvent;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\HashValue;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\SourceKeyword;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\UriValue;

/**
 * Lets a site that enforces a Content Security Policy run the loader and load
 * its tagging host.
 *
 * The loader is allowed by its HASH, not only by the nonce it carries: TYPO3
 * drops the nonce from every cacheable page (it decides that while rendering,
 * before LoaderMiddleware adds the script), and a cacheable page is nearly
 * every page. The hash is added only where the policy does not already allow
 * inline scripts: a hash switches 'unsafe-inline' off, and adding one to such
 * a policy would block every other inline script on the customer's site.
 *
 * What the loader loads comes from the site's tagging address, which is per
 * site and changes when a custom domain goes live, so none of this can be a
 * static mutation in Configuration/ContentSecurityPolicies.php. Only our own
 * host is added: the policies for Google's hosts are the site's.
 */
#[AsEventListener(identifier: 'signalhost-server-side-tagging/csp')]
final class CspMutation
{
    public function __construct(private readonly Store $store) {}

    public function __invoke(PolicyMutatedEvent $event): void
    {
        try {
            $scope = $event->scope;
            if (!$scope->isFrontendSite() || $scope->siteIdentifier === null) {
                return;
            }
            $payload = $this->store->payload($scope->siteIdentifier);
            if (!$payload || empty($payload['ready'])) {
                return;
            }
            $origin = new UriValue('https://' . $payload['host']);
            $inline = Snippet::inline($payload['host'], $payload['loader_path']);
            $policy = $event->getCurrentPolicy();
            foreach ([Directive::ConnectSrc, Directive::ImgSrc, Directive::FrameSrc] as $directive) {
                $policy = $policy->extend($directive, $origin);
            }
            $scripts = [Directive::ScriptSrc];
            if ($policy->has(Directive::ScriptSrcElem)) {
                $scripts[] = Directive::ScriptSrcElem;
            }
            foreach ($scripts as $directive) {
                $current = $policy->get($directive) ?? $policy->get(Directive::DefaultSrc);
                $allowsInline = $current !== null && $current->contains(SourceKeyword::unsafeInline);
                $policy = $allowsInline || $inline === null
                    ? $policy->extend($directive, $origin)
                    : $policy->extend($directive, $origin, HashValue::hash($inline));
            }
            $event->setCurrentPolicy($policy);
        } catch (\Throwable $e) {
            // A policy we could not extend is the site's own; never break it.
        }
    }
}
