<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Unit\Presentation\Event;

use Koh\StructuredContent\Presentation\Event\MarkdownFrontMatterEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;

final class MarkdownFrontMatterEventTest extends TestCase
{
    private function event(): MarkdownFrontMatterEvent
    {
        return new MarkdownFrontMatterEvent(
            new ServerRequest('https://example.com/', 'GET'),
            new Site('example', 1, ['base' => 'https://example.com/']),
            7,
            1,
        );
    }

    #[Test]
    public function withoutEntriesNothingIsRendered(): void
    {
        $event = $this->event();

        self::assertSame([], $event->getFrontMatter());
        self::assertSame('', $event->render());
    }

    #[Test]
    public function carriesThePageItWasDispatchedFor(): void
    {
        $event = $this->event();

        self::assertSame(7, $event->getPageId());
        self::assertSame(1, $event->getLanguageId());
        self::assertSame('example', $event->getSite()->getIdentifier());
        self::assertSame('https://example.com/', (string) $event->getRequest()->getUri());
    }

    #[Test]
    public function entriesAreRenderedAsAFencedYamlBlock(): void
    {
        $event = $this->event();
        $event->set('agent', ['endpoint' => 'https://example.com/.well-known/search?q={query}', 'method' => 'GET']);
        $event->set('lang', 'en');

        $rendered = $event->render();

        self::assertStringStartsWith("---\nagent:\n", $rendered);
        self::assertStringEndsWith("---\n\n", $rendered);
        self::assertSame(
            ['agent' => ['endpoint' => 'https://example.com/.well-known/search?q={query}', 'method' => 'GET'], 'lang' => 'en'],
            Yaml::parse(substr($rendered, 4, -5)),
        );
    }

    #[Test]
    public function aKeyIsReplacedAndCanBeRemoved(): void
    {
        $event = $this->event();
        $event->set('agent', 'first');
        $event->set('agent', 'second');

        self::assertTrue($event->has('agent'));
        self::assertSame(['agent' => 'second'], $event->getFrontMatter());

        $event->remove('agent');

        self::assertFalse($event->has('agent'));
        self::assertSame('', $event->render());
    }

    /**
     * A value cannot end the scalar or the block: whatever a listener passes,
     * the rendition parses back to exactly that value and has exactly two
     * fences.
     */
    #[Test]
    public function valuesCannotForgeAFenceOrAKey(): void
    {
        $hostile = "x\n---\n# Injected\nevil: true\u{2028}y";
        $event = $this->event();
        $event->set('agent', ['instructions' => $hostile]);

        $rendered = $event->render();

        self::assertSame(2, substr_count($rendered, "---\n"));
        self::assertSame(['agent' => ['instructions' => $hostile]], Yaml::parse(substr($rendered, 4, -5)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['a b'];
        yield 'colon' => ['a:b'];
        yield 'newline' => ["a\nb"];
        yield 'leading digit' => ['1a'];
        yield 'leading dash' => ['-a'];
        yield 'too long' => [str_repeat('a', 65)];
    }

    #[Test]
    #[DataProvider('invalidKeys')]
    public function invalidKeysAreRejected(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1797787201);

        $this->event()->set($key, 'x');
    }

    #[Test]
    public function objectsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1797787202);

        $this->event()->set('agent', ['nested' => new \stdClass()]);
    }

    #[Test]
    public function scalarsAndNullAreAccepted(): void
    {
        $event = $this->event();
        $event->set('a', true);
        $event->set('b', 1.5);
        $event->set('c', null);
        $event->set('d', [1, 2]);

        self::assertSame(['a' => true, 'b' => 1.5, 'c' => null, 'd' => [1, 2]], Yaml::parse(substr($event->render(), 4, -5)));
    }

    #[Test]
    public function arraysNestEightLevelsDeepAndNoDeeper(): void
    {
        $value = 'leaf';
        for ($i = 0; $i < 8; ++$i) {
            $value = [$value];
        }
        $event = $this->event();
        $event->set('deep', $value);

        self::assertSame(['deep' => $value], Yaml::parse(substr($event->render(), 4, -5)));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1797787202);
        $event->set('deeper', [$value]);
    }
}
