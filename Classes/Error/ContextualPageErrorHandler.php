<?php

declare(strict_types=1);

namespace Shawesome\Contextual404Pages\Error;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Controller\ErrorPageController;
use TYPO3\CMS\Core\Domain\Access\RecordAccessVoter;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Error\PageErrorHandler\PageContentErrorHandler;
use TYPO3\CMS\Core\Error\PageErrorHandler\PageErrorHandlerInterface;
use TYPO3\CMS\Core\Exception\Page\RootLineException;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Routing\PageSlugCandidateProvider;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;

/**
 * Shows the error page of the branch of the page tree the requested URL belongs to.
 *
 * The closest existing page of the URL is the starting point. From there, the first page
 * up to the site root with a usable error page wins, so the site root holds the default.
 */
final class ContextualPageErrorHandler implements PageErrorHandlerInterface
{
    public const FIELD = 'tx_shawesomecontextual404pages_page';

    /**
     * Page types that have no content of their own. Those of other extensions are allowed.
     */
    private const UNSUITABLE_PAGE_TYPES = [
        PageRepository::DOKTYPE_LINK,
        PageRepository::DOKTYPE_BE_USER_SECTION,
        PageRepository::DOKTYPE_SPACER,
        PageRepository::DOKTYPE_SYSFOLDER,
    ];

    public function __construct(private readonly int $statusCode) {}

    /**
     * @param array<string, mixed> $reasons
     */
    public function handlePageError(ServerRequestInterface $request, string $message, array $reasons = []): ResponseInterface
    {
        $site = $request->getAttribute('site');
        // The core sets the attribute in the request of an error page. If that one fails as well,
        // another error page must not be looked up, as they could request each other endlessly.
        $errorPageId = $site instanceof Site && $request->getAttribute('originalRequest') === null
            ? $this->findErrorPage($request, $site)
            : 0;

        if ($errorPageId === 0) {
            return $this->createDefaultResponse($message);
        }

        // The core renders the page, including language, CSP headers and loop protection.
        return GeneralUtility::makeInstance(
            PageContentErrorHandler::class,
            $this->statusCode,
            ['errorContentSource' => 't3://page?uid=' . $errorPageId]
        )->handlePageError($request, $message, $reasons);
    }

    private function findErrorPage(ServerRequestInterface $request, Site $site): int
    {
        $language = $request->getAttribute('language');
        $language = $this->getAvailableLanguage($site, $language instanceof SiteLanguage ? $language : $site->getDefaultLanguage());
        $context = $this->createContext($language);

        [$pageId, $mountPoint] = $this->findClosestPage($request, $site, $language, $context);
        // The mount point can be a parameter of the URL that does not fit, and the page can be one of another site.
        $errorPageIds = $this->getErrorPagesOfBranch($pageId, $mountPoint, $site, $context)
            ?: $this->getErrorPagesOfBranch($pageId, '', $site, $context)
            ?: $this->getErrorPagesOfBranch($site->getRootPageId(), '', $site, $context);
        foreach ($errorPageIds as $errorPageId) {
            $errorPageId = $this->resolveErrorPage($errorPageId, $context);
            if ($errorPageId > 0 && $this->isUsableInItsSite($errorPageId, $site, $language)) {
                return $errorPageId;
            }
        }
        return 0;
    }

    /**
     * Returns the values of the field from the page up to the site root, or nothing if the page is not part of the site.
     *
     * @return list<int>
     */
    private function getErrorPagesOfBranch(int $pageId, string $mountPoint, Site $site, Context $context): array
    {
        $errorPageIds = [];
        foreach ($this->getRootLine($pageId, $mountPoint, $context) as $page) {
            if (isset($page['_MOUNT_PAGE'])) {
                // The mounted page replaces the mount point here, but the setting of the mount point comes first.
                $mountPage = GeneralUtility::makeInstance(PageRepository::class, $context)->getPage_noCheck((int)$page['_MOUNT_PAGE']['uid']);
                $errorPageIds[] = (int)($mountPage[self::FIELD] ?? 0);
            }
            $errorPageIds[] = (int)($page[self::FIELD] ?? 0);
            // Do not inherit from a site this one is nested in.
            if ((int)($page['_MOUNT_PAGE']['uid'] ?? $page['uid']) === $site->getRootPageId()) {
                return $errorPageIds;
            }
        }
        return [];
    }

    /**
     * Returns the pages from the given one up to the root of the page tree, or nothing if one of them is missing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRootLine(int $pageId, string $mountPoint, Context $context): array
    {
        try {
            return GeneralUtility::makeInstance(RootlineUtility::class, $pageId, $mountPoint, $context)->get();
        } catch (RootLineException) {
            return [];
        }
    }

    private function createContext(SiteLanguage $language): Context
    {
        $context = clone GeneralUtility::makeInstance(Context::class);
        $context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));
        return $context;
    }

    /**
     * Returns the language the core renders an error page of the site in.
     */
    private function getAvailableLanguage(Site $site, SiteLanguage $language): SiteLanguage
    {
        $available = $language->isEnabled() ? $site->getAllLanguages()[$language->getLanguageId()] ?? null : null;
        $available ??= $site->getDefaultLanguage();
        if ($available->isEnabled()) {
            return $available;
        }
        $enabledLanguages = $site->getLanguages();
        return reset($enabledLanguages) ?: $available;
    }

    /**
     * Returns the page of the request, or the one with the longest slug the URL starts with,
     * and the mount point it is shown in.
     *
     * @return array{int, string}
     */
    private function findClosestPage(ServerRequestInterface $request, Site $site, SiteLanguage $language, Context $context): array
    {
        $routing = $request->getAttribute('routing');
        // The page exists, but cannot be shown, or a plugin on it did not find its record.
        if ($routing instanceof PageArguments && $routing->getPageId() > 0) {
            $mountPoint = $routing->getArguments()['MP'] ?? '';
            $isValid = is_string($mountPoint) && preg_match('/^\d+-\d+(,\d+-\d+)*$/D', $mountPoint) === 1;
            return [$routing->getPageId(), $isValid ? $mountPoint : ''];
        }

        $path = $routing instanceof SiteRouteResult ? $routing->getTail() : $request->getUri()->getPath();
        $candidates = GeneralUtility::makeInstance(PageSlugCandidateProvider::class, $context, $site, null)
            ->getCandidatesForPath('/' . trim($path, '/'), $language);

        $closest = null;
        foreach ($candidates as $candidate) {
            // Candidates of fallback languages follow those of the requested language.
            if ($closest === null || strlen($candidate['slug']) > strlen($closest['slug'])) {
                $closest = $candidate;
            }
        }
        return $closest === null
            ? [$site->getRootPageId(), '']
            : [(int)($closest['l10n_parent'] ?: $closest['uid']), (string)($closest['MPvar'] ?? '')];
    }

    /**
     * Returns the page to render, which is the target if the error page is a shortcut, or 0 if there is none.
     *
     * TYPO3 13 does not follow the redirect of a shortcut, but answers with the status 500.
     */
    private function resolveErrorPage(int $pageId, Context $context): int
    {
        if ($pageId <= 0 || !$this->isUsable($pageId, $context)) {
            return 0;
        }
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $context);
        try {
            $page = $pageRepository->resolveShortcutPage($pageRepository->getPage($pageId));
        } catch (\Exception) {
            // The target is missing or not accessible, or shortcuts are looping. The types differ by version.
            return 0;
        }
        if ((int)$page['uid'] === $pageId) {
            // Still a shortcut: TYPO3 13 does not resolve random subpages here.
            return (int)$page['doktype'] === PageRepository::DOKTYPE_SHORTCUT ? 0 : $pageId;
        }
        return $this->isUsable((int)$page['uid'], $context) ? (int)$page['uid'] : 0;
    }

    /**
     * Whether the error page has content that visitors can see in the language of the request.
     */
    private function isUsable(int $pageId, Context $context): bool
    {
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $context);
        $page = $pageRepository->getPage($pageId);
        if ($page === [] || !$pageRepository->isPageSuitableForLanguage($page, $context->getAspect('language'))) {
            return false;
        }
        $pageType = (int)$page['doktype'];
        if (in_array($pageType, self::UNSUITABLE_PAGE_TYPES, true)) {
            return false;
        }
        // The mount point shows the mounted page instead of itself.
        if ($pageType === PageRepository::DOKTYPE_MOUNTPOINT && $page['mount_pid_ol']) {
            $page = $pageRepository->getPage((int)$page['mount_pid']);
            if ($page === [] || !$pageRepository->isPageSuitableForLanguage($page, $context->getAspect('language'))) {
                return false;
            }
        }
        // The page shows the content of another page.
        $contentPageId = (int)($page['content_from_pid'] ?? 0);
        if ($contentPageId > 0) {
            $contentPageType = (int)($pageRepository->getPage($contentPageId)['doktype'] ?? PageRepository::DOKTYPE_SYSFOLDER);
            if (
                in_array($contentPageType, [PageRepository::DOKTYPE_SPACER, PageRepository::DOKTYPE_SYSFOLDER], true)
                || !$this->isRootLineAccessible($contentPageId, $context)
            ) {
                return false;
            }
        }
        return $this->isRootLineAccessible($pageId, $context);
    }

    /**
     * Whether no page above restricts the access to its subpages.
     */
    private function isRootLineAccessible(int $pageId, Context $context): bool
    {
        $rootLine = $this->getRootLine($pageId, '', $context);
        $accessVoter = GeneralUtility::makeInstance(RecordAccessVoter::class);
        foreach ($rootLine as $page) {
            if (
                (int)$page['doktype'] === PageRepository::DOKTYPE_BE_USER_SECTION
                || !$accessVoter->accessGrantedForPageInRootLine($page, $context)
            ) {
                return false;
            }
        }
        return $rootLine !== [];
    }

    /**
     * Whether the site of the error page exists and can show it. Another site can have other languages and fallbacks.
     */
    private function isUsableInItsSite(int $pageId, Site $currentSite, SiteLanguage $language): bool
    {
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($pageId);
        } catch (SiteNotFoundException) {
            return false;
        }
        return $site->getIdentifier() === $currentSite->getIdentifier()
            || $this->isUsable($pageId, $this->createContext($this->getAvailableLanguage($site, $language)));
    }

    private function createDefaultResponse(string $message): ResponseInterface
    {
        $content = GeneralUtility::makeInstance(ErrorPageController::class)
            ->errorAction('Page Not Found', $message, 0, $this->statusCode);
        return new HtmlResponse($content, $this->statusCode);
    }
}
