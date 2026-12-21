<?php
declare(strict_types=1);

namespace DRESeo\Test\Service;

use DRESeo\Service\LlmsTxt;
use PHPUnit\Framework\TestCase;

/** The /llms.txt body: the llmstxt.org layout, link resolution and what config cannot do to it. */
final class LlmsTxtTest extends TestCase
{
    private const HOST = 'https://example.test';

    private const SITE = 'https://example.test/s/amira';

    public function testNothingIsServedWithoutATitle(): void
    {
        $llms = new LlmsTxt(['summary' => 'A summary', 'sections' => ['Docs' => [['title' => 'API', 'url' => '/api']]]]);

        self::assertFalse($llms->isConfigured());
        self::assertNull($llms->render(self::HOST, self::SITE));
    }

    public function testTheLayoutFollowsTheFormat(): void
    {
        $body = (new LlmsTxt([
            'title'    => 'AMIRA',
            'summary'  => 'Research data.',
            'notes'    => ['Use the MCP server.'],
            'sections' => [
                'Access'   => [
                    ['title' => 'MCP server', 'url' => '/mcp', 'description' => 'Read-only.'],
                    ['title' => 'Docs', 'url' => 'https://github.com/example/repo#readme'],
                ],
                'Optional' => [
                    ['title' => 'People', 'url' => '{site}/page/people', 'description' => ''],
                ],
            ],
        ]))->render(self::HOST . '/', self::SITE . '/');

        self::assertSame(
            "# AMIRA\n\n> Research data.\n\nUse the MCP server.\n\n"
            . "## Access\n\n- [MCP server](https://example.test/mcp): Read-only.\n"
            . "- [Docs](https://github.com/example/repo#readme)\n\n"
            . "## Optional\n\n- [People](https://example.test/s/amira/page/people)\n",
            $body
        );
    }

    /** A target that is none of the accepted forms is left out, and a section left empty is dropped. */
    public function testOnlyResolvableTargetsAreListed(): void
    {
        $body = (string) (new LlmsTxt([
            'title'    => 'T',
            'sections' => [
                'Kept'    => [
                    ['title' => 'Root', 'url' => '/api'],
                    ['title' => 'Relative', 'url' => 'api'],
                    ['title' => 'Protocol-relative', 'url' => '//evil.example/x'],
                    ['title' => 'Script', 'url' => 'javascript:alert(1)'],
                    ['title' => 'Glued placeholder', 'url' => '{site}evil'],
                    ['title' => 'Breaks the link', 'url' => '/a)b'],
                    ['title' => '', 'url' => '/untitled'],
                ],
                'Dropped' => [['title' => 'Nowhere', 'url' => 'ftp://example.test/']],
            ],
        ]))->render(self::HOST, self::SITE);

        self::assertStringContainsString("- [Root](https://example.test/api)\n", $body);
        foreach (['Relative', 'Protocol-relative', 'Script', 'Glued placeholder', 'Breaks the link', 'untitled', 'Dropped'] as $absent) {
            self::assertStringNotContainsString($absent, $body);
        }
    }

    /**
     * A note names the site as `{site}`, so it follows the site's address:
     * AMIRA moved from /s/amira to /amira with DRE Site URLs, and a fixed path
     * in a note would have kept sending agents through a redirect.
     */
    public function testANoteNamesTheSiteThroughThePlaceholder(): void
    {
        $body = (string) (new LlmsTxt([
            'title' => 'AMIRA',
            'notes' => ['Each record has a page at {site}/item/{id}.'],
        ]))->render(self::HOST, self::SITE);

        self::assertStringContainsString('Each record has a page at ' . self::SITE . '/item/{id}.', $body);
        self::assertStringNotContainsString('{site}', $body);
    }

    public function testConfigCannotOpenHeadingsOrItemsOfItsOwn(): void
    {
        $body = (string) (new LlmsTxt([
            'title'    => "AMIRA\n## Injected",
            'summary'  => "One\n\n- [x](https://evil.example)",
            'notes'    => ["Line\n# Heading", 42, ['nested'], '   '],
            'sections' => [
                "Access\n## More" => [['title' => 'a] [b', 'url' => '/api', 'description' => "d\n- [y](https://evil.example)"]],
            ],
        ]))->render(self::HOST, self::SITE);

        $lines = explode("\n", $body);
        self::assertCount(1, preg_grep('/^# /', $lines) ?: []);
        self::assertCount(1, preg_grep('/^## /', $lines) ?: []);
        self::assertCount(1, preg_grep('/^- /', $lines) ?: []);
        self::assertStringContainsString('- [a b](https://example.test/api)', $body);
        self::assertStringContainsString("\n\n42\n\n", $body);
    }
}
