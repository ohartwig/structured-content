<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Functional;

use Koh\StructuredContent\Infrastructure\Hooks\DataHandlerHook;
use Koh\StructuredContent\Presentation\Middleware\AboutEntryLoader;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The about entries in the JSON-LD of a translated page are those of the
 * page translation.
 *
 * Observed in production: an English page carried five English entries of
 * its own (attached to the page translation record), while its JSON-LD
 * listed the German entries of the default page, with links to the German
 * Wikipedia. The middleware selected the entries by the routed page id,
 * which is always the uid of the default-language page.
 *
 * The page record is prepared the way the frontend hands it to the
 * middleware (PageInformation::getPageRecord()): the default-language row
 * overlaid with its translation, which keeps the default `uid` and carries
 * the translation's uid in `_LOCALIZED_UID`.
 */
final class TranslatedAboutEntriesTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['koh/structured-content'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/TranslatedAboutEntries.csv');
    }

    #[Test]
    public function aTranslatedPageListsItsOwnEntries(): void
    {
        self::assertSame(
            ['TYPO3', 'Open-source software'],
            $this->entryNames(2, $this->english()),
            'the English entries in their own sorting; hidden entries, other languages and other fields left out',
        );
        self::assertSame(
            ['https://en.wikipedia.org/wiki/TYPO3', 'https://en.wikipedia.org/wiki/Open-source_software'],
            array_column($this->entries(2, $this->english()), 'same_as'),
        );
    }

    #[Test]
    public function aTranslatedPageWithoutEntriesFallsBackToTheDefaultPage(): void
    {
        // Translations created before entries could be maintained per
        // language keep the about of their default page.
        self::assertSame(['Kubernetes'], $this->entryNames(4, $this->english()));
    }

    #[Test]
    public function theDefaultLanguageListsTheDefaultEntries(): void
    {
        self::assertSame(
            ['TYPO3', 'Quelloffene Software', 'Kai Ole Hartwig'],
            $this->entryNames(2, new LanguageAspect(0)),
            'entries of the default language and for all languages; an entry in another language is not one of them',
        );
    }

    #[Test]
    public function savingAnEntryOfATranslationFlushesTheCacheOfThePage(): void
    {
        // Every language of a page is cached under the tag of the
        // default-language page; the entry hangs on the translation.
        $cache = $this->get(CacheManager::class)->getCache('structured_content_schema');
        $cache->set('jsonld_site_1_2', '{}', ['pageId_2']);
        $cache->set('jsonld_site_1_4', '{}', ['pageId_4']);

        (new DataHandlerHook())->processDatamap_afterDatabaseOperations(
            'update',
            'tx_structuredcontent_about_entry',
            20,
            ['name' => 'Open source'],
            GeneralUtility::makeInstance(DataHandler::class),
        );

        self::assertFalse($cache->has('jsonld_site_1_2'), 'the JSON-LD of the page must be rebuilt');
        self::assertTrue($cache->has('jsonld_site_1_4'), 'other pages stay cached');
    }

    private function english(): LanguageAspect
    {
        return new LanguageAspect(1, 1, LanguageAspect::OVERLAYS_MIXED, [0]);
    }

    /**
     * @return list<mixed>
     */
    private function entryNames(int $defaultPageUid, LanguageAspect $language): array
    {
        return array_column($this->entries($defaultPageUid, $language), 'name');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(int $defaultPageUid, LanguageAspect $language): array
    {
        return (new AboutEntryLoader($this->get(ConnectionPool::class)))
            ->load($defaultPageUid, $this->pageRecord($defaultPageUid, $language));
    }

    /**
     * The page record as PageInformation::getPageRecord() carries it.
     *
     * @return array<string, mixed>
     */
    private function pageRecord(int $defaultPageUid, LanguageAspect $language): array
    {
        $context = GeneralUtility::makeInstance(Context::class);
        $context->setAspect('language', $language);
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $context);

        $page = $pageRepository->getPage($defaultPageUid);
        self::assertNotSame([], $page);
        if (0 === $language->getId()) {
            self::assertArrayNotHasKey('_LOCALIZED_UID', $page);
        }

        return $page;
    }
}
