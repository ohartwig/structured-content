<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Presentation\Event;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Collects the endpoints an agent can call on this site, for the
 * "## Agent endpoints" section of the llms.txt.
 *
 * Dispatched by the llms.txt middleware for every llms.txt it answers (not for
 * llms-full.md). Listeners add an endpoint with {@see add()}; when at least one
 * exists, the file ends with the section, one line per endpoint:
 *
 *     ## Agent endpoints
 *
 *     - [Search for Agents](https://example.com/.well-known/search): Site search in Markdown …
 *
 * The same section a Sylius shop's llms.txt carries (koh/sylius-agent-contracts).
 * Without endpoints the file is unchanged, so the event costs nothing on sites
 * that do not use it.
 *
 * Title and description are flattened to one line and cannot open a link, a
 * heading or a list of their own; the URL must be an absolute http(s) URL. A
 * listener therefore has nothing to escape itself.
 *
 * The answer is a public, cacheable response: put nothing in it that depends
 * on the visitor.
 */
final class LlmsTxtAgentEndpointsEvent
{
    public const string SECTION_HEADING = 'Agent endpoints';

    private const string URL_PATTERN = '~^https?://[^\s<>()\[\]"\'`\\\\]+$~D';

    private const int MAX_TEXT_LENGTH = 300;

    /** @var array<string, array{title: string, url: string, description: string}> by URL */
    private array $endpoints = [];

    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly Site $site,
        private readonly int $languageId,
    ) {}

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getSite(): Site
    {
        return $this->site;
    }

    public function getLanguageId(): int
    {
        return $this->languageId;
    }

    /**
     * Adds an endpoint, replacing one with the same URL.
     *
     * @throws \InvalidArgumentException for an empty title or a URL that is not absolute http(s)
     */
    public function add(string $title, string $url, string $description = ''): void
    {
        $title = self::linkText($title);
        if ('' === $title) {
            throw new \InvalidArgumentException('An agent endpoint needs a title.', 1798456801);
        }
        if (1 !== preg_match(self::URL_PATTERN, $url)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an absolute http(s) URL.', $url), 1798456802);
        }

        $this->endpoints[$url] = ['title' => $title, 'url' => $url, 'description' => self::inline($description)];
    }

    /** @return list<array{title: string, url: string, description: string}> */
    public function getEndpoints(): array
    {
        return array_values($this->endpoints);
    }

    /**
     * The section, starting with a blank line and ending with a newline, or ''
     * when no listener added an endpoint.
     */
    public function render(): string
    {
        if ([] === $this->endpoints) {
            return '';
        }

        $lines = ['', '## ' . self::SECTION_HEADING, ''];
        foreach ($this->endpoints as $endpoint) {
            $line = '- [' . $endpoint['title'] . '](' . $endpoint['url'] . ')';
            if ('' !== $endpoint['description']) {
                $line .= ': ' . $endpoint['description'];
            }
            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * One line of plain text: every line break and control character
     * (C1 controls such as NEL, U+2028 and U+2029 included) becomes a space, a backslash is
     * escaped, angle brackets and a leading block marker lose their meaning,
     * and the text is cut to a sane length.
     */
    private static function inline(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}]|\x{2028}|\x{2029}/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $text = str_replace(['\\', '<', '>'], ['\\\\', '&lt;', '&gt;'], $text);
        if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            $text = rtrim(mb_substr($text, 0, self::MAX_TEXT_LENGTH - 1)) . '…';
        }
        if (1 === preg_match('/^[#>\-+*]|^\d+[.)]/', $text)) {
            $text = '\\' . $text;
        }

        return $text;
    }

    /** Like {@see inline()}, and brackets cannot close the link early. */
    private static function linkText(string $text): string
    {
        return str_replace(['[', ']'], ['(', ')'], self::inline($text));
    }
}
