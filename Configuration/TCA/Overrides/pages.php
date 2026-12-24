<?php

declare(strict_types=1);

use Shawesome\Contextual404Pages\Error\ContextualPageErrorHandler;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

defined('TYPO3') or die();

$labels = 'LLL:EXT:shawesome_contextual_404_pages/Resources/Private/Language/locallang_db.xlf:';

// The database column is created from this definition.
ExtensionManagementUtility::addTCAcolumns('pages', [
    ContextualPageErrorHandler::FIELD => [
        'label' => $labels . 'pages.error_page',
        'description' => $labels . 'pages.error_page.description',
        'exclude' => true,
        // The page is chosen once; its translation is shown in the language of the request.
        'l10n_mode' => 'exclude',
        'config' => [
            'type' => 'group',
            'allowed' => 'pages',
            'relationship' => 'manyToOne',
            'size' => 1,
            'default' => 0,
        ],
    ],
]);

ExtensionManagementUtility::addToAllTCAtypes(
    'pages',
    ContextualPageErrorHandler::FIELD,
    '',
    'after:php_tree_stop'
);
