<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Unit\Presentation\Http;

use Koh\StructuredContent\Presentation\Http\SharedCachePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\AspectInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Frontend\Aspect\PreviewAspect;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

final class SharedCachePolicyTest extends TestCase
{
    private const NOW = 1_800_000_000;

    #[Test]
    public function aVisitorsAnswerMayBeSharedForAnHour(): void
    {
        self::assertSame('public, max-age=3600', $this->policy()->cacheControl());
        self::assertSame('public, max-age=3600', $this->policy([
            'frontend.user' => new UserAspect(),
            'backend.user' => new UserAspect(),
            'workspace' => new WorkspaceAspect(0),
            'frontend.preview' => new PreviewAspect(false),
        ])->cacheControl());
    }

    #[Test]
    public function eachKindOfSessionAloneKeepsTheAnswerPrivate(): void
    {
        $editor = $this->createStub(BackendUserAuthentication::class);
        $editor->userid_column = 'uid';
        $editor->user = ['uid' => 1];

        foreach ([
            'frontend.user' => new UserAspect($this->createStub(FrontendUserAuthentication::class), [0, -2, 1]),
            'backend.user' => new UserAspect($editor),
            'workspace' => new WorkspaceAspect(1),
            'frontend.preview' => new PreviewAspect(true),
        ] as $name => $aspect) {
            self::assertSame('private, no-store', $this->policy([$name => $aspect])->cacheControl(), $name);
        }
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, int}>
     */
    public static function rootLines(): iterable
    {
        yield 'no end date' => [[['endtime' => 0]], 3600];
        yield 'the page ends within the hour' => [[['endtime' => self::NOW + 600]], 600];
        yield 'the page ends later' => [[['endtime' => self::NOW + 7200]], 3600];
        yield 'the page has ended' => [[['endtime' => self::NOW - 5]], 0];
        yield 'an ancestor ends, for itself only' => [[[], ['endtime' => self::NOW + 600, 'extendToSubpages' => 0]], 3600];
        yield 'an ancestor ends, with its subpages' => [[[], ['endtime' => (string) (self::NOW + 600), 'extendToSubpages' => '1']], 600];
        yield 'the earliest end counts' => [[['endtime' => self::NOW + 300], ['endtime' => self::NOW + 600, 'extendToSubpages' => 1]], 300];
    }

    /**
     * @param list<array<string, mixed>> $rootLine
     */
    #[Test]
    #[DataProvider('rootLines')]
    public function theLifetimeEndsWithThePage(array $rootLine, int $lifetime): void
    {
        self::assertSame('public, max-age=' . $lifetime, $this->policy()->cacheControl($rootLine));
    }

    /**
     * @param array<string, AspectInterface> $aspects
     */
    private function policy(array $aspects = []): SharedCachePolicy
    {
        $context = new Context();
        $context->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . self::NOW)));
        foreach ($aspects as $name => $aspect) {
            $context->setAspect($name, $aspect);
        }

        return new SharedCachePolicy($context);
    }
}
