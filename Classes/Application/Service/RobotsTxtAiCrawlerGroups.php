<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Application\Service;

/**
 * Names the AI crawlers in a robots.txt that governs them only through
 * `User-Agent: *`; apart from the optional training block below, without
 * changing what any of them may fetch.
 *
 * A crawler that finds a group naming it ignores the `*` group (RFC 9309,
 * 2.2.1). The groups added here therefore carry a verbatim copy of every rule
 * line of the `*` group - Allow, Disallow, Content-Signal, Crawl-delay - so
 * each named crawler ends up with exactly the rules it had before. What
 * changes is only that the file now says, per purpose, which crawlers it
 * means: model training, search index, fetches on behalf of a user.
 *
 * The body is left untouched when it has no `*` group to copy from, or when
 * it already names one of these crawlers: then somebody wrote explicit rules
 * for them, and those are not second-guessed.
 *
 * The token table follows the operators' own documentation as recorded in
 * the handbook (product/visibility-measurement.md, "Crawler tokens", read
 * 2026-11-28). Classic search crawlers (Googlebot, bingbot, Applebot) are
 * deliberately not named: their rules are search rules, set for search.
 *
 * Crawlers whose only documented use is model training may be shut out
 * (`$blockTraining`): their group then says `Disallow: /`, keeping the
 * Content-Signal line. Training tokens whose operator documents a second
 * use that answers people - Google-Extended (grounding in Gemini apps and
 * Vertex AI), meta-externalagent (also indexing for Meta's AI products),
 * Amazonbot (also answers in Amazon's products) - sit in a group of their
 * own and keep the rules of `*`: blocking them would also take the site out
 * of those answers. Operators' pages read 2026-12-02.
 */
final readonly class RobotsTxtAiCrawlerGroups
{
    /** Groups whose tokens are only used for model training. */
    public const string TRAINING_ONLY = 'model training only';

    /** @var array<string, list<string>> purpose label => user-agent tokens */
    public const array GROUPS = [
        self::TRAINING_ONLY => [
            'GPTBot',
            'ClaudeBot',
            'Applebot-Extended',
            'MistralAI-Training',
            'CCBot',
        ],
        'model training, also used for answers' => [
            'Google-Extended',
            'meta-externalagent',
            'Amazonbot',
        ],
        'search index' => [
            'OAI-SearchBot',
            'Claude-SearchBot',
            'PerplexityBot',
            'Meta-WebIndexer',
            'Amzn-SearchBot',
            'MistralAI-Index',
        ],
        'fetches on behalf of a user' => [
            'ChatGPT-User',
            'Claude-User',
            'Perplexity-User',
            'Google-Agent',
            'meta-externalfetcher',
            'Amzn-User',
            'MistralAI-User',
        ],
    ];

    public function apply(string $body, bool $blockTraining = false): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $body);
        if (false === $lines) {
            return $body;
        }

        $wildcardStart = null;
        $wildcardRules = [];
        $inWildcard = false;
        $lastWasAgent = false;
        $named = self::namedTokens();

        foreach ($lines as $index => $raw) {
            $line = trim(explode('#', $raw, 2)[0]);
            if ('' === $line) {
                continue;
            }
            $colon = strpos($line, ':');
            if (false === $colon) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));

            if ('user-agent' === $key) {
                if (isset($named[strtolower($value)])) {
                    return $body;
                }
                if (!$lastWasAgent) {
                    // A new group starts.
                    $inWildcard = false;
                }
                if ('*' === $value) {
                    $inWildcard = true;
                    $wildcardStart ??= self::groupStart($lines, $index);
                }
                $lastWasAgent = true;

                continue;
            }

            $lastWasAgent = false;
            // Sitemap is not a group member (RFC 9309, 2.3.5): it stays where
            // it is and is not copied.
            if ($inWildcard && 'sitemap' !== $key) {
                $wildcardRules[] = $line;
            }
        }

        if (null === $wildcardStart || [] === $wildcardRules) {
            return $body;
        }

        $eol = str_contains($body, "\r\n") ? "\r\n" : "\n";
        $insert = [];
        foreach (self::GROUPS as $purpose => $tokens) {
            $insert[] = '# AI crawlers: ' . $purpose;
            foreach ($tokens as $token) {
                $insert[] = 'User-Agent: ' . $token;
            }
            if ($blockTraining && self::TRAINING_ONLY === $purpose) {
                // Keep everything but the path rules, then shut the door.
                foreach ($wildcardRules as $rule) {
                    if (1 !== preg_match('/^(allow|disallow)\s*:/i', $rule)) {
                        $insert[] = $rule;
                    }
                }
                $insert[] = 'Disallow: /';
            } else {
                foreach ($wildcardRules as $rule) {
                    $insert[] = $rule;
                }
            }
            $insert[] = '';
        }

        array_splice($lines, $wildcardStart, 0, $insert);

        return implode($eol, $lines);
    }

    /**
     * Index of the first user-agent line of the group that contains the line
     * at $index, so the new groups go in front of the whole `*` group.
     *
     * @param list<string> $lines
     */
    private static function groupStart(array $lines, int $index): int
    {
        $start = $index;
        for ($i = $index - 1; $i >= 0; --$i) {
            $line = trim(explode('#', $lines[$i], 2)[0]);
            if ('' === $line) {
                continue;
            }
            if (1 !== preg_match('/^user-agent\s*:/i', $line)) {
                break;
            }
            $start = $i;
        }

        return $start;
    }

    /** @return array<string, true> lower-cased tokens */
    private static function namedTokens(): array
    {
        $named = [];
        foreach (self::GROUPS as $tokens) {
            foreach ($tokens as $token) {
                $named[strtolower($token)] = true;
            }
        }
        // Older or alternative names that equally mean "this file already
        // has rules for AI crawlers".
        foreach (['anthropic-ai', 'claude-web', 'cohere-ai', 'bytespider', 'applebot-extended'] as $token) {
            $named[$token] = true;
        }

        return $named;
    }
}
