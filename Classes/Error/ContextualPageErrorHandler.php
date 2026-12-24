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
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Routing\PageSlugCandidateProvider;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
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

    /**
     * @param array<string, mixed> $configuration
     */
    public function __construct(private readonly int $statusCode, array $configuration) {}

    /**
     * @param array<string, mixed> $reasons
     */
    public function handlePageError(ServerRequestInterface $request, string $message, array $reasons = []): ResponseInterface
    {
        $site = $request->getAttribute('site');
        $errorPageId = $site instanceof Site ? $this->findErrorPage($request, $site) : 0;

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
        if (!$language instanceof SiteLanguage) {
            $language = $site->getDefaultLanguage();
        }
        $context = clone GeneralUtility::makeInstance(Context::class);
        $context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));

        [$pageId, $mountPoint] = $this->findClosestPage($request, $site, $language, $context);
        foreach (GeneralUtility::makeInstance(RootlineUtility::class, $pageId, $mountPoint, $context)->get() as $page) {
            $errorPageId = $this->resolveErrorPage((int)($page[self::FIELD] ?? 0), $context);
            if ($errorPageId > 0) {
                return $errorPageId;
            }
            // Do not inherit from a site this one is nested in.
            if ((int)$page['uid'] === $site->getRootPageId()) {
                break;
            }
        }
        return 0;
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
            return [$routing->getPageId(), (string)($routing->getRouteArguments()['MP'] ?? '')];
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
        if (
            $pageType === PageRepository::DOKTYPE_MOUNTPOINT
            && $page['mount_pid_ol']
            && $pageRepository->getPage((int)$page['mount_pid']) === []
        ) {
            return false;
        }
        // A page above can extend its access restrictions to its subpages.
        $accessVoter = GeneralUtility::makeInstance(RecordAccessVoter::class);
        foreach (GeneralUtility::makeInstance(RootlineUtility::class, $pageId, '', $context)->get() as $parent) {
            if (!$accessVoter->accessGrantedForPageInRootLine($parent, $context)) {
                return false;
            }
        }
        return true;
    }

    private function createDefaultResponse(string $message): ResponseInterface
    {
        $content = GeneralUtility::makeInstance(ErrorPageController::class)
            ->errorAction('Page Not Found', $message, 0, $this->statusCode);
        return new HtmlResponse($content, $this->statusCode);
    }
}
