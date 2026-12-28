<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Unit\Presentation\Event;

use Koh\StructuredContent\Presentation\Event\LlmsTxtAgentEndpointsEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;

final class LlmsTxtAgentEndpointsEventTest extends TestCase
{
    private function event(): LlmsTxtAgentEndpointsEvent
    {
        return new LlmsTxtAgentEndpointsEvent(
            new ServerRequest('https://example.com/en/llms.txt', 'GET'),
            new Site('example', 1, ['base' => 'https://example.com/']),
            1,
        );
    }

    #[Test]
    public function withoutEndpointsNothingIsRendered(): void
    {
        $event = $this->event();

        self::assertSame([], $event->getEndpoints());
        self::assertSame('', $event->render());
    }

    #[Test]
    public function carriesTheFileItWasDispatchedFor(): void
    {
        $event = $this->event();

        self::assertSame(1, $event->getLanguageId());
        self::assertSame('example', $event->getSite()->getIdentifier());
        self::assertSame('https://example.com/en/llms.txt', (string) $event->getRequest()->getUri());
    }

    #[Test]
    public function endpointsAreRenderedAsTheAgentEndpointsSection(): void
    {
        $event = $this->event();
        $event->add('Search for Agents', 'https://example.com/en/.well-known/search', 'Site search in Markdown: GET ?q={query}.');
        $event->add('Feed', 'https://example.com/feed.xml');

        self::assertSame(
            "\n## Agent endpoints\n\n"
            . "- [Search for Agents](https://example.com/en/.well-known/search): Site search in Markdown: GET ?q={query}.\n"
            . "- [Feed](https://example.com/feed.xml)\n",
            $event->render(),
        );
    }

    #[Test]
    public function anEndpointWithTheSameUrlIsReplaced(): void
    {
        $event = $this->event();
        $event->add('Old', 'https://example.com/.well-known/search', 'old');
        $event->add('New', 'https://example.com/.well-known/search', 'new');

        self::assertSame(
            [['title' => 'New', 'url' => 'https://example.com/.well-known/search', 'description' => 'new']],
            $event->getEndpoints(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a line break cannot start a heading' => ["Search\n## Forged", 'Search ## Forged'];
        yield 'U+2028 and NEL are line breaks too' => ["A\u{2028}B\u{0085}C", 'A B C'];
        yield 'brackets cannot close the link' => ['A](https://evil.example) [B', 'A)(https://evil.example) (B'];
        yield 'a backslash is escaped' => ['A\\B', 'A\\\\B'];
        yield 'angle brackets lose their meaning' => ['<script>', '&lt;script&gt;'];
        yield 'a leading list marker is escaped' => ['- item', '\\- item'];
        yield 'a leading number with a dot is escaped' => ['1. item', '\\1. item'];
        yield 'surrounding space is trimmed' => ["  A \t B  ", 'A B'];
    }

    #[Test]
    #[DataProvider('texts')]
    public function titlesAndDescriptionsStayOnOneLine(string $text, string $expected): void
    {
        $event = $this->event();
        $event->add($text, 'https://example.com/a', $text);

        $endpoint = $event->getEndpoints()[0];
        self::assertSame($expected, $endpoint['title']);
        self::assertSame(1, substr_count($event->render(), "\n- "));
        self::assertStringNotContainsString("\n#", substr($event->render(), 20));
    }

    #[Test]
    public function aDescriptionKeepsItsBracketsButStaysOneLine(): void
    {
        $event = $this->event();
        $event->add('A', 'https://example.com/a', "GET ?q=[x]\nnext");

        self::assertSame('GET ?q=[x] next', $event->getEndpoints()[0]['description']);
    }

    #[Test]
    public function aLongDescriptionIsCut(): void
    {
        $event = $this->event();
        $event->add('A', 'https://example.com/a', str_repeat('x', 400));

        $description = $event->getEndpoints()[0]['description'];
        self::assertSame(300, mb_strlen($description));
        self::assertStringEndsWith('…', $description);
    }

    #[Test]
    public function aTitleThatIsEmptyAfterCleaningIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1798456801);

        $this->event()->add(" \n ", 'https://example.com/a');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badUrls(): iterable
    {
        yield 'relative' => ['/.well-known/search'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'another scheme' => ['ftp://example.com/'];
        yield 'whitespace' => ['https://example.com/a b'];
        yield 'a parenthesis would end the link' => ['https://example.com/a)(b'];
        yield 'a line break' => ["https://example.com/a\nb"];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('badUrls')]
    public function aUrlThatIsNotAbsoluteHttpIsRefused(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1798456802);

        $this->event()->add('A', $url);
    }
}
