<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Presentation\Event;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Collects the YAML front matter of a page's Markdown rendition.
 *
 * Dispatched by the Markdown negotiation middleware for every page it answers
 * as `text/markdown`. Listeners add top-level entries with {@see set()}; when
 * at least one entry exists, the rendition starts with a `---` fenced YAML
 * block holding them, followed by the page itself. Without entries the
 * rendition is unchanged, so the event costs nothing on sites that do not
 * use it.
 *
 * Values are plain data — scalars, null and arrays of those — and are dumped
 * with the Symfony YAML component, which quotes every string that could end
 * a scalar or the block. A listener therefore cannot forge a fence or a
 * second key by accident, and has nothing to escape itself.
 *
 * The answer is a public, cacheable response: put nothing in it that depends
 * on the visitor.
 */
final class MarkdownFrontMatterEvent
{
    private const string KEY_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/D';

    /** How deep arrays may nest inside one entry. */
    private const int MAX_DEPTH = 8;

    /** @var array<string, mixed> */
    private array $frontMatter = [];

    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly Site $site,
        private readonly int $pageId,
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

    public function getPageId(): int
    {
        return $this->pageId;
    }

    public function getLanguageId(): int
    {
        return $this->languageId;
    }

    /**
     * Sets a top-level entry, replacing one of the same key.
     *
     * @param string $key   a plain YAML key: letters, digits, `_`, `.`, `-`, starting with a letter or `_`
     * @param mixed  $value a scalar, null, or a (nested) array of those
     *
     * @throws \InvalidArgumentException
     */
    public function set(string $key, mixed $value): void
    {
        if (1 !== preg_match(self::KEY_PATTERN, $key)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid front-matter key.', $key), 1797787201);
        }
        if (!self::isPlainData($value)) {
            throw new \InvalidArgumentException(sprintf('The front-matter entry "%s" must hold scalars, null or arrays of those.', $key), 1797787202);
        }

        $this->frontMatter[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->frontMatter);
    }

    public function remove(string $key): void
    {
        unset($this->frontMatter[$key]);
    }

    /** @return array<string, mixed> */
    public function getFrontMatter(): array
    {
        return $this->frontMatter;
    }

    /**
     * The fenced front-matter block followed by a blank line, or '' when no
     * listener added anything.
     */
    public function render(): string
    {
        if ([] === $this->frontMatter) {
            return '';
        }

        return "---\n" . Yaml::dump($this->frontMatter, \PHP_INT_MAX, 2, Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE) . "---\n\n";
    }

    private static function isPlainData(mixed $value, int $depth = 0): bool
    {
        if (null === $value || is_scalar($value)) {
            return true;
        }
        if (!is_array($value) || $depth >= self::MAX_DEPTH) {
            return false;
        }
        foreach ($value as $item) {
            if (!self::isPlainData($item, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
