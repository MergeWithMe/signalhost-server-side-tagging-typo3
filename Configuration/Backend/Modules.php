<?php

declare(strict_types=1);

use Signalhost\ServerSideTagging\Controller\DashboardController;

/**
 * Site Management › SignalHost.
 *
 * The path is fixed, not derived from the parent, so it is the same on every
 * TYPO3 version this extension supports. The return from signalhost.io lands
 * on the public route in Routes.php and is refreshed to this module.
 */
return [
    'signalhost_server_side_tagging' => [
        'parent' => 'site',
        'position' => ['after' => 'site_configuration'],
        'access' => 'admin',
        'workspaces' => 'live',
        'path' => '/module/signalhost',
        'iconIdentifier' => 'signalhost-server-side-tagging',
        'labels' => 'LLL:EXT:signalhost_server_side_tagging/Resources/Private/Language/locallang_mod.xlf',
        'routes' => [
            '_default' => [
                'target' => DashboardController::class . '::indexAction',
            ],
            'refresh' => [
                'path' => '/refresh',
                'target' => DashboardController::class . '::refreshAction',
            ],
            'disconnect' => [
                'path' => '/disconnect',
                'target' => DashboardController::class . '::disconnectAction',
                'methods' => ['POST'],
            ],
        ],
    ],
];
