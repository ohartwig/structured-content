<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Unit\Presentation\Middleware;

use Koh\StructuredContent\Application\Service\RobotsTxtAiCrawlerGroups;
use Koh\StructuredContent\Presentation\Middleware\RobotsTxtMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * The site's own robots.txt route answers; the middleware only adds the
 * named AI crawler groups to a successful plain-text answer for the site
 * root's robots.txt.
 */
final class RobotsTxtMiddlewareTest extends TestCase
{
    private const string ROBOTS = "User-Agent: *\nContent-Signal: ai-train=no, search=yes, ai-input=yes\nAllow: /\n";

    /**
     * @param array<string, bool> $robotsTxt
     */
    private function site(bool $enabled = true, string $base = 'https://example.com/', array $robotsTxt = []): Site
    {
        return new Site('example', 1, [
            'base' => $base,
            'languages' => [['languageId' => 0, 'title' => 'Deutsch', 'locale' => 'de_DE.UTF-8', 'base' => '/']],
            'settings' => ['structuredContent' => ['robotsTxt' => ['nameAiCrawlers' => $enabled, ...$robotsTxt]]],
        ]);
    }

    #[Test]
    public function testTrainingOnlyCrawlersAreBlockedByDefault(): void
    {
        $body = (string) $this->process('/robots.txt', $this->site(), $this->handler())->getBody();

        self::assertStringContainsString("User-Agent: CCBot\nContent-Signal: ai-train=no, search=yes, ai-input=yes\nDisallow: /\n", $body);
        self::assertStringContainsString("User-Agent: MistralAI-User\nContent-Signal: ai-train=no, search=yes, ai-input=yes\nAllow: /\n", $body);
    }

    #[Test]
    public function testASiteCanKeepTrainingCrawlersAllowed(): void
    {
        $site = $this->site(robotsTxt: ['blockTrainingCrawlers' => false]);

        $body = (string) $this->process('/robots.txt', $site, $this->handler())->getBody();

        self::assertStringNotContainsString('Disallow: /', $body);
        self::assertStringContainsString('User-Agent: GPTBot', $body);
    }

    private function handler(string $body = self::ROBOTS, int $status = 200, string $type = 'text/plain; charset=utf-8'): RequestHandlerInterface
    {
        $handler = self::createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new HtmlResponse($body, $status, ['Content-Type' => $type]));

        return $handler;
    }

    private function process(string $path, ?Site $site, RequestHandlerInterface $handler): ResponseInterface
    {
        $request = new ServerRequest('https://example.com' . $path, 'GET');
        if (null !== $site) {
            $request = $request->withAttribute('site', $site);
        }

        return (new RobotsTxtMiddleware(new RobotsTxtAiCrawlerGroups(), new StreamFactory()))->process($request, $handler);
    }

    #[Test]
    public function testTheSitesRobotsTxtGetsTheNamedGroups(): void
    {
        $response = $this->process('/robots.txt', $this->site(), $this->handler());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('User-Agent: GPTBot', (string) $response->getBody());
        self::assertStringEndsWith(self::ROBOTS, (string) $response->getBody());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function testASiteUnderAPathGetsItUnderThatPath(): void
    {
        $response = $this->process('/sub/robots.txt', $this->site(base: 'https://example.com/sub/'), $this->handler());

        self::assertStringContainsString('User-Agent: GPTBot', (string) $response->getBody());
    }

    #[Test]
    public function testASiteThatSwitchedItOffKeepsItsFile(): void
    {
        $response = $this->process('/robots.txt', $this->site(false), $this->handler());

        self::assertSame(self::ROBOTS, (string) $response->getBody());
    }

    #[Test]
    public function testOtherPathsAndAnswersAreLeftAlone(): void
    {
        self::assertSame(self::ROBOTS, (string) $this->process('/en/robots.txt', $this->site(), $this->handler())->getBody());
        self::assertSame(self::ROBOTS, (string) $this->process('/robots.txt', null, $this->handler())->getBody());
        self::assertSame(self::ROBOTS, (string) $this->process('/robots.txt', $this->site(), $this->handler(status: 404))->getBody());
        self::assertSame(self::ROBOTS, (string) $this->process('/robots.txt', $this->site(), $this->handler(type: 'text/html; charset=utf-8'))->getBody());
    }
}
