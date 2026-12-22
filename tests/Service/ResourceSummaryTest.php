<?php
declare(strict_types=1);

namespace DRESeo\Test\Service;

use DRESeo\Service\CitationKindMap;
use DRESeo\Service\ResourceSummary;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use PHPUnit\Framework\TestCase;

/** The meta description written for a record that has none of its own. */
final class ResourceSummaryTest extends TestCase
{
    /** @param (\Closure(string):string)|null $translate */
    private static function resourceSummary(?\Closure $translate = null): ResourceSummary
    {
        $config = require __DIR__ . '/../../config/module.config.php';
        $citation = $config['dre_seo']['citation'];

        return new ResourceSummary(new CitationKindMap($citation['template_kinds'], $citation['default_kind']), $translate);
    }

    public function testARecordWithADescriptionIsDescribedByIt(): void
    {
        $item = new ItemRepresentation('A book', 15, 'book', [
            'dcterms:description' => [new ValueRepresentation("An  account\nof things.")],
        ]);

        $this->assertSame('An account of things.', self::resourceSummary()->describe($item, 'AMIRA'));
    }

    public function testAWorkWithoutADescriptionIsDescribedByItsTypeAuthorsYearAndContainer(): void
    {
        $chapter = new ItemRepresentation('Introduction', 14, 'book chapter', [
            'bibo:authorList' => [
                new ValueRepresentation('', new ItemRepresentation('Fendler, Ute', 4, idValue: 101)),
                new ValueRepresentation('', new ItemRepresentation('Kohl, Marie-Anne', 4, idValue: 102)),
                new ValueRepresentation('', new ItemRepresentation('Vierke, Clarissa', 4, idValue: 103)),
            ],
            'dcterms:date' => [new ValueRepresentation('2024')],
            'dcterms:isPartOf' => [new ValueRepresentation('Of Worlds and Artworks : A Relational View')],
        ]);

        $this->assertSame(
            'Book chapter by Ute Fendler, Marie-Anne Kohl et al. (2024), in Of Worlds and Artworks: A Relational View.',
            self::resourceSummary()->describe($chapter, 'AMIRA')
        );
    }

    public function testAnOrganisationAuthorKeepsItsNameInTheDescription(): void
    {
        $report = new ItemRepresentation('Annual report', 12, 'report', [
            'dcterms:creator' => [new ValueRepresentation('', new ItemRepresentation('Institute of African Studies, University of Bayreuth', 2, idValue: 900))],
            'dcterms:date' => [new ValueRepresentation('2024')],
        ]);

        $this->assertSame(
            'Report by Institute of African Studies, University of Bayreuth (2024).',
            self::resourceSummary()->describe($report, 'AMIRA')
        );
    }

    public function testADescriptiveRecordSaysWhatKindOfRecordItIsAndWhere(): void
    {
        $person = new ItemRepresentation('Aas, Norbert', 4, 'Person');

        $this->assertSame('Aas, Norbert — person record in AMIRA.', self::resourceSummary()->describe($person, 'AMIRA'));
    }

    /** The sentence is in the page's language; what the record says stays as recorded. */
    public function testTheGeneratedSentenceIsTranslatedTheRecordsValuesAreNot(): void
    {
        $french = \DRESeo\Scripts\catalogue((string) file_get_contents(dirname(__DIR__, 2) . '/language/fr.po'), 'fr');
        $summary = self::resourceSummary(static fn (string $text): string => $french[$text] ?? $text);
        $author = static fn (string $name, int $id): ValueRepresentation => new ValueRepresentation('', new ItemRepresentation($name, 4, idValue: $id));

        $this->assertSame(
            'Aas, Norbert — notice de personne dans AMIRA.',
            $summary->describe(new ItemRepresentation('Aas, Norbert', 4, 'Person'), 'AMIRA')
        );
        $this->assertSame('Sans titre — notice de personne.', $summary->describe(new ItemRepresentation('', 4, 'Person'), ''));
        $this->assertSame(
            'Book chapter par Ute Fendler et Marie-Anne Kohl (2024), dans Of Worlds.',
            $summary->describe(new ItemRepresentation('Introduction', 14, 'book chapter', [
                'bibo:authorList' => [$author('Fendler, Ute', 101), $author('Kohl, Marie-Anne', 102)],
                'dcterms:date' => [new ValueRepresentation('2024')],
                'dcterms:isPartOf' => [new ValueRepresentation('Of Worlds')],
            ]), 'AMIRA')
        );
    }
}
