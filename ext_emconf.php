<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'shawesome Contextual 404 Pages',
    'description' => 'Shows a different 404 page depending on the branch of the page tree the requested URL belongs to.',
    'category' => 'fe',
    'author' => 'shawesome',
    'author_email' => 'hello@shawesome.de',
    'state' => 'stable',
    'version' => '1.0.0',
    'constraints' => [
        'depends' => [
            'php' => '8.2.0-8.5.99',
            'typo3' => '13.4.0-14.3.99',
            'frontend' => '13.4.0-14.3.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
    'autoload' => [
        'psr-4' => [
            'Shawesome\\Contextual404Pages\\' => 'Classes/',
        ],
    ],
];
