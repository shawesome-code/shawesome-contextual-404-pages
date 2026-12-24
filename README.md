# shawesome Contextual 404 Pages for TYPO3

By [shawesome](https://shawesome.de/) · Open source under the [GNU General Public License v2 or later](LICENSE).

> Prototype, tested with TYPO3 13.4.42 and 14.3.14 on PHP 8.5.

Shows a different 404 page depending on the branch of the page tree the requested URL belongs to. A missing product leads to the 404 page of the shop, a missing article to the one of the blog.

## Setup

1. Install the extension and run `vendor/bin/typo3 extension:setup`.
2. Register the handler in `config/sites/<site>/config.yaml`:

   ```yaml
   errorHandling:
     -
       errorCode: 404
       errorHandler: PHP
       errorPhpClassFQCN: Shawesome\Contextual404Pages\Error\ContextualPageErrorHandler
   ```

3. Choose a page in the field *404 page for this branch* of the page properties (tab *Behaviour*). The one of the site root is the default.

## How the page is chosen

The closest existing page of the URL is the starting point: `/shop/missing` belongs to `/shop`. From there up to the site root, the first page with a 404 page applies. 404 pages that are hidden, deleted or not available in the requested language are skipped. Without any, the error page of TYPO3 is shown.

## Extensions with their own error handling

A plugin that answers a missing record itself does not reach this handler. For the extension `news`, set `plugin.tx_news.settings.detail.errorHandling = pageNotFoundHandler`.
