<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Presentation\Http;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;

/**
 * Who may store an answer that this extension builds from the page tree.
 *
 * The queries behind these answers apply the groups of the current frontend
 * user and the preview settings of a backend user. What such a request gets
 * can differ from what a visitor may see, and the URL is the same. It must not
 * end up in a cache that others read from. The conditions are those under
 * which TYPO3 itself sends no cacheable page.
 */
final readonly class SharedCachePolicy
{
    private const int LIFETIME = 3600;

    public function __construct(
        private Context $context,
    ) {}

    /**
     * @param list<array<string, mixed>> $rootLine page records of the answered page and its ancestors
     */
    public function cacheControl(array $rootLine = []): string
    {
        if (!$this->isAnonymousVisitor()) {
            return 'private, no-store';
        }

        return 'public, max-age=' . $this->lifetime($rootLine);
    }

    private function isAnonymousVisitor(): bool
    {
        $frontendUser = $this->context->hasAspect('frontend.user') ? $this->context->getAspect('frontend.user') : null;

        return !($frontendUser instanceof UserAspect && $frontendUser->isUserOrGroupSet())
            && !$this->flag('backend.user', 'isLoggedIn')
            && !$this->flag('workspace', 'isOffline')
            && !$this->flag('frontend.preview', 'isPreview');
    }

    /**
     * An aspect may be missing: llms.txt is answered before the middleware
     * that sets `frontend.preview` has run.
     */
    private function flag(string $aspect, string $property): bool
    {
        return $this->context->hasAspect($aspect) && true === $this->context->getPropertyFromAspect($aspect, $property, false);
    }

    /**
     * An hour, or less when the page goes offline before that. The end date of
     * an ancestor counts when it extends to subpages.
     *
     * @param list<array<string, mixed>> $rootLine
     */
    private function lifetime(array $rootLine): int
    {
        $lifetime = self::LIFETIME;
        foreach ($rootLine as $index => $page) {
            $endtime = (int) ($page['endtime'] ?? 0);
            if ($endtime > 0 && (0 === $index || 1 === (int) ($page['extendToSubpages'] ?? 0))) {
                $now = (int) $this->context->getPropertyFromAspect('date', 'timestamp', time());
                $lifetime = min($lifetime, max(0, $endtime - $now));
            }
        }

        return $lifetime;
    }
}
