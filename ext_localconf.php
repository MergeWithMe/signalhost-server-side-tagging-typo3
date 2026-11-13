<?php

declare(strict_types=1);

defined('TYPO3') or die();

// The return from signalhost.io after "Connect with SignalHost" (see ReturnController).
$GLOBALS['TYPO3_CONF_VARS']['FE']['eID_include']['signalhost_server_side_tagging']
    = \Signalhost\ServerSideTagging\Controller\ReturnController::class . '::handle';
