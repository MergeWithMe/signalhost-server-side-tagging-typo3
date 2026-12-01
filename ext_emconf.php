<?php

/**
 * Classic-mode installations and TER read this file; Composer reads
 * composer.json. Keep the version and the constraints of both in step.
 */
$EM_CONF[$_EXTKEY] = [
    'title' => 'SignalHost Server-Side Tagging for Google Tag Manager',
    'description' => 'Server-side Google Tag Manager (sGTM) hosting for TYPO3: connect a site once, and the tracking loader is on every page, past ad blockers, kept up to date.',
    'category' => 'services',
    'author' => 'Algorithmo Server-Side Tag Manager Team',
    'author_email' => 'hello@signalhost.io',
    'author_company' => 'Algorithmo GmbH',
    'state' => 'stable',
    'version' => '1.1.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.4.99',
            'php' => '8.2.0-8.5.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
