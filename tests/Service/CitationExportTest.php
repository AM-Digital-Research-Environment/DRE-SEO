<?php
declare(strict_types=1);

namespace DRESeo\Test\Service;

use DRESeo\Service\Citation\CitationRecord;
use DRESeo\Service\Citation\Creator;
use DRESeo\Service\Citation\IssuedDate;
use DRESeo\Service\CitationExport;
use DRESeo\Service\CitationFormatter;
use DRESeo\Service\CitationKind;
use DRESeo\Service\HttpCache;
use PHPUnit\Framework\TestCase;

/** The BibTeX, RIS, CSL-JSON and plain-text downloads served at /cite. */
final class CitationExportTest extends TestCase
{
    private static function exportFixture(CitationKind $kind = CitationKind::Article, ?string $degree = null): CitationRecord
    {
        return new CitationRecord(
            id: 42,
            kind: $kind,
            title: 'Muslim Politics',
            authors: [Creator::parse('Jean-Louis Triaud', false)],
            editors: [Creator::parse('David Robinson', false)],
            issued: IssuedDate::parse('2018-12-07'),
            container: 'Journal of African History',
            publisher: 'Brill',
            volume: '42',
            issue: '3',
            pageFirst: '185',
            pageLast: '209',
            issn: '1234-5678',
            doi: '10.1234/ab_cd',
            url: 'https://data.africamultiple.uni-bayreuth.de/s/amira/item/42',
            language: 'English',
            abstract: 'An abstract.',
            keywords: ['Islam', 'Benin'],
            accession: 'abz-01-0000',
            degree: $degree,
        );
    }

    public function testBibTeXCarriesTheEntryTypeCiteKeyAndJournalFields(): void
    {
        $bibtex = (new CitationExport())->serialize(self::exportFixture(), 'bibtex');

        $this->assertTrue(str_starts_with($bibtex, '@article{abz-01-0000,'), 'entry type and cite key');
        $this->assertTrue(str_contains($bibtex, 'author    = {Triaud, Jean-Louis}'), 'inverted author');
        $this->assertTrue(str_contains($bibtex, 'editor    = {Robinson, David}'), 'editor');
        $this->assertTrue(str_contains($bibtex, 'title     = {{Muslim Politics}}'), 'title case is brace-protected');
        $this->assertTrue(str_contains($bibtex, 'journal   = {Journal of African History}'), 'container is the journal');
        $this->assertTrue(str_contains($bibtex, 'year      = {2018}'), 'year');
        $this->assertTrue(str_contains($bibtex, 'pages     = {185--209}'), 'en-dashed page range');
        $this->assertTrue(str_contains($bibtex, 'issn      = {1234-5678}'), 'issn');
        $this->assertTrue(str_contains($bibtex, 'keywords  = {Islam, Benin}'), 'keywords');
        $this->assertTrue(str_ends_with($bibtex, "}\n"), 'the entry is closed');
    }

    public function testBibTeXLeavesDOIAndURLVerbatimButEscapesLaTeXSpecialsElsewhere(): void
    {
        $export = new CitationExport();
        $record = new CitationRecord(
            id: 1,
            kind: CitationKind::Book,
            title: 'Faith & Power_now',
            authors: [Creator::parse('Africa Multiple Cluster of Excellence', true)],
            publisher: 'Brill',
            doi: '10.1234/ab_cd',
            url: 'https://example.test/s/amira/item/1?x=a_b',
        );
        $bibtex = $export->serialize($record, 'bibtex');

        // An underscore must reach biber literally inside doi/url…
        $this->assertTrue(str_contains($bibtex, 'doi       = {10.1234/ab_cd}'), 'the DOI is verbatim');
        $this->assertTrue(str_contains($bibtex, 'url       = {https://example.test/s/amira/item/1?x=a_b}'), 'the URL is verbatim');
        // …but must be escaped in a title, where LaTeX would read it as a subscript.
        $this->assertTrue(str_contains($bibtex, 'Faith \\& Power\\_now'), 'LaTeX specials are escaped in text fields');
        // An institution stays one braced field so BibTeX cannot split it.
        $this->assertTrue(str_contains($bibtex, 'author    = {{Africa Multiple Cluster of Excellence}}'), 'institution braced');
    }

    public function testBibTeXRoutesTheContainerByKind(): void
    {
        $export = new CitationExport();
        // Field names are column-aligned to the widest key in the entry, so match
        // the field rather than a fixed run of spaces.
        $field = static fn (string $bibtex, string $name, string $value): bool
            => (bool) preg_match('/\b' . $name . '\s+= \{' . preg_quote($value, '/') . '\}/', $bibtex);

        $conference = $export->serialize(self::exportFixture(CitationKind::Conference), 'bibtex');
        $this->assertTrue(str_starts_with($conference, '@inproceedings{'), 'conference entry type');
        $this->assertTrue($field($conference, 'booktitle', 'Journal of African History'), 'proceedings in booktitle');

        $thesis = $export->serialize(self::exportFixture(CitationKind::Thesis, 'doctoral'), 'bibtex');
        $this->assertTrue(str_starts_with($thesis, '@phdthesis{'), 'thesis entry type');
        $this->assertTrue($field($thesis, 'school', 'Brill'), 'the awarding institution is the school');
        $this->assertTrue(!preg_match('/^\s*type\s/m', $thesis), 'a dissertation needs no type override');

        // Classic BibTeX has no bachelor's or generic thesis; `type` relabels them.
        $masters = $export->serialize(self::exportFixture(CitationKind::Thesis, 'masters'), 'bibtex');
        $this->assertTrue(str_starts_with($masters, '@mastersthesis{'), "master's thesis entry type");
        $bachelors = $export->serialize(self::exportFixture(CitationKind::Thesis, 'bachelors'), 'bibtex');
        $this->assertTrue(str_starts_with($bachelors, '@mastersthesis{'), "bachelor's thesis entry type");
        $this->assertTrue($field($bachelors, 'type', "Bachelor's thesis"), "a bachelor's thesis is relabelled");
        $habilitation = $export->serialize(self::exportFixture(CitationKind::Thesis), 'bibtex');
        $this->assertTrue(str_starts_with($habilitation, '@phdthesis{'), 'a thesis with no degree stays @phdthesis');
        $this->assertTrue($field($habilitation, 'type', 'Thesis'), 'but is not printed as a PhD');

        $report = $export->serialize(self::exportFixture(CitationKind::Report), 'bibtex');
        $this->assertTrue(str_starts_with($report, '@techreport{'), 'report entry type');
        $this->assertTrue($field($report, 'institution', 'Brill'), 'the issuing body is the institution');

        $this->assertTrue(str_starts_with($export->serialize(self::exportFixture(CitationKind::Dataset), 'bibtex'), '@dataset{'));
    }

    public function testARecordWithNoAccessionIdFallsBackToAnItemCiteKey(): void
    {
        $export = new CitationExport();
        $record = new CitationRecord(id: 42, kind: CitationKind::Item, title: 'A record');

        $this->assertTrue(str_starts_with($export->serialize($record, 'bibtex'), '@misc{item-42,'));
        $this->assertSame('item-42.bib', $export->filename($record, 'bibtex'));
    }

    public function testRISIsCRLFDelimitedTypedAndTerminated(): void
    {
        $ris = (new CitationExport())->serialize(self::exportFixture(), 'ris');

        $this->assertTrue(str_starts_with($ris, "TY  - JOUR\r\n"), 'the type tag opens the record');
        $this->assertTrue(str_contains($ris, "AU  - Triaud, Jean-Louis\r\n"), 'author');
        $this->assertTrue(str_contains($ris, "ED  - Robinson, David\r\n"), 'editor');
        $this->assertTrue(str_contains($ris, "T2  - Journal of African History\r\n"), 'container in T2');
        $this->assertTrue(str_contains($ris, "PY  - 2018\r\n"), 'year');
        $this->assertTrue(str_contains($ris, "DA  - 2018/12/07\r\n"), 'full date, zero-padded');
        $this->assertTrue(str_contains($ris, "SP  - 185\r\n"), 'start page');
        $this->assertTrue(str_contains($ris, "EP  - 209\r\n"), 'end page');
        $this->assertTrue(str_contains($ris, "SN  - 1234-5678\r\n"), 'issn in the standard-number slot');
        $this->assertTrue(str_contains($ris, "DO  - 10.1234/ab_cd\r\n"), 'doi');
        $this->assertTrue(str_contains($ris, "KW  - Islam\r\n") && str_contains($ris, "KW  - Benin\r\n"), 'one KW per keyword');
        $this->assertTrue(str_ends_with($ris, "ER  - \r\n"), 'the end tag closes the record');
    }

    public function testAnIntervalIsARangeWhereTheFormatHasOneAndItsYearWhereNot(): void
    {
        $record = new CitationRecord(
            id: 7722,
            kind: CitationKind::Item,
            title: 'Field recordings',
            issued: IssuedDate::parse('1950-01-01/1962-01-01'),
        );
        $export = new CitationExport();

        $csl = json_decode($export->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame([[1950, 1, 1], [1962, 1, 1]], $csl['issued']['date-parts'], 'a CSL date range');

        $ris = $export->serialize($record, 'ris');
        $this->assertTrue(str_contains($ris, "PY  - 1950\r\n"), 'RIS holds one year');
        $this->assertTrue(str_contains($ris, "DA  - 1950\r\n"), 'never 1 January 1950');

        $bibtex = $export->serialize($record, 'bibtex');
        $this->assertSame(1, preg_match('/^  date +=\s\{1950-01-01\/1962-01-01\},$/m', $bibtex), 'a biblatex date range');
    }

    public function testABooksPageCountIsItsTotalNeverItsPages(): void
    {
        $book = new CitationRecord(id: 41169, kind: CitationKind::Book, title: 'Decolonial Horizons', pageCount: '310');
        $export = new CitationExport();

        $bibtex = $export->serialize($book, 'bibtex');
        $this->assertSame(1, preg_match('/^  pagetotal +=\s\{310\},$/m', $bibtex), 'biblatex pagetotal');
        $this->assertTrue(!str_contains($bibtex, 'pages '), 'no page range');

        $csl = json_decode($export->serialize($book, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('310', $csl['number-of-pages']);
        $this->assertTrue(!array_key_exists('page', $csl));
    }

    public function testASeriesNumberIsBiblatexNumberNotAVolume(): void
    {
        $export = new CitationExport();
        // /s/amira/item/41169: book 4 of the series Africa Multiple.
        $book = new CitationRecord(id: 41169, kind: CitationKind::Book, title: 'Decolonial Horizons', container: 'Africa Multiple', volume: '4');
        $bibtex = $export->serialize($book, 'bibtex');
        $this->assertSame(1, preg_match('/^  number +=\s\{4\},$/m', $bibtex));
        $this->assertSame(0, preg_match('/^  volume /m', $bibtex), 'not one volume of a multi-volume work');

        // /s/amira/item/46451: a working paper's number.
        $report = new CitationRecord(id: 46451, kind: CitationKind::Report, title: 'Lockdowns', container: 'CREMA Working Paper', volume: '2020-09');
        $this->assertSame(1, preg_match('/^  number +=\s\{2020-09\},$/m', $export->serialize($report, 'bibtex')));

        // A volume of a multi-volume book with no series stays a volume.
        $volume = new CitationRecord(id: 1, kind: CitationKind::Book, title: 'Handbook', volume: '2');
        $this->assertSame(1, preg_match('/^  volume +=\s\{2\},$/m', $export->serialize($volume, 'bibtex')));

        // CSL-JSON draws the same line: a series number is collection-number,
        // a volume with no series stays a volume.
        $csl = json_decode($export->serialize($book, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('Africa Multiple', $csl['collection-title']);
        $this->assertSame('4', $csl['collection-number']);
        $this->assertTrue(!array_key_exists('volume', $csl), 'not one volume of a multi-volume work');

        $csl = json_decode($export->serialize($volume, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('2', $csl['volume']);
        $this->assertTrue(!array_key_exists('collection-number', $csl), 'no series to number it in');
        $this->assertTrue(!array_key_exists('collection-title', $csl));

        $csl = json_decode($export->serialize($report, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('2020-09', $csl['collection-number']);
    }

    public function testAKeywordHoldingACommaStaysOneKeyword(): void
    {
        $record = new CitationRecord(id: 1, kind: CitationKind::Book, title: 'A book', keywords: ['Africa Multiple', 'Schramm, Katharina']);
        $bibtex = (new CitationExport())->serialize($record, 'bibtex');

        $this->assertStringContainsString('{Africa Multiple, {Schramm, Katharina}}', $bibtex);
    }

    public function testBracesInAValueCannotCloseTheBibTeXField(): void
    {
        $record = new CitationRecord(id: 1, kind: CitationKind::Book, title: 'Odd} title', abstract: 'x}, author = {y');
        $bibtex = (new CitationExport())->serialize($record, 'bibtex');

        // BibTeX counts a backslashed brace too, so a brace is a command.
        $this->assertStringContainsString('title    = {{Odd\textbraceright{} title}}', $bibtex);
        $this->assertStringContainsString('abstract = {x\textbraceright{}, author = \textbraceleft{}y}', $bibtex);
        $this->assertSame(0, preg_match('/^  author/m', $bibtex), 'no injected field');
        foreach (explode("\n", trim($bibtex)) as $line) {
            if (str_starts_with($line, '  ')) {
                $this->assertSame(substr_count($line, '{'), substr_count($line, '}'), "balanced: {$line}");
            }
        }
    }

    public function testVerbatimFieldsAndPagesCannotUnbalanceTheEntry(): void
    {
        $record = new CitationRecord(
            id: 1,
            kind: CitationKind::Article,
            title: 'A title',
            pageFirst: 'S-1',
            pageLast: 'S-5',
            doi: '10.1000/a}b',
            url: "https://example.test/{x}\nnext",
        );
        $bibtex = (new CitationExport())->serialize($record, 'bibtex');

        $this->assertStringContainsString('pages = {S-1--S-5}', $bibtex, 'only the range separator is an en dash');
        $this->assertStringContainsString('doi   = {10.1000/a%7Db}', $bibtex);
        $this->assertStringContainsString('url   = {https://example.test/%7Bx%7Dnext}', $bibtex);
    }

    public function testInvalidUtf8NeitherEmptiesCslJsonNorBreaksARisRecord(): void
    {
        $record = new CitationRecord(id: 1, kind: CitationKind::Article, title: "Caf\xE9", abstract: "Bad \xE9 byte\nER  - \nTY  - JOUR");
        $export = new CitationExport();

        $csl = json_decode((string) $export->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame("Caf\u{FFFD}", $csl['title']);

        $ris = (string) $export->serialize($record, 'ris');
        $this->assertSame(1, preg_match_all('/^TY  - /m', $ris), 'no injected record');
        $this->assertSame(1, preg_match_all('/^ER  - /m', $ris));
        $this->assertStringContainsString('ER  - TY  - JOUR', $ris, 'the newlines are collapsed');

        $this->assertStringContainsString('Caf', (string) $export->serialize($record, 'txt'));
    }

    public function testCslLanguageIsTheLocaleCode(): void
    {
        $record = new CitationRecord(id: 1, kind: CitationKind::Article, title: 'Ein Artikel', language: 'German', languageCode: 'de');
        $csl = json_decode((new CitationExport())->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];

        $this->assertSame('de', $csl['language']);
    }

    public function testRISCollapsesNewlinesInsideAValue(): void
    {
        $record = new CitationRecord(
            id: 1,
            kind: CitationKind::Item,
            title: 'A record',
            abstract: "First line.\nSecond line."
        );
        $ris = (new CitationExport())->serialize($record, 'ris');

        $this->assertTrue(str_contains($ris, 'AB  - First line. Second line.'), 'a value stays on one line');
    }

    public function testCSLJSONIsAnArrayOfOneTypedItem(): void
    {
        $json = (new CitationExport())->serialize(self::exportFixture(), 'csljson');
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue(is_array($decoded) && count($decoded) === 1, 'CSL-JSON is an array of items');
        $item = $decoded[0];
        $this->assertSame('abz-01-0000', $item['id']);
        $this->assertSame('article-journal', $item['type']);
        $this->assertSame('Muslim Politics', $item['title']);
        $this->assertSame('Triaud', $item['author'][0]['family']);
        $this->assertSame('Jean-Louis', $item['author'][0]['given']);
        $this->assertSame('Journal of African History', $item['container-title']);
        $this->assertSame([[2018, 12, 7]], $item['issued']['date-parts']);
        $this->assertSame('185-209', $item['page']);
        $this->assertSame('1234-5678', $item['ISSN']);
        $this->assertSame('10.1234/ab_cd', $item['DOI']);
    }

    public function testCSLJSONKeepsAnInstitutionAsALiteralName(): void
    {
        $record = new CitationRecord(
            id: 1,
            kind: CitationKind::Report,
            title: 'Annual report',
            authors: [Creator::parse('Africa Multiple Cluster of Excellence', true)]
        );
        $decoded = json_decode(
            (string) (new CitationExport())->serialize($record, 'csljson'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            ['literal' => 'Africa Multiple Cluster of Excellence'],
            $decoded[0]['author'][0]
        );
    }

    public function testADateLessRecordOmitsTheIssuedBlockEntirely(): void
    {
        $record = new CitationRecord(id: 1, kind: CitationKind::Item, title: 'A record');
        $decoded = json_decode(
            (string) (new CitationExport())->serialize($record, 'csljson'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $this->assertTrue(!array_key_exists('issued', $decoded[0]), 'no date means no date-parts');
        $this->assertTrue(!str_contains((string) (new CitationExport())->serialize($record, 'ris'), 'PY  - '));
    }

    public function testDownloadFilenamesAreSanitisedAndExtensionCorrect(): void
    {
        $export = new CitationExport();
        $record = self::exportFixture();

        $this->assertSame('abz-01-0000.bib', $export->filename($record, 'bibtex'));
        $this->assertSame('abz-01-0000.ris', $export->filename($record, 'ris'));
        $this->assertSame('abz-01-0000.json', $export->filename($record, 'csljson'));

        $awkward = new CitationRecord(id: 7, kind: CitationKind::Item, accession: 'a b/c"d');
        $name = $export->filename($awkward, 'bibtex');
        $this->assertTrue((bool) preg_match('/^[A-Za-z0-9._-]+$/', $name), "unsafe filename: {$name}");
    }

    public function testAnUnknownFormatSerialisesToNothing(): void
    {
        $this->assertSame(null, (new CitationExport())->serialize(self::exportFixture(), 'endnote'));
    }

    public function testAnAuthorityRecordExportsAsAWebPageOfTheDatabase(): void
    {
        $export = new CitationExport();
        $record = new CitationRecord(
            id: 778,
            kind: CitationKind::Person,
            title: 'Aas, Norbert',
            publisher: 'Africa Multiple Cluster of Excellence',
            url: 'https://data.africamultiple.uni-bayreuth.de/s/amira/item/778',
            genre: 'Person record',
            archive: 'AMIRA',
            updated: IssuedDate::parse('2026-06-09'),
        );

        $ris = $export->serialize($record, 'ris');
        $this->assertTrue(str_starts_with($ris, "TY  - ELEC\r\n"), 'RIS web page');
        $this->assertTrue(str_contains($ris, "T2  - AMIRA\r\n"), 'the site is the secondary title');
        $this->assertTrue(str_contains($ris, "M3  - Person record\r\n"), 'the record type is the website type');
        $this->assertTrue(str_contains($ris, "DA  - 2026/06/09\r\n"), 'dated by its last change');
        $this->assertTrue(!str_contains($ris, 'AU  - '), 'an entry has no author');

        $csl = json_decode((string) $export->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('webpage', $csl['type']);
        $this->assertSame('AMIRA', $csl['container-title']);
        $this->assertSame('Person record', $csl['genre']);
        $this->assertSame([[2026, 6, 9]], $csl['issued']['date-parts']);

        $bibtex = $export->serialize($record, 'bibtex');
        $this->assertTrue(str_starts_with($bibtex, '@online{item-778,'), 'biblatex @online');
        $this->assertTrue((bool) preg_match('/organization\s+= \{AMIRA\}/', $bibtex), 'the database hosts the page');
        $this->assertTrue((bool) preg_match('/date\s+= \{2026-06-09\}/', $bibtex), 'biblatex full date');
    }

    public function testABookExportsItsSeriesAsASeriesNotAContainer(): void
    {
        $export = new CitationExport();
        $record = new CitationRecord(
            id: 1,
            kind: CitationKind::Book,
            title: 'Writing the Slave Trade Trauma',
            container: 'Afrikanische Literaturen',
            publisher: 'Akademische Verlagsanstalt',
            volume: '1',
            isbn: '978-3-96091-668-0',
            place: 'München',
        );

        $csl = json_decode((string) $export->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('Afrikanische Literaturen', $csl['collection-title']);
        $this->assertSame('1', $csl['collection-number']);
        $this->assertTrue(!isset($csl['container-title']), 'a book sits in no container');
        $this->assertSame('München', $csl['publisher-place']);

        $bibtex = $export->serialize($record, 'bibtex');
        $this->assertTrue((bool) preg_match('/series\s+= \{Afrikanische Literaturen\}/', $bibtex), 'BibTeX series');
        $this->assertTrue((bool) preg_match('/address\s+= \{München\}/', $bibtex), 'BibTeX address');

        $ris = $export->serialize($record, 'ris');
        $this->assertTrue(str_contains($ris, "T2  - Afrikanische Literaturen\r\n"), 'Zotero reads a book T2 as its series');
        $this->assertTrue(str_contains($ris, "SN  - 978-3-96091-668-0\r\n"), 'the ISBN');
    }

    public function testRisGivesABooksIsbnBeforeItsSeriesIssn(): void
    {
        $ris = static fn (CitationKind $kind): string => (string) (new CitationExport())->serialize(
            new CitationRecord(id: 1, kind: $kind, title: 'A title', issn: '1234-5678', isbn: '978-3-96091-668-0'),
            'ris'
        );

        $this->assertStringContainsString("SN  - 978-3-96091-668-0\r\n", $ris(CitationKind::Chapter));
        $this->assertStringContainsString("SN  - 978-3-96091-668-0\r\n", $ris(CitationKind::Book));
        $this->assertStringContainsString("SN  - 1234-5678\r\n", $ris(CitationKind::Article));
    }

    public function testAChapterExportsItsBooksSeriesAndNumber(): void
    {
        $export = new CitationExport();
        $record = new CitationRecord(
            id: 1,
            kind: CitationKind::Chapter,
            title: 'A chapter',
            authors: [Creator::parse('Ada Example', false)],
            publisher: 'University of Bayreuth',
            bookTitle: 'Africa*n Relations',
            series: 'University of Bayreuth African Studies Online',
            seriesNumber: '11',
        );

        $csl = json_decode((string) $export->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('Africa*n Relations', $csl['container-title']);
        $this->assertSame('University of Bayreuth African Studies Online', $csl['collection-title']);
        $this->assertSame('11', $csl['collection-number']);
        $this->assertArrayNotHasKey('volume', $csl);

        $bibtex = $export->serialize($record, 'bibtex');
        $this->assertTrue((bool) preg_match('/series\s+= \{University of Bayreuth African Studies Online\}/', $bibtex), 'BibTeX series');
        $this->assertTrue((bool) preg_match('/number\s+= \{11\}/', $bibtex), 'biblatex number');
        $this->assertFalse((bool) preg_match('/volume\s+=/', $bibtex));

        $ris = $export->serialize($record, 'ris');
        $this->assertTrue(str_contains($ris, "T2  - Africa*n Relations\r\n"), 'the book');
        $this->assertTrue(str_contains($ris, "T3  - University of Bayreuth African Studies Online\r\n"), 'Zotero reads a book section T3 as its series');
        $this->assertTrue(str_contains($ris, "SV  - 11\r\n"), 'and SV as its series number');

        $chicago = (new CitationFormatter())->format($record, 'chicago');
        $this->assertStringContainsString('University of Bayreuth African Studies Online 11.', $chicago);
    }

    public function testAResearchItemExportsTheArchiveThatHoldsIt(): void
    {
        $record = new CitationRecord(
            id: 8179,
            kind: CitationKind::Item,
            title: 'Untitled',
            container: 'Liberian broadcasts',
            accession: 'abn-99-009f',
            genre: 'Moving image',
            archive: 'AMIRA',
        );
        $export = new CitationExport();

        $ris = $export->serialize($record, 'ris');
        $this->assertTrue(str_contains($ris, "DB  - AMIRA\r\n") && str_contains($ris, "AN  - abn-99-009f\r\n"), 'archive and accession');

        $csl = json_decode((string) $export->serialize($record, 'csljson'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('AMIRA', $csl['archive']);
        $this->assertSame('abn-99-009f', $csl['archive_location']);
        $this->assertSame('Moving image', $csl['genre']);
    }

    public function testThePlainTextDownloadIsTheDefaultStyleWithoutMarkup(): void
    {
        $export = new CitationExport(new CitationFormatter(), 'chicago');

        $text = $export->serialize(self::exportFixture(), 'txt');

        $this->assertTrue(str_starts_with($text, 'Triaud, Jean-Louis.'), 'Chicago, author first: ' . $text);
        $this->assertTrue(!str_contains($text, '<') && !str_contains($text, '&'), 'no markup or entities');
        $this->assertTrue(str_contains($text, '“Muslim Politics.”'), 'typographic quotes survive as UTF-8');
        $this->assertTrue(str_ends_with($text, "https://doi.org/10.1234/ab_cd.\n"), 'one line, newline-terminated');
        $this->assertSame('abz-01-0000.txt', $export->filename(self::exportFixture(), 'txt'), 'deterministic filename');
        $this->assertSame('text/plain; charset=utf-8', CitationExport::FORMATS['txt'][1]);
        $this->assertSame($text, $export->serialize(self::exportFixture(), 'txt'), 'deterministic body');
    }

    public function testCitationDownloadsRevalidateByTheirETagAlone(): void
    {
        $etag = HttpCache::etag('body');

        $this->assertTrue(HttpCache::notModified($etag, $etag));
        $this->assertTrue(HttpCache::notModified($etag, '"other", W/' . $etag));
        $this->assertTrue(HttpCache::notModified($etag, '*'));
        $this->assertTrue(!HttpCache::notModified($etag, '"other"'));
        $this->assertTrue(!HttpCache::notModified($etag, HttpCache::etag('corrected body')), 'a changed body is sent again');
        $this->assertTrue(!HttpCache::notModified($etag, null), 'no condition, no 304');
        $this->assertTrue(!HttpCache::notModified($etag, ' '));
    }

    /** What the export words itself follows the language asked for; the record's values do not. */
    public function testAFrenchDownloadIsWordedInFrench(): void
    {
        $export = new CitationExport(new CitationFormatter());
        $thesis = self::exportFixture(CitationKind::Thesis, 'masters');

        $this->assertSame("Master's thesis", json_decode((string) $export->serialize($thesis, 'csljson'), true)[0]['genre']);
        $this->assertSame('Mémoire de master', json_decode((string) $export->serialize($thesis, 'csljson', 'fr'), true)[0]['genre']);
        $this->assertStringContainsString("M3  - Mémoire de master\r\n", (string) $export->serialize($thesis, 'ris', 'fr'));
        $this->assertStringContainsString('Thèse', (string) $export->serialize(self::exportFixture(CitationKind::Thesis), 'bibtex', 'fr'));
        $this->assertSame(
            (new CitationFormatter())->entryLabel(self::exportFixture(CitationKind::Person), 'fr'),
            json_decode((string) $export->serialize(self::exportFixture(CitationKind::Person), 'csljson', 'fr'), true)[0]['genre']
        );
        $this->assertNotSame($export->serialize($thesis, 'txt'), $export->serialize($thesis, 'txt', 'fr'));
        foreach (['bibtex', 'ris', 'csljson', 'txt'] as $format) {
            $this->assertStringContainsString($thesis->title, (string) $export->serialize($thesis, $format, 'fr'));
            $this->assertSame($export->serialize($thesis, $format), $export->serialize($thesis, $format, 'en'), 'English unless asked');
        }
    }
}
