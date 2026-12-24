# shawesome Contextual 404 Pages

By [shawesome](https://shawesome.de/) · Open source under the [GNU General Public License v2 or later](LICENSE).

Extension for the content management system TYPO3. It shows a different 404 page depending on the branch of the page tree the requested URL belongs to. A missing product leads to the 404 page of the shop, a missing article to the one of the blog.

![Field "404 page for this branch" in the page properties](.github/images/page-properties.png)

## Requirements

TYPO3 13.4 or 14.3 and PHP 8.2 or later. Tested with TYPO3 13.4.42 and 14.3.14 on PHP 8.2 and 8.5.

## Setup

1. Install the extension:

   ```bash
   composer require shawesome/contextual-404-pages
   vendor/bin/typo3 extension:setup
   ```

2. Register the handler in the `config.yaml` of each site, in `config/sites/<site>/`:

   ```yaml
   errorHandling:
     -
       errorCode: 404
       errorHandler: PHP
       errorPhpClassFQCN: Shawesome\Contextual404Pages\Error\ContextualPageErrorHandler
   ```

3. Choose a page in the field *404 page for this branch* of the page properties (tab *Behavior*). The one of the site root is the default.

Editors without admin rights see the field once their user group has access to it (*Allowed excludefields*).

## How the page is chosen

The closest existing page of the URL is the starting point: `/shop/missing` belongs to `/shop`. Folders and menu separators in the URL count as well. From there up to the site root, the first page with a usable 404 page applies. Without any, the error page of TYPO3 is shown.

A 404 page is skipped if it

- is hidden, deleted, or outside its start and end time,
- is not accessible to the visitor, also because of a protected page above it,
- is not available in the requested language or its fallbacks,
- is not part of a site,
- has no content of its own: links, folders, menu separators, backend user sections, shortcuts without a usable target, and mount points that show such a page, a shortcut or another mount point instead of themselves,
- shows the content of another page that is not accessible.

If the 404 page is a shortcut, its target is shown.

- **Mount points:** Below a mount point, the 404 pages of its branch apply, not those above the mounted page.
- **Several sites:** The 404 page can be part of another site. A site nested in the page tree of another one does not inherit its 404 pages.
- **Workspaces:** The preview uses the 404 pages of the workspace.

## Known limitations

- Preview links of workspaces: if a missing URL is opened directly with the parameter `ADMCMD_prev` and its 404 page exists only in the workspace, TYPO3 13 answers with the status 500 and TYPO3 14 with its own error page. It works once the preview is open.
- Preview with a simulated user group: if a plugin on the previewed page reports a missing record and the 404 page is only accessible to that group, TYPO3 13 may answer with the status 500.
- Folders and menu separators inside a mounted page tree are not taken into account in TYPO3 14. The 404 page of the closest page above applies.
- A mount point that points to another mount point leads to the status 500 in TYPO3 itself.

## Extensions with their own error handling

A plugin that answers a missing record itself does not reach this handler. For the extension `news`, set `plugin.tx_news.settings.detail.errorHandling = pageNotFoundHandler`.

## Development

```bash
composer install
composer check:style
composer check:types
composer test
```

The functional tests need a database, see the [documentation of the testing framework](https://docs.typo3.org/permalink/t3coreapi:testing). With SQLite: `typo3DatabaseDriver=pdo_sqlite composer test`.

## Trademark

TYPO3 is a trademark of the TYPO3 Association. This extension is an independent project and not affiliated with or endorsed by the TYPO3 Association.
