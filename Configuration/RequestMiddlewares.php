<?php

declare(strict_types=1);

use Signalhost\ServerSideTagging\Middleware\LoaderMiddleware;

/**
 * Inside the CSP middleware (so the request carries the nonce, and the policy
 * is compiled after the loader consumed it) and inside the site resolver.
 */
return [
    'frontend' => [
        'signalhost/server-side-tagging/loader' => [
            'target' => LoaderMiddleware::class,
            'after' => [
                'typo3/cms-frontend/site',
                'typo3/cms-frontend/csp-headers',
            ],
            'before' => [
                'typo3/cms-core/response-propagation',
            ],
        ],
    ],
];
