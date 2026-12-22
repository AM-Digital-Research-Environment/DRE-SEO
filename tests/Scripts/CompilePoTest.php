<?php
declare(strict_types=1);

namespace DRESeo\Test\Scripts;

use DRESeo\Service\Citation\CitationRecord;
use DRESeo\Service\CitationFormatter;
use DRESeo\Service\CitationKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function DRESeo\Scripts\catalogue;
use function DRESeo\Scripts\compilePo;
use function DRESeo\Scripts\poProblems;

/**
 * .github/scripts/compile-po.php on a scratch catalogue: what reaches the .mo
 * Omeka loads, read back with a minimal .mo reader; and the checks of its
 * library (lib/po.php), on faulty entries and on the French the module ships.
 */
final class CompilePoTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/dre-seo-po-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/language', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/language/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root . '/language');
        @rmdir($this->root);
    }

    public function testTheCatalogueKeepsItsHeaderContextAndPluralsAndDropsFuzzyEntries(): void
    {
        file_put_contents($this->root . '/language/de_DE.po', implode("\n", [
            'msgid ""',
            'msgstr ""',
            '"Language: de_DE\n"',
            '"Plural-Forms: nplurals=2; plural=(n != 1);\n"',
            '',
            'msgid "Save"',
            'msgstr "Speichern"',
            '',
            '#, fuzzy',
            'msgid "Regenerate"',
            'msgstr "Neu erzeugen?"',
            '',
            'msgctxt "button"',
            'msgid "Open"',
            'msgstr "Öffnen"',
            '',
            'msgid "%d item"',
            'msgid_plural "%d items"',
            'msgstr[0] "%d Objekt"',
            'msgstr[1] "%d Objekte"',
            'msgid "Untranslated"',
            'msgstr ""',
            '',
        ]));

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/.github/scripts/compile-po.php')
            . ' ' . escapeshellarg('--root=' . $this->root), $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        $entries = self::readMo((string) file_get_contents($this->root . '/language/de_DE.mo'));
        $this->assertStringContainsString('plural=(n != 1)', $entries[''], "the catalogue's own Plural-Forms");
        $this->assertSame('Speichern', $entries['Save']);
        $this->assertArrayNotHasKey('Regenerate', $entries, 'a fuzzy entry is not a translation');
        $this->assertSame('Öffnen', $entries["button\x04Open"]);
        $this->assertSame("%d Objekt\0%d Objekte", $entries["%d item\0%d items"]);
        $this->assertArrayNotHasKey('Untranslated', $entries);
    }

    /** @return array<string,array{string,string,string}> .po file name, its entry's lines, the problem reported */
    public static function faultyEntries(): array
    {
        $one = static fn (string $translation): string => 'msgid "%1$s in %2$s"' . "\n" . 'msgstr "' . $translation . '"';
        return [
            'missing' => ['fr.po', '', 'is missing'],
            'untranslated' => ['fr.po', $one(''), 'is not translated'],
            'fuzzy' => ['fr.po', "#, fuzzy\n" . $one('%1$s dans %2$s'), 'is not translated'],
            'a lost placeholder' => ['fr.po', $one('%1$s'), 'has the placeholders'],
            'an invented placeholder' => ['fr.po', $one('%1$s dans %2$s, %3$s'), 'has the placeholders'],
            'gone from the template' => ['fr.po', $one('%1$s dans %2$s') . "\n\nmsgid \"Old\"\nmsgstr \"Vieux\"", 'is not in template.pot'],
            'translated twice' => ['fr.po', $one('%1$s dans %2$s') . "\n\n" . $one('%1$s en %2$s'), 'is translated twice'],
            'an ordinary space before a colon' => ['fr.po', $one('%1$s : %2$s'), 'wrong spacing'],
            'a straight apostrophe' => ['fr.po', $one("%1\$s à l'intérieur de %2\$s"), 'straight apostrophe'],
            'another plural rule than core' => [
                'fr.po',
                "msgid \"\"\nmsgstr \"Plural-Forms: nplurals=2; plural=(n > 1);\\n\"\n\n" . $one('%1$s dans %2$s')
                    . "\n\nmsgid \"%d page\"\nmsgid_plural \"%d pages\"\nmsgstr[0] \"%d page\"\nmsgstr[1] \"%d pages\"",
                "must be core's",
            ],
        ];
    }

    #[DataProvider('faultyEntries')]
    public function testTheCheckNamesWhatIsWrongWithACatalogue(string $file, string $text, string $problem): void
    {
        $template = 'msgid "%1$s in %2$s"' . "\n" . 'msgstr ""';
        if (str_contains($text, 'msgid_plural')) {
            $template .= "\n\nmsgid \"%d page\"\nmsgid_plural \"%d pages\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"";
        }

        $problems = poProblems($template, $text, $file);

        $this->assertCount(1, $problems, implode("\n", $problems));
        $this->assertStringContainsString($problem, $problems[0]);
    }

    public function testAGoodCatalogueHasNoProblemAndATypographyRuleIsFrenchOnly(): void
    {
        $template = 'msgid "%1$s in %2$s"' . "\n" . 'msgstr ""';
        $entry = static fn (string $text): string => 'msgid "%1$s in %2$s"' . "\n" . 'msgstr "' . $text . '"';

        $this->assertSame([], poProblems($template, $entry("%2\$s\u{00A0}: «\u{00A0}%1\$s\u{00A0}»"), 'fr.po'));
        $this->assertSame([], poProblems($template, $entry("%1\$s: it's %2\$s"), 'de_DE.po'));
    }

    /** The catalogue the repository ships: what `compile-po.php --check` checks in CI. */
    public function testTheFrenchCatalogueIsCompleteAndCompiled(): void
    {
        $language = dirname(__DIR__, 2) . '/language/';
        $po = (string) file_get_contents($language . 'fr.po');

        $this->assertSame([], poProblems((string) file_get_contents($language . 'template.pot'), $po, 'language/fr.po'));
        $this->assertSame(
            bin2hex(compilePo($po, 'fr')),
            bin2hex((string) file_get_contents($language . 'fr.mo')),
            'language/fr.mo is stale: run composer i18n'
        );
    }

    /** A rule of another length than core's three fails every French page. */
    public function testACatalogueWithoutPluralsDeclaresNoPluralRule(): void
    {
        $shipped = self::readMo((string) file_get_contents(dirname(__DIR__, 2) . '/language/fr.mo'));
        $this->assertStringNotContainsString('Plural-Forms', $shipped['']);

        $header = catalogue("msgid \"\"\nmsgstr \"Language: fr\\nPlural-Forms: nplurals=2; plural=(n > 1);\\n\"\n", 'fr')[''];
        $this->assertSame("Language: fr\n", $header);
    }

    /** The page's text and the citation beside it name a record the same way. */
    public function testTheRecordTypesAreTheCitationFormatters(): void
    {
        $french = catalogue((string) file_get_contents(dirname(__DIR__, 2) . '/language/fr.po'), 'fr');
        $formatter = new CitationFormatter();
        foreach (CitationKind::cases() as $kind) {
            if ($kind->entryLabel() !== null) {
                $record = new CitationRecord(id: 1, kind: $kind, title: 'A record');
                $this->assertSame($formatter->entryLabel($record, 'fr'), $french[$kind->entryLabel()] ?? null);
            }
        }
    }

    /** @return array<string,string> */
    private static function readMo(string $mo): array
    {
        $header = unpack('Vmagic/Vrevision/Vcount/Voriginals/Vtranslations', $mo);
        self::assertIsArray($header);
        $entries = [];
        for ($i = 0; $i < $header['count']; $i++) {
            $id = unpack('Vlength/Voffset', $mo, $header['originals'] + $i * 8);
            $str = unpack('Vlength/Voffset', $mo, $header['translations'] + $i * 8);
            self::assertIsArray($id);
            self::assertIsArray($str);
            $entries[substr($mo, $id['offset'], $id['length'])] = substr($mo, $str['offset'], $str['length']);
        }
        return $entries;
    }
}
