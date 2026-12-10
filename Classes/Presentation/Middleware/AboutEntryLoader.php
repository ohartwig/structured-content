<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Presentation\Middleware;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The about entries (tx_structuredcontent_about_entry) of a page in the
 * language it is rendered in, for JsonLdInjectorMiddleware to hand to the
 * schema generators as `_aboutEntries`.
 *
 * The entries are inline children of a page record. Like any inline
 * children they are not overlaid along with their parent: a page
 * translation owns its own entries, attached to the uid of the translation
 * record (`parent_uid` = overlay uid, `sys_language_uid` = the translation's
 * language). The page record of the frontend (PageInformation::getPageRecord())
 * is the default-language row overlaid with its translation; it keeps the
 * default `uid` and carries the translation's uid in `_LOCALIZED_UID`, the
 * same convention TranslatedInlineChildrenTrait relies on for content
 * elements.
 *
 * - Default language: the entries of the default page, in the default
 *   language or for all languages (-1).
 * - Translated page with entries of its own: those entries, in the
 *   translation's language or for all languages.
 * - Translated page without entries of its own: the entries of the default
 *   page. Many translations were created before entries could be maintained
 *   per language; they keep the `about` of their default page instead of
 *   losing it. This differs from content element collections on purpose:
 *   the frontend shows no about entries, so there is no rendered page the
 *   fallback could contradict.
 */
final class AboutEntryLoader
{
    private const TABLE = 'tx_structuredcontent_about_entry';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * @param int                  $defaultPageUid uid of the page in the default language (the routed page id)
     * @param array<string, mixed> $pageRecord     the page record as overlaid for the requested language
     *
     * @return list<array<string, mixed>>
     */
    public function load(int $defaultPageUid, array $pageRecord): array
    {
        if ($defaultPageUid <= 0) {
            return [];
        }

        $localizedUid = (int) ($pageRecord['_LOCALIZED_UID'] ?? 0);
        if ($localizedUid > 0 && $localizedUid !== $defaultPageUid) {
            $language = (int) ($pageRecord['sys_language_uid'] ?? 0);
            $entries = $this->entriesOf($localizedUid, [$language, -1]);
            if ([] !== $entries) {
                return $entries;
            }
        }

        return $this->entriesOf($defaultPageUid, [0, -1]);
    }

    /**
     * @param list<int> $languages
     *
     * @return list<array<string, mixed>>
     */
    private function entriesOf(int $parentUid, array $languages): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class));

        return $qb
            ->select('schema_type', 'name', 'same_as', 'sorting')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('parent_table', $qb->createNamedParameter('pages')),
                $qb->expr()->eq('parent_field', $qb->createNamedParameter('tx_structuredcontent_about')),
                $qb->expr()->eq('parent_uid', $qb->createNamedParameter($parentUid, ParameterType::INTEGER)),
                $qb->expr()->in(
                    'sys_language_uid',
                    $qb->createNamedParameter(array_values(array_unique($languages)), ArrayParameterType::INTEGER),
                ),
            )
            ->orderBy('sorting', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();
    }
}
