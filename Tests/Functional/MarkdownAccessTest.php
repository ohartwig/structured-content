<?php

declare(strict_types=1);

namespace Koh\StructuredContent\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Who may read an answer, and who may store it: the whole frontend chain runs,
 * so the access check is the one a visitor meets.
 */
final class MarkdownAccessTest extends FunctionalTestCase
{
    private const PUBLIC = 'public, max-age=3600';
    private const PRIVATE = 'private, no-store';

    protected array $testExtensionsToLoad = ['koh/structured-content'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/MarkdownAccess.csv');
        $this->setUpFrontendRootPage(1);
        $this->getConnectionPool()->getConnectionForTable('sys_template')
            ->update('sys_template', ['config' => "page = PAGE\npage.10 = TEXT\npage.10.value = html"], ['pid' => 1]);
        $directory = Environment::getConfigPath() . '/sites/test';
        @mkdir($directory, 0o777, true);
        file_put_contents($directory . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => 'https://example.test/',
            'websiteTitle' => 'Example',
            'dependencies' => ['koh/structured-content'],
            'languages' => [['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'enabled' => true]],
        ], 5));
    }

    #[Test]
    public function aVisitorGetsThePublicPartsAndTheyMayBeCached(): void
    {
        $response = $this->markdown('/');

        self::assertSame('text/markdown; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame(self::PUBLIC, $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Public text', (string) $response->getBody());
        self::assertStringNotContainsString('Text for members', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function restrictedPages(): iterable
    {
        yield 'behind a login' => ['/members', 'Text of the members page'];
        yield 'hidden' => ['/hidden', 'Text of the hidden page'];
    }

    #[Test]
    #[DataProvider('restrictedPages')]
    public function aVisitorNeverReadsARestrictedPage(string $path, string $text): void
    {
        $response = $this->markdown($path);

        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
        self::assertStringNotContainsString($text, (string) $response->getBody());
    }

    #[Test]
    public function whatAMemberReadsIsNotStoredForOthers(): void
    {
        $member = (new InternalRequestContext())->withFrontendUserId(1);
        foreach (['/' => 'Text for members', '/members' => 'Text of the members page'] as $path => $text) {
            $response = $this->markdown($path, $member);

            self::assertStringContainsString($text, (string) $response->getBody());
            self::assertSame(self::PRIVATE, $response->getHeaderLine('Cache-Control'), $path);
        }
    }

    #[Test]
    public function whatAnEditorPreviewsIsNotStoredForOthers(): void
    {
        $response = $this->markdown('/hidden', (new InternalRequestContext())->withBackendUserId(1));

        self::assertStringContainsString('Text of the hidden page', (string) $response->getBody());
        self::assertSame(self::PRIVATE, $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function theGeneratedFilesFollowTheSameRule(): void
    {
        $visitor = $this->request('/llms-full.md');
        self::assertSame(self::PUBLIC, $visitor->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('Text for members', (string) $visitor->getBody());

        $member = $this->request('/llms-full.md', (new InternalRequestContext())->withFrontendUserId(1));
        self::assertStringContainsString('Text for members', (string) $member->getBody());
        self::assertSame(self::PRIVATE, $member->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function anAnswerIsNotStoredLongerThanThePageIsOnline(): void
    {
        // The request reads the time from the date aspect, which TYPO3 fills
        // from EXEC_TIME at bootstrap. Counting from time() instead let a
        // slow runner cross a second and answer 601 (main pipelines 662081, 662578).
        $now = (int) ($GLOBALS['EXEC_TIME'] ?? time());
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['endtime' => $now + 600], ['uid' => 1]);

        self::assertSame(1, preg_match('/^public, max-age=(\d+)$/', $this->markdown('/')->getHeaderLine('Cache-Control'), $match));
        self::assertGreaterThan(0, (int) $match[1]);
        self::assertLessThanOrEqual(600, (int) $match[1]);
    }

    #[Test]
    public function aWeightOfZeroRefusesMarkdown(): void
    {
        foreach (['text/html, text/markdown;q=0', 'text/markdown; q=0.000, */*'] as $accept) {
            self::assertStringStartsNotWith('text/markdown', $this->request('/', null, $accept)->getHeaderLine('Content-Type'), $accept);
        }
        self::assertStringStartsWith('text/markdown', $this->request('/', null, 'text/html, text/markdown;q=0.5')->getHeaderLine('Content-Type'));
    }

    private function markdown(string $path, ?InternalRequestContext $context = null): ResponseInterface
    {
        return $this->request($path, $context, 'text/markdown');
    }

    private function request(string $path, ?InternalRequestContext $context = null, string $accept = '*/*'): ResponseInterface
    {
        return $this->executeFrontendSubRequest(
            (new InternalRequest('https://example.test' . $path))->withHeader('Accept', $accept),
            $context,
        );
    }
}
