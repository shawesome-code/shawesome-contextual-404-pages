<?php

declare(strict_types=1);

namespace Shawesome\Contextual404Pages\Tests\Functional\Error;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Shawesome\Contextual404Pages\Error\ContextualPageErrorHandler;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ContextualPageErrorHandlerTest extends FunctionalTestCase
{
    private const CORE_ERROR_PAGE = 'Page Not Found';

    protected array $coreExtensionsToLoad = ['typo3/cms-workspaces'];

    protected array $testExtensionsToLoad = ['shawesome/contextual-404-pages'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        foreach (['main' => 1, 'second' => 60, 'nested' => 70] as $identifier => $rootPageId) {
            $this->setUpFrontendRootPage($rootPageId, ['EXT:shawesome_contextual_404_pages/Tests/Functional/Error/Fixtures/setup.typoscript']);
            $this->writeSite($identifier, $rootPageId);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function missingUrls(): iterable
    {
        // Page tree
        yield 'site root' => ['http://main.test/missing', '404 Default'];
        yield 'branch' => ['http://main.test/shop/missing', '404 Shop'];
        yield 'trailing slash' => ['http://main.test/shop/missing/', '404 Shop'];
        yield 'several missing segments' => ['http://main.test/shop/missing/deeper', '404 Shop'];
        yield 'subpage without own 404 page' => ['http://main.test/shop/mugs/missing', '404 Shop'];
        yield 'similar beginning of the slug' => ['http://main.test/shopping', '404 Default'];
        yield 'hidden page' => ['http://main.test/shop/hidden', '404 Shop'];
        yield 'invalid cHash of an existing page' => ['http://main.test/shop/mugs?tx_example=1&cHash=invalid', '404 Shop'];

        // 404 pages that are skipped
        yield 'hidden 404 page' => ['http://main.test/shop/sale/missing', '404 Shop'];
        yield 'protected 404 page' => ['http://main.test/uses-protected/missing', '404 Default'];
        yield '404 page below a protected page' => ['http://main.test/uses-protected-parent/missing', '404 Default'];
        yield 'before the start time' => ['http://main.test/uses-future/missing', '404 Default'];
        yield 'after the end time' => ['http://main.test/uses-expired/missing', '404 Default'];
        yield 'link' => ['http://main.test/uses-link/missing', '404 Default'];
        yield 'backend user section' => ['http://main.test/uses-backend-section/missing', '404 Default'];
        yield 'folder' => ['http://main.test/uses-folder/missing', '404 Default'];
        yield 'spacer' => ['http://main.test/uses-spacer/missing', '404 Default'];
        yield 'overlaying mount point without target' => ['http://main.test/uses-mount-broken/missing', '404 Default'];
        yield 'shortcut without target' => ['http://main.test/uses-sc-broken/missing', '404 Default'];
        yield 'shortcut loop' => ['http://main.test/uses-sc-loop/missing', '404 Default'];
        yield 'shortcut to a folder' => ['http://main.test/uses-sc-folder/missing', '404 Default'];

        yield '404 page that is not part of a site' => ['http://main.test/uses-without-site/missing', '404 Default'];
        yield '404 page below a backend user section' => ['http://main.test/uses-in-section/missing', '404 Default'];
        yield '404 page with a broken rootline' => ['http://main.test/uses-orphan/missing', '404 Default'];
        yield '404 page with the content of a hidden page' => ['http://main.test/uses-content-hidden/missing', '404 Default'];
        yield 'overlaying mount point without translated target' => ['http://main.test/de/uses-mount-untranslated/missing', '404 Default DE'];
        yield 'overlaying mount point to a folder' => ['http://main.test/uses-mount-folder/missing', '404 Default'];
        yield 'overlaying mount point to a link' => ['http://main.test/uses-mount-link/missing', '404 Default'];
        yield 'overlaying mount point to a backend user section' => ['http://main.test/uses-mount-section/missing', '404 Default'];
        yield 'overlaying mount point to a shortcut' => ['http://main.test/uses-mount-shortcut/missing', '404 Default'];
        yield 'overlaying mount point to a mount point' => ['http://main.test/uses-mount-mount/missing', '404 Default'];
        yield '404 page with the content of a shortcut without target' => ['http://main.test/uses-content-sc-broken/missing', '404 Default'];
        yield '404 page with the content of a mount point without target' => ['http://main.test/uses-content-mount-broken/missing', '404 Default'];

        // 404 pages that are shown
        yield '404 page with the content of a visible page' => ['http://main.test/uses-content-visible/missing', '404 Content Visible'];
        yield 'between start and end time' => ['http://main.test/uses-current/missing', 'Current'];
        yield 'shortcut' => ['http://main.test/uses-sc-page/missing', '404 Shop'];
        yield 'shortcut to a shortcut' => ['http://main.test/uses-sc-chain/missing', '404 Shop'];
        yield 'shortcut with an unused reference to the content of a hidden page' => ['http://main.test/uses-sc-content/missing', '404 Shop'];
        yield '404 page with the content of a shortcut' => ['http://main.test/uses-content-sc/missing', '404 Content SC'];
        yield '404 page with the content of an overlaying mount point' => ['http://main.test/uses-content-mount/missing', '404 Content Mount'];

        // Folders and menu separators are no pages of their own, but the closest page of the URL
        yield 'folder in the URL' => ['http://main.test/products/missing', '404 Shop'];
        yield 'translated folder in the URL' => ['http://main.test/de/produkte/missing', '404 Shop DE'];
        yield 'folder of a fallback language in the URL' => ['http://main.test/at/produkte/missing', '404 Shop DE'];
        yield 'page in a folder' => ['http://main.test/products/product/missing', '404 Shop'];
        yield 'menu separator in the URL' => ['http://main.test/menu-group/missing', '404 Shop'];
        yield 'folder below a page in the URL' => ['http://main.test/shop/folder/missing', '404 Source'];
        yield 'folder itself' => ['http://main.test/products', '404 Shop'];
        yield 'similar beginning of the slug of a folder' => ['http://main.test/products-new', '404 Default'];
        yield 'folder of another site with the same slug' => ['http://second.test/products/missing', '404 Source'];

        // Mount points
        yield 'origin of a mount point' => ['http://main.test/source/area/missing', '404 Source'];
        yield 'mount point' => ['http://main.test/host/mount/missing', '404 Host'];
        yield 'subpage of a mount point' => ['http://main.test/host/mount/child/missing', '404 Host'];
        yield 'overlaying mount point' => ['http://main.test/host/overlay/missing', '404 Host'];
        yield 'subpage of an overlaying mount point' => ['http://main.test/host/overlay/child/missing', '404 Host'];

        yield 'overlaying mount point with own 404 page' => ['http://main.test/host/overlay-own/missing', '404 Shop'];
        yield 'subpage of an overlaying mount point with own 404 page' => ['http://main.test/host/overlay-own/child/missing', '404 Shop'];
        yield 'overlaying mount point, 404 page of the mounted page' => ['http://main.test/host/overlay-shop/missing', '404 Shop'];
        yield 'mount point as parameter' => ['http://main.test/?id=44&MP=43-46&tx_example=1&cHash=invalid', '404 Host'];
        yield 'mount point as parameter, malformed' => ['http://main.test/?id=44&MP=x-1&tx_example=1&cHash=invalid', '404 Source'];
        yield 'mount point as parameter, wrong page' => ['http://main.test/?id=44&MP=1-2&tx_example=1&cHash=invalid', '404 Source'];
        yield 'mount point as parameter, too long' => ['http://main.test/?id=44&MP=' . str_repeat('43-46,', 60) . '43-46&tx_example=1&cHash=invalid', '404 Source'];

        // Languages: de is strict, at falls back to de and en, fr is free
        yield 'strict' => ['http://main.test/de/laden/missing', '404 Shop DE'];
        yield 'strict, 404 page not translated' => ['http://main.test/de/blog-de/missing', '404 Default DE'];
        yield 'fallback to the first language' => ['http://main.test/at/laden/missing', '404 Shop DE'];
        yield 'fallback to the second language' => ['http://main.test/at/blog-de/missing', '404 Blog'];
        yield 'free, 404 page not translated' => ['http://main.test/fr/missing', self::CORE_ERROR_PAGE];

        yield 'disabled language' => ['http://main.test/it/missing', '404 Default'];
        yield 'fallback, but strict in the site of the 404 page' => ['http://main.test/at/uses-second-site/missing', '404 Default DE'];
        yield 'other fallback in the site of the 404 page' => ['http://main.test/ch/uses-second-fallback/missing', '404 Second Fallback'];

        // Sites
        yield 'second site' => ['http://second.test/missing', '404 Second'];
        yield '404 page of another site' => ['http://second.test/cross/missing', '404 Shop'];
        yield 'slug of another site' => ['http://second.test/shop/missing', '404 Second'];
        yield 'page ID of another site' => ['http://main.test/?id=61', '404 Default'];
        yield 'page ID of the surrounding site' => ['http://nested.test/?id=3', self::CORE_ERROR_PAGE];
        yield 'nested site does not inherit' => ['http://nested.test/child/missing', self::CORE_ERROR_PAGE];
    }

    #[Test]
    #[DataProvider('missingUrls')]
    public function showsErrorPageOfTheBranch(string $url, string $expectedTitle): void
    {
        $this->assertErrorPage($expectedTitle, $url);
    }

    #[Test]
    public function showsProtectedErrorPageToMembers(): void
    {
        $this->assertErrorPage('404 Protected', 'http://main.test/uses-protected/missing', (new InternalRequestContext())->withFrontendUserId(1));
    }

    #[Test]
    public function usesTheErrorPageOfTheWorkspaceInPreview(): void
    {
        $this->assertErrorPage('404 Default', 'http://main.test/draft/missing');
        $this->assertErrorPage(
            '404 Shop',
            'http://main.test/draft/missing',
            (new InternalRequestContext())->withBackendUserId(1)->withWorkspaceId(1)
        );
    }

    /**
     * The error page itself fails: another one must not be looked up, they could call each other.
     */
    #[Test]
    public function showsTheErrorPageOfTheCoreWithinTheRequestOfAnErrorPage(): void
    {
        $site = $this->get(SiteFinder::class)->getSiteByIdentifier('main');
        $request = (new ServerRequest('http://main.test/shop/missing'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withAttribute('originalRequest', new ServerRequest('http://main.test/missing'));
        $response = (new ContextualPageErrorHandler(404))->handlePageError($request, 'Test');
        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString(self::CORE_ERROR_PAGE, (string)$response->getBody());
    }

    #[Test]
    public function sendsTheContentSecurityPolicyWithTheErrorPageOfTheCore(): void
    {
        $site = new Site('nested', 70, [
            'base' => 'http://nested.test/',
            'languages' => [['languageId' => 0, 'title' => 'English', 'base' => '/', 'locale' => 'en_US.UTF-8']],
            'contentSecurityPolicies' => ['enforce' => true],
        ]);
        $request = (new ServerRequest('http://nested.test/child/missing'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE);
        $response = (new ContextualPageErrorHandler(404))->handlePageError($request, 'Test');
        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString(self::CORE_ERROR_PAGE, (string)$response->getBody());
        self::assertNotSame('', $response->getHeaderLine('Content-Security-Policy'));
    }

    private function assertErrorPage(string $expectedTitle, string $url, ?InternalRequestContext $context = null): void
    {
        $response = $this->executeFrontendSubRequest(new InternalRequest($url), $context);
        self::assertSame(404, $response->getStatusCode());
        preg_match('#<title>(.*?)</title>#s', (string)$response->getBody(), $matches);
        self::assertSame($expectedTitle, trim($matches[1] ?? ''));
    }

    private function writeSite(string $identifier, int $rootPageId): void
    {
        $languages = [['languageId' => 0, 'title' => 'English', 'base' => '/', 'locale' => 'en_US.UTF-8']];
        if ($identifier === 'main') {
            $languages[] = ['languageId' => 1, 'title' => 'German', 'base' => '/de/', 'locale' => 'de_DE.UTF-8', 'fallbackType' => 'strict', 'fallbacks' => ''];
            $languages[] = ['languageId' => 2, 'title' => 'Austrian', 'base' => '/at/', 'locale' => 'de_AT.UTF-8', 'fallbackType' => 'fallback', 'fallbacks' => '1,0'];
            $languages[] = ['languageId' => 3, 'title' => 'French', 'base' => '/fr/', 'locale' => 'fr_FR.UTF-8', 'fallbackType' => 'free', 'fallbacks' => ''];
        }
        if ($identifier === 'main') {
            $languages[] = ['languageId' => 4, 'title' => 'Italian', 'base' => '/it/', 'locale' => 'it_IT.UTF-8', 'fallbackType' => 'strict', 'fallbacks' => '', 'enabled' => false];
            $languages[] = ['languageId' => 5, 'title' => 'Swiss', 'base' => '/ch/', 'locale' => 'de_CH.UTF-8', 'fallbackType' => 'fallback', 'fallbacks' => '1,0'];
        }
        if ($identifier === 'second') {
            $languages[] = ['languageId' => 2, 'title' => 'Austrian', 'base' => '/at/', 'locale' => 'de_AT.UTF-8', 'fallbackType' => 'strict', 'fallbacks' => ''];
            $languages[] = ['languageId' => 5, 'title' => 'Swiss', 'base' => '/ch/', 'locale' => 'de_CH.UTF-8', 'fallbackType' => 'fallback', 'fallbacks' => '0'];
        }
        $this->get(SiteWriter::class)->write($identifier, [
            'rootPageId' => $rootPageId,
            'base' => 'http://' . $identifier . '.test/',
            'languages' => $languages,
            'errorHandling' => [
                [
                    'errorCode' => 404,
                    'errorHandler' => 'PHP',
                    'errorPhpClassFQCN' => ContextualPageErrorHandler::class,
                ],
            ],
        ]);
    }
}
