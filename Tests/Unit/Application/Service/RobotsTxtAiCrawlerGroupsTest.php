<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Unit\Application\Service;

use Koh\StructuredContent\Application\Service\RobotsTxtAiCrawlerGroups;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The named AI crawler groups must not change what any crawler may fetch:
 * a crawler that finds its own group ignores `*`, so every rule of `*` has
 * to travel into each named group.
 */
final class RobotsTxtAiCrawlerGroupsTest extends TestCase
{
    private const string SITE = "User-Agent: *\nContent-Signal: ai-train=no, search=yes, ai-input=yes\nAllow: /\n\nSitemap: https://example.com/sitemap.xml\n";

    #[Test]
    public function testEveryPurposeGetsItsOwnGroupWithTheRulesOfTheWildcard(): void
    {
        $result = (new RobotsTxtAiCrawlerGroups())->apply(self::SITE);

        self::assertStringContainsString("# AI crawlers: model training\nUser-Agent: GPTBot\n", $result);
        self::assertStringContainsString("User-Agent: OAI-SearchBot\n", $result);
        self::assertStringContainsString("User-Agent: ChatGPT-User\n", $result);
        // One copy of the rules per group, plus the original in `*`.
        self::assertSame(4, substr_count($result, "Content-Signal: ai-train=no, search=yes, ai-input=yes\nAllow: /\n"));
        self::assertSame(1, substr_count($result, 'Sitemap:'));
        self::assertStringEndsWith("User-Agent: *\nContent-Signal: ai-train=no, search=yes, ai-input=yes\nAllow: /\n\nSitemap: https://example.com/sitemap.xml\n", $result);
    }

    #[Test]
    public function testEachNamedCrawlerKeepsExactlyTheRulesItHadBefore(): void
    {
        $body = "User-Agent: *\nDisallow: /typo3/\nAllow: /\nCrawl-delay: 2\n";

        $groups = self::rulesByAgent((new RobotsTxtAiCrawlerGroups())->apply($body));

        foreach (RobotsTxtAiCrawlerGroups::GROUPS as $tokens) {
            foreach ($tokens as $token) {
                self::assertSame(['Disallow: /typo3/', 'Allow: /', 'Crawl-delay: 2'], $groups[strtolower($token)], $token);
            }
        }
        self::assertSame(['Disallow: /typo3/', 'Allow: /', 'Crawl-delay: 2'], $groups['*']);
    }

    #[Test]
    public function testAFileThatAlreadyNamesAnAiCrawlerIsLeftAlone(): void
    {
        $body = "User-agent: GPTBot\nDisallow: /\n\nUser-agent: *\nAllow: /\n";

        self::assertSame($body, (new RobotsTxtAiCrawlerGroups())->apply($body));
    }

    #[Test]
    public function testAFileWithoutAWildcardGroupIsLeftAlone(): void
    {
        $body = "User-agent: Googlebot\nAllow: /\n";

        self::assertSame($body, (new RobotsTxtAiCrawlerGroups())->apply($body));
    }

    #[Test]
    public function testTheGroupsGoInFrontOfAWildcardThatSharesItsGroup(): void
    {
        $body = "User-agent: Googlebot\nAllow: /\n\nUser-agent: Seznambot\nUser-agent: *\nDisallow: /private/\n";

        $result = (new RobotsTxtAiCrawlerGroups())->apply($body);

        self::assertStringStartsWith("User-agent: Googlebot\nAllow: /\n\n# AI crawlers: model training\n", $result);
        self::assertStringEndsWith("\nUser-agent: Seznambot\nUser-agent: *\nDisallow: /private/\n", $result);
        self::assertSame(['Disallow: /private/'], self::rulesByAgent($result)['gptbot']);
    }

    #[Test]
    public function testApplyingTwiceChangesNothingMore(): void
    {
        $groups = new RobotsTxtAiCrawlerGroups();
        $once = $groups->apply(self::SITE);

        self::assertSame($once, $groups->apply($once));
    }

    /**
     * A minimal RFC 9309 grouping: lower-cased agent => its rule lines.
     *
     * @return array<string, list<string>>
     */
    private static function rulesByAgent(string $body): array
    {
        $groups = [];
        $agents = [];
        $lastWasAgent = false;
        foreach (preg_split('/\n/', $body) ?: [] as $raw) {
            $line = trim(explode('#', $raw, 2)[0]);
            if ('' === $line || str_starts_with(strtolower($line), 'sitemap:')) {
                continue;
            }
            if (str_starts_with(strtolower($line), 'user-agent:')) {
                if (!$lastWasAgent) {
                    $agents = [];
                }
                $agent = strtolower(trim(substr($line, 11)));
                $agents[] = $agent;
                $groups[$agent] ??= [];
                $lastWasAgent = true;

                continue;
            }
            $lastWasAgent = false;
            foreach ($agents as $agent) {
                $groups[$agent][] = $line;
            }
        }

        return $groups;
    }
}
