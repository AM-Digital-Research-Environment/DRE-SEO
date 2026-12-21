<?php
declare(strict_types=1);

namespace DRESeo\Service;

/**
 * The /llms.txt body (https://llmstxt.org): a short Markdown guide that tells
 * a language-model agent what the site holds and where its machine-readable
 * entry points are, so that it queries the MCP server, the API or the linked
 * data instead of scraping pages. The content is the instance's
 * `dre_seo.llms` block (config/instance.config.php); this class only lays it
 * out in the format's order: an H1 title, a blockquote summary, free
 * paragraphs, then H2 sections of `- [title](url): description` links.
 *
 * Link targets are written in config as an absolute http(s) URL, a path from
 * the host root (`/mcp`), or a path under the default site (`{site}/page/…`),
 * so the file follows the host it is served from, staging included. Anything
 * else is dropped rather than published as a broken link. A note may name the
 * site the same way (`{site}/item/{id}`), so it follows the site's address
 * when DRE Site URLs moves it (`/s/amira` became `/amira`).
 */
final class LlmsTxt
{
    /** Stands for the default site's URL at the start of a link target. */
    public const SITE_PLACEHOLDER = '{site}';

    private readonly string $title;

    private readonly string $summary;

    /** @var list<string> */
    private readonly array $notes;

    /** @var array<string,list<array{title:string,url:string,description:string}>> */
    private readonly array $sections;

    /** @param array<mixed> $config the `dre_seo.llms` block */
    public function __construct(array $config = [])
    {
        $this->title = self::line($config['title'] ?? '');
        $this->summary = self::line($config['summary'] ?? '');
        $notes = [];
        foreach (is_array($config['notes'] ?? null) ? $config['notes'] : [] as $note) {
            $note = self::line($note);
            if ($note !== '') {
                $notes[] = $note;
            }
        }
        $this->notes = $notes;

        $sections = [];
        foreach (is_array($config['sections'] ?? null) ? $config['sections'] : [] as $name => $links) {
            $name = self::line($name);
            if ($name === '' || !is_array($links)) {
                continue;
            }
            foreach ($links as $link) {
                if (!is_array($link)) {
                    continue;
                }
                $title = self::linkText($link['title'] ?? '');
                $url = self::line($link['url'] ?? '');
                if ($title === '' || $url === '') {
                    continue;
                }
                $sections[$name][] = [
                    'title' => $title,
                    'url' => $url,
                    'description' => self::line($link['description'] ?? ''),
                ];
            }
        }
        $this->sections = $sections;
    }

    /** Whether the instance configured a file to serve: a title is the minimum. */
    public function isConfigured(): bool
    {
        return $this->title !== '';
    }

    /**
     * @param string $hostUrl scheme, host and port, without a trailing slash
     * @param string $siteUrl the default site's URL, for `{site}` targets
     * @return string|null null when nothing is configured
     */
    public function render(string $hostUrl, string $siteUrl): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }
        $hostUrl = rtrim($hostUrl, '/');
        $siteUrl = rtrim($siteUrl, '/');

        $blocks = ['# ' . $this->title];
        if ($this->summary !== '') {
            $blocks[] = '> ' . $this->summary;
        }
        foreach ($this->notes as $note) {
            $blocks[] = $siteUrl !== '' ? str_replace(self::SITE_PLACEHOLDER, $siteUrl, $note) : $note;
        }
        foreach ($this->sections as $name => $links) {
            $lines = [];
            foreach ($links as $link) {
                $url = self::resolve($link['url'], $hostUrl, $siteUrl);
                if ($url === null) {
                    continue;
                }
                $lines[] = '- [' . $link['title'] . '](' . $url . ')'
                    . ($link['description'] !== '' ? ': ' . $link['description'] : '');
            }
            if ($lines !== []) {
                $blocks[] = '## ' . $name . "\n\n" . implode("\n", $lines);
            }
        }
        return implode("\n\n", $blocks) . "\n";
    }

    /** An absolute URL for a configured target, or null when it is none of the accepted forms. */
    private static function resolve(string $target, string $hostUrl, string $siteUrl): ?string
    {
        if (str_starts_with($target, self::SITE_PLACEHOLDER)) {
            $rest = substr($target, strlen(self::SITE_PLACEHOLDER));
            return ($rest === '' || $rest[0] === '/') && $siteUrl !== '' ? self::safe($siteUrl . $rest) : null;
        }
        if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return self::safe($hostUrl . $target);
        }
        if (preg_match('#^https?://[^/\s]+#i', $target) === 1) {
            return self::safe($target);
        }
        return null;
    }

    /** A URL that cannot close the Markdown link around it. */
    private static function safe(string $url): ?string
    {
        return preg_match('/[\s()<>]/', $url) === 1 ? null : $url;
    }

    /**
     * One line of text: a stray newline in config must not be able to open a
     * heading or a list item of its own.
     */
    private static function line(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    /** Link text, without the brackets that would end it early. */
    private static function linkText(mixed $value): string
    {
        return trim(str_replace(['[', ']'], '', self::line($value)));
    }
}
