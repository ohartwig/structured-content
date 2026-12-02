<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Presentation\Middleware;

use Koh\StructuredContent\Application\Service\RobotsTxtAiCrawlerGroups;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Names the AI crawlers in the site's /robots.txt, grouped by purpose,
 * with the rules the `*` group already gives them.
 *
 * The robots.txt itself stays where it is written: a `staticText` route in
 * the site configuration. This middleware wraps the static route resolver,
 * lets it answer, and only rewrites a successful plain-text answer for the
 * site root's robots.txt. Every site that loads the set gets the named
 * groups without repeating the crawler list in each installation; a site
 * switches it off with `structuredContent.robotsTxt.nameAiCrawlers: false`.
 * Crawlers used only for model training get `Disallow: /` unless the site
 * sets `structuredContent.robotsTxt.blockTrainingCrawlers: false`.
 */
final readonly class RobotsTxtMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RobotsTxtAiCrawlerGroups $groups,
        private StreamFactoryInterface $streamFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        $site = $request->getAttribute('site');
        if (!$site instanceof Site || !self::isRobotsTxt($request->getUri()->getPath(), $site)) {
            return $response;
        }
        $settings = $site->getSettings();
        if (!(bool) $settings->get('structuredContent.enabled', true)
            || !(bool) $settings->get('structuredContent.robotsTxt.nameAiCrawlers', true)
        ) {
            return $response;
        }
        if (200 !== $response->getStatusCode()
            || !str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/plain')
        ) {
            return $response;
        }

        $body = (string) $response->getBody();
        $rewritten = $this->groups->apply(
            $body,
            (bool) $settings->get('structuredContent.robotsTxt.blockTrainingCrawlers', true),
        );
        if ($rewritten === $body) {
            return $response;
        }

        return $response
            ->withBody($this->streamFactory->createStream($rewritten))
            ->withoutHeader('Content-Length');
    }

    public static function isRobotsTxt(string $path, Site $site): bool
    {
        return $path === rtrim($site->getBase()->getPath(), '/') . '/robots.txt';
    }
}
